<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Store\AddOrderItemRequest;
use App\Http\Requests\Api\V1\Store\ChangeOrderItemPriceListRequest;
use App\Http\Requests\Api\V1\Store\ListOrdersRequest;
use App\Http\Requests\Api\V1\Store\UpdateOrderItemQuantityRequest;
use App\Http\Requests\Api\V1\Store\UpdateOrderRequest;
use App\Http\Resources\CommercialOperationListResource;
use App\Http\Resources\CommercialOperationResource;
use App\Http\Resources\OrderEditabilityResource;
use App\Models\CommercialOperation;
use App\Models\OperationItem;
use App\Services\OrderEditabilityService;
use App\Services\OrderHistoryBuilder;
use App\Services\OrderItemEditService;
use App\Services\OrderShareMessageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(private readonly OrderHistoryBuilder $historyBuilder) {}

    public function shareMessage(
        Request $request,
        OrderShareMessageService $shareMessageService,
        string $id
    ): JsonResponse {
        $operation = CommercialOperation::query()
            ->forStore($request->user()->store_id)
            ->with(['items.product.stockMeasurementUnit'])
            ->find($id);

        if (! $operation || $operation->type !== 'order') {
            return response()->json([
                'status' => 'error', 'message' => 'Pedido no encontrado.', 'data' => null,
                'errors' => ['id' => ['El pedido no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        if ($operation->status === 'cancelled') {
            return response()->json([
                'status' => 'error', 'message' => 'No se puede compartir un pedido cancelado.', 'data' => null,
                'errors' => ['id' => ['El pedido está cancelado.']],
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Mensaje para el cliente generado exitosamente.',
            'data' => ['message' => $shareMessageService->build($operation, $request->user()->store->name)],
            'errors' => null,
        ]);
    }

    /**
     * Listado paginado de pedidos de la tienda.
     *
     * @OA\Get(
     *   path="/store/orders",
     *   summary="Listar pedidos de la tienda",
     *   tags={"Store - Pedidos"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="date", in="query", @OA\Schema(type="string", format="date"), description="Filtrar por fecha de entrega (YYYY-MM-DD). Ignora date_from y date_to."),
     *   @OA\Parameter(name="date_from", in="query", @OA\Schema(type="string", format="date"), description="Filtrar desde fecha (YYYY-MM-DD)"),
     *   @OA\Parameter(name="date_to", in="query", @OA\Schema(type="string", format="date"), description="Filtrar hasta fecha (YYYY-MM-DD)"),
     *   @OA\Parameter(name="status", in="query", @OA\Schema(type="string", enum={"open", "confirmed", "cancelled", "closed"}), description="Filtrar por estado. Default: activos (open, confirmed)"),
     *   @OA\Parameter(name="operation_number", in="query", @OA\Schema(type="string"), description="Búsqueda por número de pedido (parcial)"),
     *   @OA\Parameter(name="customer_name", in="query", @OA\Schema(type="string"), description="Búsqueda por nombre de cliente"),
     *   @OA\Parameter(name="locality", in="query", @OA\Schema(type="string"), description="Búsqueda por localidad del domicilio de entrega"),
     *   @OA\Parameter(name="has_pending_balance", in="query", @OA\Schema(type="boolean"), description="Filtrar pedidos con o sin saldo pendiente"),
     *   @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer", default=20), description="Items por página"),
     *   @OA\Parameter(name="page", in="query", @OA\Schema(type="integer", default=1), description="Número de página"),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Pedidos obtenidos exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Pedidos obtenidos exitosamente."),
     *       @OA\Property(property="data", type="object",
     *         @OA\Property(property="items", type="array", @OA\Items(ref="#/components/schemas/CommercialOperationListResource")),
     *         @OA\Property(property="total", type="integer", example=25),
     *         @OA\Property(property="per_page", type="integer", example=20),
     *         @OA\Property(property="current_page", type="integer", example=1),
     *         @OA\Property(property="last_page", type="integer", example=2)
     *       ),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=401, description="No autenticado"),
     *   @OA\Response(response=403, description="Sin permisos")
     * )
     */
    public function index(ListOrdersRequest $request): JsonResponse
    {
        $storeId = $request->user()->store_id;

        $query = CommercialOperation::forStore($storeId)
            ->byType('order')
            ->with(['customer.addresses.locality', 'items.product.stockMeasurementUnit', 'payments', 'routeStops.items', 'routeStops.route']);

        // Status filter: applied only when explicitly provided
        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }

        // Filtros de fecha
        if ($request->filled('date')) {
            $query->whereDate('requested_delivery_date', $request->date);
        } else {
            if ($request->filled('date_from')) {
                $query->whereDate('requested_delivery_date', '>=', $request->date_from);
            }

            if ($request->filled('date_to')) {
                $query->whereDate('requested_delivery_date', '<=', $request->date_to);
            }
        }

        // Búsqueda por número de pedido
        if ($request->filled('operation_number')) {
            $query->where('operation_number', 'like', '%'.$request->operation_number.'%');
        }

        // Búsqueda por nombre de cliente
        if ($request->filled('customer_name')) {
            $query->whereHas('customer', function ($q) use ($request) {
                $q->where('display_name', 'like', '%'.$request->customer_name.'%');
            });
        }

        // Búsqueda por localidad del domicilio de entrega
        if ($request->filled('locality')) {
            $query->whereHas('customer.addresses', function ($q) use ($request) {
                $q->where('type', 'delivery')
                    ->whereHas('locality', function ($q2) use ($request) {
                        $q2->where('name', 'like', '%'.$request->locality.'%');
                    });
            });
        }

        if ($request->has('has_pending_balance')) {
            $operator = $request->boolean('has_pending_balance') ? '>' : '<=';
            $query->whereRaw(
                "commercial_operations.total {$operator} (SELECT COALESCE(SUM(operation_payments.amount), 0) FROM operation_payments WHERE operation_payments.operation_id = commercial_operations.id AND operation_payments.status = 'active')"
            );
        }

        $query->orderBy('requested_delivery_date', 'asc')
            ->orderBy('operation_number', 'asc');

        $query->withSum('activePayments', 'amount');

        $operations = $query->paginate($request->per_page ?? 20);

        return response()->json([
            'status' => 'success',
            'message' => 'Pedidos obtenidos exitosamente.',
            'data' => [
                'items' => CommercialOperationListResource::collection($operations->items()),
                'total' => $operations->total(),
                'per_page' => $operations->perPage(),
                'current_page' => $operations->currentPage(),
                'last_page' => $operations->lastPage(),
            ],
            'errors' => null,
        ]);
    }

    /**
     * Detalle completo de un pedido.
     *
     * @OA\Get(
     *   path="/store/orders/{id}",
     *   summary="Ver detalle de un pedido",
     *   tags={"Store - Pedidos"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Pedido obtenido exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Pedido obtenido exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=401, description="No autenticado"),
     *   @OA\Response(response=403, description="Sin permisos"),
     *   @OA\Response(response=404, description="Pedido no encontrado")
     * )
     */
    public function show(Request $request, string $id, OrderHistoryBuilder $historyBuilder): JsonResponse
    {
        $storeId = $request->user()->store_id;

        $operation = CommercialOperation::query()
            ->forStore($storeId)
            ->with([
                'customer.addresses.locality',
                'items.product.stockMeasurementUnit',
                'payments.storePaymentMethod.paymentMethod',
                'payments.cashSession',
                'payments.registeredBy',
                'user',
                'routeStops.items.product',
                'routeStops.route',
            ])
            ->withSum('activePayments', 'amount')
            ->withExists('declaredRouteCollections as has_pending_route_collection')
            ->find($id);

        if (! $operation) {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado.',
                'data' => null,
                'errors' => ['id' => ['El pedido no existe o no pertenece a tu tienda.']],
            ], 404);
        }

        if ($operation->type !== 'order') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado.',
                'data' => null,
                'errors' => ['id' => ['El recurso solicitado no es un pedido.']],
            ], 404);
        }

        $historyBuilder->attach($operation, $storeId);

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido obtenido exitosamente.',
            'data' => CommercialOperationResource::make($operation),
            'errors' => null,
        ], 200);
    }

    /**
     * Snapshot read-only de editabilidad. La futura edición debe recalcular
     * estas reglas bajo lock dentro de su propia transacción.
     *
     * @OA\Get(
     *   path="/store/orders/{id}/editability",
     *   summary="Consultar restricciones de edición de un pedido",
     *   tags={"Store - Pedidos"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Editabilidad del pedido obtenida exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Editabilidad del pedido obtenida exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/OrderEditability"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=401, description="No autenticado"),
     *   @OA\Response(response=403, description="Sin permisos"),
     *   @OA\Response(response=404, description="Pedido no encontrado")
     * )
     */
    public function editability(
        Request $request,
        OrderEditabilityService $editabilityService,
        string $id
    ): JsonResponse {
        $operation = CommercialOperation::query()
            ->forStore($request->user()->store_id)
            ->with('items.product')
            ->find($id);

        if (! $operation || $operation->type !== 'order') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado.',
                'data' => null,
                'errors' => ['id' => ['El pedido no existe, no pertenece a tu tienda o no es un pedido.']],
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Editabilidad del pedido obtenida exitosamente.',
            'data' => OrderEditabilityResource::make($editabilityService->describe($operation)),
            'errors' => null,
        ]);
    }

    /**
     * Actualiza los ítems y/o la fecha de entrega de un pedido. El domicilio
     * permanece fuera de este endpoint.
     *
     * @OA\Put(
     *   path="/store/orders/{id}",
     *   summary="Editar ítems y/o fecha de entrega de un pedido",
     *   tags={"Store - Pedidos"},
     *   security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\RequestBody(
     *     required=true,
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="items", type="array", minItems=1, @OA\Items(
     *         type="object",
     *         required={"product_id", "quantity"},
     *         @OA\Property(property="product_id", type="string", format="uuid"),
     *         @OA\Property(property="operation_item_id", type="string", format="uuid", nullable=true, description="Identidad estable para una línea existente."),
     *         @OA\Property(property="price_list_id", type="string", format="uuid", nullable=true, description="Null representa Común."),
     *         @OA\Property(property="quantity", type="integer", minimum=1, example=10)
     *       )),
     *       @OA\Property(property="requested_delivery_date", type="string", format="date", example="2026-09-20", description="Requiere reason cuando cambia."),
     *       @OA\Property(property="reason", type="string", enum={"customer_requested_reschedule", "customer_absent", "address_closed", "weather_conditions", "operational_issue", "other"}),
     *       @OA\Property(property="observation", type="string", nullable=true, description="Obligatoria cuando reason es other.")
     *     )
     *   ),
     *
     *   @OA\Response(
     *     response=200,
     *     description="Pedido actualizado exitosamente",
     *
     *     @OA\JsonContent(
     *
     *       @OA\Property(property="status", type="string", example="success"),
     *       @OA\Property(property="message", type="string", example="Pedido actualizado exitosamente."),
     *       @OA\Property(property="data", ref="#/components/schemas/CommercialOperationResource"),
     *       @OA\Property(property="errors", type="null", example=null)
     *     )
     *   ),
     *
     *   @OA\Response(response=403, description="Sin permisos"),
     *   @OA\Response(response=404, description="Pedido no encontrado"),
     *   @OA\Response(response=422, description="Edición no permitida o datos inválidos")
     * )
     */
    public function update(
        UpdateOrderRequest $request,
        OrderItemEditService $itemEditService,
        OrderHistoryBuilder $historyBuilder,
        string $id
    ): JsonResponse {
        $storeId = $request->user()->store_id;
        $operation = CommercialOperation::forStore($storeId)->find($id);

        if (! $operation || $operation->type !== 'order') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pedido no encontrado.',
                'data' => null,
                'errors' => ['id' => ['El pedido no existe, no pertenece a tu tienda o no es un pedido.']],
            ], 404);
        }

        $operation = $itemEditService->update(
            $operation,
            $request->has('items') ? $request->validated('items') : null,
            $request->has('requested_delivery_date') ? $request->validated('requested_delivery_date') : null,
            $request->validated('reason'),
            $request->validated('observation'),
            $request->user()
        );
        $operation->load([
            'customer.addresses.locality',
            'user',
            'items.product',
            'payments.storePaymentMethod.paymentMethod',
            'payments.cashSession',
            'payments.registeredBy',
            'events.user',
            'routeStops.items.product',
            'routeStops.route',
        ])->loadSum('activePayments', 'amount');
        $historyBuilder->attach($operation, $storeId);

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido actualizado exitosamente.',
            'data' => CommercialOperationResource::make($operation),
            'errors' => null,
        ]);
    }

    /**
     * @OA\Post(
     *   path="/store/orders/{id}/items", summary="Agregar cantidad a una combinación comercial de pedido",
     *   tags={"Store - Pedidos"}, security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\RequestBody(required=true, @OA\JsonContent(required={"product_id", "quantity"},
     *
     *     @OA\Property(property="product_id", type="string", format="uuid"),
     *     @OA\Property(property="quantity", type="string", example="1.0000"),
     *     @OA\Property(property="price_list_id", type="string", format="uuid", nullable=true, description="Null representa Común.")
     *   )), @OA\Response(response=200, description="Ítem agregado")
     * )
     */
    public function addItem(AddOrderItemRequest $request, OrderItemEditService $itemEditService, string $id): JsonResponse
    {
        $order = CommercialOperation::forStore($request->user()->store_id)->where('type', 'order')->find($id);
        if (! $order) {
            return response()->json(['status' => 'error', 'message' => 'Pedido no encontrado.', 'data' => null, 'errors' => ['id' => ['El pedido no existe o no pertenece a tu tienda.']]], 404);
        }
        $itemEditService->addItem($order, $request->validated(), $request->user());

        return $this->orderResponse($order->fresh(), 'Ítem agregado al pedido exitosamente.');
    }

    /**
     * @OA\Patch(
     *   path="/store/orders/{id}/items/{item}/price-list", summary="Cambiar PriceList de una línea de pedido",
     *   tags={"Store - Pedidos"}, security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *   @OA\Parameter(name="item", in="path", required=true, @OA\Schema(type="string", format="uuid")),
     *
     *   @OA\RequestBody(required=true, @OA\JsonContent(@OA\Property(property="price_list_id", type="string", format="uuid", nullable=true))),
     *
     *   @OA\Response(response=200, description="Lista de precios actualizada")
     * )
     */
    public function changeItemPriceList(ChangeOrderItemPriceListRequest $request, OrderItemEditService $itemEditService, string $id, string $item): JsonResponse
    {
        $order = CommercialOperation::forStore($request->user()->store_id)->where('type', 'order')->find($id);
        $operationItem = $order ? OperationItem::where('operation_id', $order->id)->find($item) : null;
        if (! $order || ! $operationItem) {
            return response()->json(['status' => 'error', 'message' => 'Ítem del pedido no encontrado.', 'data' => null, 'errors' => ['item' => ['El ítem no existe o no pertenece al pedido.']]], 404);
        }
        $itemEditService->changePriceList($order, $operationItem, $request->validated('price_list_id'), $request->user());

        return $this->orderResponse($order->fresh(), 'Lista de precios del ítem actualizada exitosamente.');
    }

    /**
     * @OA\Patch(
     *   path="/store/orders/{id}/items/{item}",
     *   summary="Actualizar cantidad de una línea de pedido",
     *   description="La línea se identifica exclusivamente por operation_item_id. Conserva los snapshots comerciales existentes; no utiliza el precio ni el descuento vivo.",
     *   tags={"Store - Pedidos"}, security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid"), description="ID del pedido"),
     *   @OA\Parameter(name="item", in="path", required=true, @OA\Schema(type="string", format="uuid"), description="operation_item_id perteneciente al pedido"),
     *
     *   @OA\RequestBody(required=true, @OA\JsonContent(required={"quantity"}, @OA\Property(property="quantity", type="string", example="4.0000"))),
     *
     *   @OA\Response(response=200, description="Cantidad actualizada y pedido recalculado"),
     *   @OA\Response(response=404, description="Pedido o línea inexistente o fuera de alcance de la Store"),
     *   @OA\Response(response=422, description="Cantidad o estado de pedido no editable")
     * )
     */
    public function updateItemQuantity(UpdateOrderItemQuantityRequest $request, OrderItemEditService $service, string $id, string $item): JsonResponse
    {
        $order = CommercialOperation::forStore($request->user()->store_id)->where('type', 'order')->find($id);
        $line = $order ? OperationItem::where('operation_id', $order->id)->find($item) : null;
        if (! $order || ! $line) {
            return response()->json(['status' => 'error', 'message' => 'Ítem no encontrado.', 'data' => null, 'errors' => ['item' => ['La línea no pertenece al pedido indicado.']]], 404);
        }
        $service->updateItemQuantity($order, $line, $request->validated('quantity'), $request->user());

        return $this->orderResponse($order->fresh(), 'Cantidad actualizada.');
    }

    /**
     * @OA\Delete(
     *   path="/store/orders/{id}/items/{item}",
     *   summary="Eliminar una línea de pedido",
     *   description="La línea se elimina de manera inequívoca mediante operation_item_id y el pedido se recalcula.",
     *   tags={"Store - Pedidos"}, security={{"sanctum":{}}},
     *
     *   @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="string", format="uuid"), description="ID del pedido"),
     *   @OA\Parameter(name="item", in="path", required=true, @OA\Schema(type="string", format="uuid"), description="operation_item_id perteneciente al pedido"),
     *
     *   @OA\Response(response=200, description="Línea eliminada y pedido recalculado"),
     *   @OA\Response(response=404, description="Pedido o línea inexistente o fuera de alcance de la Store"),
     *   @OA\Response(response=422, description="Estado de pedido o compromiso impide eliminar la línea")
     * )
     */
    public function deleteItem(Request $request, OrderItemEditService $service, string $id, string $item): JsonResponse
    {
        $order = CommercialOperation::forStore($request->user()->store_id)->where('type', 'order')->find($id);
        $line = $order ? OperationItem::where('operation_id', $order->id)->find($item) : null;
        if (! $order || ! $line) {
            return response()->json(['status' => 'error', 'message' => 'Ítem no encontrado.', 'data' => null, 'errors' => ['item' => ['La línea no pertenece al pedido indicado.']]], 404);
        }
        $service->deleteItem($order, $line, $request->user());

        return $this->orderResponse($order->fresh(), 'Ítem eliminado.');
    }

    private function orderResponse(CommercialOperation $operation, string $message): JsonResponse
    {
        $operation->load(['customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod', 'payments.cashSession', 'payments.registeredBy', 'events.user', 'routeStops.items.product', 'routeStops.route'])->loadSum('activePayments', 'amount')->loadExists('declaredRouteCollections as has_pending_route_collection');
        $this->historyBuilder->attach($operation, $operation->store_id);

        return response()->json(['status' => 'success', 'message' => $message, 'data' => CommercialOperationResource::make($operation), 'errors' => null]);
    }
}
