<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Store\CancelOrderRequest;
use App\Http\Requests\Api\V1\Store\CancelPendingDeliveryRequest;
use App\Http\Requests\Api\V1\Store\ListCommercialOperationsRequest;
use App\Http\Requests\Api\V1\Store\RescheduleDeliveryDateRequest;
use App\Http\Requests\Api\V1\Store\StoreCommercialOperationRequest;
use App\Http\Resources\CommercialOperationReceiptResource;
use App\Http\Resources\CommercialOperationResource;
use App\Models\CommercialOperation;
use App\Models\User;
use App\Services\CancelPendingDeliveryService;
use App\Services\CommercialOperationService;
use App\Services\OrderHistoryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CommercialOperationController extends Controller
{
    public function cancelPendingDelivery(
        CancelPendingDeliveryRequest $request,
        CancelPendingDeliveryService $service,
        OrderHistoryBuilder $historyBuilder,
        string $id
    ): JsonResponse {
        $storeId = $request->user()->store_id;
        $operation = CommercialOperation::forStore($storeId)->find($id);

        if (! $operation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Operación comercial no encontrada.',
                'data' => null,
                'errors' => ['id' => ['La operación comercial no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        $operation = $service->cancel(
            $operation,
            $request->validated('reason'),
            $request->user()
        );
        $operation->load([
            'customer.addresses.locality',
            'user',
            'items.product',
            'payments.storePaymentMethod.paymentMethod',
            'events.user',
        ])->loadSum('activePayments', 'amount');
        $historyBuilder->attach($operation, $storeId);

        return response()->json([
            'status' => 'success',
            'message' => 'Mercadería pendiente cancelada exitosamente.',
            'data' => CommercialOperationResource::make($operation),
            'errors' => null,
        ]);
    }

    /**
     * Display a listing of commercial operations for the authenticated user's store.
     *
     * @OA\Get(
     *   path="/store/operations",
     *   summary="Listar operaciones comerciales de la tienda",
     *   tags={"Store - Operaciones Comerciales"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="type", in="query", @OA\Schema(type="string", enum={"sale", "order"}), description="Filtrar por tipo de operación"),
     *   @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"open", "confirmed", "cancelled", "closed"}), description="Filtrar por estado"),
     *   @OA\Parameter(name="customer_id", in="query", @OA\Schema(type="string", format="uuid"), description="Filtrar por cliente"),
     *   @OA\Parameter(name="date_from", in="query", @OA\Schema(type="string", format="date"), description="Fecha de inicio (YYYY-MM-DD)"),
     *   @OA\Parameter(name="date_to", in="query", @OA\Schema(type="string", format="date"), description="Fecha de fin (YYYY-MM-DD)"),
     *   @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", default=15), description="Items por página"),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Operaciones comerciales obtenidas exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Operaciones comerciales obtenidas exitosamente."),
     *       @OA\Property(property="data", type="object",
     *         @OA\Property(property="items", type="array", @OA\Items(ref="#/components/schemas/CommercialOperationResource")),
     *         @OA\Property(property="total", type="integer", example=25),
     *         @OA\Property(property="per_page", type="integer", example=15),
     *         @OA\Property(property="current_page", type="integer", example=1),
     *         @OA\Property(property="last_page", type="integer", example=2)
     *       ),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=401, description="No autenticado")
     * )
     */
    public function index(ListCommercialOperationsRequest $request): JsonResponse
    {
        $storeId = $request->user()->store_id;
        $requestedType = $request->input('type');
        $allowedTypes = [];

        if ($request->user()->can('pos.view') && $request->user()->store?->hasFeature('pos')) {
            $allowedTypes[] = 'sale';
        }
        if ($request->user()->can('orders.view') && $request->user()->store?->hasFeature('orders')) {
            $allowedTypes[] = 'order';
        }

        if ($requestedType) {
            $this->authorizeOperationAbility($request->user(), $requestedType, 'view');
            $allowedTypes = [$requestedType];
        }

        if ($allowedTypes === []) {
            abort(403, 'No tenés permiso para consultar operaciones comerciales.');
        }

        $query = CommercialOperation::forStore($storeId)
            ->whereIn('type', $allowedTypes)
            ->with(['customer.addresses.locality', 'user', 'items', 'payments.storePaymentMethod'])
            ->withSum('activePayments', 'amount')
            ->when($request->filled('type'), function ($query) use ($request) {
                $query->byType($request->type);
            })
            ->when($request->filled('status'), function ($query) use ($request) {
                $query->byStatus($request->status);
            })
            ->when($request->filled('operation_number'), function ($query) use ($request) {
                $query->where('operation_number', 'like', trim($request->operation_number).'%');
            })
            ->when($request->filled('customer_id'), function ($query) use ($request) {
                $query->forCustomer($request->customer_id);
            })
            ->when($request->filled('date_from') || $request->filled('date_to'), function ($query) use ($request) {
                $query->betweenDates($request->date_from, $request->date_to);
            })
            ->orderBy('created_at', 'desc');

        $operations = $query->paginate($request->get('per_page', 15));

        return response()->json([
            'status' => 'success',
            'message' => 'Operaciones comerciales obtenidas exitosamente.',
            'data' => [
                'items' => CommercialOperationResource::collection($operations->items()),
                'total' => $operations->total(),
                'per_page' => $operations->perPage(),
                'current_page' => $operations->currentPage(),
                'last_page' => $operations->lastPage(),
            ],
            'errors' => null,
        ]);
    }

    /**
     * Store a newly created commercial operation.
     *
     * @OA\Post(
     *   path="/store/operations",
     *   summary="Crear una operación comercial (venta o pedido)",
     *   tags={"Store - Operaciones Comerciales"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\RequestBody(
     *     required=true,
     *
     *     @OA\JsonContent(
     *       required={"type", "items"},
     *
     *       @OA\Property(property="type", type="string", enum={"sale", "order"}, example="sale"),
     *       @OA\Property(property="customer_id", type="string", format="uuid", nullable=true),
     *       @OA\Property(property="requested_delivery_date", type="string", format="date", nullable=true),
     *       @OA\Property(property="items", type="array",
     *
     *         @OA\Items(type="object",
     *
     *           @OA\Property(property="product_id", type="string", format="uuid"),
     *           @OA\Property(property="quantity", type="integer", example=1),
     *           @OA\Property(property="price", type="number", example=100.00, nullable=true, description="Legacy; el backend usa Product.price."),
     *           @OA\Property(property="tax_amount", type="number", example=21.00, nullable=true),
     *           @OA\Property(property="discount_amount", type="number", example=0, nullable=true, description="Legacy; el backend calcula el descuento."),
     *           @OA\Property(property="price_list_id", type="string", format="uuid", nullable=true, description="Null representa Común.")
     *         )
     *       ),
     *       @OA\Property(property="payments", type="array",
     *
     *         @OA\Items(type="object",
     *
     *           @OA\Property(property="store_payment_method_id", type="string", format="uuid"),
     *           @OA\Property(property="amount", type="number", example=100.00),
     *           @OA\Property(property="reference", type="string", nullable=true)
     *         )
     *       )
     *     )
     *   ),
     *
     *   @OA\Response(
     *     response=201,
     *     description="Operación comercial creada exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Operación comercial creada exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=422, description="Error de validación")
     * )
     */
    public function store(StoreCommercialOperationRequest $request, CommercialOperationService $service): JsonResponse
    {
        $data = $request->validated();
        $this->authorizeOperationAbility($request->user(), $data['type'], 'create');

        // A deposit is a collection even when it is registered atomically with
        // an order. Creating an order never grants financial authority.
        if ($data['type'] === 'order' && ! empty($data['payments'])) {
            Gate::authorize('orders.collect');
        }

        try {
            $operation = $service->create(
                $data,
                $request->user()->store_id,
                $request->user()->id
            );

            $operation->load([
                'customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod',
                'payments.cashSession', 'payments.registeredBy',
            ])->loadSum('activePayments', 'amount');

            return response()->json([
                'status' => 'success',
                'message' => 'Operación comercial creada exitosamente.',
                'data' => CommercialOperationResource::make($operation),
                'errors' => null,
            ], 201);
        } catch (ValidationException $e) {
            throw $e;
        }
    }

    /**
     * Display the specified commercial operation.
     *
     * @OA\Get(
     *   path="/store/operations/{id}",
     *   summary="Ver una operación comercial específica",
     *   tags={"Store - Operaciones Comerciales"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Operación comercial obtenida exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Operación comercial obtenida exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=404, description="Operación comercial no encontrada")
     * )
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $storeId = $request->user()->store_id;

        $operation = CommercialOperation::forStore($storeId)
            ->with(['customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod'])
            ->withSum('activePayments', 'amount')
            ->find($id);

        if (! $operation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Operación comercial no encontrada.',
                'data' => null,
                'errors' => ['id' => ['La operación comercial no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        $this->authorizeOperationAbility($request->user(), $operation->type, 'view');

        return response()->json([
            'status' => 'success',
            'message' => 'Operación comercial obtenida exitosamente.',
            'data' => CommercialOperationResource::make($operation),
            'errors' => null,
        ], 200);
    }

    /**
     * @OA\Get(
     *   path="/store/operations/{id}/receipt",
     *   summary="Obtener los datos documentales de una venta",
     *   tags={"Store - Operaciones Comerciales"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Comprobante de venta obtenido exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Comprobante de venta obtenido exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationReceiptResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=404, description="Operación comercial no encontrada"),
     *   @OA\Response(response=422, description="La operación no es una venta")
     * )
     */
    public function receipt(Request $request, string $id): JsonResponse
    {
        $storeId = $request->user()->store_id;

        $operation = CommercialOperation::forStore($storeId)
            ->with([
                'store',
                'customer.addresses.locality',
                'user',
                'items' => fn ($query) => $query->with('product.stockMeasurementUnit')->orderBy('created_at')->orderBy('id'),
                'payments' => fn ($query) => $query->orderBy('created_at')->orderBy('id'),
                'payments.storePaymentMethod.paymentMethod',
            ])
            ->find($id);

        if (! $operation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Operación comercial no encontrada.',
                'data' => null,
                'errors' => ['id' => ['La operación comercial no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        if ($operation->type !== 'sale') {
            throw ValidationException::withMessages([
                'operation' => ['El comprobante está disponible únicamente para ventas.'],
            ]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Comprobante de venta obtenido exitosamente.',
            'data' => CommercialOperationReceiptResource::make($operation),
            'errors' => null,
        ]);
    }

    /**
     * Reschedule the delivery date of a commercial operation.
     *
     * @OA\Put(
     *   path="/store/operations/{operation}/reschedule",
     *   summary="Reprogramar fecha de entrega de un pedido",
     *   tags={"Store - Operaciones Comerciales"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="operation", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\RequestBody(
     *     required=true,
     *
     *     @OA\JsonContent(
     *       required={"new_date", "reason"},
     *
     *       @OA\Property(property="new_date", type="string", format="date", example="2026-08-01"),
     *       @OA\Property(property="reason", type="string", enum={"customer_requested_reschedule", "customer_absent", "address_closed", "weather_conditions", "operational_issue", "other"}, example="customer_requested_reschedule"),
     *       @OA\Property(property="observation", type="string", nullable=true, example="El cliente solicitó cambiar la fecha.")
     *     )
     *   ),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Operación reprogramada exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Operación reprogramada exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=403, description="Sin permisos"),
     *   @OA\Response(response=404, description="Operación no encontrada"),
     *   @OA\Response(response=422, description="Error de validación")
     * )
     */
    public function reschedule(
        RescheduleDeliveryDateRequest $request,
        CommercialOperationService $service,
        OrderHistoryBuilder $historyBuilder,
        string $id
    ): JsonResponse {
        $storeId = $request->user()->store_id;

        $operation = CommercialOperation::forStore($storeId)->find($id);

        if (! $operation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Operación comercial no encontrada.',
                'data' => null,
                'errors' => ['id' => ['La operación comercial no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        try {
            $operation = $service->rescheduleDeliveryDate(
                $operation,
                $request->validated('new_date'),
                $request->validated('reason'),
                $request->validated('observation'),
                $request->user()
            );

            $operation->load([
                'customer.addresses.locality',
                'user',
                'items.product',
                'payments.storePaymentMethod.paymentMethod',
                'events.user',
            ]);
            $historyBuilder->attach($operation, $storeId);

            return response()->json([
                'status' => 'success',
                'message' => 'Operación reprogramada exitosamente.',
                'data' => CommercialOperationResource::make($operation),
                'errors' => null,
            ], 200);
        } catch (ValidationException $e) {
            throw $e;
        }
    }

    /**
     * Cancel a commercial operation (order only, open status only).
     *
     * @OA\Put(
     *   path="/store/operations/{operation}/cancel",
     *   summary="Cancelar un pedido",
     *   tags={"Store - Operaciones Comerciales"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="operation", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\RequestBody(
     *     required=true,
     *
     *     @OA\JsonContent(
     *       required={"reason_code"},
     *
     *       @OA\Property(property="reason_code", type="string", enum={"customer_cancelled", "payment_failed", "out_of_stock", "pricing_error", "duplicate_order", "other"}, example="customer_cancelled"),
     *       @OA\Property(property="reason_note", type="string", nullable=true, example="El cliente ya no necesita el pedido.")
     *     )
     *   ),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Operación cancelada exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Operación cancelada exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=403, description="Sin permisos"),
     *   @OA\Response(response=404, description="Operación no encontrada"),
     *   @OA\Response(response=422, description="Error de validación")
     * )
     */
    public function cancel(
        CancelOrderRequest $request,
        CommercialOperationService $service,
        OrderHistoryBuilder $historyBuilder,
        string $id
    ): JsonResponse {
        $storeId = $request->user()->store_id;

        $operation = CommercialOperation::forStore($storeId)->find($id);

        if (! $operation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Operación comercial no encontrada.',
                'data' => null,
                'errors' => ['id' => ['La operación comercial no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        try {
            $operation = $service->cancel(
                $operation,
                $request->validated('reason_code'),
                $request->validated('reason_note'),
                $request->user()
            );

            $operation->load([
                'customer.addresses.locality',
                'user',
                'items.product',
                'payments.storePaymentMethod.paymentMethod',
                'events.user',
            ]);
            $historyBuilder->attach($operation, $storeId);

            return response()->json([
                'status' => 'success',
                'message' => 'Operación cancelada exitosamente.',
                'data' => CommercialOperationResource::make($operation),
                'errors' => null,
            ], 200);
        } catch (ValidationException $e) {
            throw $e;
        }
    }

    private function authorizeOperationAbility(User $user, string $type, string $action): void
    {
        [$feature, $permission] = match ($type) {
            'sale' => ['pos', "pos.{$action}"],
            'order' => ['orders', "orders.{$action}"],
            default => abort(404, 'Tipo de operación no encontrado.'),
        };

        abort_unless($user->store?->hasFeature($feature), 403, 'La tienda no tiene habilitada esta funcionalidad.');

        Gate::authorize($permission);
    }
}
