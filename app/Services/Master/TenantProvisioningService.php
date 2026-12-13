<?php

namespace App\Services\Master;

use App\Models\Master\Company;
use App\Models\Master\Plan;
use App\Models\Master\Subscription;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Employee;
use App\Models\Tenant\Setting;
use App\Services\Tenant\EmployeeAccessService;
use Database\Seeders\Tenant\CashManagementSeeder;
use Database\Seeders\Tenant\WorkshopRbacSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Cadastra uma oficina nova na plataforma: empresa, assinatura, tenant, banco de dados,
 * migrações, dados essenciais e acesso do dono.
 *
 * Cada etapa é idempotente e o progresso fica em tenant.settings.provisioning,
 * para que uma falha possa ser reprocessada a partir da etapa que parou.
 */
class TenantProvisioningService
{
    public const STEPS = ['database', 'migrations', 'seed', 'owner', 'activate'];

    public const ENVIRONMENTS = ['production', 'demo', 'staging'];

    public function __construct(private EmployeeAccessService $employeeAccess) {}

    /**
     * Banco do tenant a partir do slug: prime_tenant_<slug com underscores>
     */
    public static function databaseNameFor(string $slug): string
    {
        return 'prime_tenant_' . substr(str_replace('-', '_', $slug), 0, 50);
    }

    public static function databaseExists(string $name): bool
    {
        $connection = DB::connection(config('tenancy.database.template_tenant_connection'));

        if ($connection->getDriverName() !== 'mysql' && $connection->getDriverName() !== 'mariadb') {
            return false;
        }

        return (bool) $connection->selectOne(
            'select schema_name from information_schema.schemata where schema_name = ?',
            [$name]
        );
    }

    /**
     * @param  array{name:string, slug:string, cnpj?:?string, email?:?string, phone?:?string, city?:?string, state?:?string,
     *               plan_id:int, environment:string, owner_name:string, owner_email:string, owner_whatsapp?:?string}  $data
     * @return array{tenant: Tenant, owner_password: ?string, invite_token: ?string}
     */
    public function provision(array $data, User $actor): array
    {
        $plan = Plan::findOrFail($data['plan_id']);

        $tenant = DB::connection(config('tenancy.database.central_connection'))->transaction(function () use ($data, $actor, $plan) {
            $company = Company::create([
                'name' => $data['name'],
                'cnpj' => $data['cnpj'] ?? null,
                'email' => $data['email'] ?? $data['owner_email'],
                'phone' => $data['phone'] ?? null,
                'city' => $data['city'] ?? null,
                'state' => $data['state'] ?? null,
                'country' => 'BR',
                'status' => Company::STATUS_ACTIVE,
                'activated_at' => now(),
                'owner_id' => $actor->id,
            ]);

            Subscription::create([
                'company_id' => $company->id,
                'plan_id' => $plan->id,
                'status' => Subscription::STATUS_ACTIVE,
                'started_at' => now(),
                'renews_at' => now()->addDays($plan->billing_cycle_days ?: 30),
                'current_amount' => $plan->price,
                'created_by' => $actor->id,
            ]);

            // Sem eventos: o banco e as migrações rodam como etapas explícitas (ver runSteps)
            return Tenant::withoutEvents(function () use ($data, $company, $actor) {
                $tenant = new Tenant();
                $tenant->forceFill([
                    'id' => (string) Str::uuid7(),
                    'company_id' => $company->id,
                    'slug' => $data['slug'],
                    'database_name' => self::databaseNameFor($data['slug']),
                    'db_host' => config('database.connections.mysql.host'),
                    'db_port' => (int) config('database.connections.mysql.port'),
                    'db_username' => config('database.connections.mysql.username'),
                    // A senha criptografada não cabe em varchar(191): o tenant herda a do .env
                    'db_password' => null,
                    'db_driver' => 'mysql',
                    'status' => Tenant::STATUS_SETUP,
                    'settings' => [
                        'language' => 'pt_BR',
                        'timezone' => 'America/Sao_Paulo',
                        'environment' => $data['environment'],
                        'owner' => [
                            'name' => $data['owner_name'],
                            'email' => strtolower(trim($data['owner_email'])),
                            'whatsapp' => $data['owner_whatsapp'] ?? null,
                        ],
                        'provisioning' => ['completed' => [], 'failed_step' => null, 'error' => null],
                    ],
                    'created_by' => $actor->id,
                ])->save();

                return $tenant;
            });
        });

        return $this->runSteps($tenant);
    }

