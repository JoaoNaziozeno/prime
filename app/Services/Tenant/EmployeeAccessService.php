<?php

namespace App\Services\Tenant;

use App\Models\Master\User;
use App\Models\Tenant\Employee;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Acesso ao sistema dos membros da equipe (usuário do master + perfil no tenant + convite).
 * Usado pela tela de Equipe e pelo cadastro de oficinas no módulo Plataforma.
 */
class EmployeeAccessService
{
    /**
     * Cria ou atualiza o usuário do master ligado ao membro da equipe, vincula à empresa
     * do tenant atual, aplica o perfil (Dono, Balcão, Mecânico) e devolve um token de
     * convite quando o acesso é novo.
     */
    public function syncSystemAccess(Employee $employee, array $validated, bool $forceInviteOnNewAccess): ?string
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

    /**
     * Gera o token de convite (válido por 7 dias) e grava apenas o hash.
     */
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
}
