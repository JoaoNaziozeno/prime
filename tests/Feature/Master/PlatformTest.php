<?php

use App\Models\Master\AuditLog;
use App\Models\Master\Company;
use App\Models\Master\Plan;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Employee;
use App\Models\Tenant\PaymentMethod;
use App\Models\Tenant\Role;
use Illuminate\Support\Facades\Hash;

const PLATFORM_API = 'http://localhost/api/platform';
const LOGIN_URL = 'http://localhost/api/auth/login';

function platformNewWorkshop(array $overrides = []): array
{
    return array_merge([
        'name' => 'Oficina São Jorge',
        'cnpj' => '12345678000199',
        'phone' => '(31) 3333-4444',
        'city' => 'Belo Horizonte',
        'state' => 'MG',
        'plan_id' => Plan::first()->id,
        'environment' => 'production',
        'owner_name' => 'Carlos Souza',
        'owner_email' => 'Carlos@SaoJorge.com.br',
        'owner_whatsapp' => '31988887777',
    ], $overrides);
}

describe('Platform module', function () {
    beforeEach(function () {
        $this->superAdmin = User::factory()->superAdmin()->create(['is_active' => true, 'email' => 'root@prime.test']);
        Plan::factory()->basic()->create();

        // Como nos demais testes: mantém a conexão tenant ativa (o $tenant->run() restaura este tenant ao terminar)
        tenancy()->initialize(Tenant::factory()->active()->create(['slug' => 'platform-host']));
    });

    describe('access control', function () {
        test('only active super admins can use the platform routes', function () {
            $this->getJson(PLATFORM_API . '/tenants')->assertUnauthorized();

            $admin = User::factory()->admin()->create(['is_active' => true]);
            $this->actingAs($admin)->getJson(PLATFORM_API . '/tenants')->assertForbidden();

            $user = User::factory()->user()->create(['is_active' => true]);
            $this->actingAs($user)->postJson(PLATFORM_API . '/tenants', platformNewWorkshop())->assertForbidden();

            $this->actingAs($this->superAdmin)->getJson(PLATFORM_API . '/tenants')->assertOk();
        });

        test('prime:super-admin promotes an existing user', function () {
            $user = User::factory()->admin()->create(['email' => 'dono@oficina.com']);

            $this->artisan('prime:super-admin', ['email' => 'dono@oficina.com'])->assertSuccessful();
            expect($user->fresh()->role)->toBe('super_admin');

            $this->artisan('prime:super-admin', ['email' => 'naoexiste@oficina.com'])->assertFailed();
        });
    });

    describe('workshop provisioning', function () {
        test('creates company, subscription, active tenant, essentials and owner access', function () {
            $response = $this->actingAs($this->superAdmin)
                ->postJson(PLATFORM_API . '/tenants', platformNewWorkshop())
                ->assertCreated()
                ->assertJsonPath('tenant.slug', 'oficina-sao-jorge')
                ->assertJsonPath('tenant.status', Tenant::STATUS_ACTIVE)
                ->assertJsonPath('tenant.environment', 'production')
                ->assertJsonPath('tenant.database_name', 'prime_tenant_oficina_sao_jorge')
                ->assertJsonPath('tenant.plan.name', Plan::first()->name)
                ->assertJsonPath('tenant.provisioning.completed', ['database', 'migrations', 'seed', 'owner', 'activate']);

            $password = $response->json('owner_password');
            $inviteToken = $response->json('invite_token');
            expect($password)->toHaveLength(12)
                ->and($inviteToken)->toHaveLength(64);

            $tenant = Tenant::where('slug', 'oficina-sao-jorge')->firstOrFail();
            expect($tenant->db_password)->toBeNull()
                ->and($tenant->company->activeSubscription)->not->toBeNull();

            // Dono no master: admin da empresa, com a senha provisória
            $owner = User::where('email', 'carlos@saojorge.com.br')->firstOrFail();
            expect($owner->role)->toBe('admin')
                ->and($owner->companies()->first()->id)->toBe($tenant->company_id)
                ->and(Hash::check($password, $owner->password))->toBeTrue();

            // Dados essenciais e funcionário Dono no banco da oficina
            $tenant->run(function () use ($owner, $inviteToken) {
                expect(Role::pluck('name')->all())->toContain('Dono', 'Balcão', 'Mecânico')
                    ->and(Branch::where('code', 'MATRIZ')->exists())->toBeTrue()
                    ->and(PaymentMethod::where('code', 'pix')->exists())->toBeTrue();

                $employee = Employee::where('user_id', $owner->id)->firstOrFail();
                expect($employee->invite_token_hash)->toBe(hash('sha256', $inviteToken))
                    ->and($owner->getTenantRoleNames())->toBe(['Dono']);
            });

            // A senha provisória entra no sistema e cai na oficina certa
            $this->postJson(LOGIN_URL, ['email' => 'carlos@saojorge.com.br', 'password' => $password])
                ->assertOk()
                ->assertJsonPath('tenant.slug', 'oficina-sao-jorge');

            expect(AuditLog::where('source', 'platform')->where('action', 'created')->exists())->toBeTrue();
        });

        test('validates slug, reserved names and owner e-mail', function () {
            $this->actingAs($this->superAdmin)->postJson(PLATFORM_API . '/tenants', platformNewWorkshop())->assertCreated();

            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['owner_email' => 'outro@oficina.com']))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['slug' => 'Já existe uma oficina com este endereço de acesso.']);

            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['name' => 'Outra', 'slug' => 'api', 'owner_email' => 'x@y.com']))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['slug']);

            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['name' => 'Oficina Nova', 'owner_email' => 'novo@oficina.com', 'cnpj' => '12.345.678/0001-99']))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['cnpj' => 'Já existe uma empresa cadastrada com este CNPJ.']);

            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['name' => 'Oficina Nova', 'cnpj' => '11111111000111', 'owner_email' => 'root@prime.test']))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['owner_email' => 'Este e-mail já tem uma conta no Prime ERP.']);
        });

        test('requires a valid CNPJ', function () {
            $this->actingAs($this->superAdmin);

            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['cnpj' => '']))
                ->assertStatus(422)->assertJsonValidationErrors(['cnpj' => 'Informe o CNPJ da oficina.']);
            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['cnpj' => '123']))
                ->assertStatus(422)->assertJsonValidationErrors(['cnpj' => 'O CNPJ precisa ter 14 dígitos.']);
            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop(['cnpj' => '12.345.678/0001-99']))
                ->assertCreated();
            expect(Company::where('cnpj', '12345678000199')->exists())->toBeTrue();
        });

        test('retry resumes an unfinished workshop from the pending steps', function () {
            $this->actingAs($this->superAdmin)->postJson(PLATFORM_API . '/tenants', platformNewWorkshop())->assertCreated();
            $tenant = Tenant::where('slug', 'oficina-sao-jorge')->firstOrFail();

            // Simula uma falha na última etapa
            $settings = $tenant->settings;
            $settings['provisioning'] = ['completed' => ['database', 'migrations', 'seed', 'owner'], 'failed_step' => 'activate', 'error' => 'boom'];
            $tenant->forceFill(['status' => Tenant::STATUS_SETUP, 'settings' => $settings])->save();

            $this->postJson(PLATFORM_API . "/tenants/{$tenant->id}/retry")
                ->assertOk()
                ->assertJsonPath('tenant.status', Tenant::STATUS_ACTIVE)
                ->assertJsonPath('tenant.provisioning.failed_step', null);

            $this->postJson(PLATFORM_API . "/tenants/{$tenant->id}/retry")->assertStatus(422);
        });

        test('pauses, reactivates and resets owner access', function () {
            $this->actingAs($this->superAdmin)->postJson(PLATFORM_API . '/tenants', platformNewWorkshop())->assertCreated();
            $tenant = Tenant::where('slug', 'oficina-sao-jorge')->firstOrFail();

            $this->patchJson(PLATFORM_API . "/tenants/{$tenant->id}/status", ['status' => 'paused'])
                ->assertOk()->assertJsonPath('tenant.status', 'paused');
            $this->patchJson(PLATFORM_API . "/tenants/{$tenant->id}/status", ['status' => 'active'])
                ->assertOk()->assertJsonPath('tenant.status', 'active');

            $reset = $this->postJson(PLATFORM_API . "/tenants/{$tenant->id}/owner-access")->assertOk();
            $owner = User::where('email', 'carlos@saojorge.com.br')->first();
            expect(Hash::check($reset->json('owner_password'), $owner->password))->toBeTrue()
                ->and($reset->json('invite_token'))->toHaveLength(64);
        });

        test('only demo and staging workshops can be deleted, with slug confirmation', function () {
            $this->actingAs($this->superAdmin)->postJson(PLATFORM_API . '/tenants', platformNewWorkshop())->assertCreated();
            $production = Tenant::where('slug', 'oficina-sao-jorge')->firstOrFail();

            $this->deleteJson(PLATFORM_API . "/tenants/{$production->id}", ['confirm_slug' => 'oficina-sao-jorge'])
                ->assertStatus(422);

            $this->postJson(PLATFORM_API . '/tenants', platformNewWorkshop([
                'name' => 'Homologação', 'environment' => 'staging', 'cnpj' => '98765432000110',
                'owner_name' => 'Equipe de Testes', 'owner_whatsapp' => null, 'owner_email' => 'homolog@prime.test',
            ]))->assertCreated();
            $staging = Tenant::where('slug', 'homologacao')->firstOrFail();
            $stagingCompanyId = $staging->company_id;

            $this->deleteJson(PLATFORM_API . "/tenants/{$staging->id}", ['confirm_slug' => 'errado'])->assertStatus(422);
            $this->deleteJson(PLATFORM_API . "/tenants/{$staging->id}", ['confirm_slug' => 'homologacao'])->assertNoContent();

            expect(Tenant::withTrashed()->find($staging->id))->toBeNull()
                ->and(Company::find($stagingCompanyId))->toBeNull()
                ->and(User::where('email', 'homolog@prime.test')->first()->is_active)->toBeFalse();
        });
    });

    describe('super admins', function () {
        test('creates a super admin with a one-time password and promotes existing users', function () {
            $created = $this->actingAs($this->superAdmin)
                ->postJson(PLATFORM_API . '/super-admins', ['name' => 'Maria Suporte', 'email' => 'Maria@Prime.test'])
                ->assertCreated()
                ->assertJsonPath('data.email', 'maria@prime.test');
            expect(Hash::check($created->json('password'), User::where('email', 'maria@prime.test')->value('password')))->toBeTrue();

            User::factory()->admin()->create(['email' => 'dono@x.com']);
            $this->postJson(PLATFORM_API . '/super-admins', ['name' => 'Dono', 'email' => 'dono@x.com'])
                ->assertCreated()
                ->assertJsonPath('password', null);
            expect(User::where('email', 'dono@x.com')->value('role'))->toBe('super_admin');

            $this->postJson(PLATFORM_API . '/super-admins', ['name' => 'Dono', 'email' => 'dono@x.com'])->assertStatus(422);

            $this->getJson(PLATFORM_API . '/super-admins')->assertOk()->assertJsonCount(3, 'data');
        });

        test('cannot deactivate yourself or the last active super admin', function () {
            $this->actingAs($this->superAdmin)
                ->patchJson(PLATFORM_API . "/super-admins/{$this->superAdmin->id}", ['is_active' => false])
                ->assertStatus(422);

            $other = User::factory()->superAdmin()->create(['is_active' => true]);
            $this->patchJson(PLATFORM_API . "/super-admins/{$other->id}", ['is_active' => false])
                ->assertOk()->assertJsonPath('data.is_active', false);

            // Sobrou só um ativo: o próprio usuário, e ele não pode se desativar
            $this->patchJson(PLATFORM_API . "/super-admins/{$this->superAdmin->id}", ['is_active' => false])
                ->assertStatus(422);
        });
    });

    describe('master password', function () {
        beforeEach(function () {
            $this->owner = User::factory()->admin()->create([
                'email' => 'dono@oficina.com',
                'password' => Hash::make('senha-do-dono'),
                'is_active' => true,
                'two_factor_secret' => 'JBSWY3DPEHPK3PXP',
                'two_factor_confirmed_at' => now(),
            ]);
        });

        test('is disabled when no hash is configured', function () {
            config(['erp.master_password.hash' => null]);

            $this->postJson(LOGIN_URL, ['email' => 'dono@oficina.com', 'password' => 'senha-master-super-longa'])
                ->assertUnauthorized();
        });

        test('logs into any account, bypassing 2FA, with a short token and an audit entry', function () {
            config(['erp.master_password.hash' => Hash::make('senha-master-super-longa')]);

            $response = $this->postJson(LOGIN_URL, ['email' => 'dono@oficina.com', 'password' => 'senha-master-super-longa'])
                ->assertOk()
                ->assertJsonPath('master_access', true)
                ->assertJsonPath('user.email', 'dono@oficina.com');

            $token = $this->owner->tokens()->latest('id')->first();
            expect($token->name)->toBe('master-access')
                ->and($token->expires_at->between(now()->addMinutes(119), now()->addMinutes(121)))->toBeTrue()
                ->and($response->json('expires_in'))->toBe(7200);

            $audit = AuditLog::where('source', 'master_password')->first();
            expect($audit->user_email)->toBe('dono@oficina.com')
                ->and($audit->description)->toContain('senha master');

            // Também entra em super administradores
            $this->postJson(LOGIN_URL, ['email' => 'root@prime.test', 'password' => 'senha-master-super-longa'])
                ->assertOk()->assertJsonPath('user.role', 'super_admin');

            // A senha normal do usuário continua pedindo 2FA
            $this->postJson(LOGIN_URL, ['email' => 'dono@oficina.com', 'password' => 'senha-do-dono'])
                ->assertStatus(422)->assertJsonPath('two_factor_required', true);
        });

        test('wrong passwords and inactive users stay blocked', function () {
            config(['erp.master_password.hash' => Hash::make('senha-master-super-longa')]);

            $this->postJson(LOGIN_URL, ['email' => 'dono@oficina.com', 'password' => 'chute-errado'])->assertUnauthorized();
            $this->postJson(LOGIN_URL, ['email' => 'naoexiste@oficina.com', 'password' => 'senha-master-super-longa'])->assertUnauthorized();

            $this->owner->update(['is_active' => false]);
            $this->postJson(LOGIN_URL, ['email' => 'dono@oficina.com', 'password' => 'senha-master-super-longa'])
                ->assertUnauthorized()
                ->assertJsonPath('message', 'Esta conta de usuário está desativada.');

            expect(AuditLog::where('source', 'master_password')->exists())->toBeFalse();
        });
    });
});
