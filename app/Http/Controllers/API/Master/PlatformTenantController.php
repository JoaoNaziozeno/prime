<?php

namespace App\Http\Controllers\API\Master;

use App\Http\Controllers\Controller;
use App\Models\Master\AuditLog;
use App\Models\Master\Company;
use App\Models\Master\Plan;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Services\Master\TenantProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Módulo Plataforma: cadastro e gestão das oficinas (tenants). Acesso só para super administradores.
 */
class PlatformTenantController extends Controller
{
    private const RESERVED_SLUGS = ['api', 'admin', 'www', 'plataforma', 'platform', 'app', 'master', 'central'];

    public function __construct(private TenantProvisioningService $provisioning) {}

    /**
     * GET /api/platform/tenants
     */
    public function index(): JsonResponse
    {
        $tenants = Tenant::with(['company.activeSubscription.plan'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Tenant $tenant) => $this->format($tenant));

        return response()->json(['data' => $tenants]);
    }

    /**
     * GET /api/platform/plans
     */
    public function plans(): JsonResponse
    {
        return response()->json([
            'data' => Plan::where('is_active', true)->orderBy('price')->get(['id', 'name', 'price', 'billing_cycle_days', 'max_users', 'max_branches']),
        ]);
    }

    /**
     * POST /api/platform/tenants - cadastra uma oficina nova
     */
    public function store(Request $request): JsonResponse
    {
        $request->merge([
            'slug' => Str::slug((string) ($request->input('slug') ?: $request->input('name'))),
            'cnpj' => preg_replace('/\D/', '', (string) $request->input('cnpj')) ?: null,
            'owner_email' => strtolower(trim((string) $request->input('owner_email'))),
        ]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => ['required', 'string', 'min:3', 'max:40', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::notIn(self::RESERVED_SLUGS), Rule::unique(Tenant::class, 'slug')],
            // companies.cnpj é NOT NULL e único no master: obrigatório no cadastro de oficina
            'cnpj' => ['required', 'digits:14', Rule::unique(Company::class, 'cnpj')],
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:30',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|size:2',
            'plan_id' => ['required', 'integer', Rule::exists(Plan::class, 'id')],
            'environment' => ['required', Rule::in(TenantProvisioningService::ENVIRONMENTS)],
            'owner_name' => 'required|string|max:255',
            'owner_email' => ['required', 'email', 'max:255', Rule::unique(User::class, 'email')],
            'owner_whatsapp' => 'nullable|string|max:30',
        ], [
            'slug.unique' => 'Já existe uma oficina com este endereço de acesso.',
            'slug.not_in' => 'Este endereço de acesso é reservado.',
            'slug.regex' => 'Use apenas letras minúsculas, números e hífens.',
            'owner_email.unique' => 'Este e-mail já tem uma conta no Prime ERP.',
            'cnpj.unique' => 'Já existe uma empresa cadastrada com este CNPJ.',
            'cnpj.required' => 'Informe o CNPJ da oficina.',
            'cnpj.digits' => 'O CNPJ precisa ter 14 dígitos.',
        ]);

        if (TenantProvisioningService::databaseExists(TenantProvisioningService::databaseNameFor($validated['slug']))) {
            return response()->json([
                'message' => 'Já existe um banco de dados para este endereço de acesso.',
                'errors' => ['slug' => ['Já existe um banco de dados para este endereço de acesso.']],
            ], 422);
        }

        try {
            $result = $this->provisioning->provision($validated, $request->user());
        } catch (Throwable $e) {
            $tenant = Tenant::where('slug', $validated['slug'])->first();

            return response()->json([
                'error' => 'O cadastro parou numa etapa. Corrija o problema e use "Reprocessar".',
                'detail' => $e->getMessage(),
                'tenant' => $tenant ? $this->format($tenant) : null,
            ], 500);
        }

        $this->audit($request, $result['tenant'], 'created', "Oficina {$result['tenant']->slug} cadastrada");

