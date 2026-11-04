<?php

use App\Enums\Tenant\CashSessionStatus;
use App\Models\Master\Company;
use App\Models\Master\Tenant;
use App\Models\Master\User;
use App\Models\Tenant\Branch;
use App\Models\Tenant\CashRegister;
use App\Models\Tenant\CashSession;
use App\Models\Tenant\Customer;
use App\Models\Tenant\InventoryLog;
use App\Models\Tenant\Invoice;
use App\Models\Tenant\OrderMessage;
use App\Models\Tenant\OrderOfService;
use App\Models\Tenant\PaymentMethod;
use App\Models\Tenant\Product;
use App\Models\Tenant\Service;
use App\Models\Tenant\Vehicle;

// Cria uma OS com uma linha de serviço e uma de peça (2x filtro) via API
function flowCreateQuotedOrder($test): OrderOfService
{
    $order = $test->actingAs($test->user)->withHeaders($test->headers)
        ->postJson("{$test->api}/orders", [
            'customer_id' => $test->customer->id,
            'vehicle_id' => $test->vehicle->id,
            'description' => 'Barulho no motor',
        ])->assertCreated()->json();

    $test->postJson("{$test->api}/orders/{$order['id']}/services", [
        'service_id' => $test->service->id,
        'quantity' => 1,
    ])->assertCreated();

    $test->postJson("{$test->api}/orders/{$order['id']}/products", [
        'product_id' => $test->product->id,
        'quantity' => 2,
    ])->assertCreated();

    return OrderOfService::find($order['id']);
}

function flowSendQuote($test, OrderOfService $order): string
{
    return $test->actingAs($test->user)->withHeaders($test->headers)
        ->postJson("{$test->api}/orders/{$order->id}/send-quote")
        ->assertOk()
        ->json('token');
}