    /**
     * Executa as etapas ainda não concluídas. Em caso de falha, registra a etapa e o erro
     * no tenant e relança a exceção.
     *
     * @return array{tenant: Tenant, owner_password: ?string, invite_token: ?string}
     */
    public function runSteps(Tenant $tenant): array
    {
        $result = ['tenant' => $tenant, 'owner_password' => null, 'invite_token' => null];
        $completed = $tenant->settings['provisioning']['completed'] ?? [];

        foreach (self::STEPS as $step) {
            if (in_array($step, $completed, true)) {
                continue;
            }

            try {
                match ($step) {
                    'database' => $this->createDatabase($tenant),
                    'migrations' => $this->runMigrations($tenant),
                    'seed' => $this->seedEssentials($tenant),
                    'owner' => $result = array_merge($result, $this->setupOwner($tenant)),
                    'activate' => $tenant->forceFill([
                        'status' => Tenant::STATUS_ACTIVE,
                        'activated_at' => now(),
                    ])->save(),
                };
            } catch (Throwable $e) {
                $this->recordProgress($tenant, $completed, $step, $e->getMessage());
                throw $e;
            }

            $completed[] = $step;
            $this->recordProgress($tenant, $completed);
        }

        $result['tenant'] = $tenant->fresh();

        return $result;
    }

    /**
     * Nova senha provisória e novo convite para o dono de uma oficina já cadastrada.
     *
     * @return array{owner_password: string, invite_token: string}
     */
    public function resetOwnerAccess(Tenant $tenant): array
    {
        $ownerEmail = $tenant->settings['owner']['email'] ?? null;
        $owner = $ownerEmail ? User::where('email', $ownerEmail)->first() : null;

        if (!$owner) {
            throw new RuntimeException('Dono da oficina não encontrado. Reprocesse o cadastro da oficina.');
        }

        $password = $this->generateProvisionalPassword();
        $owner->forceFill(['password' => Hash::make($password), 'is_active' => true])->save();

        $token = $tenant->run(function () use ($owner) {
            $employee = Employee::where('user_id', $owner->id)->firstOrFail();

            return $this->employeeAccess->issueInviteToken($employee);
        });

        return ['owner_password' => $password, 'invite_token' => $token];
    }

    private function createDatabase(Tenant $tenant): void
    {
        // Nos testes o tenant usa o SQLite de teste, como no pipeline do stancl (TenancyServiceProvider)
        if (app()->environment('testing')) {
            return;
        }

        if (self::databaseExists($tenant->database()->getName())) {
            return;
        }

        $tenant->database()->manager()->createDatabase($tenant);
    }

    private function runMigrations(Tenant $tenant): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $exitCode = Artisan::call('tenants:migrate', [
            '--tenants' => [$tenant->getTenantKey()],
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException('Falha ao rodar as migrações da oficina: ' . trim(Artisan::output()));
        }
    }

    private function seedEssentials(Tenant $tenant): void
    {
        $tenant->run(function () use ($tenant) {
            (new WorkshopRbacSeeder())->run();
            (new CashManagementSeeder())->run();

            Branch::firstOrCreate(
                ['code' => 'MATRIZ'],
                ['name' => 'Matriz', 'city' => $tenant->company?->city, 'state' => $tenant->company?->state, 'status' => 'active']
            );

            Setting::updateOrCreate(['key' => 'company_name'], ['value' => $tenant->company?->name, 'type' => 'string', 'group' => 'general']);
            if ($tenant->company?->phone) {
                Setting::updateOrCreate(['key' => 'company_phone'], ['value' => $tenant->company->phone, 'type' => 'string', 'group' => 'general']);
            }
        });
    }

    /**
     * @return array{owner_password: ?string, invite_token: ?string}
     */
    private function setupOwner(Tenant $tenant): array
    {
        $owner = $tenant->settings['owner'];
        $isNewUser = !User::where('email', $owner['email'])->exists();

        $token = $tenant->run(function () use ($owner) {
            $employee = Employee::firstOrCreate(
                ['name' => $owner['name'], 'whatsapp' => $owner['whatsapp']],
                ['function' => Employee::FUNCTION_OTHER, 'status' => Employee::STATUS_ACTIVE]
            );

            // Cria/vincula o usuário do master, a empresa (company_user) e o perfil Dono no tenant
            return $this->employeeAccess->syncSystemAccess($employee, [
                'email' => $owner['email'],
                'profile' => WorkshopRbacSeeder::ROLE_OWNER,
            ], true);
        });

        $password = null;
        if ($isNewUser) {
            $password = $this->generateProvisionalPassword();
            User::where('email', $owner['email'])->first()
                ->forceFill(['password' => Hash::make($password)])
                ->save();
        }

        return ['owner_password' => $password, 'invite_token' => $token];
    }

    private function recordProgress(Tenant $tenant, array $completed, ?string $failedStep = null, ?string $error = null): void
    {
        $settings = $tenant->settings ?? [];
        $settings['provisioning'] = [
            'completed' => array_values(array_unique($completed)),
            'failed_step' => $failedStep,
            'error' => $error ? Str::limit($error, 500) : null,
            'updated_at' => now()->toIso8601String(),
        ];

        $tenant->forceFill(['settings' => $settings])->saveQuietly();
    }

    private function generateProvisionalPassword(): string
    {
        // Sem caracteres ambíguos (0/O, 1/l/I) para facilitar o repasse por telefone
        $alphabet = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $password = '';
        for ($i = 0; $i < 12; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }
}
