<?php

namespace App\Http\Resources;

use App\Models\OperationItem;
use App\Support\MoneyMath;
use App\Support\OperationItemCommercialConfiguration;
use App\Support\QuantityMath;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * @OA\Schema(
 *   schema="CommercialOperationResource",
 *   type="object",
 *   title="CommercialOperationResource",
 *
 *   @OA\Property(property="id", type="string", format="uuid"),
 *   @OA\Property(property="operation_number", type="string"),
 *   @OA\Property(property="type", type="string"),
 *   @OA\Property(property="status", type="string"),
 *   @OA\Property(property="requested_delivery_date", type="string", format="date", nullable=true),
 *   @OA\Property(property="delivery_time_from", type="string", nullable=true, example=null),
 *   @OA\Property(property="delivery_time_to", type="string", nullable=true, example=null),
 *   @OA\Property(property="subtotal", type="number", format="float"),
 *   @OA\Property(property="tax", type="number", format="float"),
 *   @OA\Property(property="discount", type="number", format="float"),
 *   @OA\Property(property="total", type="number", format="float"),
 *   @OA\Property(property="paid_amount", type="number", format="float"),
 *   @OA\Property(property="pending_amount", type="number", format="float"),
 *   @OA\Property(property="completed_at", type="string", format="date-time", nullable=true),
 *   @OA\Property(property="created_at", type="string", format="date-time"),
 *   @OA\Property(property="updated_at", type="string", format="date-time"),
 *   @OA\Property(property="branch_id", type="string", format="uuid", nullable=true),
 *   @OA\Property(property="customer_display_name", type="string", nullable=true),
 *   @OA\Property(property="created_by", type="object",
 *     @OA\Property(property="id", type="string", format="uuid"),
 *     @OA\Property(property="name", type="string")
 *   ),
 *   @OA\Property(property="customer", type="object",
 *     @OA\Property(property="id", type="string", format="uuid"),
 *     @OA\Property(property="name", type="string"),
 *     @OA\Property(property="phone", type="string", nullable=true),
 *     @OA\Property(property="email", type="string", nullable=true)
 *   ),
 *   @OA\Property(property="delivery_address", type="object", nullable=true,
 *     @OA\Property(property="id", type="string", format="uuid"),
 *     @OA\Property(property="street", type="string", nullable=true),
 *     @OA\Property(property="number", type="string", nullable=true),
 *     @OA\Property(property="locality", type="string", nullable=true),
 *     @OA\Property(property="province", type="string", nullable=true),
 *     @OA\Property(property="notes", type="string", nullable=true),
 *     @OA\Property(property="full_address", type="string", nullable=true)
 *   ),
 *   @OA\Property(property="items", type="array", @OA\Items(ref="#/components/schemas/OperationItemResource")),
 *   @OA\Property(property="payments", type="array", @OA\Items(ref="#/components/schemas/OperationPaymentResource")),
 *   @OA\Property(property="events", type="array", @OA\Items(ref="#/components/schemas/CommercialOperationEventResource")),
 *   @OA\Property(property="history", type="array", description="Historial funcional normalizado del pedido", @OA\Items(type="object")),
 *   @OA\Property(property="route_ids", type="array", @OA\Items(type="string", format="uuid"), description="IDs de rutas activas (no canceladas) donde está asignado este pedido"),
 *   @OA\Property(property="has_pending_route_collection", type="boolean"),
 *   @OA\Property(property="delivery_summary", type="object", description="Resumen operativo de mercadería pendiente")
 * )
 */
class CommercialOperationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        // Legacy or partial snapshots fall back to the current Product config.
        // Loading it here keeps that fallback free of per-line queries.
        $this->resource->loadMissing('items.product.stockMeasurementUnit');
        $paidAmount = $this->paid_amount;

        return [
            'id' => $this->id,
            'operation_number' => $this->operation_number,
            'type' => $this->type,
            'status' => $this->status,
            'requested_delivery_date' => $this->requested_delivery_date?->format('Y-m-d'),
            'delivery_time_from' => null,
            'delivery_time_to' => null,
            'subtotal' => (float) $this->subtotal,
            'tax' => (float) $this->tax,
            'discount' => (float) $this->discount,
            'total' => (float) $this->total,
            'paid_amount' => $paidAmount,
            'pending_amount' => max(0, (float) $this->total - $paidAmount),
            'completed_at' => $this->completed_at?->format('Y-m-d H:i:s'),
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'updated_at' => $this->updated_at?->format('Y-m-d H:i:s'),
            'branch_id' => $this->branch_id,
            'customer_display_name' => $this->customer_display_name,
            'created_by' => $this->whenLoaded('user', fn () => [
                'id' => $this->user_id,
                'name' => $this->user?->name,
            ]),
            'customer' => $this->whenLoaded('customer', fn () => [
                'id' => $this->customer->id,
                'name' => $this->customer->display_name,
                'phone' => null,
                'email' => null,
            ]),
            'delivery_address' => $this->getDeliveryAddress(),
            'items' => $this->whenLoaded('items', fn () => $this->currentCommercialItems()),
            'payments' => OperationPaymentResource::collection($this->whenLoaded('payments')),
            'events' => CommercialOperationEventResource::collection($this->whenLoaded('events')),
            'history' => $this->history ?? [],
            'route_ids' => $this->whenLoaded('routeStops', fn () => $this->routeStops
                ->where('status', '!=', 'cancelled')
                ->pluck('route_id')
                ->unique()
                ->values()
                ->toArray(), []),
            'has_pending_route_collection' => $this->hasPendingRouteCollection(),
            'delivery_summary' => $this->when(
                $this->type === 'order',
                fn () => app(\App\Services\DeliverySummaryService::class)->summarize($this->resource)
            ),
        ];
    }

    private function hasPendingRouteCollection(): bool
    {
        return (bool) ($this->resource->getAttribute('has_pending_route_collection') ?? false);
    }

    private function getDeliveryAddress(): ?array
    {
        $address = $this->delivery_address;

        if (! $address) {
            return null;
        }

        $street = $address->street ?? '';
        $number = $address->number ?? '';
        $fullAddress = trim($street.' '.$number);

        return [
            'id' => $address->id,
            'street' => $address->street,
            'number' => $address->number,
            'locality' => $address->locality?->name,
            'province' => $address->locality?->province?->name,
            'notes' => $address->observations,
            'full_address' => $fullAddress ?: null,
        ];
    }

    /**
     * OperationItem preserves commercial history, including lines reduced to
     * zero. The order response instead represents the products currently
     * owed: inactive lines are omitted and only economically equivalent lines
     * of the same product and commercial measurement configuration may be
     * combined for sales. Order lines retain one-to-one IDs because those IDs
     * are used by line-level quantity editing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function currentCommercialItems(): array
    {
        /** @var Collection<int, OperationItem> $items */
        $items = $this->items
            ->filter(fn (OperationItem $item): bool => QuantityMath::isPositive($item->quantity))
            ->sortBy([
                ['product_id', 'asc'],
                ['created_at', 'asc'],
                ['id', 'asc'],
            ]);

        return $items
            ->groupBy('product_id')
            ->flatMap(function (Collection $productItems): array {
                $groups = [];

                foreach ($productItems as $item) {
                    $configuration = OperationItemCommercialConfiguration::resolve($item);
                    $groupIndex = $this->type === 'order' ? false : collect($groups)->search(
                        fn (array $group): bool => $this->hasSameCommercialTerms(
                            $group['source'],
                            $item,
                            $group['configuration'],
                            $configuration
                        )
                    );

                    if ($groupIndex === false) {
                        $groups[] = [
                            'source' => $item,
                            'configuration' => $configuration,
                            'quantity' => QuantityMath::normalize($item->quantity),
                            'subtotal' => MoneyMath::normalize($item->subtotal),
                            'tax_amount' => MoneyMath::normalize($item->tax_amount),
                            'discount_amount' => MoneyMath::normalize($item->discount_amount),
                        ];

                        continue;
                    }

                    $groups[$groupIndex]['quantity'] = QuantityMath::add($groups[$groupIndex]['quantity'], $item->quantity);
                    $groups[$groupIndex]['subtotal'] = MoneyMath::add($groups[$groupIndex]['subtotal'], $item->subtotal);
                    $groups[$groupIndex]['tax_amount'] = MoneyMath::add($groups[$groupIndex]['tax_amount'], $item->tax_amount);
                    $groups[$groupIndex]['discount_amount'] = MoneyMath::add($groups[$groupIndex]['discount_amount'], $item->discount_amount);
                }

                return collect($groups)->map(function (array $group): array {
                    /** @var OperationItem $source */
                    $source = $group['source'];

                    return [
                        // Stable representative key for the display line. The
                        // underlying OperationItems remain untouched.
                        'id' => $source->id,
                        'product_id' => $source->product_id,
                        'product_name' => $source->product_name,
                        'quantity' => $group['quantity'],
                        'price' => (float) $source->price,
                        'subtotal' => (float) MoneyMath::normalize($group['subtotal']),
                        'price_list_id' => $source->price_list_id,
                        'price_list_name' => $source->price_list_name,
                        'discount_percentage' => (float) $source->discount_percentage,
                        'tax_amount' => (float) MoneyMath::normalize($group['tax_amount']),
                        'discount_amount' => (float) MoneyMath::normalize($group['discount_amount']),
                        'stock_measurement_unit' => $group['configuration']['stock_measurement_unit'],
                        'sale_quantity_step' => $group['configuration']['sale_quantity_step'],
                    ];
                })->all();
            })
            ->values()
            ->all();
    }

    /**
     * @param  array{stock_measurement_unit: array{code: string, symbol: string}|null, sale_quantity_step: string|null}  $firstConfiguration
     * @param  array{stock_measurement_unit: array{code: string, symbol: string}|null, sale_quantity_step: string|null}  $secondConfiguration
     */
    private function hasSameCommercialTerms(
        OperationItem $first,
        OperationItem $second,
        array $firstConfiguration,
        array $secondConfiguration
    ): bool {
        return $firstConfiguration === $secondConfiguration
            && $this->hasSamePhysicalSnapshot($first, $second)
            && $first->price_list_id === $second->price_list_id
            && $first->price_list_name === $second->price_list_name
            && MoneyMath::compare($first->discount_percentage, $second->discount_percentage) === 0
            && MoneyMath::compare($first->price, $second->price) === 0
            && $this->hasSameUnitCostSnapshot($first, $second)
            && bccomp(
                bcmul(MoneyMath::normalize($first->tax_amount), QuantityMath::normalize($second->quantity), 8),
                bcmul(MoneyMath::normalize($second->tax_amount), QuantityMath::normalize($first->quantity), 8),
                8
            ) === 0
            && bccomp(
                bcmul(MoneyMath::normalize($first->discount_amount), QuantityMath::normalize($second->quantity), 8),
                bcmul(MoneyMath::normalize($second->discount_amount), QuantityMath::normalize($first->quantity), 8),
                8
            ) === 0;
    }

    private function hasSamePhysicalSnapshot(OperationItem $first, OperationItem $second): bool
    {
        if ($first->stock_source_product_id !== $second->stock_source_product_id) {
            return false;
        }

        if ($first->stock_consumption_quantity === null || $second->stock_consumption_quantity === null) {
            return $first->stock_consumption_quantity === $second->stock_consumption_quantity;
        }

        return QuantityMath::compare($first->stock_consumption_quantity, $second->stock_consumption_quantity) === 0;
    }

    private function hasSameUnitCostSnapshot(OperationItem $first, OperationItem $second): bool
    {
        if ($first->unit_cost_snapshot === null || $second->unit_cost_snapshot === null) {
            return $first->unit_cost_snapshot === $second->unit_cost_snapshot;
        }

        return MoneyMath::compare($first->unit_cost_snapshot, $second->unit_cost_snapshot) === 0;
    }
}
