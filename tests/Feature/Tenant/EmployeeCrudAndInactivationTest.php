<?php

use App\Models\Master\Company;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Employee;

describe('Employee CRUD and Inactivation', function () {
    beforeEach(function () {
        $this->owner = User::factory()->admin()->create(['is_active' => true]);
        $this->company = Company::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'Oficina Prime Mecânica',
        ]);
        $this->owner->companies()->attach($this->company->id, ['role' => 'admin']);

        $this->tenant = Tenant::factory()->active()->create([
            'company_id' => $this->company->id,
            'slug' => 'equipe-tenant',
        ]);

        tenancy()->initialize($this->tenant);

        $this->api = 'http://equipe-tenant.prime-erp.local/api';
        $this->headers = ['X-Tenant' => 'equipe-tenant'];
    });

    it('creates an employee without system access', function () {
        $response = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Carlos Eduardo Silva',
                'nickname' => 'Carlão',
                'whatsapp' => '(11) 98888-7777',
                'cpf' => '123.456.789-01',
                'function' => 'mechanic',
                'hired_at' => '2025-03-10',
                'color' => '#10B981',
                'has_system_access' => false,
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.name', 'Carlos Eduardo Silva')
            ->assertJsonPath('data.nickname', 'Carlão')
            ->assertJsonPath('data.display_name', 'Carlão')
            ->assertJsonPath('data.cpf', '12345678901')
            ->assertJsonPath('data.function', 'mechanic')
            ->assertJsonPath('data.function_label', 'Mecânico')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.has_system_access', false)
            ->assertJsonPath('data.user_id', null);

        $this->assertDatabaseHas('employees', [
            'name' => 'Carlos Eduardo Silva',
            'nickname' => 'Carlão',
            'cpf' => '12345678901',
            'function' => 'mechanic',
            'status' => 'active',
        ], 'tenant');
    });

    it('creates an employee with system access and generates a single-use invite and WhatsApp link', function () {
        $response = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Roberto Mendes',
                'nickname' => 'Beto Eletricista',
                'whatsapp' => '11999991111',
                'function' => 'electrician',
                'has_system_access' => true,
                'email' => 'beto@oficina.com.br',
                'profile' => 'Mecânico',
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.has_system_access', true)
            ->assertJsonPath('data.email', 'beto@oficina.com.br')
            ->assertJsonPath('data.profile', 'Mecânico')
            ->assertJsonPath('data.invite_status', 'pending');

        $data = $response->json('data');
        expect($data['user_id'])->not->toBeNull()
            ->and($data['invite_token'])->not->toBeEmpty()
            ->and($data['invite_url'])->toContain('/convite/equipe-tenant/')
            ->and($data['whatsapp_url'])->toContain('https://wa.me/5511999991111');

        $createdUser = User::find($data['user_id']);
        expect($createdUser)->not->toBeNull()
            ->and($createdUser->email)->toBe('beto@oficina.com.br')
            ->and($createdUser->role)->toBe('user')
            ->and($createdUser->hasTenantRole('Mecânico'))->toBeTrue();
    });

    it('enforces unique optional CPF while allowing multiple employees without CPF', function () {
        Employee::factory()->create([
            'name' => 'Primeiro Funcionário',
            'cpf' => '11122233344',
        ]);

        $duplicate = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Segundo Funcionário',
                'cpf' => '111.222.333-44',
                'function' => 'mechanic',
            ]);

        $duplicate->assertStatus(422)
            ->assertJsonValidationErrors(['cpf']);

        $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Sem CPF 1',
                'cpf' => '',
                'function' => 'bodyworker',
            ])->assertCreated();

        $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Sem CPF 2',
                'cpf' => null,
                'function' => 'attendant',
            ])->assertCreated();
    });

    it('lists, filters by function and status, searches, and updates employees', function () {
        Employee::factory()->create([
            'name' => 'João Mecânico',
            'nickname' => 'Jão',
            'function' => 'mechanic',
            'status' => 'active',
        ]);
        $bodyworker = Employee::factory()->create([
            'name' => 'Pedro Funileiro',
            'nickname' => 'Pedrão',
            'function' => 'bodyworker',
            'status' => 'inactive',
        ]);

        $mechanicsResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->getJson("{$this->api}/employees?function=mechanic");

        $mechanicsResp->assertOk();
        expect($mechanicsResp->json('data'))->toHaveCount(1)
            ->and($mechanicsResp->json('data.0.display_name'))->toBe('Jão');

        $inactiveResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->getJson("{$this->api}/employees?status=inactive");

        $inactiveResp->assertOk();
        expect($inactiveResp->json('data'))->toHaveCount(1)
            ->and($inactiveResp->json('data.0.id'))->toBe($bodyworker->id);

        $updateResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->putJson("{$this->api}/employees/{$bodyworker->id}", [
                'nickname' => 'Pedro Pintura',
                'status' => 'active',
            ]);

        $updateResp->assertOk()
            ->assertJsonPath('data.nickname', 'Pedro Pintura')
            ->assertJsonPath('data.status', 'active');
    });

    it('never physically deletes an employee on DELETE, only inactivating and disabling system access', function () {
        $createResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Marcos Mecânico',
                'nickname' => 'Marcão',
                'function' => 'mechanic',
                'has_system_access' => true,
                'email' => 'marcao@oficina.com.br',
                'profile' => 'Mecânico',
            ]);

        $createResp->assertCreated();
        $employeeId = $createResp->json('data.id');
        $userId = $createResp->json('data.user_id');

        $mechanicUser = User::findOrFail($userId);
        $mechanicUser->createToken('test-device');
        expect($mechanicUser->tokens()->count())->toBe(1);

        $deleteResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->deleteJson("{$this->api}/employees/{$employeeId}");

        $deleteResp->assertOk()
            ->assertJsonPath('data.id', $employeeId)
            ->assertJsonPath('data.status', 'inactive')
            ->assertJsonPath('data.has_system_access', false);

        $this->assertDatabaseHas('employees', [
            'id' => $employeeId,
            'status' => 'inactive',
        ], 'tenant');

        $mechanicUser->refresh();
        expect($mechanicUser->is_active)->toBeFalse()
            ->and($mechanicUser->tokens()->count())->toBe(0);

        $this->actingAs($mechanicUser)
            ->withHeaders($this->headers)
            ->getJson("{$this->api}/orders")
            ->assertStatus(403);
    });
});
