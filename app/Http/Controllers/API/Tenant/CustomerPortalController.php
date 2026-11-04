<?php

namespace App\Http\Controllers\API\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\OrderOfService;
use App\Services\Tenant\CustomerPortalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CustomerPortalController extends Controller
{
    public function __construct(
        protected CustomerPortalService $customerPortalService
    ) {}

    /**
     * GET /api/public/quotes/{token} - Orçamento para aprovação do cliente (sem login)
     */
    public function showQuote(Request $request, string $token): JsonResponse
    {
        $order = $this->resolveQuote($request, $token);
        if ($order instanceof JsonResponse) {
            return $order;
        }

        $order->load(['customer', 'vehicle', 'serviceLines.service', 'productLines.product']);

        $services = $order->serviceLines
            ->where('status', '!=', \App\Models\Tenant\OrderServiceLine::STATUS_CANCELLED)
            ->map(fn ($line) => [
                'description' => $line->service?->name,
                'quantity' => (float) $line->quantity,
                'unit_price' => (float) $line->unit_price,
                'total_price' => (float) $line->total_price,
            ])->values();

        $products = $order->productLines->map(fn ($line) => [
            'description' => $line->product?->name,
            'quantity' => (float) $line->quantity,
            'unit_price' => (float) $line->unit_price,
            'total_price' => (float) $line->total_price,
        ])->values();

        // Apenas o necessário para o cliente decidir: sem custos, margens ou notas internas
        return response()->json([
            'workshop' => tenant()->company->name ?? null,
            'reference_number' => $order->reference_number,
            'status' => $order->status,
            'customer_name' => $order->customer?->name,
            'vehicle' => $order->vehicle ? [
                'plate' => $order->vehicle->plate,
                'brand' => $order->vehicle->brand,
                'model' => $order->vehicle->model,
                'year' => $order->vehicle->year,
            ] : null,
            'description' => $order->description,
            'services' => $services,
            'products' => $products,
            'total' => (float) $order->estimated_cost,
            'expires_at' => $order->quote_token_expires_at?->toIso8601String(),
            'approved_at' => $order->getMetadataValue('quote.approved_at'),
        ]);
    }

    /**
     * POST /api/public/quotes/{token}/approve
     */
    public function approveQuote(Request $request, string $token): JsonResponse
    {
        $order = $this->resolveQuote($request, $token);
        if ($order instanceof JsonResponse) {
            return $order;
        }

        try {
            $order = $this->customerPortalService->approveQuote($order, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage(), 'status' => $order->status], 409);
        }

        return response()->json(['message' => 'Orçamento aprovado. Obrigado!', 'status' => $order->status]);
    }

    /**
     * POST /api/public/quotes/{token}/reject
     */
    public function rejectQuote(Request $request, string $token): JsonResponse
    {
        $validated = $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        $order = $this->resolveQuote($request, $token);
        if ($order instanceof JsonResponse) {
            return $order;
        }

        try {
            $order = $this->customerPortalService->rejectQuote($order, $validated['reason'] ?? null, $request->ip());
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage(), 'status' => $order->status], 409);
        }

        return response()->json(['message' => 'Recebemos sua resposta. A oficina entrará em contato.', 'status' => $order->status]);
    }

    /**
     * Localiza a OS pelo token público, garantindo que o tenant do header é o mesmo que foi inicializado.
     */
    private function resolveQuote(Request $request, string $token): OrderOfService|JsonResponse
    {
        $slug = $request->header('X-Tenant');
        $notFound = response()->json(['error' => 'Orçamento não encontrado ou link inválido.'], 404);

        if (!$slug || !tenant() || tenant()->slug !== $slug || strlen($token) !== 64) {
            return $notFound;
        }

        $order = OrderOfService::findByQuoteToken($token);
        if (!$order) {
            return $notFound;
        }

        if (!$order->hasValidQuoteToken()) {
            return response()->json(['error' => 'Este link expirou. Peça um novo link à oficina.'], 410);
        }

        return $order;
    }

    public function profile(Request $request): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\Tenant\Customer) {
            return response()->json(['error' => 'Acesso restrito a clientes.'], 403);
        }

        return response()->json($request->user());
    }

    public function orders(Request $request): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\Tenant\Customer) {
            return response()->json(['error' => 'Acesso restrito a clientes.'], 403);
        }

        $orders = OrderOfService::where('customer_id', $request->user()->id)
            ->latest()
            ->paginate(20);

        return response()->json($orders);
    }

    public function showOrder(Request $request, OrderOfService $order): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\Tenant\Customer) {
            return response()->json(['error' => 'Acesso restrito a clientes.'], 403);
        }

        if ($order->customer_id !== $request->user()->id) {
            return response()->json(['error' => 'Acesso não autorizado.'], 403);
        }

        return response()->json($order->load(['productLines.product', 'serviceLines.service', 'items']));
    }

    public function messages(Request $request, OrderOfService $order): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\Tenant\Customer) {
            return response()->json(['error' => 'Acesso restrito a clientes.'], 403);
        }

        if ($order->customer_id !== $request->user()->id) {
            return response()->json(['error' => 'Acesso não autorizado.'], 403);
        }

        return response()->json($order->messages()->oldest()->get());
    }

    public function sendMessage(Request $request, OrderOfService $order): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\Tenant\Customer) {
            return response()->json(['error' => 'Acesso restrito a clientes.'], 403);
        }

        if ($order->customer_id !== $request->user()->id) {
            return response()->json(['error' => 'Acesso não autorizado.'], 403);
        }

        $validated = $request->validate([
            'message' => 'required|string',
        ]);

        $message = $this->customerPortalService->sendMessage(
            $order,
            'customer',
            (string) $request->user()->id,
            $validated['message']
        );

        return response()->json($message, 201);
    }
}
