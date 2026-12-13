<?php

namespace App\Http\Controllers\API\Tenant;

use App\DTOs\Tenant\CreateOrderServiceLineDTO;
use App\DTOs\Tenant\UpdateOrderServiceLineDTO;
use App\Http\Controllers\Controller;
use App\Models\Tenant\OrderOfService;
use App\Models\Tenant\OrderServiceLine;
use App\Services\Tenant\CostAllocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderServiceLineController extends Controller
{
    public function __construct(
        private CostAllocationService $costAllocationService
    ) {}

    /**
     * List all service lines for an order
     */
    public function index(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('view', $order);

        $lines = $order->serviceLines()->with(['service', 'employee'])->get();

        $canViewCost = $request->user()?->canViewCostAndMargin() ?? false;
        if (!$canViewCost) {
            $lines->each(fn (OrderServiceLine $line) => $this->hideCostFields($line));
        }

        return response()->json($lines);
    }

    /**
     * Add a service line to an order
     */
    public function store(Request $request, OrderOfService $order): JsonResponse
    {
        $this->authorize('create', OrderServiceLine::class);

        $validated = $request->validate([
            'service_id' => 'required|uuid|exists:tenant.services,id',
            'employee_id' => 'nullable|integer|exists:tenant.employees,id',
            'assigned_to' => 'nullable',
            'quantity' => 'required|numeric|min:0.01',
            'unit_price' => 'nullable|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'metadata' => 'nullable|array',
        ]);

        try {
            $dto = CreateOrderServiceLineDTO::fromRequest($validated);
            $line = $this->costAllocationService->addServiceLine($order, $dto, (string) (auth()->id() ?? '00000000-0000-0000-0000-000000000000'));
            $line->load(['service', 'employee']);

            if (!($request->user()?->canViewCostAndMargin() ?? false)) {
                $this->hideCostFields($line);
            }

            return response()->json($line, 201);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Get a specific service line
     */
    public function show(Request $request, OrderOfService $order, OrderServiceLine $service): JsonResponse
    {
        $this->authorize('view', $service);

        $service->load(['service', 'employee']);

        if (!($request->user()?->canViewCostAndMargin() ?? false)) {
            $this->hideCostFields($service);
        }

        return response()->json($service);
    }

    /**
     * Update a service line
     */
    public function update(Request $request, OrderOfService $order, OrderServiceLine $service): JsonResponse
    {
        $this->authorize('update', $service);

        $validated = $request->validate([
            'employee_id' => 'nullable|integer|exists:tenant.employees,id',
            'assigned_to' => 'nullable',
            'quantity' => 'nullable|numeric|min:0.01',
            'unit_price' => 'nullable|numeric|min:0',
            'cost_price' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            'metadata' => 'nullable|array',
            'status' => 'nullable|in:pending,in_progress,completed,cancelled',
        ]);

        try {
            $dto = UpdateOrderServiceLineDTO::fromRequest($validated);
            $line = $this->costAllocationService->updateServiceLine($service, $dto, (string) (auth()->id() ?? '00000000-0000-0000-0000-000000000000'));
            $line->load(['service', 'employee']);

            if (!($request->user()?->canViewCostAndMargin() ?? false)) {
                $this->hideCostFields($line);
            }

            return response()->json($line);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Delete a service line
     */
    public function destroy(OrderOfService $order, OrderServiceLine $service): JsonResponse
    {
        $this->authorize('delete', $service);

        try {
            $this->costAllocationService->removeServiceLine($service, (string) (auth()->id() ?? '00000000-0000-0000-0000-000000000000'));
            return response()->json(null, 204);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Start execution of a service line
     */
    public function start(Request $request, OrderOfService $order, OrderServiceLine $service): JsonResponse
    {
        $this->authorize('start', $service);

        try {
            $dto = new UpdateOrderServiceLineDTO(status: OrderServiceLine::STATUS_IN_PROGRESS);
            $line = $this->costAllocationService->updateServiceLine($service, $dto, (string) (auth()->id() ?? '00000000-0000-0000-0000-000000000000'));
            $line->load(['service', 'employee']);

            if (!($request->user()?->canViewCostAndMargin() ?? false)) {
                $this->hideCostFields($line);
            }

            return response()->json($line);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Complete execution of a service line
     */
    public function complete(Request $request, OrderOfService $order, OrderServiceLine $service): JsonResponse
    {
        $this->authorize('complete', $service);

        $validated = $request->validate([
            'hours_spent' => 'nullable|numeric|min:0',
        ]);

        try {
            $dto = new UpdateOrderServiceLineDTO(
                quantity: isset($validated['hours_spent']) ? (float) $validated['hours_spent'] : null,
                status: OrderServiceLine::STATUS_COMPLETED
            );
            $line = $this->costAllocationService->updateServiceLine($service, $dto, (string) (auth()->id() ?? '00000000-0000-0000-0000-000000000000'));
            $line->load(['service', 'employee']);

            if (!($request->user()?->canViewCostAndMargin() ?? false)) {
                $this->hideCostFields($line);
            }

            return response()->json($line);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    /**
     * Cancel execution of a service line
     */
    public function cancel(Request $request, OrderOfService $order, OrderServiceLine $service): JsonResponse
    {
        $this->authorize('cancel', $service);

        try {
            $dto = new UpdateOrderServiceLineDTO(status: OrderServiceLine::STATUS_CANCELLED);
            $line = $this->costAllocationService->updateServiceLine($service, $dto, (string) (auth()->id() ?? '00000000-0000-0000-0000-000000000000'));
            $line->load(['service', 'employee']);

            if (!($request->user()?->canViewCostAndMargin() ?? false)) {
                $this->hideCostFields($line);
            }

            return response()->json($line);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 400);
        }
    }

    protected function hideCostFields(OrderServiceLine $line): void
    {
        $line->makeHidden(['cost_price', 'total_cost', 'margin_amount', 'margin_percentage']);
        if ($line->relationLoaded('service') && $line->service) {
            $line->service->makeHidden(['cost_price', 'margin_amount', 'margin_percentage']);
        }
    }
}
