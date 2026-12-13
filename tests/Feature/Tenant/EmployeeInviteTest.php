<?php

use App\Models\Master\Company;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Employee;
use Illuminate\Support\Facades\Hash;

describe('Employee single-use invite flow', function () {
    beforeEach(function () {
        $this->owner = User::factory()->admin()->create(['is_active' => true]);
        $this->company = Company::factory()->create([
            'owner_id' => $this->owner->id,
            'name' => 'Auto Center Prime',
        ]);
        $this->owner->companies()->attach($this->company->id, ['role' => 'admin']);

        $this->tenant = Tenant::factory()->active()->create([
            'company_id' => $this->company->id,
            'slug' => 'convite-tenant',
        ]);

        tenancy()->initialize($this->tenant);

        $this->api = 'http://convite-tenant.prime-erp.local/api';
        $this->headers = ['X-Tenant' => 'convite-tenant'];
    });

    it('accepts a valid invite token, sets the password, and rejects token reuse', function () {
        $createResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Lucas Oliveira',
                'nickname' => 'Lucão',
                'whatsapp' => '11987654321',
                'function' => 'mechanic',
                'has_system_access' => true,
                'email' => 'lucao@autocenter.com',
                'profile' => 'Mecânico',
            ])->assertCreated();

        $token = $createResp->json('data.invite_token');
        $userId = $createResp->json('data.user_id');

        expect($token)->not->toBeEmpty();

        // 1. Public GET shows invite details
        $showResp = $this->withHeaders($this->headers)
            ->getJson("/api/public/invites/{$token}");

        $showResp->assertOk()
            ->assertJsonPath('data.display_name', 'Lucão')
            ->assertJsonPath('data.email', 'lucao@autocenter.com')
            ->assertJsonPath('data.profile', 'Mecânico')
            ->assertJsonPath('data.company_name', 'Auto Center Prime');

        // 2. Public POST creates the password
        $acceptResp = $this->withHeaders($this->headers)
            ->postJson("/api/public/invites/{$token}/accept", [
                'password' => 'Oficina@2026',
                'password_confirmation' => 'Oficina@2026',
            ]);

        $acceptResp->assertOk()
            ->assertJsonPath('data.email', 'lucao@autocenter.com');

        $user = User::findOrFail($userId);
        expect(Hash::check('Oficina@2026', $user->password))->toBeTrue()
            ->and($user->is_active)->toBeTrue();

        // 3. Reusing the same token must fail (single-use)
        $this->withHeaders($this->headers)
            ->getJson("/api/public/invites/{$token}")
            ->assertStatus(404);

        $this->withHeaders($this->headers)
            ->postJson("/api/public/invites/{$token}/accept", [
                'password' => 'OutraSenha123',
                'password_confirmation' => 'OutraSenha123',
            ])
            ->assertStatus(404);
    });

    it('rejects an expired invite token with 410 Gone', function () {
        $createResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Renato Funileiro',
                'nickname' => 'Renatão',
                'function' => 'bodyworker',
                'has_system_access' => true,
                'email' => 'renato@autocenter.com',
                'profile' => 'Mecânico',
            ])->assertCreated();

        $employeeId = $createResp->json('data.id');
        $token = $createResp->json('data.invite_token');

        Employee::where('id', $employeeId)->update([
            'invite_token_expires_at' => now()->subMinute(),
        ]);

        $this->withHeaders($this->headers)
            ->getJson("/api/public/invites/{$token}")
            ->assertStatus(410);

        $this->withHeaders($this->headers)
            ->postJson("/api/public/invites/{$token}/accept", [
                'password' => 'Oficina@2026',
                'password_confirmation' => 'Oficina@2026',
            ])
            ->assertStatus(410);
    });

    it('invalidates the previous token when regenerating a new invite', function () {
        $createResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", [
                'name' => 'Paula Balcão',
                'nickname' => 'Paula',
                'whatsapp' => '11912345678',
                'function' => 'attendant',
                'has_system_access' => true,
                'email' => 'paula@autocenter.com',
                'profile' => 'Balcão',
            ])->assertCreated();

        $employeeId = $createResp->json('data.id');
        $firstToken = $createResp->json('data.invite_token');

        $regenResp = $this->actingAs($this->owner)
            ->withHeaders($this->headers)
            ->postJson("{$this->api}/employees/{$employeeId}/invite")
            ->assertOk();

        $secondToken = $regenResp->json('data.invite_token');
        expect($secondToken)->not->toBe($firstToken);

        // Old token is now invalid
        $this->withHeaders($this->headers)
            ->getJson("/api/public/invites/{$firstToken}")
            ->assertStatus(404);

        // New token works
        $this->withHeaders($this->headers)
            ->getJson("/api/public/invites/{$secondToken}")
            ->assertOk()
            ->assertJsonPath('data.email', 'paula@autocenter.com');
    });
});

