<?php

namespace App\Http\Controllers\API\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Master\User;
use App\Models\Tenant\Employee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class EmployeeInviteController extends Controller
{
    public function show(string $token): JsonResponse
    {
        [$employee, $user, $error] = $this->resolveInvite($token);
        if ($error) {
            return $error;
        }

        $roleNames = $user->getTenantRoleNames();
        $profile = $roleNames[0] ?? ($user->role === 'admin' ? 'Dono' : 'Mecânico');

        return response()->json([
            'data' => [
                'employee_id' => $employee->id,
                'name' => $employee->name,
                'nickname' => $employee->nickname,
                'display_name' => $employee->display_name,
                'function' => $employee->function,
                'function_label' => $employee->function_label,
                'email' => $user->email,
                'profile' => $profile,
                'company_name' => tenant('company')?->name ?? 'Oficina',
                'tenant_slug' => tenant()->slug,
                'expires_at' => $employee->invite_token_expires_at?->toIso8601String(),
            ],
        ]);
    }

    public function accept(Request $request, string $token): JsonResponse
    {
        [$employee, $user, $error] = $this->resolveInvite($token);
        if ($error) {
            return $error;
        }

        $validated = $request->validate([
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $user->update([
            'password' => Hash::make($validated['password']),
            'is_active' => true,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ]);

        $employee->update([
            'invite_token_hash' => null,
            'invite_token_expires_at' => null,
        ]);

        return response()->json([
            'message' => 'Senha criada com sucesso! Você já pode acessar o sistema.',
            'data' => [
                'email' => $user->email,
                'name' => $employee->name,
            ],
        ]);
    }

    /**
     * @return array{0: ?Employee, 1: ?User, 2: ?JsonResponse}
     */
    protected function resolveInvite(string $token): array
    {
        if (!function_exists('tenant') || !tenant()) {
            return [null, null, response()->json([
                'message' => 'Oficina não identificada.',
            ], 400)];
        }

        $hash = hash('sha256', $token);
        $employee = Employee::where('invite_token_hash', $hash)->first();

        if (!$employee || !$employee->user_id) {
            return [null, null, response()->json([
                'message' => 'Convite inválido ou já utilizado.',
            ], 404)];
        }

        if ($employee->status !== Employee::STATUS_ACTIVE) {
            return [null, null, response()->json([
                'message' => 'Este cadastro da equipe está inativo.',
            ], 410)];
        }

        if ($employee->invite_token_expires_at && $employee->invite_token_expires_at->isPast()) {
            return [null, null, response()->json([
                'message' => 'Este link de convite expirou. Solicite um novo link ao responsável da oficina.',
            ], 410)];
        }

        $user = User::find($employee->user_id);
        if (!$user) {
            return [null, null, response()->json([
                'message' => 'Conta de usuário não encontrada.',
            ], 404)];
        }

        return [$employee, $user, null];
    }
}

