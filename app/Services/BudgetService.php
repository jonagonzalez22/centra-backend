<?php

namespace App\Services;

use App\Models\Budget;
use App\Models\BudgetEvent;
use App\Models\BudgetItem;
use App\Models\BudgetRevision;
use App\Models\Customer;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\User;
use App\Support\MoneyMath;
use App\Support\QuantityMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BudgetService
{
    /**
     * Calculates the exact draft values without creating a budget, revision, event,
     * inventory movement or any other commercial side effect.
     */
    public function preview(array $data, User $actor, ?Budget $budget = null): array
    {
        $existing = collect();
        if ($budget) {
            $draft = BudgetRevision::forStore($actor->store_id)
                ->where('budget_id', $budget->id)
                ->where('status', BudgetRevision::STATUS_DRAFT)
                ->first();
            if (! $draft) {
                throw ValidationException::withMessages(['revision' => ['No existe un borrador editable para este presupuesto.']]);
            }
            $existing = $draft->items()->get()->keyBy('id');
        }

        $items = collect($data['items'] ?? [])->map(function (array $line) use ($existing, $actor) {
            $historical = isset($line['id']) ? $existing->get($line['id']) : null;
            if (isset($line['id']) && ! $historical) {
                throw ValidationException::withMessages(['items' => ['El ítem no pertenece al borrador.']]);
            }
            $quantity = QuantityMath::normalize($line['quantity']);
            if ($historical && empty($line['price_list_changed'])) {
                if (MoneyMath::compare($historical->tax_amount, '0.00') !== 0 && QuantityMath::compare($quantity, $historical->quantity) !== 0) {
                    throw ValidationException::withMessages(['items' => ['No se puede cambiar la cantidad de una línea con impuesto histórico sin una regla tributaria para recalcularlo.']]);
                }
                $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $historical->unit_price);
                $discount = MoneyMath::percentage($subtotal, $historical->discount_percentage);

                return $this->previewItem($historical->id, $historical->product_id, $historical->product_name_snapshot, $historical->product_sku_snapshot, $historical->measurement_unit_code_snapshot, $historical->measurement_unit_symbol_snapshot, $historical->sale_quantity_step_snapshot, $quantity, $historical->unit_price, $historical->price_list_id, $historical->price_list_name_snapshot, $historical->discount_percentage, $subtotal, $discount, $historical->tax_amount);
            }
            $productId = $line['product_id'] ?? $historical?->product_id;
            $product = Product::forStore($actor->store_id)->where('is_active', true)->where('is_sellable', true)->with('stockMeasurementUnit')->find($productId);
            if (! $product) {
                throw ValidationException::withMessages(['items' => ['El producto no existe, no pertenece a la tienda o no está habilitado para venta.']]);
            }
            if ($error = $product->commercialQuantityError($quantity)) {
                throw ValidationException::withMessages(['quantity' => [$error]]);
            }
            if ($historical && MoneyMath::compare($historical->tax_amount, '0.00') !== 0) {
                throw ValidationException::withMessages(['items' => ['No se puede cambiar la lista de una línea con impuesto histórico sin una regla tributaria para recalcularlo.']]);
            }
            $list = $this->priceList($line['price_list_id'] ?? null, $actor->store_id);
            $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $product->price);
            $discount = MoneyMath::percentage($subtotal, $list?->discount_percentage ?? '0');

            return $this->previewItem($historical?->id, $product->id, $product->name, $product->sku, $product->stockMeasurementUnit->code, $product->stockMeasurementUnit->symbol, $product->sale_quantity_step, $quantity, $product->price, $list?->id, $list?->name, $list?->discount_percentage ?? '0', $subtotal, $discount, '0.00');
        });
        $sum = fn (string $field) => $items->reduce(fn (string $total, array $item) => MoneyMath::add($total, $item[$field]), '0.00');
        $subtotal = $sum('subtotal');
        $tax = $sum('tax_amount');
        $discount = $sum('discount_amount');

        return ['items' => $items->values()->all(), 'subtotal' => $subtotal, 'tax' => $tax, 'discount' => $discount, 'total' => MoneyMath::subtract(MoneyMath::add($subtotal, $tax), $discount)];
    }

    private function previewItem(?string $id, string $productId, string $name, ?string $sku, string $unitCode, string $unitSymbol, string $step, string $quantity, string $unitPrice, ?string $priceListId, ?string $priceListName, string $discountPercentage, string $subtotal, string $discount, string $tax): array
    {
        return ['id' => $id, 'product_id' => $productId, 'product_name' => $name, 'product_sku' => $sku ?? '', 'quantity' => $quantity, 'measurement_unit' => ['code' => $unitCode, 'symbol' => $unitSymbol], 'sale_quantity_step' => $step, 'unit_price' => MoneyMath::normalize($unitPrice), 'price_list_id' => $priceListId, 'price_list_name' => $priceListName, 'discount_percentage' => MoneyMath::normalize($discountPercentage), 'discount_amount' => $discount, 'subtotal' => $subtotal, 'tax_amount' => $tax, 'line_total' => MoneyMath::subtract(MoneyMath::add($subtotal, $tax), $discount)];
    }

    public function create(array $data, User $actor): Budget
    {
        return DB::transaction(function () use ($data, $actor) {
            $number = Budget::generateNumber($actor->store_id);
            $budget = Budget::create(['store_id' => $actor->store_id, 'budget_number' => $number, 'status' => Budget::STATUS_DRAFT]);
            $revision = $this->createRevision($budget, $data, $actor, 1, true);
            $this->event($budget, $revision, 'created', $actor);

            return $budget->fresh();
        });
    }

    public function updateDraft(Budget $budget, array $data, User $actor): Budget
    {
        return DB::transaction(function () use ($budget, $data, $actor) {
            $budget = Budget::forStore($actor->store_id)->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            if (in_array($budget->status, [Budget::STATUS_CANCELLED, Budget::STATUS_CONVERTED], true)) {
                throw ValidationException::withMessages(['budget' => ['El presupuesto no puede editarse en su estado actual.']]);
            }
            $revision = BudgetRevision::forStore($actor->store_id)->where('budget_id', $budget->id)->where('status', BudgetRevision::STATUS_DRAFT)->lockForUpdate()->first();
            if (! $revision) {
                throw ValidationException::withMessages(['revision' => ['No existe un borrador editable para este presupuesto.']]);
            }
            if ((int) $data['revision_lock_version'] !== $revision->lock_version) {
                throw ValidationException::withMessages(['revision_lock_version' => ['El borrador fue modificado por otro usuario. Recargá el presupuesto antes de guardar.']]);
            }
            $this->applyDraft($revision, $data, $actor);
            $this->event($budget, $revision, 'draft_updated', $actor);

            return $budget->fresh();
        });
    }

    public function issue(Budget $budget, User $actor): Budget
    {
        return DB::transaction(function () use ($budget, $actor) {
            $budget = Budget::forStore($actor->store_id)->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            if (in_array($budget->status, [Budget::STATUS_CANCELLED, Budget::STATUS_CONVERTED], true)) {
                throw ValidationException::withMessages(['budget' => ['El presupuesto no puede emitirse en su estado actual.']]);
            }
            $draft = BudgetRevision::forStore($actor->store_id)->where('budget_id', $budget->id)->where('status', BudgetRevision::STATUS_DRAFT)->lockForUpdate()->first();
            if (! $draft) {
                throw ValidationException::withMessages(['revision' => ['No existe una revisión en borrador para emitir.']]);
            }
            if (! $draft->items()->exists()) {
                throw ValidationException::withMessages(['items' => ['El presupuesto debe tener al menos un producto.']]);
            }
            $this->assertRecipient($draft);
            $this->assertValidUntil($draft, $actor);
            $this->assertTotals($draft);
            $current = BudgetRevision::where('budget_id', $budget->id)->where('is_current', true)->lockForUpdate()->first();
            if ($current && $current->id !== $draft->id) {
                $current->update(['is_current' => false, 'status' => BudgetRevision::STATUS_SUPERSEDED, 'updated_by' => $actor->id]);
            }
            $draft->update(['status' => BudgetRevision::STATUS_ISSUED, 'is_current' => true, 'issued_at' => now(), 'updated_by' => $actor->id]);
            $budget->update(['status' => Budget::STATUS_ISSUED]);
            $this->event($budget, $draft, 'issued', $actor);

            return $budget->fresh();
        });
    }

    public function revise(Budget $budget, User $actor): Budget
    {
        try {
            return DB::transaction(function () use ($budget, $actor) {
                // The budget row serializes all revision lifecycle changes for this budget.
                $budget = Budget::forStore($actor->store_id)->whereKey($budget->id)->lockForUpdate()->firstOrFail();
                if ($budget->status !== Budget::STATUS_ISSUED) {
                    throw ValidationException::withMessages(['budget' => ['Sólo un presupuesto emitido puede revisarse.']]);
                }
                if (BudgetRevision::where('budget_id', $budget->id)->where('status', BudgetRevision::STATUS_DRAFT)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages(['revision' => ['Ya existe un borrador de revisión para este presupuesto.']]);
                }
                $source = BudgetRevision::where('budget_id', $budget->id)->where('is_current', true)->where('status', BudgetRevision::STATUS_ISSUED)->lockForUpdate()->firstOrFail();
                $nextRevisionNumber = ((int) BudgetRevision::where('budget_id', $budget->id)->max('revision_number')) + 1;
                $revision = $this->createRevision($budget, $this->revisionPayload($source), $actor, $nextRevisionNumber, false);
                foreach ($source->items()->orderBy('id')->get() as $item) {
                    BudgetItem::create(collect($item->getAttributes())->only((new BudgetItem)->getFillable())->except(['budget_revision_id'])->merge(['store_id' => $budget->store_id, 'budget_revision_id' => $revision->id])->all());
                }
                $this->recalculate($revision);
                $revision->save();
                $this->event($budget, $revision, 'revision_created', $actor, ['source_revision_id' => $source->id]);

                return $budget->fresh();
            });
        } catch (QueryException $exception) {
            if (! $this->isRevisionNumberConflict($exception)) {
                throw $exception;
            }

            report($exception);

            throw ValidationException::withMessages([
                'revision' => ['No se pudo crear la nueva versión porque el presupuesto fue actualizado por otro usuario. Recargá e intentá nuevamente.'],
            ]);
        }
    }

    public function abandon(Budget $budget, User $actor): Budget
    {
        return DB::transaction(function () use ($budget, $actor) {
            $budget = Budget::forStore($actor->store_id)->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $draft = BudgetRevision::where('budget_id', $budget->id)->where('status', BudgetRevision::STATUS_DRAFT)->lockForUpdate()->firstOrFail();
            $draft->update(['status' => BudgetRevision::STATUS_ABANDONED, 'updated_by' => $actor->id]);
            $this->event($budget, $draft, 'revision_abandoned', $actor);

            return $budget->fresh();
        });
    }

    public function cancel(Budget $budget, User $actor): Budget
    {
        return DB::transaction(function () use ($budget, $actor) {
            $budget = Budget::forStore($actor->store_id)->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            if ($budget->status === Budget::STATUS_CONVERTED) {
                throw ValidationException::withMessages(['budget' => ['No se puede cancelar un presupuesto convertido.']]);
            }
            if ($budget->status === Budget::STATUS_CANCELLED) {
                throw ValidationException::withMessages(['budget' => ['El presupuesto ya está cancelado.']]);
            }
            $budget->update(['status' => Budget::STATUS_CANCELLED]);
            $this->event($budget, null, 'cancelled', $actor);

            return $budget->fresh();
        });
    }

    public function associateCustomer(Budget $budget, string $customerId, User $actor): Budget
    {
        return DB::transaction(function () use ($budget, $customerId, $actor) {
            $budget = Budget::forStore($actor->store_id)->whereKey($budget->id)->lockForUpdate()->firstOrFail();
            $revision = BudgetRevision::where('budget_id', $budget->id)->where('is_current', true)->lockForUpdate()->firstOrFail();
            $customer = Customer::forStore($actor->store_id)->find($customerId);
            if (! $customer) {
                throw ValidationException::withMessages(['customer_id' => ['El cliente no pertenece a la tienda.']]);
            }
            $revision->update(['customer_id' => $customer->id, 'updated_by' => $actor->id]);
            $this->event($budget, $revision, 'customer_associated', $actor, ['customer_id' => $customer->id]);

            return $budget->fresh();
        });
    }

    private function createRevision(Budget $budget, array $data, User $actor, int $number, bool $current): BudgetRevision
    {
        $revision = BudgetRevision::create(['store_id' => $budget->store_id, 'budget_id' => $budget->id, 'revision_number' => $number, 'status' => BudgetRevision::STATUS_DRAFT, 'is_current' => $current, 'created_by' => $actor->id, 'updated_by' => $actor->id]);
        $this->applyDraft($revision, $data, $actor);

        return $revision;
    }

    private function applyDraft(BudgetRevision $revision, array $data, User $actor): void
    {
        $this->applyRecipient($revision, $data, $actor->store_id);
        $revision->fill(['notes' => $data['notes'] ?? null, 'terms_snapshot' => $data['terms'] ?? null, 'valid_until' => $data['valid_until'] ?? null, 'updated_by' => $actor->id]);
        if (array_key_exists('items', $data)) {
            $existing = $revision->items()->lockForUpdate()->get()->keyBy('id');
            $seen = [];
            $identities = [];
            foreach ($data['items'] as $line) {
                $item = isset($line['id']) ? $existing->get($line['id']) : null;
                if (isset($line['id']) && ! $item) {
                    throw ValidationException::withMessages(['items' => ['El ítem no pertenece al borrador.']]);
                }
                if ($item && in_array($item->id, $seen, true)) {
                    throw ValidationException::withMessages(['items' => ['Un ítem no puede incluirse más de una vez.']]);
                }
                if ($item && isset($line['product_id']) && $line['product_id'] !== $item->product_id) {
                    throw ValidationException::withMessages(['items' => ['No se puede cambiar el producto de una línea histórica. Eliminála y agregá una nueva línea.']]);
                }
                if ($item && empty($line['price_list_changed']) && array_key_exists('price_list_id', $line) && $line['price_list_id'] !== $item->price_list_id) {
                    throw ValidationException::withMessages(['items' => ['Indicá explícitamente el cambio de lista de precios para recalcular una línea existente.']]);
                }
                if (! $item && empty($line['product_id'])) {
                    throw ValidationException::withMessages(['items' => ['Cada ítem nuevo debe indicar un producto.']]);
                }
                $seen[] = $item?->id;
                $saved = $this->upsertItem($revision, $item, $line, $actor->store_id);
                $identity = $saved->product_id.'|'.($saved->price_list_id ?? 'common');
                if (isset($identities[$identity])) {
                    throw ValidationException::withMessages(['items' => ['No se permiten líneas duplicadas para el mismo producto y lista de precios.']]);
                }
                $identities[$identity] = true;
            }
            $removedIds = $existing->keys()->diff(array_filter($seen))->all();
            if ($removedIds !== []) {
                $revision->items()->whereIn('id', $removedIds)->delete();
            }
        }
        $this->recalculate($revision);
        $revision->lock_version++;
        $revision->save();
    }

    private function upsertItem(BudgetRevision $revision, ?BudgetItem $item, array $line, string $storeId): BudgetItem
    {
        $quantity = QuantityMath::normalize($line['quantity']);
        if ($item && empty($line['price_list_changed'])) {
            if (MoneyMath::compare($item->tax_amount, '0.00') !== 0 && QuantityMath::compare($quantity, $item->quantity) !== 0) {
                throw ValidationException::withMessages(['items' => ['No se puede cambiar la cantidad de una línea con impuesto histórico sin una regla tributaria para recalcularlo.']]);
            }
            $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $item->unit_price);
            $discount = MoneyMath::percentage($subtotal, $item->discount_percentage);
            $item->update(['quantity' => $quantity, 'subtotal' => $subtotal, 'discount_amount' => $discount, 'line_total' => MoneyMath::subtract(MoneyMath::add($subtotal, $item->tax_amount), $discount)]);

            return $item->fresh();
        }
        $productId = $line['product_id'] ?? $item?->product_id;
        $product = Product::forStore($storeId)->where('is_active', true)->where('is_sellable', true)->with('stockMeasurementUnit')->find($productId);
        if (! $product) {
            throw ValidationException::withMessages(['items' => ['El producto no existe, no pertenece a la tienda o no está habilitado para venta.']]);
        }
        if ($error = $product->commercialQuantityError($quantity)) {
            throw ValidationException::withMessages(['quantity' => [$error]]);
        }
        $list = $this->priceList($line['price_list_id'] ?? null, $storeId);
        $subtotal = MoneyMath::multiplyQuantityByPrice($quantity, $product->price);
        $discount = MoneyMath::percentage($subtotal, $list?->discount_percentage ?? '0');
        if ($item && MoneyMath::compare($item->tax_amount, '0.00') !== 0) {
            throw ValidationException::withMessages(['items' => ['No se puede cambiar la lista de una línea con impuesto histórico sin una regla tributaria para recalcularlo.']]);
        }
        $attributes = ['store_id' => $storeId, 'budget_revision_id' => $revision->id, 'product_id' => $product->id, 'price_list_id' => $list?->id, 'product_name_snapshot' => $product->name, 'product_sku_snapshot' => $product->sku, 'measurement_unit_code_snapshot' => $product->stockMeasurementUnit->code, 'measurement_unit_symbol_snapshot' => $product->stockMeasurementUnit->symbol, 'sale_quantity_step_snapshot' => $product->sale_quantity_step, 'quantity' => $quantity, 'unit_price' => $product->price, 'price_list_name_snapshot' => $list?->name, 'discount_percentage' => $list?->discount_percentage ?? '0', 'subtotal' => $subtotal, 'discount_amount' => $discount, 'tax_amount' => '0.00', 'line_total' => MoneyMath::subtract($subtotal, $discount)];
        if ($item) {
            $item->update($attributes);

            return $item->fresh();
        }

        return BudgetItem::create($attributes);
    }

    private function priceList(?string $id, string $storeId): ?PriceList
    {
        if (! $id) {
            return null;
        } $list = PriceList::forStore($storeId)->where('is_active', true)->find($id);
        if (! $list) {
            throw ValidationException::withMessages(['price_list_id' => ['La lista de precios no existe, no pertenece a la tienda o está inactiva.']]);
        }

        return $list;
    }

    private function recalculate(BudgetRevision $revision): void
    {
        $items = $revision->items()->get();
        $sum = fn (string $field) => $items->reduce(fn (string $total, BudgetItem $item) => MoneyMath::add($total, $item->{$field}), '0.00');
        $subtotal = $sum('subtotal');
        $tax = $sum('tax_amount');
        $discount = $sum('discount_amount');
        $revision->fill(['subtotal' => $subtotal, 'tax' => $tax, 'discount' => $discount, 'total' => MoneyMath::subtract(MoneyMath::add($subtotal, $tax), $discount)]);
    }

    private function applyRecipient(BudgetRevision $revision, array $data, string $storeId): void
    {
        $customerId = $data['customer_id'] ?? null;
        $name = trim((string) ($data['occasional_customer_name'] ?? ''));
        if ($customerId) {
            $customer = Customer::forStore($storeId)->find($customerId);
            if (! $customer) {
                throw ValidationException::withMessages(['customer_id' => ['El cliente no pertenece a la tienda.']]);
            } $revision->fill(['customer_id' => $customer->id, 'customer_display_name_snapshot' => $customer->display_name, 'occasional_customer_name' => null, 'occasional_customer_phone' => null]);
        } elseif ($name !== '') {
            $revision->fill(['customer_id' => null, 'customer_display_name_snapshot' => null, 'occasional_customer_name' => $name, 'occasional_customer_phone' => $data['occasional_customer_phone'] ?? null]);
        } elseif (array_key_exists('customer_id', $data) || array_key_exists('occasional_customer_name', $data)) {
            $revision->fill(['customer_id' => null, 'customer_display_name_snapshot' => null, 'occasional_customer_name' => null, 'occasional_customer_phone' => null]);
        }
    }

    private function assertRecipient(BudgetRevision $r): void
    {
        if (! $r->customer_id && blank($r->occasional_customer_name)) {
            throw ValidationException::withMessages(['recipient' => ['Indicá un cliente registrado o un destinatario ocasional.']]);
        }
    }

    private function assertValidUntil(BudgetRevision $r, User $actor): void
    {
        if (! $r->valid_until) {
            throw ValidationException::withMessages(['valid_until' => ['No podés emitir este presupuesto porque no tiene una fecha de validez. Completá la fecha para continuar.']]);
        }

        $timezone = $actor->store->timezone ?: config('app.timezone');
        $validUntil = CarbonImmutable::parse($r->valid_until->format('Y-m-d'), $timezone);

        if ($validUntil->lt(CarbonImmutable::now($timezone)->startOfDay())) {
            throw ValidationException::withMessages(['valid_until' => ['No podés emitir este presupuesto porque su fecha de validez venció. Modificá la fecha para continuar.']]);
        }
    }

    private function assertTotals(BudgetRevision $r): void
    {
        $before = $r->getOriginal('total');
        $this->recalculate($r);
        if ($before !== null && MoneyMath::compare($r->total, $before) !== 0) {
            throw ValidationException::withMessages(['total' => ['Los totales persistidos son inconsistentes.']]);
        }
    }

    private function event(Budget $b, ?BudgetRevision $r, string $type, User $u, array $metadata = []): void
    {
        BudgetEvent::create(['store_id' => $b->store_id, 'budget_id' => $b->id, 'budget_revision_id' => $r?->id, 'event_type' => $type, 'metadata' => $metadata ?: null, 'user_id' => $u->id]);
    }

    private function revisionPayload(BudgetRevision $r): array
    {
        return ['customer_id' => $r->customer_id, 'occasional_customer_name' => $r->occasional_customer_name, 'occasional_customer_phone' => $r->occasional_customer_phone, 'notes' => $r->notes, 'terms' => $r->terms_snapshot, 'valid_until' => $r->valid_until?->format('Y-m-d')];
    }

    private function isRevisionNumberConflict(QueryException $exception): bool
    {
        return ($exception->errorInfo[1] ?? null) === 1062
            && str_contains($exception->getMessage(), 'budget_revisions_budget_id_revision_number_unique');
    }
}