describe('Order of Service flow', function () {

    beforeEach(function () {
        $this->user = User::factory()->superAdmin()->create();
        $this->company = Company::factory()->create(['name' => 'Oficina do Teste']);
        $this->tenant = Tenant::factory()->active()->create([
            'company_id' => $this->company->id,
            'slug' => 'flow-tenant',
        ]);
        tenancy()->initialize($this->tenant);

        $this->api = 'http://flow-tenant.prime-erp.local/api';
        $this->headers = ['X-Tenant' => 'flow-tenant'];

        $this->branch = Branch::factory()->create();
        $this->customer = Customer::create([
            'name' => 'Maria Silva',
            'phone' => '(11) 98888-7777',
            'type' => 'individual',
            'status' => Customer::STATUS_ACTIVE,
        ]);
        $this->vehicle = Vehicle::factory()->create([
            'customer_id' => $this->customer->id,
            'plate' => 'ABC-1D23',
        ]);

        $this->service = Service::factory()->create(['name' => 'Troca de óleo', 'base_price' => 80]);
        $this->product = Product::factory()->create([
            'name' => 'Filtro de óleo',
            'unit_price' => 45,
            'cost_price' => 20,
            'stock_quantity' => 10,
            'is_serialized' => false,
            'has_batches' => false,
        ]);
    });

    describe('POST /orders', function () {
        test('creates a draft order with integer ids, default branch and sequential reference', function () {
            $first = $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders", [
                    'customer_id' => $this->customer->id,
                    'vehicle_id' => $this->vehicle->id,
                    'description' => 'Luz da injeção acesa',
                ]);

            $first->assertCreated()
                ->assertJsonPath('status', OrderOfService::STATUS_DRAFT)
                ->assertJsonPath('reference_number', 'OS-000001');
            expect((int) $first->json('branch_id'))->toBe($this->branch->id);

            $second = $this->postJson("{$this->api}/orders", ['customer_id' => $this->customer->id, 'description' => 'Revisão']);
            $second->assertCreated()->assertJsonPath('reference_number', 'OS-000002');
        });

        test('requires the problem description', function () {
            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders", ['customer_id' => $this->customer->id])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['description' => 'Informe o relato do problema.']);
        });

        test('rejects a vehicle that belongs to another customer', function () {
            $other = Customer::create(['name' => 'Outro', 'type' => 'individual']);

            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders", [
                    'customer_id' => $other->id,
                    'vehicle_id' => $this->vehicle->id,
                    'description' => 'Teste',
                ])
                ->assertStatus(422)
                ->assertJsonPath('error', 'O veículo informado pertence a outro cliente.');
        });

        test('fails clearly when the tenant has no branch', function () {
            Vehicle::query()->update(['branch_id' => null]);
            Branch::query()->delete();

            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders", ['customer_id' => $this->customer->id, 'description' => 'Teste'])
                ->assertStatus(422)
                ->assertJsonPath('error', 'Nenhuma filial cadastrada para abrir a OS.');
        });
    });

    describe('GET /orders', function () {
        beforeEach(function () {
            $this->otherCustomer = Customer::create(['name' => 'João Pereira', 'type' => 'individual']);
            $otherVehicle = Vehicle::factory()->create(['customer_id' => $this->otherCustomer->id, 'plate' => 'XYZ9876']);

            $this->orderA = OrderOfService::factory()->draft()->create([
                'customer_id' => $this->customer->id,
                'vehicle_id' => $this->vehicle->id,
                'branch_id' => $this->branch->id,
            ]);
            $this->orderB = OrderOfService::factory()->approved()->create([
                'customer_id' => $this->otherCustomer->id,
                'vehicle_id' => $otherVehicle->id,
                'branch_id' => $this->branch->id,
            ]);
        });

        test('searches by plate with or without hyphen', function () {
            foreach (['ABC1D23', 'abc-1d23', '1D23'] as $term) {
                $ids = collect($this->actingAs($this->user)->withHeaders($this->headers)
                    ->getJson("{$this->api}/orders?search={$term}")
                    ->assertOk()
                    ->json('data'))->pluck('id');

                expect($ids->all())->toBe([$this->orderA->id]);
            }
        });

        test('searches by customer name and filters by status', function () {
            $byName = $this->actingAs($this->user)->withHeaders($this->headers)
                ->getJson("{$this->api}/orders?search=Pereira")->json('data');
            expect(collect($byName)->pluck('id')->all())->toBe([$this->orderB->id]);

            $byStatus = $this->getJson("{$this->api}/orders?status=draft")->json('data');
            expect(collect($byStatus)->pluck('id')->all())->toBe([$this->orderA->id]);

            $empty = $this->getJson("{$this->api}/orders?status=")->json('data');
            expect($empty)->toHaveCount(2);
        });
    });

    test('GET /orders/{id} returns lines and totals', function () {
        $order = flowCreateQuotedOrder($this);

        $this->getJson("{$this->api}/orders/{$order->id}")
            ->assertOk()
            ->assertJsonCount(1, 'service_lines')
            ->assertJsonCount(1, 'product_lines')
            ->assertJsonPath('service_lines.0.service.name', 'Troca de óleo')
            ->assertJsonPath('total_billed_price', 170)
            ->assertJsonPath('invoice', null)
            ->assertJsonMissingPath('quote_token_hash');
    });

    describe('POST /orders/{id}/send-quote', function () {
        test('moves the order to pending approval and stores only the token hash', function () {
            $order = flowCreateQuotedOrder($this);
            $token = flowSendQuote($this, $order);

            $order->refresh();
            expect($token)->toHaveLength(64)
                ->and($order->status)->toBe(OrderOfService::STATUS_PENDING_APPROVAL)
                ->and($order->quote_token_hash)->toBe(hash('sha256', $token))
                ->and($order->quote_token_expires_at->isFuture())->toBeTrue()
                ->and($order->getMetadataValue('quote.sent_at'))->not->toBeNull();
        });

        test('requires at least one line', function () {
            $order = OrderOfService::factory()->draft()->create(['customer_id' => $this->customer->id, 'branch_id' => $this->branch->id]);

            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders/{$order->id}/send-quote")
                ->assertStatus(422);
        });

        test('resending invalidates the previous link', function () {
            $order = flowCreateQuotedOrder($this);
            $oldToken = flowSendQuote($this, $order);
            $newToken = flowSendQuote($this, $order);

            expect($newToken)->not->toBe($oldToken);
            $this->getJson("{$this->api}/public/quotes/{$oldToken}", $this->headers)->assertNotFound();
            $this->getJson("{$this->api}/public/quotes/{$newToken}", $this->headers)->assertOk();
        });

        test('is forbidden once the order is approved', function () {
            $order = OrderOfService::factory()->approved()->create(['customer_id' => $this->customer->id, 'branch_id' => $this->branch->id]);

            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders/{$order->id}/send-quote")
                ->assertForbidden();
        });
    });

    describe('public quote approval', function () {
        test('shows the quote without login and without internal costs', function () {
            $order = flowCreateQuotedOrder($this);
            $order->update(['internal_notes' => 'segredo interno']);
            $token = flowSendQuote($this, $order);
            auth()->forgetGuards();

            $response = $this->getJson("{$this->api}/public/quotes/{$token}", $this->headers);

            $response->assertOk()
                ->assertJsonPath('workshop', 'Oficina do Teste')
                ->assertJsonPath('reference_number', $order->reference_number)
                ->assertJsonPath('vehicle.plate', 'ABC-1D23')
                ->assertJsonPath('total', 170)
                ->assertJsonPath('products.0.description', 'Filtro de óleo')
                ->assertJsonPath('products.0.total_price', 90);

            expect($response->getContent())
                ->not->toContain('cost_price')
                ->not->toContain('total_cost')
                ->not->toContain('segredo interno');
        });

        test('customer approves: order becomes approved with the quoted amount', function () {
            $order = flowCreateQuotedOrder($this);
            $token = flowSendQuote($this, $order);
            auth()->forgetGuards();

            $this->postJson("{$this->api}/public/quotes/{$token}/approve", [], $this->headers)
                ->assertOk()
                ->assertJsonPath('status', OrderOfService::STATUS_APPROVED);

            $order->refresh();
            expect($order->status)->toBe(OrderOfService::STATUS_APPROVED)
                ->and((float) $order->approved_amount)->toBe(170.0)
                ->and($order->getMetadataValue('quote.approved_by'))->toBe('customer');

            // O link continua abrindo (mostra "aprovado"), mas não aceita nova resposta
            $this->getJson("{$this->api}/public/quotes/{$token}", $this->headers)
                ->assertOk()->assertJsonPath('status', OrderOfService::STATUS_APPROVED);
            $this->postJson("{$this->api}/public/quotes/{$token}/reject", [], $this->headers)
                ->assertStatus(409);
        });

        test('customer rejects: order goes back to draft with the reason and a message', function () {
            $order = flowCreateQuotedOrder($this);
            $token = flowSendQuote($this, $order);
            auth()->forgetGuards();

            $this->postJson("{$this->api}/public/quotes/{$token}/reject", ['reason' => 'Achei caro'], $this->headers)
                ->assertOk()
                ->assertJsonPath('status', OrderOfService::STATUS_DRAFT);

            $order->refresh();
            expect($order->status)->toBe(OrderOfService::STATUS_DRAFT)
                ->and($order->quote_token_hash)->toBeNull()
                ->and($order->getMetadataValue('quote.rejection_reason'))->toBe('Achei caro')
                ->and(OrderMessage::where('order_of_service_id', $order->id)->value('message'))
                ->toBe('Orçamento recusado: Achei caro');

            // Link revogado: a OS em revisão não fica exposta
            $this->getJson("{$this->api}/public/quotes/{$token}", $this->headers)->assertNotFound();
        });

        test('rejects invalid, expired and cross-tenant tokens', function () {
            $order = flowCreateQuotedOrder($this);
            $token = flowSendQuote($this, $order);
            auth()->forgetGuards();

            $this->getJson("{$this->api}/public/quotes/" . str_repeat('a', 64), $this->headers)->assertNotFound();
            $this->getJson("{$this->api}/public/quotes/{$token}", ['X-Tenant' => 'outra-oficina'])->assertNotFound();
            $this->flushHeaders()->getJson("{$this->api}/public/quotes/{$token}")->assertNotFound();

            $order->update(['quote_token_expires_at' => now()->subMinute()]);
            $this->getJson("{$this->api}/public/quotes/{$token}", $this->headers)->assertStatus(410);
            $this->postJson("{$this->api}/public/quotes/{$token}/approve", [], $this->headers)->assertStatus(410);

            expect($order->fresh()->status)->toBe(OrderOfService::STATUS_PENDING_APPROVAL);
        });
    });

    describe('execution', function () {
        test('starting the order deducts the stock of quoted parts', function () {
            $order = flowCreateQuotedOrder($this);
            $order->update(['status' => OrderOfService::STATUS_APPROVED]);

            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders/{$order->id}/start")
                ->assertOk()
                ->assertJsonPath('status', OrderOfService::STATUS_IN_PROGRESS);

            expect($this->product->fresh()->stock_quantity)->toBe(8);
            $log = InventoryLog::where('product_id', $this->product->id)->latest()->first();
            expect($log->type)->toBe(InventoryLog::TYPE_OUTBOUND)
                ->and((int) $log->quantity)->toBe(2);
        });

        test('cannot start without enough stock and nothing is deducted', function () {
            $order = flowCreateQuotedOrder($this);
            $order->update(['status' => OrderOfService::STATUS_APPROVED]);
            $this->product->update(['stock_quantity' => 1]);

            $this->actingAs($this->user)->withHeaders($this->headers)
                ->postJson("{$this->api}/orders/{$order->id}/start")
                ->assertStatus(400);

            expect($order->fresh()->status)->toBe(OrderOfService::STATUS_APPROVED)
                ->and($this->product->fresh()->stock_quantity)->toBe(1);
        });
    });

    test('full flow: create, quote, approve, execute, complete and receive payment', function () {
        $order = flowCreateQuotedOrder($this);
        $token = flowSendQuote($this, $order);

        $this->postJson("{$this->api}/public/quotes/{$token}/approve", [], $this->headers)->assertOk();

        $this->actingAs($this->user)->withHeaders($this->headers);
        $this->postJson("{$this->api}/orders/{$order->id}/start")->assertOk();
        $this->postJson("{$this->api}/orders/{$order->id}/complete", ['actual_cost' => 170])
            ->assertOk()
            ->assertJsonPath('status', OrderOfService::STATUS_COMPLETED);

        $register = CashRegister::create(['branch_id' => $this->branch->id, 'name' => 'Balcão', 'type' => 'user_station']);
        $session = CashSession::create([
            'cash_register_id' => $register->id,
            'user_id' => $this->user->id,
            'status' => CashSessionStatus::OPEN,
            'opened_at' => now(),
            'opening_balance' => 0,
        ]);
        $pix = PaymentMethod::factory()->create(['name' => 'PIX']);
        $cash = PaymentMethod::factory()->create(['name' => 'Dinheiro']);

        $this->postJson("{$this->api}/cash/session/{$session->id}/receive-os", [
            'order_of_service_id' => $order->id,
            'splits' => [
                ['payment_method_id' => $pix->id, 'amount' => 100],
                ['payment_method_id' => $cash->id, 'amount' => 70],
            ],
        ])->assertCreated();

        $invoice = Invoice::where('order_of_service_id', $order->id)->first();
        expect($invoice->status)->toBe('paid')
            ->and((float) $invoice->paid_amount)->toBe(170.0);

        $this->getJson("{$this->api}/orders/{$order->id}")
            ->assertJsonPath('invoice.status', 'paid');
    });
});
