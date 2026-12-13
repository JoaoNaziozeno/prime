<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class MasterPasswordCommand extends Command
{
    protected $signature = 'prime:master-password {--disable : Remove a senha master (desliga o recurso)}';

    protected $description = 'Define a senha master da plataforma (grava apenas o hash no .env)';

    private const ENV_KEY = 'PRIME_MASTER_PASSWORD_HASH';

    public function handle(): int
    {
        $envPath = app()->environmentFilePath();

        if (!is_file($envPath) || !is_writable($envPath)) {
            $this->error("Não foi possível escrever em {$envPath}.");
            return self::FAILURE;
        }

        if ($this->option('disable')) {
            $this->writeEnv($envPath, null);
            $this->info('Senha master desligada.');
            return self::SUCCESS;
        }

        $password = (string) $this->secret('Nova senha master (mínimo 16 caracteres)');

        if (mb_strlen($password) < 16) {
            $this->error('A senha master precisa ter pelo menos 16 caracteres.');
            return self::FAILURE;
        }

        if ($password !== (string) $this->secret('Repita a senha master')) {
            $this->error('As senhas não conferem.');
            return self::FAILURE;
        }

        $this->writeEnv($envPath, Hash::make($password));

        $this->info('Senha master definida. Apenas o hash foi gravado no .env.');
        $this->warn('Cada uso fica registrado na auditoria. Não compartilhe esta senha.');

        return self::SUCCESS;
    }

    private function writeEnv(string $path, ?string $hash): void
    {
        $lines = preg_split('/\r?\n/', (string) file_get_contents($path));
        $lines = array_values(array_filter($lines, fn ($line) => !str_starts_with($line, self::ENV_KEY . '=')));

        // Remove linhas vazias do fim antes de anexar
        while ($lines && trim(end($lines)) === '') {
            array_pop($lines);
        }

        if ($hash !== null) {
            // Aspas simples: o hash bcrypt tem "$" e não pode ser interpolado pelo dotenv
            $lines[] = self::ENV_KEY . "='{$hash}'";
        }

        file_put_contents($path, implode(PHP_EOL, $lines) . PHP_EOL);
    }
}
