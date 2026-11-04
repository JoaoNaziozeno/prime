<?php

namespace App\Http\Controllers\API\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StoreEmployeeRequest;
use App\Http\Requests\Tenant\UpdateEmployeeRequest;
use App\Models\Master\User;
use App\Models\Tenant\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Employee::class);

        $query = Employee::query()->withActiveOrdersCount();

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $digits = preg_replace('/\D/', '', $search);

            $query->where(function ($q) use ($search, $digits) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('nickname', 'like', "%{$search}%")
                    ->orWhere('whatsapp', 'like', "%{$search}%");

                if ($digits !== '') {
                    $q->orWhere('cpf', 'like', "%{$digits}%")
                        ->orWhere('whatsapp', 'like', "%{$digits}%");
                }
            });
        }

        $functionFilter = $request->input('function', $request->input('funcao'));
        if ($functionFilter && $functionFilter !== 'all') {
            $query->where('function', Employee::normalizeFunction((string) $functionFilter));
        }

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }

        $perPage = max(1, min(200, (int) $request->input('per_page', 50)));

        $paginator = $query
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderBy('name')
            ->paginate($perPage);

        $items = collect($paginator->items())->map(fn (Employee $employee) => $this->formatEmployee($employee));

        return response()->json([
            'data' => $items->values(),
            'pagination' => [
                'total' => $paginator->total(),
                'per_page' => $paginator->perPage(),
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
            ],
        ]);
    }

    public function assignable(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user || (!$user->isOwnerInTenant() && !$user->isCounterInTenant() && !$user->isMechanicInTenant() && !$user->hasTenantPermission('orders.view'))) {
            abort(403);
        }

        $employees = Employee::query()
            ->active()
            ->orderBy('name')
            ->get(['id', 'name', 'nickname', 'function', 'color', 'status']);

        return response()->json([
            'data' => $employees,
        ]);
    }

    public function store(StoreEmployeeRequest $request): JsonResponse
    {
        $this->authorize('create', Employee::class);

        $validated = $request->validated();

        $employee = new Employee([
            'name' => $validated['name'],
            'nickname' => $validated['nickname'] ?? null,
            'whatsapp' => $validated['whatsapp'] ?? null,
            'cpf' => $validated['cpf'] ?? null,
            'function' => $validated['function'],
            'status' => $validated['status'] ?? Employee::STATUS_ACTIVE,
            'hired_at' => $validated['hired_at'] ?? null,
            'color' => $validated['color'] ?? '#3B82F6',
            'user_id' => $validated['user_id'] ?? null,
        ]);

        $employee->save();

        $rawInviteToken = null;
        $hasAccess = $request->has('has_system_access')
            ? $request->boolean('has_system_access')
            : (!empty($validated['email']) && !empty($validated['profile']));

        if ($hasAccess) {
            $rawInviteToken = $this->syncSystemAccess($employee, $validated, true);
        }

        $employee = Employee::query()
            ->withActiveOrdersCount()
            ->findOrFail($employee->id);

        return response()->json([
            'message' => 'Membro da equipe cadastrado com sucesso.',
            'data' => $this->formatEmployee($employee, $rawInviteToken),
        ], 201);
    }

    public function show(Employee $employee): JsonResponse
    {
        $this->authorize('view', $employee);

        $loaded = Employee::query()
            ->withActiveOrdersCount()
            ->findOrFail($employee->id);

        return response()->json([
            'data' => $this->formatEmployee($loaded),
        ]);
    }

    public function update(UpdateEmployeeRequest $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        $validated = $request->validated();

        $fillableKeys = ['name', 'nickname', 'whatsapp', 'cpf', 'function', 'status', 'hired_at', 'color', 'user_id'];
        $updateData = array_intersect_key($validated, array_flip($fillableKeys));

        $employee->fill($updateData);
        $employee->save();

        $rawInviteToken = null;

        if ($request->has('has_system_access')) {
            if ($request->boolean('has_system_access')) {
                $rawInviteToken = $this->syncSystemAccess($employee, $validated, false);
            } else {
                $this->disableSystemAccess($employee);
            }
        } elseif (!empty($validated['email']) || !empty($validated['profile'])) {
            $rawInviteToken = $this->syncSystemAccess($employee, $validated, false);
        }

        if ($employee->status === Employee::STATUS_INACTIVE) {
            $this->disableSystemAccess($employee);
        } elseif ($employee->user_id) {
            $user = User::find($employee->user_id);
            if ($user && $request->has('status') && $employee->status === Employee::STATUS_ACTIVE && $request->boolean('has_system_access', true)) {
                $user->update(['is_active' => true]);
            }
        }

        $loaded = Employee::query()
            ->withActiveOrdersCount()
            ->findOrFail($employee->id);

        return response()->json([
            'message' => 'Cadastro atualizado com sucesso.',
            'data' => $this->formatEmployee($loaded, $rawInviteToken),
        ]);
    }

    /**
     * Inactivate employee instead of deleting so OS history stays intact.
     */
    public function destroy(Employee $employee): JsonResponse
    {
        $this->authorize('delete', $employee);

        $employee->update([
            'status' => Employee::STATUS_INACTIVE,
            'invite_token_hash' => null,
            'invite_token_expires_at' => null,
        ]);

        $this->disableSystemAccess($employee);

        $loaded = Employee::query()
            ->withActiveOrdersCount()
            ->findOrFail($employee->id);

        return response()->json([
            'message' => 'Membro da equipe inativado com sucesso.',
            'data' => $this->formatEmployee($loaded),
        ]);
    }

    /**
     * Generate or regenerate a single-use invite token and WhatsApp link.
     */
    public function generateInvite(Request $request, Employee $employee): JsonResponse
    {
        $this->authorize('update', $employee);

        if ($employee->status !== Employee::STATUS_ACTIVE) {
            return response()->json([
                'message' => 'Não é possível gerar convite para um membro inativo.',
            ], 422);
        }

        if (!$employee->user_id) {
            if ($request->filled('email')) {
                $profile = StoreEmployeeRequest::normalizeProfile((string) $request->input('profile', 'Mecânico'));
                $rawToken = $this->syncSystemAccess($employee, [
                    'email' => strtolower(trim((string) $request->input('email'))),
                    'profile' => $profile,
                ], true);

                $loaded = Employee::query()->withActiveOrdersCount()->findOrFail($employee->id);

                return response()->json([
                    'message' => 'Link de convite gerado com sucesso.',
                    'data' => $this->formatEmployee($loaded, $rawToken),
                ]);
            }

            return response()->json([
                'message' => 'Este membro da equipe ainda não possui acesso ao sistema habilitado.',
            ], 422);
        }

        $rawToken = $this->issueInviteToken($employee);

        $loaded = Employee::query()->withActiveOrdersCount()->findOrFail($employee->id);

        return response()->json([
            'message' => 'Link de convite gerado com sucesso.',
            'data' => $this->formatEmployee($loaded, $rawToken),
        ]);
    }

    protected function syncSystemAccess(Employee $employee, array $validated, bool $forceInviteOnNewAccess): ?string
    {
        $company = tenant('company');
        $email = isset($validated['email']) ? strtolower(trim((string) $validated['email'])) : null;
        $profile = $validated['profile'] ?? null;

        $user = $employee->user_id ? User::find($employee->user_id) : null;

        if (!$user && $email) {
            $user = User::where('email', $email)->first();
        }

        // Ensure another employee in this tenant is not already linked to this user
        if ($user) {
            $conflicting = Employee::where('user_id', $user->id)
                ->where('id', '!=', $employee->id)
                ->first();

            if ($conflicting) {
                throw ValidationException::withMessages([
                    'email' => ['Este e-mail já está vinculado a outro membro da equipe.'],
                ]);
            }
        }

        $isNewUser = false;

        if (!$user) {
            if (!$email) {
                throw ValidationException::withMessages([
                    'email' => ['Informe o e-mail para liberar o acesso ao sistema.'],
                ]);
            }

            $user = User::create([
                'name' => $employee->name,
                'email' => $email,
                'phone' => $employee->whatsapp,
                'password' => Hash::make(Str::random(40)),
                'role' => $profile === 'Dono' ? 'admin' : 'user',
                'is_active' => $employee->status === Employee::STATUS_ACTIVE,
            ]);
            $isNewUser = true;
        } else {
            $userUpdates = [
                'name' => $employee->name,
                'is_active' => $employee->status === Employee::STATUS_ACTIVE,
            ];

            if ($email && $email !== $user->email) {
                if (User::where('email', $email)->where('id', '!=', $user->id)->exists()) {
                    throw ValidationException::withMessages([
                        'email' => ['Este e-mail já está em uso por outro usuário.'],
                    ]);
                }
                $userUpdates['email'] = $email;
            }

            if ($employee->whatsapp) {
                $userUpdates['phone'] = $employee->whatsapp;
            }

            if ($profile && !$user->isSuperAdmin()) {
                $userUpdates['role'] = $profile === 'Dono' ? 'admin' : 'user';
            }

            $user->update($userUpdates);
        }

        if ($company) {
            $pivotRole = $profile === 'Dono' ? 'admin' : 'user';
            $company->users()->syncWithoutDetaching([
                $user->id => ['role' => $pivotRole],
            ]);
        }

        if ($profile) {
            $user->syncTenantRole($profile);
        }

        $wasUnlinked = $employee->user_id !== $user->id;
        if ($wasUnlinked) {
            $employee->user_id = $user->id;
            $employee->save();
        }

        if ($isNewUser || $wasUnlinked || $forceInviteOnNewAccess) {
            return $this->issueInviteToken($employee);
        }

        return null;
    }

    protected function disableSystemAccess(Employee $employee): void
    {
        if ($employee->invite_token_hash || $employee->invite_token_expires_at) {
            $employee->update([
                'invite_token_hash' => null,
                'invite_token_expires_at' => null,
            ]);
        }

        if (!$employee->user_id) {
            return;
        }

        $user = User::find($employee->user_id);
        if ($user) {
            $user->update(['is_active' => false]);
            $user->tokens()->delete();
        }
    }

    public function issueInviteToken(Employee $employee): string
    {
        $rawToken = Str::random(64);

        $employee->update([
            'invite_token_hash' => hash('sha256', $rawToken),
            'invite_token_expires_at' => now()->addDays(7),
            'invite_sent_at' => now(),
        ]);

        return $rawToken;
    }

    protected function formatEmployee(Employee $employee, ?string $rawInviteToken = null): array
    {
        $user = $employee->user_id ? User::find($employee->user_id) : null;
        $roleNames = $user ? $user->getTenantRoleNames() : [];
        $profile = $roleNames[0] ?? ($user && $user->role === 'admin' ? 'Dono' : null);

        $hasSystemAccess = (bool) ($user && $user->is_active && $employee->status === Employee::STATUS_ACTIVE);

        $inviteStatus = 'none';
        if ($user) {
            if ($employee->invite_token_hash && $employee->invite_token_expires_at && $employee->invite_token_expires_at->isFuture()) {
                $inviteStatus = 'pending';
            } elseif ($employee->invite_token_hash && $employee->invite_token_expires_at && $employee->invite_token_expires_at->isPast()) {
                $inviteStatus = 'expired';
            } elseif ($user->last_login_at || !$employee->invite_token_hash) {
                $inviteStatus = 'accepted';
            }
        }

        $data = [
            'id' => $employee->id,
            'name' => $employee->name,
            'nickname' => $employee->nickname,
            'display_name' => $employee->display_name,
            'whatsapp' => $employee->whatsapp,
            'cpf' => $employee->cpf,
            'function' => $employee->function,
            'function_label' => $employee->function_label,
            'status' => $employee->status,
            'hired_at' => $employee->hired_at?->format('Y-m-d'),
            'admitido_em' => $employee->admitido_em,
            'color' => $employee->color,
            'user_id' => $employee->user_id,
            'has_system_access' => $hasSystemAccess,
            'email' => $user?->email,
            'profile' => $profile,
            'invite_status' => $inviteStatus,
            'invite_sent_at' => $employee->invite_sent_at?->toIso8601String(),
            'invite_expires_at' => $employee->invite_token_expires_at?->toIso8601String(),
            'active_orders_count' => (int) ($employee->active_orders_count ?? 0),
            'created_at' => $employee->created_at?->toIso8601String(),
            'updated_at' => $employee->updated_at?->toIso8601String(),
        ];

        if ($rawInviteToken !== null) {
            $inviteUrl = $this->buildInviteUrl($rawInviteToken);
            $data['invite_token'] = $rawInviteToken;
            $data['invite_url'] = $inviteUrl;
            $data['whatsapp_url'] = $this->buildWhatsappInviteUrl($employee, $inviteUrl);
        }

        return $data;
    }

    protected function buildInviteUrl(string $rawToken): string
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', config('app.url', 'http://localhost:5173')), '/');
        $tenantSlug = tenant() ? (tenant()->slug ?? tenant()->id) : 'default';

        return "{$frontendUrl}/convite/{$tenantSlug}/{$rawToken}";
    }

    protected function buildWhatsappInviteUrl(Employee $employee, string $inviteUrl): string
    {
        $companyName = tenant('company')?->name ?? 'Oficina';
        $displayName = $employee->display_name;

        $message = "Olá, {$displayName}! Você foi convidado(a) para acessar o sistema da {$companyName}. Crie sua senha pelo link de uso único: {$inviteUrl}";

        $rawPhone = preg_replace('/\D/', '', (string) $employee->whatsapp);
        if ($rawPhone !== '') {
            $phone = str_starts_with($rawPhone, '55') ? $rawPhone : "55{$rawPhone}";
            return "https://wa.me/{$phone}?text=" . rawurlencode($message);
        }

        return 'https://wa.me/?text=' . rawurlencode($message);
    }
}

