<?php

namespace App\Http\Controllers\API\Master;

use App\Http\Controllers\Controller;
use App\Models\Master\AuditLog;
use App\Models\Master\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Módulo Plataforma: usuários super administradores (acesso total à plataforma).
 */
class PlatformSuperAdminController extends Controller
{
    /**
     * GET /api/platform/super-admins
     */
    public function index(Request $request): JsonResponse
    {
        $admins = User::where('role', 'super_admin')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (User $user) => $this->format($user, $request->user()));

        return response()->json(['data' => $admins]);
    }

    /**
     * POST /api/platform/super-admins - cria um novo ou promove um usuário existente (pelo e-mail)
     */
    public function store(Request $request): JsonResponse
    {
        $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
        ]);

        $existing = User::where('email', $validated['email'])->first();

        if ($existing?->isSuperAdmin()) {
            return response()->json([
                'message' => 'Este usuário já é super administrador.',
                'errors' => ['email' => ['Este usuário já é super administrador.']],
            ], 422);
        }

        $password = null;

        if ($existing) {
            // Usuário já existe (ex.: dono de oficina): só promove, a senha continua a dele
            $existing->forceFill(['role' => 'super_admin', 'is_active' => true])->save();
            $user = $existing;
            $description = "Usuário {$user->email} promovido a super administrador";
        } else {
            $password = Str::password(14, symbols: false);
            $user = User::create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'password' => Hash::make($password),
                'role' => 'super_admin',
                'is_active' => true,
            ]);
            $description = "Super administrador {$user->email} criado";
        }

        $this->audit($request, $user, 'created', $description);

        return response()->json([
            'data' => $this->format($user, $request->user()),
            // Mostrada uma única vez; nula quando o usuário já existia
            'password' => $password,
        ], 201);
    }

    /**
     * PATCH /api/platform/super-admins/{user} - ativar/desativar
     */
    public function update(Request $request, User $user): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        if (!$user->isSuperAdmin()) {
            return response()->json(['error' => 'Este usuário não é super administrador.'], 404);
        }

        if (!$validated['is_active']) {
            if ($user->id === $request->user()->id) {
                return response()->json(['error' => 'Você não pode desativar a sua própria conta.'], 422);
            }

            $othersActive = User::where('role', 'super_admin')->where('is_active', true)->where('id', '!=', $user->id)->count();
            if ($othersActive === 0) {
                return response()->json(['error' => 'É preciso manter pelo menos um super administrador ativo.'], 422);
            }
        }

        $user->forceFill(['is_active' => $validated['is_active']])->save();

        if (!$validated['is_active']) {
            $user->tokens()->delete();
        }

        $this->audit($request, $user, 'updated', $validated['is_active']
            ? "Super administrador {$user->email} reativado"
            : "Super administrador {$user->email} desativado");

        return response()->json(['data' => $this->format($user, $request->user())]);
    }

    private function format(User $user, User $actor): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'is_active' => (bool) $user->is_active,
            'two_factor_enabled' => (bool) $user->two_factor_confirmed_at,
            'last_login_at' => $user->last_login_at?->toIso8601String(),
            'is_me' => $user->id === $actor->id,
        ];
    }

    private function audit(Request $request, User $target, string $action, string $description): void
    {
        $actor = $request->user();

        AuditLog::create([
            'user_id' => $actor->id,
            'user_email' => $actor->email,
            'user_name' => $actor->name,
            'model_type' => User::class,
            'model_id' => $target->id,
            'model_name' => $target->email,
            'action' => $action,
            'description' => $description,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'method' => $request->method(),
            'endpoint' => $request->path(),
            'source' => 'platform',
        ]);
    }
}
