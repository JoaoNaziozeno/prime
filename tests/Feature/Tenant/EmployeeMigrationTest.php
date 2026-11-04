<?php

use App\Models\Master\Company;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Driver;
use App\Models\Tenant\Employee;
use App\Models\Tenant\Role;

describe('Drivers and Users migration to Employees', function () {
    beforeEach(function () {
        $this->owner = User::factory()->admin()->create(['is_active' => true]);
        $this->company = Company::factory()->create(['owner_id' => $this->owner->id]);
        $this->owner->companies()->attach($this->company->id, ['role' => 'admin']);

        $this->tenant = Tenant::factory()->active()->create([
            'company_id' => $this->company->id,
            'slug' => 'migracao-tenant',
        ]);

        tenancy()->initialize($this->tenant);
    });

    it('migrates drivers to employees with function=other and links Mecânico/Eletricista users without duplicating by CPF or email', function () {
        // 1. Driver only (no user account) -> should become Employee with function = 'other'
        $driverOnly = Driver::factory()->create([
            'name' => 'Antônio Motorista Antigo',
            'email' => 'antonio@oficina.com',
            'phone' => '11911112222',
            'cpf' => '11122233344',
            'status' => 'active',
        ]);

        // 2. Driver that also has a User account with role "Mecânico" matching by email
        $driverByEmail = Driver::factory()->create([
            'name' => 'José da Silva',
            'email' => 'jose.mecanico@oficina.com',
            'phone' => '11922223333',
            'cpf' => '22233344455',
            'status' => 'active',
        ]);
        $userMatchEmail = User::factory()->user()->create([
            'name' => 'José da Silva',
            'email' => 'jose.mecanico@oficina.com',
            'is_active' => true,
        ]);
        $this->company->users()->attach($userMatchEmail->id, ['role' => 'user']);
        $userMatchEmail->assignTenantRole(Role::firstOrCreate(['name' => 'Mecânico']));

        // 3. Driver that also has a User account with role "Eletricista" matching by CPF
        $driverByCpf = Driver::factory()->create([
            'name' => 'Paulo Eletricista',
            'email' => 'paulo.antigo@oficina.com',
            'phone' => '11933334444',
            'cpf' => '33344455566',
            'status' => 'active',
        ]);
        $userMatchCpf = User::factory()->user()->create([
            'name' => 'Paulo Eletricista',
            'email' => 'paulo.novo@oficina.com',
            'cpf' => '333.444.555-66',
            'is_active' => true,
        ]);
        $this->company->users()->attach($userMatchCpf->id, ['role' => 'user']);
        $userMatchCpf->assignTenantRole(Role::firstOrCreate(['name' => 'Eletricista']));

        // 4. User with role "Mecânico" that was NOT in drivers -> should create a new Employee linked via user_id
        $userOnlyMechanic = User::factory()->user()->create([
            'name' => 'Fernando Novo Mecânico',
            'email' => 'fernando@oficina.com',
            'phone' => '11944445555',
            'is_active' => true,
        ]);
        $this->company->users()->attach($userOnlyMechanic->id, ['role' => 'user']);
        $userOnlyMechanic->assignTenantRole('Mecânico');

        // Run the migration command (and verify idempotency by running twice)
        $this->artisan('tenant:migrate-employees')->assertSuccessful();
        $this->artisan('tenant:migrate-employees')->assertSuccessful();

        // Total employees must be 4 (no duplicates for José or Paulo)
        expect(Employee::count())->toBe(4);

        // Verify Driver Only -> function = 'other', user_id = null
        $empDriverOnly = Employee::where('cpf', '11122233344')->first();
        expect($empDriverOnly)->not->toBeNull()
            ->and($empDriverOnly->function)->toBe('other')
            ->and($empDriverOnly->user_id)->toBeNull()
            ->and($empDriverOnly->legacy_driver_id)->toBe($driverOnly->id);

        // Verify Driver matched by Email -> linked to userMatchEmail, function upgraded to 'mechanic'
        $empEmail = Employee::where('cpf', '22233344455')->first();
        expect($empEmail)->not->toBeNull()
            ->and($empEmail->user_id)->toBe($userMatchEmail->id)
            ->and($empEmail->function)->toBe('mechanic')
            ->and($empEmail->legacy_driver_id)->toBe($driverByEmail->id);

        // Verify Driver matched by CPF -> linked to userMatchCpf, function upgraded to 'electrician'
        $empCpf = Employee::where('cpf', '33344455566')->first();
        expect($empCpf)->not->toBeNull()
            ->and($empCpf->user_id)->toBe($userMatchCpf->id)
            ->and($empCpf->function)->toBe('electrician')
            ->and($empCpf->legacy_driver_id)->toBe($driverByCpf->id);

        // Verify User-only Mechanic -> created as Employee with user_id and function = 'mechanic'
        $empUserOnly = Employee::where('user_id', $userOnlyMechanic->id)->first();
        expect($empUserOnly)->not->toBeNull()
            ->and($empUserOnly->name)->toBe('Fernando Novo Mecânico')
            ->and($empUserOnly->function)->toBe('mechanic');

        // Verify drivers table was NOT dropped or emptied
        expect(Driver::count())->toBe(3);
    });
});