        return response()->json([
            'tenant' => $this->format($result['tenant']),
            'owner_password' => $result['owner_password'],
            'invite_token' => $result['invite_token'],
        ], 201);
    }

    /**
     * POST /api/platform/tenants/{tenant}/retry - reprocessa a partir da etapa que falhou
     */
    public function retry(Request $request, Tenant $tenant): JsonResponse
    {
        if ($tenant->status !== Tenant::STATUS_SETUP) {
            return response()->json(['error' => 'Esta oficina já está configurada.'], 422);
        }

        try {
            $result = $this->provisioning->runSteps($tenant);
        } catch (Throwable $e) {
            return response()->json([
                'error' => 'O cadastro parou novamente.',
                'detail' => $e->getMessage(),
                'tenant' => $this->format($tenant->fresh()),
            ], 500);
        }

        $this->audit($request, $tenant, 'updated', "Cadastro da oficina {$tenant->slug} reprocessado");

        return response()->json([
            'tenant' => $this->format($result['tenant']),
            'owner_password' => $result['owner_password'],
            'invite_token' => $result['invite_token'],
        ]);
    }

    /**
     * PATCH /api/platform/tenants/{tenant}/status - pausar ou reativar
     */
    public function updateStatus(Request $request, Tenant $tenant): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([Tenant::STATUS_ACTIVE, Tenant::STATUS_PAUSED])],
        ]);

        if ($tenant->status === Tenant::STATUS_SETUP) {
            return response()->json(['error' => 'Conclua o cadastro da oficina antes de alterar o status.'], 422);
        }

        $tenant->forceFill(['status' => $validated['status']])->save();

        $this->audit($request, $tenant, 'updated', $validated['status'] === Tenant::STATUS_PAUSED
            ? "Oficina {$tenant->slug} pausada"
            : "Oficina {$tenant->slug} reativada");

        return response()->json(['tenant' => $this->format($tenant->fresh())]);
    }

    /**
     * POST /api/platform/tenants/{tenant}/owner-access - nova senha provisória e novo convite do dono
     */
    public function ownerAccess(Request $request, Tenant $tenant): JsonResponse
    {
        try {
            $result = $this->provisioning->resetOwnerAccess($tenant);
        } catch (Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        $this->audit($request, $tenant, 'custom', "Novo acesso gerado para o dono da oficina {$tenant->slug}");

        return response()->json($result + ['tenant' => $this->format($tenant)]);
    }

    /**
     * DELETE /api/platform/tenants/{tenant} - só demonstração/homologação; apaga também o banco
     */
    public function destroy(Request $request, Tenant $tenant): JsonResponse
    {
        $environment = $tenant->settings['environment'] ?? 'production';

        if ($environment === 'production') {
            return response()->json(['error' => 'Oficinas de produção não podem ser excluídas, apenas pausadas.'], 422);
        }

        if ($request->input('confirm_slug') !== $tenant->slug) {
            return response()->json(['error' => 'Digite o endereço de acesso da oficina para confirmar a exclusão.'], 422);
        }

        $company = $tenant->company;
        $slug = $tenant->slug;

        // forceDelete dispara TenantDeleted → DeleteDatabase (stancl) e apaga o banco da oficina
        $tenant->forceDelete();

        if ($company && $company->tenants()->withTrashed()->doesntExist()) {
            // Desativa contas que só pertenciam a esta oficina (super administradores nunca)
            foreach ($company->users as $user) {
                if (!$user->isSuperAdmin() && $user->companies()->count() === 1) {
                    $user->forceFill(['is_active' => false])->save();
                    $user->tokens()->delete();
                }
            }
            $company->users()->detach();
            $company->subscriptions()->delete();
            $company->delete();
        }

        $this->audit($request, null, 'deleted', "Oficina {$slug} ({$environment}) excluída com o banco de dados");

        return response()->json(null, 204);
    }

    private function format(Tenant $tenant): array
    {
        $settings = $tenant->settings ?? [];
        $subscription = $tenant->company?->activeSubscription;

        return [
            'id' => $tenant->id,
            'slug' => $tenant->slug,
            'name' => $tenant->company?->name,
            'status' => $tenant->status,
            'environment' => $settings['environment'] ?? 'production',
            'database_name' => $tenant->database_name,
            'plan' => $subscription?->plan ? ['id' => $subscription->plan->id, 'name' => $subscription->plan->name] : null,
            'owner' => $settings['owner'] ?? null,
            'provisioning' => $settings['provisioning'] ?? null,
            'city' => $tenant->company?->city,
            'state' => $tenant->company?->state,
            'created_at' => $tenant->created_at?->toIso8601String(),
            'activated_at' => $tenant->activated_at?->toIso8601String(),
        ];
    }

    private function audit(Request $request, ?Tenant $tenant, string $action, string $description): void
    {
        $user = $request->user();

        AuditLog::create([
            'user_id' => $user->id,
            'user_email' => $user->email,
            'user_name' => $user->name,
            'model_type' => Tenant::class,
            'model_id' => null,
            'model_name' => $tenant?->slug,
            'action' => $action,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'method' => $request->method(),
            'endpoint' => $request->path(),
            'metadata' => $tenant ? ['tenant_id' => $tenant->id] : null,
            'source' => 'platform',
        ]);
    }
}
