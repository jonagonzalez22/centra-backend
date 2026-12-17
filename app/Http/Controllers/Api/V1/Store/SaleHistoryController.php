<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Store\CancelSaleRequest;
use App\Http\Requests\Api\V1\Store\ListCommercialOperationsRequest;
use App\Http\Resources\CommercialOperationReceiptResource;
use App\Http\Resources\CommercialOperationResource;
use App\Models\CommercialOperation;
use App\Models\CommercialOperationEvent;
use App\Services\CancelSaleService;
use App\Services\SaleHistoryVisibilityService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SaleHistoryController extends Controller
{
    public function cancel(
        CancelSaleRequest $request,
        CancelSaleService $service,
        SaleHistoryVisibilityService $visibility,
        string $id
    ): JsonResponse {
        $sale = $visibility->findFor($request->user(), $id);

        if (! $sale) {
            return $this->notFound();
        }

        try {
            $sale = $service->cancel(
                $sale,
                $request->validated('reason_code'),
                $request->validated('reason_note'),
                $request->user()
            );
        } catch (AuthorizationException) {
            return response()->json([
                'status' => 'error',
                'message' => 'No se puede anular la venta.',
                'data' => null,
                'errors' => ['sale' => ['Esta venta requiere la intervención de un administrador de la tienda para poder anularse.']],
            ], 403);
        }
        $sale->load(['customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod']);
        $sale->loadSum('activePayments', 'amount');

        return response()->json([
            'status' => 'success',
            'message' => 'Venta cancelada exitosamente.',
            'data' => CommercialOperationResource::make($sale),
            'errors' => null,
        ]);
    }

    public function index(ListCommercialOperationsRequest $request, SaleHistoryVisibilityService $visibility): JsonResponse
    {
        $sortDirection = strtolower((string) $request->input('sort_direction', 'desc'));
        $sortDirection = in_array($sortDirection, ['asc', 'desc'], true) ? $sortDirection : 'desc';

        $sales = $visibility->queryFor($request->user())
            ->with(['customer.addresses.locality', 'user', 'items', 'payments.storePaymentMethod'])
            ->withSum('activePayments', 'amount')
            ->when($request->filled('status'), fn ($query) => $query->byStatus($request->status))
            ->when($request->filled('operation_number'), fn ($query) => $query->where('operation_number', 'like', trim($request->operation_number).'%'))
            ->when($request->filled('date_from') || $request->filled('date_to'), fn ($query) => $query->betweenDates($request->date_from, $request->date_to))
            ->orderBy('created_at', $sortDirection)
            ->paginate($request->integer('per_page', 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Ventas obtenidas exitosamente.',
            'data' => [
                'items' => CommercialOperationResource::collection($sales->items()),
                'total' => $sales->total(),
                'per_page' => $sales->perPage(),
                'current_page' => $sales->currentPage(),
                'last_page' => $sales->lastPage(),
            ],
            'errors' => null,
        ]);
    }

    public function show(Request $request, SaleHistoryVisibilityService $visibility, string $id): JsonResponse
    {
        $sale = $visibility->findFor($request->user(), $id, [
            'customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod',
        ]);

        if (! $sale) {
            return $this->notFound();
        }

        $sale->loadSum('activePayments', 'amount');
        $sale->setAttribute('history', $this->cancellationHistory($sale));

        return response()->json([
            'status' => 'success',
            'message' => 'Venta obtenida exitosamente.',
            'data' => CommercialOperationResource::make($sale),
            'errors' => null,
        ]);
    }

    public function receipt(Request $request, SaleHistoryVisibilityService $visibility, string $id): JsonResponse
    {
        $sale = $visibility->findFor($request->user(), $id, [
            'store', 'customer', 'user',
            'items' => fn ($query) => $query->with('product.stockMeasurementUnit')->orderBy('created_at')->orderBy('id'),
            'payments' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
            'payments.storePaymentMethod.paymentMethod',
        ]);

        if (! $sale) {
            return $this->notFound();
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Comprobante de venta obtenido exitosamente.',
            'data' => CommercialOperationReceiptResource::make($sale),
            'errors' => null,
        ]);
    }

    private function cancellationHistory(CommercialOperation $sale): array
    {
        if ($sale->status !== 'cancelled') {
            return [];
        }

        $events = CommercialOperationEvent::forStore($sale->store_id)
            ->where('operation_id', $sale->id)
            ->where('event_type', 'sale_cancelled')
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return $events->map(fn (CommercialOperationEvent $event): array => [
            'id' => $event->id,
            'event_type' => $event->event_type,
            'previous_status' => $event->previous_status,
            'new_status' => $event->new_status,
            'reason_code' => $event->reason_code,
            'reason_note' => $event->reason_note,
            'user' => $event->user ? [
                'id' => $event->user->id,
                'name' => $event->user->name,
            ] : null,
            'created_at' => $event->created_at?->format('Y-m-d H:i:s'),
        ])->all();
    }

    private function notFound(): JsonResponse
    {
        return response()->json([
            'status' => 'error',
            'message' => 'Venta no encontrada.',
            'data' => null,
            'errors' => ['id' => ['La venta no existe o no pertenece a tu tienda.']],
        ], 404);
    }
}
