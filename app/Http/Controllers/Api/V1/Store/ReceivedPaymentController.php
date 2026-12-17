<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Store\ListReceivedPaymentsRequest;
use App\Http\Requests\Api\V1\Store\ReverseOperationPaymentRequest;
use App\Http\Resources\ReceivedPaymentResource;
use App\Models\RouteStopCollection;
use App\Models\StorePaymentMethod;
use App\Models\User;
use App\Services\PaymentReversalService;
use App\Services\ReceivedPaymentQueryService;
use App\Services\ReceivedPaymentVisibilityService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

class ReceivedPaymentController extends Controller
{
    public function filterOptions(
        ListReceivedPaymentsRequest $request,
        ReceivedPaymentVisibilityService $visibility
    ): JsonResponse {
        $actor = $request->user();
        $paymentMethods = StorePaymentMethod::query()
            ->forStore($actor->store_id)
            ->with('paymentMethod')
            ->where(function (Builder $query) use ($actor, $visibility): void {
                $query->where('is_enabled', true)
                    ->orWhereHas('operationPayments', function (Builder $payments) use ($actor, $visibility): void {
                        $payments->whereHas('operation', fn (Builder $operation) => $operation->forStore($actor->store_id));
                        $visibility->applyActorOwnership($payments, $actor);
                    });
            })
            ->orderByDesc('is_enabled')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (StorePaymentMethod $method) => [
                'id' => $method->id,
                'name' => $method->custom_name ?? $method->paymentMethod?->name,
                'code' => $method->paymentMethod?->code,
                'is_enabled' => $method->is_enabled,
            ])
            ->values();

        $collectors = collect();
        if ($actor->hasRole('STORE_ADMIN')) {
            $payments = $visibility->queryFor($actor);
            $operationCollectorIds = (clone $payments)
                ->whereDoesntHave('routeStopCollection')
                ->whereNull('operation_payments.payment_details->route_stop_collection_id')
                ->whereNotNull('operation_payments.registered_by')
                ->distinct()
                ->pluck('operation_payments.registered_by');
            $eligiblePaymentIds = (clone $payments)->select('operation_payments.id');
            $eligibleLegacyCollectionIds = (clone $payments)
                ->whereNotNull('operation_payments.payment_details->route_stop_collection_id')
                ->select('operation_payments.payment_details->route_stop_collection_id');
            $routeCollectorIds = RouteStopCollection::query()
                ->forStore($actor->store_id)
                ->whereNotNull('declared_by')
                ->where(function (Builder $query) use ($eligiblePaymentIds, $eligibleLegacyCollectionIds): void {
                    $query->whereIn('operation_payment_id', $eligiblePaymentIds)
                        ->orWhereIn('id', $eligibleLegacyCollectionIds);
                })
                ->distinct()
                ->pluck('declared_by');
            $collectors = User::query()
                ->where('store_id', $actor->store_id)
                ->whereIn('id', $operationCollectorIds->merge($routeCollectorIds)->unique())
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $collector) => ['id' => $collector->id, 'name' => $collector->name])
                ->values();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Opciones de filtros obtenidas exitosamente.',
            'data' => ['payment_methods' => $paymentMethods, 'collectors' => $collectors],
            'errors' => null,
        ]);
    }

    public function index(ListReceivedPaymentsRequest $request, ReceivedPaymentQueryService $queryService): JsonResponse
    {
        $payments = $queryService->paginate($request->user(), $request->validated());

        return response()->json([
            'status' => 'success',
            'message' => 'Pagos recibidos obtenidos exitosamente.',
            'data' => [
                'items' => ReceivedPaymentResource::collection($payments->items()),
                'total' => $payments->total(),
                'per_page' => $payments->perPage(),
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
            ],
            'errors' => null,
        ]);
    }

    public function reverse(
        ReverseOperationPaymentRequest $request,
        string $payment,
        PaymentReversalService $service,
        ReceivedPaymentVisibilityService $visibility
    ): JsonResponse {
        if (! $visibility->findFor($request->user(), $payment)) {
            return $this->paymentNotFound();
        }

        try {
            $reversedPayment = $service->reverse($payment, $request->validated(), $request->user());
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return $this->paymentNotFound();
        }
        $reversedPayment->load([
            'operation.customer',
            'cashSession',
            'storePaymentMethod.paymentMethod',
            'registeredBy',
            'reversedBy',
            'routeStopCollection' => fn ($route) => $route
                ->forStore($request->user()->store_id)
                ->with(['routeStop.route.driver', 'declaredBy', 'verifiedBy']),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Pago anulado exitosamente.',
            'data' => ReceivedPaymentResource::make($reversedPayment),
            'errors' => null,
        ]);
    }

    private function paymentNotFound(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Pago recibido no encontrado.',
            'data' => null,
            'errors' => ['payment' => ['El pago no existe o no está disponible.']],
        ], 404);
    }
}
