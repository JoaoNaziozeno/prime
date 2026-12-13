<?php

use App\Models\Master\Company;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Customer;
use App\Models\Tenant\Employee;
use App\Models\Tenant\OrderOfService;
use App\Models\Tenant\OrderProductLine;
use App\Models\Tenant\OrderServiceLine;
use App\Models\Tenant\Product;
use App\Models\Tenant\ProductCategory;
use App\Models\Tenant\Role;
use App\Models\Tenant\Service;
use App\Models\Tenant\Vehicle;
use Database\Seeders\Tenant\WorkshopRbacSeeder;

describe('Workshop Ready-Made Profiles (Dono, Balcão, Mecânico)', function () {
    beforeEach(function () {
        $this->ownerUser = User::factory()->user()->create(['is_active' => true]);
        $this->company = Company::factory()->create([
            'owner_id' => $this->ownerUser->id,
            'name' => 'Oficina RBAC Prime',
        ]);
        $this->ownerUser->companies()->attach($this->company->id, ['role' => 'admin']);

        $this->tenant = Tenant::factory()->active()->create([
            'company_id' => $this->company->id,
            'slug' => 'rbac-tenant',
        ]);

        tenancy()->initialize($this->tenant);

        // Run idempotent seeder twice to verify idempotency
        (new WorkshopRbacSeeder())->run();
        (new WorkshopRbacSeeder())->run();

        $this->ownerUser->assignTenantRole('Dono');

        $this->counterUser = User::factory()->user()->create(['is_active' => true]);
        $this->company->users()->attach($this->counterUser->id, ['role' => 'user']);
        $this->counterUser->assignTenantRole('Balcão');
        $this->counterEmployee = Employee::factory()->attendant()->create([
            'name' => 'Carla Balcão',
            'user_id' => $this->counterUser->id,
        ]);

        $this->mechanicUser = User::factory()->user()->create(['is_active' => true]);
        $this->company->users()->attach($this->mechanicUser->id, ['role' => 'user']);
        $this->mechanicUser->assignTenantRole('Mecânico');
        $this->mechanicEmployee = Employee::factory()->mechanic()->create([
            'name' => 'Tiago Mecânico',
            'nickname' => 'Tiagão',
            'user_id' => $this->mechanicUser->id,
        ]);

        $this->otherMechanicEmployee = Employee::factory()->mechanic()->create([
            'name' => 'Outro Mecânico',
            'nickname' => 'Zé',
        ]);

        $this->api = 'http://rbac-tenant.prime-erp.local/api';
        $this->headers = ['X-Tenant' => 'rbac-tenant'];

        $this->branch = Branch::factory()->create();
        $this->customer = Customer::factory()->create();
        $this->vehicle = Vehicle::factory()->create(['customer_id' => $this->customer->id]);
        $this->service = Service::factory()->create(['base_price' => 250.00]);
        $category = ProductCategory::factory()->create();
        $this->product = Product::factory()->create([
            'category_id' => $category->id,
            'unit_price' => 120.00,
            'cost_price' => 65.00,
            'stock_quantity' => 10,
        ]);

        // Order assigned to Tiago Mecânico
        $this->assignedOrder = OrderOfService::factory()->create([
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'branch_id' => $this->branch->id,
            'status' => 'in_progress',
            'estimated_cost' => 115.00,
            'actual_cost' => 115.00,
        ]);

        $this->assignedLine = OrderServiceLine::create([
            'order_of_service_id' => $this->assignedOrder->id,
            'service_id' => $this->service->id,
            'employee_id' => $this->mechanicEmployee->id,
            'quantity' => 1,
            'unit_price' => 250.00,
            'cost_price' => 50.00,
            'total_price' => 250.00,
            'total_cost' => 50.00,
            'status' => 'pending',
            'created_by' => (string) $this->ownerUser->id,
        ]);

        $this->otherMechanicLineInSameOrder = OrderServiceLine::create([
            'order_of_service_id' => $this->assignedOrder->id,
            'service_id' => $this->service->id,
            'employee_id' => $this->otherMechanicEmployee->id,
            'quantity' => 1,
            'unit_price' => 100.00,
            'cost_price' => 20.00,
            'total_price' => 100.00,
            'total_cost' => 20.00,
            'status' => 'pending',
            'created_by' => (string) $this->ownerUser->id,
        ]);

        OrderProductLine::create([
            'order_of_service_id' => $this->assignedOrder->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'unit_price' => 120.00,
            'cost_price' => 65.00,
            'total_price' => 120.00,
            'total_cost' => 65.00,
            'status' => 'allocated',
            'created_by' => (string) $this->ownerUser->id,
        ]);

        // Order NOT assigned to Tiago Mecânico
        $this->unassignedOrder = OrderOfService::factory()->create([
            'customer_id' => $this->customer->id,
            'vehicle_id' => $this->vehicle->id,
            'branch_id' => $this->branch->id,
            'status' => 'in_progress',
        ]);

        OrderServiceLine::create([
            'order_of_service_id' => $this->unassignedOrder->id,
            'service_id' => $this->service->id,
            'employee_id' => $this->otherMechanicEmployee->id,
            'quantity' => 1,
            'unit_price' => 200.00,
            'cost_price' => 40.00,
            'total_price' => 200.00,
            'total_cost' => 40.00,
            'status' => 'pending',
            'created_by' => (string) $this->ownerUser->id,
        ]);
    });

    it('seeds Dono, Balcão, and Mecânico idempotently', function () {
        $roles = Role::pluck('name')->toArray();
        expect($roles)->toContain('Dono', 'Balcão', 'Mecânico')
            ->and(Role::where('name', 'Dono')->count())->toBe(1)
            ->and(Role::where('name', 'Balcão')->count())->toBe(1)
            ->and(Role::where('name', 'Mecânico')->count())->toBe(1);
    });

    it('grants Dono full access including Equipe, Settings, Cash, and cost/margin visibility', function () {
        $this->actingAs($this->ownerUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/employees")->assertOk();

        $this->actingAs($this->ownerUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/settings")->assertOk();

        $this->actingAs($this->ownerUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/cash-registers")->assertOk();

        $orderResp = $this->actingAs($this->ownerUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/orders/{$this->assignedOrder->id}")
            ->assertOk();

        expect($orderResp->json('service_lines.0'))->toHaveKey('cost_price')
            ->and($orderResp->json('product_lines.0'))->toHaveKey('cost_price');
    });

    it('allows Balcão to manage OS, customers, vehicles, and cash, hides cost/margin, and blocks Equipe and Settings', function () {
        // Allowed: Customers, Vehicles, Cash, Orders
        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/customers")->assertOk();

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/vehicles")->assertOk();

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/cash-registers")->assertOk();

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/cash/session/current")->assertOk();

        // Sees all orders and sale prices, but NOT cost/margin
        $ordersList = $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/orders")->assertOk();
        expect($ordersList->json('data'))->toHaveCount(2);

        $orderDetail = $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/orders/{$this->assignedOrder->id}")
            ->assertOk();

        expect($orderDetail->json('service_lines.0.unit_price'))->toBe('250.00')
            ->and($orderDetail->json('service_lines.0'))->not->toHaveKey('cost_price')
            ->and($orderDetail->json('service_lines.0'))->not->toHaveKey('total_cost')
            ->and($orderDetail->json('product_lines.0.unit_price'))->toBe('120.00')
            ->and($orderDetail->json('product_lines.0'))->not->toHaveKey('cost_price')
            ->and($orderDetail->json('product_lines.0'))->not->toHaveKey('total_cost')
            ->and($orderDetail->json())->not->toHaveKey('estimated_cost')
            ->and($orderDetail->json())->not->toHaveKey('actual_cost');

        // Products catalog hides cost_price for Balcão
        $productsResp = $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/products")->assertOk();
        expect($productsResp->json('data.0.unit_price'))->not->toBeNull()
            ->and($productsResp->json('data.0'))->not->toHaveKey('cost_price');

        // Blocked: Equipe (/employees, /users, /rbac/roles) and Settings (/settings)
        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/employees")->assertStatus(403);

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->postJson("{$this->api}/employees", ['name' => 'Teste', 'function' => 'mechanic'])
            ->assertStatus(403);

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/users")->assertStatus(403);

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/rbac/roles")->assertStatus(403);

        $this->actingAs($this->counterUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/settings")->assertStatus(403);
    });

    it('restricts Mecânico to only viewing and updating assigned OS and lines, without cost/margin or cash', function () {
        // 1. GET /orders only lists orders assigned to Tiago Mecânico
        $listResp = $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/orders")
            ->assertOk();

        expect($listResp->json('data'))->toHaveCount(1)
            ->and($listResp->json('data.0.id'))->toBe($this->assignedOrder->id);

        // 2. Can view assigned order (without cost/margin)
        $detailResp = $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/orders/{$this->assignedOrder->id}")
            ->assertOk();

        expect($detailResp->json('service_lines.0'))->not->toHaveKey('cost_price')
            ->and($detailResp->json('product_lines.0'))->not->toHaveKey('cost_price');

        // 3. Cannot view or update unassigned order
        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/orders/{$this->unassignedOrder->id}")
            ->assertStatus(403);

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->putJson("{$this->api}/orders/{$this->unassignedOrder->id}", ['internal_notes' => 'Tentativa'])
            ->assertStatus(403);

        // 4. Can start and complete his own assigned service line
        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->postJson("{$this->api}/orders/{$this->assignedOrder->id}/services/{$this->assignedLine->id}/start")
            ->assertOk()
            ->assertJsonPath('status', 'in_progress');

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->postJson("{$this->api}/orders/{$this->assignedOrder->id}/services/{$this->assignedLine->id}/complete", [
                'hours_spent' => 1.5,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'completed');

        // 5. Cannot update or start another mechanic's service line even on the same order
        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->postJson("{$this->api}/orders/{$this->assignedOrder->id}/services/{$this->otherMechanicLineInSameOrder->id}/start")
            ->assertStatus(403);

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->putJson("{$this->api}/orders/{$this->assignedOrder->id}/services/{$this->otherMechanicLineInSameOrder->id}", [
                'notes' => 'Tentando alterar linha de outro mecânico',
            ])
            ->assertStatus(403);

        // 6. Blocked from Cash, Equipe, Settings, Customers, Vehicles
        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/cash-registers")->assertStatus(403);

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/cash/session/current")->assertStatus(403);

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/employees")->assertStatus(403);

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/settings")->assertStatus(403);

        $this->actingAs($this->mechanicUser)->withHeaders($this->headers)
            ->getJson("{$this->api}/customers")->assertStatus(403);
    });
});

