<?php

namespace App\Services;

use App\Models\CommercialOperation;
use App\Models\CommercialOperationEvent;
use App\Models\OperationItem;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\User;
use App\Support\MoneyMath;
use App\Support\QuantityMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderItemEditService
{
    public function __construct(
        private readonly CommercialOperationService $commercialOperationService,
        private readonly OrderEditabilityService $orderEditabilityService,
        private readonly OrderDeliveryDateService $orderDeliveryDateService,
        private readonly ProductStockConsumptionResolver $stockConsumptionResolver,
    ) {}

    /**
     * Updates the final commercial quantities only. The editability snapshot is
     * recalculated while the order is locked; callers must not send it back.
     */
    public function update(
        CommercialOperation $operation,
        ?array $items,
        ?string $requestedDeliveryDate,
        ?string $reason,
        ?string $observation,
        User $user
    ): CommercialOperation {
        return DB::transaction(function () use ($operation, $items, $requestedDeliveryDate, $reason, $observation, $user) {
            $order = CommercialOperation::forStore($user->store_id)
                ->whereKey($operation->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->type !== 'order') {
                throw ValidationException::withMessages([
                    'order' => ['La operación indicada no es un pedido.'],
                ]);
            }

            if ($items === null) {
                $previousDate = $this->changeDeliveryDate($order, $requestedDeliveryDate, $reason);

                CommercialOperationEvent::create([
                    'store_id' => $order->store_id,
                    'operation_id' => $order->id,
                    'event_type' => 'order_edited',
                    'previous_date' => $previousDate,
                    'new_date' => $requestedDeliveryDate,
                    'reason' => $reason,
                    'observation' => $observation,
                    'metadata' => ['items' => []],
                    'user_id' => $user->id,
                    'previous_status' => $order->status,
                    'new_status' => $order->status,
                ]);

                return $order->fresh();
            }

            $lockedItems = OperationItem::query()
                ->where('operation_id', $order->id)
                ->orderBy('product_id')
                ->orderBy('created_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $order->setRelation('items', $lockedItems);

            $requestedQuantities = collect($items)
                ->mapWithKeys(fn (array $item): array => [$item['product_id'] => QuantityMath::normalize($item['quantity'])]);
            $currentQuantities = $lockedItems
                ->groupBy('product_id')
                ->map(fn (Collection $lines): string => $this->sumQuantities($lines->pluck('quantity')->all()));
            $productIds = $currentQuantities->keys()
                ->merge($requestedQuantities->keys())
                ->unique()
                ->sort()
                ->values();

            $preliminaryProducts = Product::forStore($order->store_id)
                ->whereIn('id', $productIds)
                ->get()
                ->keyBy('id');

            if ($preliminaryProducts->count() !== $productIds->count()) {
                throw ValidationException::withMessages([
                    'items' => ['Uno o más productos no existen o no pertenecen a la tienda.'],
                ]);
            }

            $stockOwnerIds = $preliminaryProducts->map(
                fn (Product $product): string => $product->stock_source_product_id ?? $product->id
            );
            $snapshotOwnerIds = $lockedItems->map(
                fn (OperationItem $item): string => $item->stock_source_product_id ?? $item->product_id
            );
            $lockIds = $productIds->merge($stockOwnerIds)->merge($snapshotOwnerIds)->unique()->sort()->values();
            $lockedProducts = Product::forStore($order->store_id)
                ->whereIn('id', $lockIds)
                ->orderBy('id')
                ->with('stockMeasurementUnit')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($lockedProducts->count() !== $lockIds->count()) {
                throw ValidationException::withMessages([
                    'items' => ['Uno o más productos no existen o no pertenecen a la tienda.'],
                ]);
            }

            $products = $lockedProducts;
            foreach ($products as $product) {
                if ($product->stock_source_product_id !== null) {
                    $source = $lockedProducts->get($product->stock_source_product_id);
                    if (! $source) {
                        throw ValidationException::withMessages([
                            'items' => ['La configuración de stock cambió durante la edición. Volvé a intentar.'],
                        ]);
                    }
                    $product->setRelation('stockSourceProduct', $source);
                }
            }

            foreach ($requestedQuantities as $productId => $requestedQuantity) {
                if ($quantityError = $products[$productId]->commercialQuantityError($requestedQuantity)) {
                    throw ValidationException::withMessages([
                        'items' => ["La cantidad solicitada para {$products[$productId]->name}: {$quantityError}"],
                    ]);
                }
            }

            $order->loadMissing('items.product');
            $editability = $this->orderEditabilityService->describe($order);

            if (! $editability['editable']) {
                throw ValidationException::withMessages([
                    'order' => [$this->editabilityMessage($editability['block_reason'])],
                ]);
            }

            $minimumQuantities = collect($editability['items'])
                ->mapWithKeys(fn (array $item): array => [$item['product_id'] => QuantityMath::normalize($item['minimum_quantity'])]);
            $changes = [];

            foreach ($productIds as $productId) {
                $currentQuantity = QuantityMath::normalize($currentQuantities->get($productId, '0'));
                $requestedQuantity = QuantityMath::normalize($requestedQuantities->get($productId, '0'));
                $minimumQuantity = QuantityMath::normalize($minimumQuantities->get($productId, '0'));

                if (QuantityMath::compare($requestedQuantity, $minimumQuantity) < 0) {
                    throw ValidationException::withMessages([
                        'items' => ["La cantidad solicitada para {$products[$productId]->name} no puede ser menor al mínimo editable de {$minimumQuantity}."],
                    ]);
                }

                if (QuantityMath::compare($requestedQuantity, $currentQuantity) !== 0) {
                    $changes[$productId] = [
                        'product_id' => $productId,
                        'product_name' => $products[$productId]->name,
                        'previous_quantity' => $currentQuantity,
                        'new_quantity' => $requestedQuantity,
                    ];
                }
            }

            if ($changes === [] && $requestedDeliveryDate === null) {
                return $order->fresh();
            }

            foreach ($changes as $productId => $change) {
                if (QuantityMath::compare($change['new_quantity'], $change['previous_quantity']) > 0
                    && (! $products[$productId]->is_active || ! $products[$productId]->is_sellable)) {
                    throw ValidationException::withMessages([
                        'items' => ["{$products[$productId]->name} no está disponible para aumentar o agregar al pedido."],
                    ]);
                }
            }

            $previousDate = $requestedDeliveryDate === null
                ? $order->requested_delivery_date?->format('Y-m-d')
                : $this->changeDeliveryDate($order, $requestedDeliveryDate, $reason);

            $paidTotal = $this->lockActivePaymentTotal($order);
            $previousTotal = MoneyMath::normalize($order->total);
            $previousLines = $lockedItems->mapWithKeys(fn (OperationItem $line): array => [$line->id => $this->lineSnapshot($line)]);

            $additionalReservations = [];
            foreach ($changes as $productId => $change) {
                $delta = QuantityMath::subtract($change['new_quantity'], $change['previous_quantity']);
                if (! QuantityMath::isPositive($delta)) {
                    continue;
                }

                $consumption = $this->stockConsumptionResolver->resolve($products[$productId]);
                $physicalQuantity = QuantityMath::multiply($delta, $consumption->consumptionFactor);
                $additionalReservations[$consumption->stockProduct->id] = QuantityMath::add(
                    $additionalReservations[$consumption->stockProduct->id] ?? '0.0000',
                    $physicalQuantity,
                );
            }

            foreach ($additionalReservations as $stockProductId => $physicalQuantity) {
                $stockProduct = $lockedProducts->get($stockProductId);
                $availableStock = QuantityMath::subtract($stockProduct->stock, $stockProduct->stock_reserved);
                if (QuantityMath::compare($availableStock, $physicalQuantity) < 0) {
                    throw ValidationException::withMessages([
                        'items' => ["No hay stock disponible suficiente para aumentar {$stockProduct->name}."],
                    ]);
                }
            }

            $reductions = [];

            foreach ($changes as $productId => $change) {
                $delta = QuantityMath::subtract($change['new_quantity'], $change['previous_quantity']);
                $product = $products[$productId];

                if (QuantityMath::isPositive($delta)) {
                    $this->addCommercialObligation($order, $product, $delta);
                    $consumption = $this->stockConsumptionResolver->resolve($product);
                    $consumption->stockProduct->update([
                        'stock_reserved' => QuantityMath::add(
                            $consumption->stockProduct->stock_reserved,
                            QuantityMath::multiply($delta, $consumption->consumptionFactor),
                        ),
                    ]);

                    continue;
                }

                $quantityToRelease = QuantityMath::isNegative($delta)
                    ? QuantityMath::subtract('0', $delta)
                    : '0.0000';

                $reductions = [
                    ...$reductions,
                    ...$this->commercialOperationService->reduceCommercialObligation(
                        $order->id,
                        $productId,
                        $quantityToRelease
                    ),
                ];
            }

            $this->commercialOperationService->releaseReservedStockForItemQuantities($order->store_id, $reductions);

            $this->commercialOperationService->recalculateTotals($order);
            $updatedOrder = CommercialOperation::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertTotalCoversAppliedPayments($updatedOrder, $paidTotal);

            CommercialOperationEvent::create([
                'store_id' => $updatedOrder->store_id,
                'operation_id' => $updatedOrder->id,
                'event_type' => 'order_edited',
                'previous_date' => $previousDate,
                'new_date' => $updatedOrder->requested_delivery_date,
                'reason' => $requestedDeliveryDate === null ? 'items_updated' : $reason,
                'observation' => $requestedDeliveryDate === null ? null : $observation,
                'metadata' => [
                    'items' => collect($changes)->map(function (array $change) use ($updatedOrder, $previousLines): array {
                        $currentLines = $updatedOrder->items()->where('product_id', $change['product_id'])->get();

                        return [
                            ...$change,
                            'previous_lines' => $previousLines->filter(fn (array $line): bool => $line['product_id'] === $change['product_id'])->values()->all(),
                            'new_lines' => $currentLines->map(fn (OperationItem $line): array => $this->lineSnapshot($line))->values()->all(),
                        ];
                    })->values()->all(),
                    'totals' => [
                        'previous' => $previousTotal,
                        'new' => MoneyMath::normalize($updatedOrder->total),
                    ],
                ],
                'user_id' => $user->id,
                'previous_status' => $updatedOrder->status,
                'new_status' => $updatedOrder->status,
            ]);

            return $updatedOrder->fresh();
        });
    }

    /** Add quantity to a commercial identity, retaining its existing snapshots. */
    public function addItem(CommercialOperation $operation, array $data, User $user): OperationItem
    {
        return DB::transaction(function () use ($operation, $data, $user): OperationItem {
            $order = CommercialOperation::forStore($user->store_id)->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $this->assertEditableOrder($order);

            $preliminaryProduct = Product::forStore($order->store_id)->whereKey($data['product_id'])->first();
            if (! $preliminaryProduct) {
                throw ValidationException::withMessages(['product_id' => ['El producto no está disponible para aumentar o agregar al pedido.']]);
            }
            $sourceId = $preliminaryProduct->stock_source_product_id ?? $preliminaryProduct->id;
            $lockedProducts = Product::forStore($order->store_id)->whereIn('id', collect([$preliminaryProduct->id, $sourceId])->unique())
                ->orderBy('id')->with('stockMeasurementUnit')->lockForUpdate()->get()->keyBy('id');
            $product = $lockedProducts->get($preliminaryProduct->id);
            if (! $product || ! $product->is_active || ! $product->is_sellable) {
                throw ValidationException::withMessages(['product_id' => ['El producto no está disponible para aumentar o agregar al pedido.']]);
            }
            if ($product->stock_source_product_id !== $preliminaryProduct->stock_source_product_id) {
                throw ValidationException::withMessages(['product_id' => ['La configuración de stock cambió durante la edición. Volvé a intentar.']]);
            }
            if ($quantityError = $product->commercialQuantityError($data['quantity'])) {
                throw ValidationException::withMessages(['quantity' => [$quantityError]]);
            }
            if ($product->stock_source_product_id !== null) {
                $source = $lockedProducts->get($product->stock_source_product_id);
                if (! $source) {
                    throw ValidationException::withMessages(['product_id' => ['La fuente física de stock no está disponible.']]);
                }
                $product->setRelation('stockSourceProduct', $source);
            }

            $priceList = $this->activePriceList($order, $data['price_list_id'] ?? null);
            $quantity = QuantityMath::normalize($data['quantity']);
            $line = OperationItem::where('operation_id', $order->id)->where('product_id', $product->id)
                ->when($priceList, fn ($query) => $query->where('price_list_id', $priceList->id), fn ($query) => $query->whereNull('price_list_id'))
                ->where('quantity', '>', 0)->orderBy('id')->lockForUpdate()->get()
                ->first(fn (OperationItem $candidate): bool => $this->lineMatchesCurrentTerms($candidate, $product, $priceList));

            $consumption = $this->stockConsumptionResolver->resolve($product);
            $physicalQuantity = QuantityMath::multiply($quantity, $consumption->consumptionFactor);
            $available = QuantityMath::subtract($consumption->stockProduct->stock, $consumption->stockProduct->stock_reserved);
            if (QuantityMath::compare($available, $physicalQuantity) < 0) {
                throw ValidationException::withMessages(['quantity' => ["No hay stock disponible suficiente para aumentar {$consumption->stockProduct->name}."]]);
            }

            $paidTotal = $this->lockActivePaymentTotal($order);
            $previousTotal = MoneyMath::normalize($order->total);

            if ($line) {
                $newQuantity = QuantityMath::add($line->quantity, $quantity);
                $subtotal = MoneyMath::multiplyQuantityByPrice($newQuantity, $line->price);
                $line->update([
                    'quantity' => $newQuantity,
                    'subtotal' => $subtotal,
                    'tax_amount' => $line->tax_amount,
                    'discount_amount' => MoneyMath::add(
                        $line->discount_amount,
                        MoneyMath::percentage(MoneyMath::multiplyQuantityByPrice($quantity, $line->price), $line->discount_percentage),
                    ),
                ]);
            } else {
                $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $product->price);
                $line = OperationItem::create([
                    'operation_id' => $order->id, 'product_id' => $product->id, 'product_name' => $product->name,
                    'price_list_id' => $priceList?->id, 'price_list_name' => $priceList?->name,
                    'discount_percentage' => $priceList?->discount_percentage ?? '0.00',
                    ...$this->stockConsumptionResolver->operationItemSnapshot($product),
                    'measurement_unit_code' => $product->stockMeasurementUnit->code,
                    'measurement_unit_symbol' => $product->stockMeasurementUnit->symbol,
                    'sale_quantity_step' => QuantityMath::normalize($product->sale_quantity_step),
                    'quantity' => $quantity, 'price' => $product->price, 'subtotal' => $subtotal,
                    'tax_amount' => '0.00', 'discount_amount' => MoneyMath::percentage($subtotal, $priceList?->discount_percentage ?? '0'),
                ]);
            }

            $consumption->stockProduct->update(['stock_reserved' => QuantityMath::add($consumption->stockProduct->stock_reserved, $physicalQuantity)]);
            $this->commercialOperationService->recalculateTotals($order);
            $this->assertTotalCoversAppliedPayments($order, $paidTotal);

            $this->recordItemEvent($order, $user, 'order_item_added', [
                'items' => [[
                    'previous' => null,
                    'new' => $this->lineSnapshot($line),
                ]],
                'totals' => ['previous' => $previousTotal, 'new' => MoneyMath::normalize($order->fresh()->total)],
            ]);

            return $line->fresh();
        });
    }

    public function updateItemQuantity(CommercialOperation $operation, OperationItem $item, int|string $quantity, User $user): OperationItem
    {
        return DB::transaction(function () use ($operation, $item, $quantity, $user): OperationItem {
            $order = CommercialOperation::forStore($user->store_id)->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $line = OperationItem::where('operation_id', $order->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $this->assertEditableOrder($order);
            $preliminaryProduct = Product::forStore($order->store_id)->whereKey($line->product_id)->firstOrFail();
            $currentSourceId = $preliminaryProduct->stock_source_product_id ?? $preliminaryProduct->id;
            $historicalSourceId = $line->stock_source_product_id ?? $line->product_id;
            $lockIds = collect([$preliminaryProduct->id, $currentSourceId, $historicalSourceId])->unique()->sort()->values();
            $lockedProducts = Product::forStore($order->store_id)->whereIn('id', $lockIds)->orderBy('id')
                ->with('stockMeasurementUnit')->lockForUpdate()->get()->keyBy('id');
            if ($lockedProducts->count() !== $lockIds->count()) {
                throw ValidationException::withMessages(['quantity' => ['La configuración física de la línea no está disponible.']]);
            }
            $product = $lockedProducts->get($line->product_id);
            if ($product->stock_source_product_id !== $preliminaryProduct->stock_source_product_id) {
                throw ValidationException::withMessages(['quantity' => ['La configuración de stock cambió durante la edición. Volvé a intentar.']]);
            }
            if ($product->stock_source_product_id !== null) {
                $product->setRelation('stockSourceProduct', $lockedProducts->get($product->stock_source_product_id));
            }
            $quantity = QuantityMath::normalize($quantity);
            $oldQuantity = QuantityMath::normalize($line->quantity);
            $delta = QuantityMath::subtract($quantity, $oldQuantity);
            if (QuantityMath::isZero($delta)) {
                return $line;
            }
            $previousLine = $this->lineSnapshot($line);
            if (! $product->sale_quantity_step || ! QuantityMath::isMultipleOf($quantity, $product->sale_quantity_step)) {
                throw ValidationException::withMessages(['quantity' => ['La cantidad no respeta el múltiplo de venta del producto.']]);
            }
            $editability = $this->orderEditabilityService->describe($order);
            $minimum = collect($editability['items'])->firstWhere('product_id', $line->product_id)['minimum_quantity'] ?? '0';
            $otherProductQuantity = $this->sumQuantities(
                $order->items->where('product_id', $line->product_id)->where('id', '!=', $line->id)->pluck('quantity')->all()
            );
            if (QuantityMath::compare(QuantityMath::add($otherProductQuantity, $quantity), $minimum) < 0) {
                throw ValidationException::withMessages(['quantity' => ["La cantidad no puede ser menor al mínimo editable de {$minimum}."]]);
            }
            if (QuantityMath::isPositive($delta)) {
                if ($line->price_list_id !== null) {
                    $active = PriceList::forStore($order->store_id)->whereKey($line->price_list_id)->where('is_active', true)->exists();
                    if (! $active) {
                        throw ValidationException::withMessages(['price_list_id' => ['La lista de precios está inactiva y no admite nuevas cantidades.']]);
                    }
                }
                if (! $product->is_active || ! $product->is_sellable) {
                    throw ValidationException::withMessages(['quantity' => ['El producto no está disponible para aumentar el pedido.']]);
                }
            }
            $consumption = $this->stockConsumptionResolver->resolve($product);
            $physicalDelta = QuantityMath::multiply(QuantityMath::isPositive($delta) ? $delta : QuantityMath::subtract('0', $delta), $consumption->consumptionFactor);
            $paidTotal = $this->lockActivePaymentTotal($order);
            $previousTotal = MoneyMath::normalize($order->total);
            $newLine = $line;
            if (QuantityMath::isPositive($delta)) {
                $available = QuantityMath::subtract($consumption->stockProduct->stock, $consumption->stockProduct->stock_reserved);
                if (QuantityMath::compare($available, $physicalDelta) < 0) {
                    throw ValidationException::withMessages(['quantity' => ['No hay stock disponible suficiente.']]);
                }
                $consumption->stockProduct->update(['stock_reserved' => QuantityMath::add($consumption->stockProduct->stock_reserved, $physicalDelta)]);
                if (! $this->samePhysicalSnapshot($line, $this->stockConsumptionResolver->operationItemSnapshot($product))) {
                    $newLine = $this->createIncrementLine($order, $line, $product, $delta);
                }
            } else {
                $this->commercialOperationService->releaseReservedStockForItemQuantities($order->store_id, [[
                    'item' => $line,
                    'quantity' => QuantityMath::subtract('0', $delta),
                ]]);
            }
            if ($newLine->id === $line->id) {
                $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $line->price);
                $line->update([
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                    'discount_amount' => MoneyMath::proportional($line->discount_amount, $quantity, $oldQuantity),
                    'tax_amount' => QuantityMath::isPositive($quantity) ? MoneyMath::proportional($line->tax_amount, $quantity, $oldQuantity) : '0.00',
                ]);
            }
            $this->commercialOperationService->recalculateTotals($order);
            $this->assertTotalCoversAppliedPayments($order, $paidTotal);

            $this->recordItemEvent($order, $user, 'order_item_quantity_changed', [
                'items' => [[
                    'previous' => $previousLine,
                    'new' => $this->lineSnapshot($newLine),
                    'created_line_id' => $newLine->id === $line->id ? null : $newLine->id,
                ]],
                'totals' => ['previous' => $previousTotal, 'new' => MoneyMath::normalize($order->fresh()->total)],
            ]);

            return $newLine->fresh();
        });
    }

    public function deleteItem(CommercialOperation $operation, OperationItem $item, User $user): void
    {
        DB::transaction(function () use ($operation, $item, $user): void {
            $order = CommercialOperation::forStore($user->store_id)->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $line = OperationItem::where('operation_id', $order->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $this->assertEditableOrder($order);
            $editability = $this->orderEditabilityService->describe($order);
            $minimum = collect($editability['items'])->firstWhere('product_id', $line->product_id)['minimum_quantity'] ?? '0';
            $remainingProductQuantity = $this->sumQuantities(
                $order->items->where('product_id', $line->product_id)->where('id', '!=', $line->id)->pluck('quantity')->all()
            );
            if (QuantityMath::compare($remainingProductQuantity, $minimum) < 0) {
                throw ValidationException::withMessages(['item' => ['La línea tiene cantidades entregadas o comprometidas y no puede eliminarse.']]);
            }
            $paidTotal = $this->lockActivePaymentTotal($order);
            $previousTotal = MoneyMath::normalize($order->total);
            $previousLine = $this->lineSnapshot($line);
            $this->commercialOperationService->releaseReservedStockForItemQuantities($order->store_id, [['item' => $line, 'quantity' => QuantityMath::normalize($line->quantity)]]);
            $line->delete();
            $this->commercialOperationService->recalculateTotals($order);
            $this->assertTotalCoversAppliedPayments($order, $paidTotal);

            $this->recordItemEvent($order, $user, 'order_item_removed', [
                'items' => [['previous' => $previousLine, 'new' => null]],
                'totals' => ['previous' => $previousTotal, 'new' => MoneyMath::normalize($order->fresh()->total)],
            ]);
        });
    }

    private function changeDeliveryDate(CommercialOperation $order, ?string $requestedDeliveryDate, ?string $reason): string
    {
        if ($requestedDeliveryDate === null) {
            throw ValidationException::withMessages([
                'requested_delivery_date' => ['La fecha de entrega es obligatoria.'],
            ]);
        }

        if ($reason === null) {
            throw ValidationException::withMessages([
                'reason' => ['El motivo es obligatorio cuando cambia la fecha de entrega.'],
            ]);
        }

        return $this->orderDeliveryDateService->change($order, $requestedDeliveryDate);
    }

    private function addCommercialObligation(CommercialOperation $order, Product $product, int|string $quantity): void
    {
        $sourceItem = $order->items()
            ->where('product_id', $product->id)
            ->where('quantity', '>', 0)
            ->lockForUpdate()
            ->get();

        $quantity = QuantityMath::normalize($quantity);
        if ($sourceItem->isNotEmpty()) {
            $fingerprints = $sourceItem->map(fn (OperationItem $line): array => $this->commercialFingerprint($line))->unique(fn (array $value): string => serialize($value));
            if ($fingerprints->count() > 1) {
                throw ValidationException::withMessages([
                    'items' => ['No se puede distribuir el aumento: el pedido tiene líneas del producto con condiciones comerciales diferentes. Editá la línea específica.'],
                ]);
            }
            $sourceLine = $sourceItem->first();
            if ($sourceLine->price_list_id !== null) {
                $this->activePriceList($order, $sourceLine->price_list_id);
            }
            $price = $sourceLine->price;
        } else {
            $sourceLine = null;
            $price = $product->price;
        }

        $newSnapshot = $this->stockConsumptionResolver->operationItemSnapshot($product);
        $matchingPhysicalLine = $sourceItem->first(fn (OperationItem $line): bool => $this->samePhysicalSnapshot($line, $newSnapshot));

        if ($matchingPhysicalLine) {
            $sourceQuantity = QuantityMath::normalize($matchingPhysicalLine->quantity);
            $newQuantity = QuantityMath::add($sourceQuantity, $quantity);
            $matchingPhysicalLine->update([
                'quantity' => $newQuantity,
                'subtotal' => MoneyMath::multiplyQuantityByPrice($newQuantity, $matchingPhysicalLine->price),
                'tax_amount' => MoneyMath::add($matchingPhysicalLine->tax_amount, MoneyMath::proportional($matchingPhysicalLine->tax_amount, $quantity, $sourceQuantity)),
                'discount_amount' => MoneyMath::add($matchingPhysicalLine->discount_amount, MoneyMath::proportional($matchingPhysicalLine->discount_amount, $quantity, $sourceQuantity)),
            ]);

            return;
        }

        OperationItem::create([
            'operation_id' => $order->id,
            'product_id' => $product->id,
            'product_name' => $sourceLine?->product_name ?? $product->name,
            'price_list_id' => $sourceLine?->price_list_id,
            'price_list_name' => $sourceLine?->price_list_name,
            'discount_percentage' => $sourceLine?->discount_percentage ?? '0.00',
            ...$newSnapshot,
            'measurement_unit_code' => $sourceLine?->measurement_unit_code ?? $product->stockMeasurementUnit->code,
            'measurement_unit_symbol' => $sourceLine?->measurement_unit_symbol ?? $product->stockMeasurementUnit->symbol,
            'sale_quantity_step' => $sourceLine?->sale_quantity_step ?? QuantityMath::normalize($product->sale_quantity_step),
            'quantity' => $quantity,
            'price' => $price,
            'subtotal' => MoneyMath::multiplyQuantityByPrice($quantity, $price),
            'tax_amount' => $sourceLine && QuantityMath::isPositive($sourceLine->quantity)
                ? MoneyMath::proportional($sourceLine->tax_amount, $quantity, $sourceLine->quantity)
                : '0.00',
            'discount_amount' => $sourceLine && QuantityMath::isPositive($sourceLine->quantity)
                ? MoneyMath::proportional($sourceLine->discount_amount, $quantity, $sourceLine->quantity)
                : '0.00',
        ]);
    }

    /**
     * Changes only the discount condition of an existing order line. The base
     * price snapshot is never reread from Product. Callers must expose this
     * through an editable-order endpoint when the line selector UX is added.
     */
    public function changePriceList(CommercialOperation $operation, OperationItem $item, ?string $priceListId, User $user): OperationItem
    {
        return DB::transaction(function () use ($operation, $item, $priceListId, $user): OperationItem {
            $order = CommercialOperation::forStore($user->store_id)->whereKey($operation->id)->lockForUpdate()->firstOrFail();
            $line = OperationItem::where('operation_id', $order->id)->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $this->assertEditableOrder($order);

            $priceList = $this->activePriceList($order, $priceListId);

            $sameList = $priceList?->id === $line->price_list_id;
            if ($sameList) {
                return $line;
            }

            $paidTotal = $this->lockActivePaymentTotal($order);
            $previousTotal = MoneyMath::normalize($order->total);
            $previousLine = $this->lineSnapshot($line);
            $subtotal = MoneyMath::multiplyQuantityByPrice($line->quantity, $line->price);
            $discount = MoneyMath::percentage($subtotal, $priceList?->discount_percentage ?? '0');
            $collision = OperationItem::where('operation_id', $order->id)
                ->where('product_id', $line->product_id)
                ->when($priceList, fn ($q) => $q->where('price_list_id', $priceList->id), fn ($q) => $q->whereNull('price_list_id'))
                ->where('quantity', '>', 0)
                ->whereKeyNot($line->id)->lockForUpdate()->first();

            if ($collision && $this->canMergePriceListLines($collision, $line, $priceList)) {
                $newQuantity = QuantityMath::add($collision->quantity, $line->quantity);
                $collision->update([
                    'quantity' => $newQuantity,
                    'subtotal' => MoneyMath::multiplyQuantityByPrice($newQuantity, $collision->price),
                    'tax_amount' => MoneyMath::add($collision->tax_amount, $line->tax_amount),
                    'discount_amount' => MoneyMath::add($collision->discount_amount, $discount),
                ]);
                $line->delete();
                $this->commercialOperationService->recalculateTotals($order);
                $this->assertTotalCoversAppliedPayments($order, $paidTotal);

                $this->recordItemEvent($order, $user, 'order_item_price_list_changed', [
                    'items' => [[
                        'previous' => $previousLine,
                        'new' => $this->lineSnapshot($collision),
                        'merged_into_line_id' => $collision->id,
                    ]],
                    'totals' => ['previous' => $previousTotal, 'new' => MoneyMath::normalize($order->fresh()->total)],
                ]);

                return $collision->fresh();
            }

            $line->update([
                'price_list_id' => $priceList?->id,
                'price_list_name' => $priceList?->name,
                'discount_percentage' => $priceList?->discount_percentage ?? '0.00',
                'subtotal' => $subtotal,
                'discount_amount' => $discount,
            ]);
            $this->commercialOperationService->recalculateTotals($order);
            $this->assertTotalCoversAppliedPayments($order, $paidTotal);

            $this->recordItemEvent($order, $user, 'order_item_price_list_changed', [
                'items' => [['previous' => $previousLine, 'new' => $this->lineSnapshot($line)]],
                'totals' => ['previous' => $previousTotal, 'new' => MoneyMath::normalize($order->fresh()->total)],
            ]);

            return $line->fresh();
        });
    }

    /** @return array<string, string|null> */
    private function lineSnapshot(OperationItem $line): array
    {
        return [
            'operation_item_id' => $line->id,
            'product_id' => $line->product_id,
            'product_name' => $line->product_name,
            'measurement_unit_code' => $line->measurement_unit_code,
            'measurement_unit_symbol' => $line->measurement_unit_symbol,
            'price_list_id' => $line->price_list_id,
            'price_list_name' => $line->price_list_name,
            'quantity' => QuantityMath::normalize($line->quantity),
            'unit_price' => MoneyMath::normalize($line->price),
            'discount_percentage' => MoneyMath::normalize($line->discount_percentage ?? '0'),
            'discount_amount' => MoneyMath::normalize($line->discount_amount),
            'tax_amount' => MoneyMath::normalize($line->tax_amount),
            'subtotal' => MoneyMath::normalize($line->subtotal),
            'total' => MoneyMath::subtract(
                MoneyMath::add($line->subtotal, $line->tax_amount),
                $line->discount_amount,
            ),
        ];
    }

    /** @param array<string, mixed> $metadata */
    private function recordItemEvent(CommercialOperation $order, User $user, string $eventType, array $metadata): void
    {
        CommercialOperationEvent::create([
            'store_id' => $order->store_id,
            'operation_id' => $order->id,
            'event_type' => $eventType,
            'reason' => $eventType,
            'metadata' => $metadata,
            'user_id' => $user->id,
            'previous_status' => $order->status,
            'new_status' => $order->status,
        ]);
    }

    private function assertEditableOrder(CommercialOperation $order): void
    {
        $order->setRelation('items', $order->items()->with('product')->lockForUpdate()->get());
        $editability = $this->orderEditabilityService->describe($order);
        if (! $editability['editable']) {
            throw ValidationException::withMessages(['order' => [$this->editabilityMessage($editability['block_reason'])]]);
        }
    }

    private function lockActivePaymentTotal(CommercialOperation $order): string
    {
        return $order->payments()->orderBy('id')->lockForUpdate()->get(['status', 'amount'])
            ->reduce(
                fn (string $total, $payment): string => $payment->status === 'active'
                    ? MoneyMath::add($total, $payment->amount)
                    : $total,
                '0.00',
            );
    }

    private function assertTotalCoversAppliedPayments(CommercialOperation $order, string $paidTotal): void
    {
        $lockedOrder = CommercialOperation::whereKey($order->id)->lockForUpdate()->firstOrFail();
        if (MoneyMath::compare($lockedOrder->total, $paidTotal) < 0) {
            throw ValidationException::withMessages([
                'items' => ['El nuevo total del pedido no puede ser menor al monto ya pagado.'],
            ]);
        }
    }

    /** @return array{price:string,price_list_id:?string,price_list_name:?string,discount_percentage:string,discount_per_unit:string,tax_per_unit:string} */
    private function commercialFingerprint(OperationItem $line): array
    {
        return [
            'price' => MoneyMath::normalize($line->price),
            'price_list_id' => $line->price_list_id,
            'price_list_name' => $line->price_list_name,
            'discount_percentage' => MoneyMath::normalize($line->discount_percentage ?? '0'),
            'discount_per_unit' => MoneyMath::proportional($line->discount_amount, '1', $line->quantity),
            'tax_per_unit' => MoneyMath::proportional($line->tax_amount, '1', $line->quantity),
            'product_name' => $line->product_name,
            'measurement_unit_code' => $line->measurement_unit_code,
            'measurement_unit_symbol' => $line->measurement_unit_symbol,
            'sale_quantity_step' => $line->sale_quantity_step === null ? null : QuantityMath::normalize($line->sale_quantity_step),
            'unit_cost_snapshot' => $line->unit_cost_snapshot === null ? null : MoneyMath::normalize($line->unit_cost_snapshot),
        ];
    }

    /** @param array{stock_source_product_id:?string,stock_consumption_quantity:?string} $snapshot */
    private function samePhysicalSnapshot(OperationItem $line, array $snapshot): bool
    {
        if ($line->stock_source_product_id !== $snapshot['stock_source_product_id']) {
            return false;
        }

        if ($line->stock_consumption_quantity === null || $snapshot['stock_consumption_quantity'] === null) {
            return $line->stock_consumption_quantity === $snapshot['stock_consumption_quantity'];
        }

        return QuantityMath::compare($line->stock_consumption_quantity, $snapshot['stock_consumption_quantity']) === 0;
    }

    private function lineMatchesCurrentTerms(OperationItem $line, Product $product, ?PriceList $priceList): bool
    {
        $subtotal = MoneyMath::multiplyQuantityByPrice($line->quantity, $line->price);
        $expectedDiscount = MoneyMath::percentage(
            MoneyMath::multiplyQuantityByPrice('1', $product->price),
            $priceList?->discount_percentage ?? '0',
        );

        return $line->price_list_id === $priceList?->id
            && $line->price_list_name === $priceList?->name
            && MoneyMath::compare($line->price, $product->price) === 0
            && MoneyMath::compare($line->discount_percentage ?? '0', $priceList?->discount_percentage ?? '0') === 0
            && MoneyMath::compare($line->discount_amount, MoneyMath::percentage($subtotal, $line->discount_percentage ?? '0')) === 0
            && MoneyMath::compare($line->tax_amount, '0') === 0
            && MoneyMath::compare($expectedDiscount, MoneyMath::percentage(MoneyMath::multiplyQuantityByPrice('1', $line->price), $line->discount_percentage ?? '0')) === 0
            && $line->product_name === $product->name
            && $line->measurement_unit_code === $product->stockMeasurementUnit?->code
            && $line->measurement_unit_symbol === $product->stockMeasurementUnit?->symbol
            && ($line->sale_quantity_step === null
                ? $product->sale_quantity_step === null
                : QuantityMath::compare($line->sale_quantity_step, $product->sale_quantity_step ?? '1') === 0)
            && $this->samePhysicalSnapshot($line, $this->stockConsumptionResolver->operationItemSnapshot($product));
    }

    private function createIncrementLine(CommercialOperation $order, OperationItem $source, Product $product, int|string $quantity): OperationItem
    {
        $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $source->price);

        return OperationItem::create([
            'operation_id' => $order->id,
            'product_id' => $source->product_id,
            'product_name' => $source->product_name,
            'price_list_id' => $source->price_list_id,
            'price_list_name' => $source->price_list_name,
            'discount_percentage' => $source->discount_percentage,
            ...$this->stockConsumptionResolver->operationItemSnapshot($product),
            'measurement_unit_code' => $source->measurement_unit_code,
            'measurement_unit_symbol' => $source->measurement_unit_symbol,
            'sale_quantity_step' => $source->sale_quantity_step,
            'quantity' => $quantity,
            'price' => $source->price,
            'subtotal' => $subtotal,
            'tax_amount' => MoneyMath::proportional($source->tax_amount, $quantity, $source->quantity),
            'discount_amount' => MoneyMath::proportional($source->discount_amount, $quantity, $source->quantity),
        ]);
    }

    private function canMergePriceListLines(OperationItem $collision, OperationItem $line, ?PriceList $priceList): bool
    {
        return MoneyMath::compare($collision->price, $line->price) === 0
            && $collision->price_list_name === $priceList?->name
            && MoneyMath::compare($collision->discount_percentage ?? '0', $priceList?->discount_percentage ?? '0') === 0
            && $collision->product_name === $line->product_name
            && $collision->measurement_unit_code === $line->measurement_unit_code
            && $collision->measurement_unit_symbol === $line->measurement_unit_symbol
            && $this->sameQuantityStep($collision, $line)
            && $this->samePhysicalSnapshot($collision, [
                'stock_source_product_id' => $line->stock_source_product_id,
                'stock_consumption_quantity' => $line->stock_consumption_quantity,
            ])
            && $this->sameUnitCostSnapshot($collision, $line)
            && MoneyMath::compare(
                MoneyMath::proportional($collision->tax_amount, '1', $collision->quantity),
                MoneyMath::proportional($line->tax_amount, '1', $line->quantity),
            ) === 0;
    }

    private function sameQuantityStep(OperationItem $left, OperationItem $right): bool
    {
        if ($left->sale_quantity_step === null || $right->sale_quantity_step === null) {
            return $left->sale_quantity_step === $right->sale_quantity_step;
        }

        return QuantityMath::compare($left->sale_quantity_step, $right->sale_quantity_step) === 0;
    }

    private function sameUnitCostSnapshot(OperationItem $left, OperationItem $right): bool
    {
        if ($left->unit_cost_snapshot === null || $right->unit_cost_snapshot === null) {
            return $left->unit_cost_snapshot === $right->unit_cost_snapshot;
        }

        return MoneyMath::compare($left->unit_cost_snapshot, $right->unit_cost_snapshot) === 0;
    }

    private function activePriceList(CommercialOperation $order, ?string $priceListId): ?PriceList
    {
        if ($priceListId === null) {
            return null;
        }
        $priceList = PriceList::forStore($order->store_id)->whereKey($priceListId)->lockForUpdate()->first();
        if (! $priceList) {
            throw ValidationException::withMessages(['price_list_id' => ['La lista de precios no existe o no pertenece a tu tienda.']]);
        }
        if (! $priceList->is_active) {
            throw ValidationException::withMessages(['price_list_id' => ['La lista de precios está inactiva.']]);
        }

        return $priceList;
    }

    /**
     * @param  array<int, int|string>  $quantities
     */
    private function sumQuantities(array $quantities): string
    {
        return array_reduce(
            $quantities,
            fn (string $total, int|string $quantity): string => QuantityMath::add($total, $quantity),
            '0.0000'
        );
    }

    private function editabilityMessage(?string $blockReason): string
    {
        return match ($blockReason) {
            'terminal_status' => 'El pedido no puede editarse en su estado actual.',
            'active_extra_sale' => 'El pedido tiene una venta extra activa en una ruta operativa.',
            default => 'El pedido no puede editarse actualmente.',
        };
    }
}
