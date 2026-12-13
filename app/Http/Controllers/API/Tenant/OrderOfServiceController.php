<?php

namespace App\Http\Controllers\API\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Invoice;
use App\Models\Tenant\OrderOfService;
use App\Models\Tenant\Vehicle;
use App\Services\Tenant\OrderService;
use App\DTOs\Tenant\CreateOrderDTO;
use App\DTOs\Tenant\UpdateOrderDTO;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderOfServiceController extends Controller
{
    public function __construct(private OrderService $service) {}

    /**
     * GET /api/orders - List all orders with optional filters
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', OrderOfService::class);

        $query = OrderOfService::query();

        $user = $request->user();
        if ($user && $user->isMechanicInTenant()) {
            $employee = $user->currentEmployee();
            $query->whereHas('serviceLines', function ($sq) use ($employee, $user) {
                if ($employee) {
                    $sq->where('employee_id', $employee->id);
                } else {
                    $sq->whereRaw('1 = 0');
                }
                $sq->orWhere('assigned_to', (string) $user->id);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->get('status'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->get('priority'));
        }

        if ($request->filled('branch_id')) {
            $query->where('branch_id', $request->get('branch_id'));
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->get('customer_id'));
        }

        if ($request->filled('employee_id')) {
            $employeeId = (int) $request->get('employee_id');
            $query->whereHas('serviceLines', function ($sq) use ($employeeId) {
                $sq->where('employee_id', $employeeId);
            });
        }

        // Busca por placa (com ou sem hífen), nº da OS ou dados do cliente
        if ($request->filled('search')) {
            $term = trim($request->get('search'));
            $plate = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $term));

            $query->where(function ($q) use ($term, $plate) {
                $q->where('reference_number', 'like', "%{$term}%")
                  ->orWhereHas('vehicle', function ($vq) use ($term, $plate) {
                      $vq->where('plate', 'like', "%{$term}%");
                      if ($plate !== '') {
                          $vq->orWhereRaw("REPLACE(UPPER(plate), '-', '') LIKE ?", ["%{$plate}%"]);
                      }
                  })
                  ->orWhereHas('customer', function ($cq) use ($term) {
                      $cq->where('name', 'like', "%{$term}%")
                         ->orWhere('trade_name', 'like', "%{$term}%")
                         ->orWhere('phone', 'like', "%{$term}%")
                         ->orWhere('cpf_cnpj', 'like', "%{$term}%");
                  });
            });
        }

        $perPage = min(max((int) $request->get('per_page', 20), 1), 100);

        $orders = $query
            ->with(['customer', 'vehicle', 'branch', 'serviceLines.employee'])
            ->latest()
            ->paginate($perPage);

        if (!($user?->canViewCostAndMargin() ?? false)) {
            $orders->getCollection()->each(fn (OrderOfService $o) => $this->hideOrderCostAndMargin($o));
        }

        return response()->json($orders);
    }

    /**
     * POST /api/orders - Create a new order
     */
    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', OrderOfService::class);

        $validated = $request->validate([
            'customer_id' => 'required|integer|exists:tenant.customers,id',
            'branch_id' => 'nullable|integer|exists:tenant.branches,id',
            'vehicle_id' => 'nullable|integer|exists:tenant.vehicles,id',
            'priority' => 'nullable|in:low,medium,high,critical',
            'description' => 'required|string',
            'internal_notes' => 'nullable|string',
            'expected_end_date' => 'nullable|date',
            'estimated_cost' => 'nullable|numeric|min:0',
        ], [
            'description.required' => 'Informe o relato do problema.',
        ]);

        // Sem filial informada, usa a filial principal do tenant
        if (empty($validated['branch_id'])) {
            $branchId = Branch::query()->orderBy('id')->value('id');
            if (!$branchId) {
                return response()->json(['error' => 'Nenhuma filial cadastrada para abrir a OS.'], 422);
            }
            $validated['branch_id'] = $branchId;
        }

        if (!empty($validated['vehicle_id'])) {
            $vehicleOwner = Vehicle::whereKey($validated['vehicle_id'])->value('customer_id');
            if ($vehicleOwner && (int) $vehicleOwner !== (int) $validated['customer_id']) {
                return response()->json(['error' => 'O veículo informado pertence a outro cliente.'], 422);
            }
        }

        try {
            $dto = CreateOrderDTO::fromRequest($validated);
            $order = $this->service->create($dto, auth()->id());

            return response()->json($order->load(['customer', 'vehicle', 'branch']), 201);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * GET /api/orders/{id} - Get a specific order
     */
    public function show(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('view', $order);

        $order->load(['customer', 'vehicle', 'branch', 'items', 'productLines.product', 'serviceLines.service', 'serviceLines.employee']);

        if (!($request->user()?->canViewCostAndMargin() ?? false)) {
            $this->hideOrderCostAndMargin($order);
        }

        return response()->json(array_merge($order->toArray(), [
            'total_billed_price' => $order->total_billed_price,
            'invoice' => Invoice::where('order_of_service_id', $order->id)->first(['id', 'invoice_number', 'status', 'total_amount', 'paid_amount']),
        ]));
    }

    /**
     * PUT /api/orders/{id} - Update an order
     */
    public function update(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('update', $order);

        $validated = $request->validate([
            'description' => 'nullable|string',
            'internal_notes' => 'nullable|string',
            'expected_end_date' => 'nullable|date',
            'estimated_cost' => 'nullable|numeric|min:0',
            'priority' => 'nullable|in:low,medium,high,critical',
        ]);

        try {
            $dto = UpdateOrderDTO::fromRequest($validated);
            $order = $this->service->update($order, $dto, auth()->id());

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * DELETE /api/orders/{id} - Delete an order
     */
    public function destroy(OrderOfService $order): JsonResponse
    {
        $this->authorize('delete', $order);

        $order->delete();

        return response()->json(null, 204);
    }

    /**
     * POST /api/orders/{id}/approve - Approve an order
     */
    public function approve(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('approve', $order);

        $validated = $request->validate([
            'approved_amount' => 'required|numeric|min:0',
        ]);

        try {
            $order = $this->service->approve($order, auth()->id(), $validated['approved_amount']);

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * POST /api/orders/{id}/send-quote - Gera o link público de aprovação do orçamento
     */
    public function sendQuote(OrderOfService $order): JsonResponse
    {
        $this->authorize('sendQuote', $order);

        if (!$order->serviceLines()->exists() && !$order->productLines()->exists()) {
            return response()->json(['error' => 'Adicione ao menos um serviço ou peça antes de enviar o orçamento.'], 422);
        }

        $token = $order->issueQuoteToken();

        return response()->json([
            'token' => $token,
            'expires_at' => $order->quote_token_expires_at->toIso8601String(),
            'order' => $order->fresh(['customer', 'vehicle', 'branch']),
        ]);
    }

    /**
     * POST /api/orders/{id}/start - Start an order
     */
    public function start(OrderOfService $order): JsonResponse
    {
        $this->authorize('start', $order);

        try {
            $order = $this->service->start($order, auth()->id());

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * POST /api/orders/{id}/complete - Complete an order
     */
    public function complete(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('complete', $order);

        $validated = $request->validate([
            'actual_cost' => 'required|numeric|min:0',
        ]);

        try {
            $order = $this->service->complete($order, auth()->id(), $validated['actual_cost']);

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * POST /api/orders/{id}/cancel - Cancel an order
     */
    public function cancel(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('cancel', $order);

        $validated = $request->validate([
            'reason' => 'nullable|string',
        ]);

        try {
            $order = $this->service->cancel($order, auth()->id(), $validated['reason'] ?? null);

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * POST /api/orders/{id}/hold - Put order on hold
     */
    public function hold(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('hold', $order);

        $validated = $request->validate([
            'reason' => 'required|string',
        ]);

        try {
            $order = $this->service->hold($order, auth()->id(), $validated['reason']);

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * POST /api/orders/{id}/resume - Resume a held order
     */
    public function resume(OrderOfService $order): JsonResponse
    {
        $this->authorize('resume', $order);

        try {
            $order = $this->service->resume($order, auth()->id());

            return response()->json($order->load(['customer', 'vehicle', 'branch']));
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * GET /api/orders/stats/summary - Get summary statistics
     */
    public function stats(Request $request): JsonResponse
    {
        $this->authorize('viewAny', OrderOfService::class);

        $branchId = $request->get('branch_id');
        $stats = $this->service->getSummaryStats($branchId);

        return response()->json($stats);
    }

    protected function hideOrderCostAndMargin(OrderOfService $order): void
    {
        $order->makeHidden([
            'estimated_cost',
            'actual_cost',
            'total_cost',
            'margin_amount',
            'margin_percentage',
            'profit',
        ]);

        if ($order->relationLoaded('serviceLines')) {
            $order->serviceLines->each(function ($line) {
                $line->makeHidden(['cost_price', 'total_cost', 'margin_amount', 'margin_percentage']);
                if ($line->relationLoaded('service') && $line->service) {
                    $line->service->makeHidden(['cost_price', 'margin_amount', 'margin_percentage']);
                }
            });
        }

        if ($order->relationLoaded('productLines')) {
            $order->productLines->each(function ($line) {
                $line->makeHidden(['cost_price', 'total_cost', 'margin_amount', 'margin_percentage']);
                if ($line->relationLoaded('product') && $line->product) {
                    $line->product->makeHidden(['cost_price', 'margin_amount', 'margin_percentage']);
                }
            });
        }
    }
}
