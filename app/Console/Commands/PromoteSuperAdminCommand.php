<?php

namespace App\Console\Commands;

use App\Models\Master\User;
use Illuminate\Console\Command;

class PromoteSuperAdminCommand extends Command
{
    protected $signature = 'prime:super-admin {email : E-mail do usuário do master}';

    protected $description = 'Promove um usuário existente a super administrador da plataforma';

    public function handle(): int
    {
        $user = User::where('email', strtolower(trim($this->argument('email'))))->first();

        if (!$user) {
            $this->error('Usuário não encontrado no banco master.');
            return self::FAILURE;
        }

        if ($user->isSuperAdmin()) {
            $this->info("{$user->email} já é super administrador.");
            return self::SUCCESS;
        }

        $previousRole = $user->role;
        $user->forceFill(['role' => 'super_admin', 'is_active' => true])->save();

        $this->info("{$user->email} promovido de '{$previousRole}' para 'super_admin'.");

        return self::SUCCESS;
    }
}
