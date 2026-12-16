<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetEvent;
use App\Models\BudgetItem;
use App\Models\BudgetRevision;
use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\User;
use App\Support\MoneyMath;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetConversionService
{
    public function __construct(private readonly CommercialOperationService $operations) {}

    /** @return array{budget: Budget, operation: CommercialOperation, already_converted: bool} */
    public function convert(string $budgetId, string $requestedDeliveryDate, User $actor): array
    {
        return DB::transaction(function () use ($budgetId, $requestedDeliveryDate, $actor): array {
            $budget = Budget::forStore($actor->store_id)->whereKey($budgetId)->lockForUpdate()->firstOrFail();

            if ($budget->status === Budget::STATUS_CONVERTED) {
                $operation = CommercialOperation::forStore($actor->store_id)
                    ->whereKey($budget->converted_operation_id)
                    ->where('type', 'order')
                    ->first();
                if (! $operation || $budget->conversion_type !== 'order' || ! $budget->converted_revision_id) {
                    throw ValidationException::withMessages(['budget' => ['El presupuesto convertido tiene una trazabilidad inconsistente.']]);
                }

                return compact('budget', 'operation') + ['already_converted' => true];
            }

            if ($budget->status !== Budget::STATUS_ISSUED) {
                throw ValidationException::withMessages(['budget' => ['Sólo un presupuesto emitido puede convertirse en pedido.']]);
            }
            if (BudgetRevision::forStore($actor->store_id)->where('budget_id', $budget->id)->where('status', BudgetRevision::STATUS_DRAFT)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['revision' => ['No se puede convertir mientras existe una versión en borrador. Emitila o descartala primero.']]);
            }

            $revision = BudgetRevision::forStore($actor->store_id)
                ->where('budget_id', $budget->id)->where('is_current', true)
                ->where('status', BudgetRevision::STATUS_ISSUED)->lockForUpdate()->first();
            if (! $revision || ! $revision->issued_at || $revision->isExpired($actor->store->timezone)) {
                throw ValidationException::withMessages(['budget' => ['El presupuesto no está vigente para convertirse en pedido.']]);
            }
            if (! $revision->customer_id || ! Customer::forStore($actor->store_id)->whereKey($revision->customer_id)->exists()) {
                throw ValidationException::withMessages(['customer_id' => ['El presupuesto debe estar asociado a un cliente registrado de la tienda.']]);
            }

            $items = BudgetItem::forStore($actor->store_id)->where('budget_revision_id', $revision->id)->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => ['El presupuesto emitido no tiene productos.']]);
            }
            $snapshot = $this->snapshot($revision, $items);
            $operation = $this->operations->createFromTrustedSnapshot([
                'type' => 'order', 'customer_id' => $revision->customer_id,
                'requested_delivery_date' => $requestedDeliveryDate,
            ], $actor->store_id, $actor->id, $snapshot);

            $budget->update([
                'status' => Budget::STATUS_CONVERTED, 'converted_operation_id' => $operation->id,
                'converted_revision_id' => $revision->id, 'conversion_type' => 'order',
                'converted_at' => now(), 'converted_by' => $actor->id,
            ]);
            BudgetEvent::create([
                'store_id' => $budget->store_id, 'budget_id' => $budget->id,
                'budget_revision_id' => $revision->id, 'event_type' => 'converted',
                'metadata' => ['operation_id' => $operation->id, 'conversion_type' => 'order'], 'user_id' => $actor->id,
            ]);

            return ['budget' => $budget->fresh(), 'operation' => $operation, 'already_converted' => false];
        });
    }

    /** @return array{budget: Budget, operation: CommercialOperation, already_converted: bool} */
    public function convertToSale(string $budgetId, array $payments, User $actor): array
    {
        return DB::transaction(function () use ($budgetId, $payments, $actor): array {
            $budget = Budget::forStore($actor->store_id)->whereKey($budgetId)->lockForUpdate()->firstOrFail();

            if ($budget->status === Budget::STATUS_CONVERTED) {
                if ($budget->conversion_type === 'order') {
                    throw ValidationException::withMessages([
                        'budget' => ['El presupuesto ya fue convertido en un pedido y no puede convertirse en venta.'],
                    ]);
                }

                $operation = CommercialOperation::forStore($actor->store_id)
                    ->whereKey($budget->converted_operation_id)
                    ->where('type', 'sale')
                    ->first();
                if (! $operation || $budget->conversion_type !== 'sale' || ! $budget->converted_revision_id) {
                    throw ValidationException::withMessages(['budget' => ['El presupuesto convertido tiene una trazabilidad inconsistente.']]);
                }

                return compact('budget', 'operation') + ['already_converted' => true];
            }

            if ($budget->status !== Budget::STATUS_ISSUED) {
                throw ValidationException::withMessages(['budget' => ['Sólo un presupuesto emitido puede convertirse en venta.']]);
            }
            if (BudgetRevision::forStore($actor->store_id)->where('budget_id', $budget->id)->where('status', BudgetRevision::STATUS_DRAFT)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages(['revision' => ['No se puede convertir mientras existe una versión en borrador. Emitila o descartala primero.']]);
            }

            $revision = BudgetRevision::forStore($actor->store_id)
                ->where('budget_id', $budget->id)->where('is_current', true)
                ->where('status', BudgetRevision::STATUS_ISSUED)->lockForUpdate()->first();
            if (! $revision || ! $revision->issued_at || $revision->isExpired($actor->store->timezone)) {
                throw ValidationException::withMessages(['budget' => ['El presupuesto no está vigente para convertirse en venta.']]);
            }
            if ($revision->customer_id && ! Customer::forStore($actor->store_id)->whereKey($revision->customer_id)->exists()) {
                throw ValidationException::withMessages(['customer_id' => ['El cliente asociado al presupuesto no existe o no pertenece a tu tienda.']]);
            }

            $items = BudgetItem::forStore($actor->store_id)->where('budget_revision_id', $revision->id)->orderBy('id')->lockForUpdate()->get();
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => ['El presupuesto emitido no tiene productos.']]);
            }

            $snapshot = $this->snapshot($revision, $items);
            $this->assertPaymentsMatchTotal($payments, $snapshot->total);

            $operation = $this->operations->createFromTrustedSnapshot([
                'type' => 'sale',
                'customer_id' => $revision->customer_id,
                'customer_display_name' => $revision->customer_id ? null : $revision->occasional_customer_name,
                'payments' => $payments,
            ], $actor->store_id, $actor->id, $snapshot);

            $budget->update([
                'status' => Budget::STATUS_CONVERTED, 'converted_operation_id' => $operation->id,
                'converted_revision_id' => $revision->id, 'conversion_type' => 'sale',
                'converted_at' => now(), 'converted_by' => $actor->id,
            ]);
            BudgetEvent::create([
                'store_id' => $budget->store_id, 'budget_id' => $budget->id,
                'budget_revision_id' => $revision->id, 'event_type' => 'converted',
                'metadata' => ['operation_id' => $operation->id, 'conversion_type' => 'sale'], 'user_id' => $actor->id,
            ]);

            return ['budget' => $budget->fresh(), 'operation' => $operation, 'already_converted' => false];
        });
    }

    private function assertPaymentsMatchTotal(array $payments, string $total): void
    {
        $paid = '0.00';
        foreach ($payments as $payment) {
            $paid = MoneyMath::add($paid, $payment['amount']);
        }

        $comparison = MoneyMath::compare($paid, $total);
        if ($comparison !== 0) {
            throw ValidationException::withMessages([
                'payments' => [$comparison < 0
                    ? 'El total de pagos debe cubrir exactamente el total del presupuesto.'
                    : 'El total de pagos no puede superar el total del presupuesto.'],
            ]);
        }
    }

    private function snapshot(BudgetRevision $revision, $items): TrustedCommercialSnapshot
    {
        $totals = ['subtotal' => '0.00', 'tax' => '0.00', 'discount' => '0.00', 'total' => '0.00'];
        $lines = [];
        foreach ($items as $item) {
            $expectedSubtotal = MoneyMath::multiplyQuantityByPrice($item->quantity, $item->unit_price);
            $expectedDiscount = MoneyMath::percentage($item->subtotal, $item->discount_percentage);
            $expectedTotal = MoneyMath::subtract(MoneyMath::add($item->subtotal, $item->tax_amount), $item->discount_amount);
            if (MoneyMath::compare($item->subtotal, $expectedSubtotal) !== 0
                || MoneyMath::compare($item->discount_amount, $expectedDiscount) !== 0
                || MoneyMath::compare($item->line_total, $expectedTotal) !== 0) {
                throw ValidationException::withMessages(['total' => ['Los importes históricos del presupuesto son inconsistentes y no pueden convertirse.']]);
            }
            $totals['subtotal'] = MoneyMath::add($totals['subtotal'], $item->subtotal);
            $totals['tax'] = MoneyMath::add($totals['tax'], $item->tax_amount);
            $totals['discount'] = MoneyMath::add($totals['discount'], $item->discount_amount);
            $totals['total'] = MoneyMath::add($totals['total'], $item->line_total);
            $lines[] = [
                'product_id' => $item->product_id, 'price_list_id' => $item->price_list_id,
                'product_name' => $item->product_name_snapshot, 'price_list_name' => $item->price_list_name_snapshot,
                'measurement_unit_code' => $item->measurement_unit_code_snapshot,
                'measurement_unit_symbol' => $item->measurement_unit_symbol_snapshot,
                'sale_quantity_step' => $item->sale_quantity_step_snapshot, 'quantity' => $item->quantity,
                'price' => $item->unit_price, 'discount_percentage' => $item->discount_percentage,
                'subtotal' => $item->subtotal, 'tax_amount' => $item->tax_amount,
                'discount_amount' => $item->discount_amount, 'line_total' => $item->line_total,
            ];
        }
        foreach ($totals as $field => $value) {
            if (MoneyMath::compare($revision->{$field}, $value) !== 0) {
                throw ValidationException::withMessages(['total' => ['Los totales históricos del presupuesto son inconsistentes y no pueden convertirse.']]);
            }
        }

        return new TrustedCommercialSnapshot($lines, $totals['subtotal'], $totals['tax'], $totals['discount'], $totals['total']);
    }
}
