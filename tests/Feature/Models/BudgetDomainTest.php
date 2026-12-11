<?php

use App\Models\Budget;
use App\Models\BudgetEvent;
use App\Models\BudgetItem;
use App\Models\BudgetRevision;
use App\Models\Category;
use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function budgetDomainContext(): array
{
    $store = Store::factory()->create(['timezone' => 'America/Argentina/Mendoza']);
    $user = User::factory()->create(['store_id' => $store->id]);
    $budget = Budget::factory()->forStore($store)->create(['budget_number' => Budget::generateNumber($store->id)]);

    return compact('store', 'user', 'budget');
}

function draftRevision(Budget $budget, User $user, array $attributes = []): BudgetRevision
{
    return BudgetRevision::factory()->forBudget($budget, $user)->create($attributes);
}

describe('budget identity and revisions', function () {
    it('generates stable store-scoped commercial numbers from an independent counter', function () {
        $firstStore = Store::factory()->create();
        $secondStore = Store::factory()->create();

        expect(Budget::generateNumber($firstStore->id))->toBe('PRES-000001')
            ->and(Budget::generateNumber($firstStore->id))->toBe('PRES-000002')
            ->and(Budget::generateNumber($secondStore->id))->toBe('PRES-000001');
    });

    it('keeps historical items, events and the current revision under one budget identity', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $revision = draftRevision($budget, $user);
        $event = BudgetEvent::factory()->forBudget($budget, $revision, $user)->create();

        expect($budget->fresh()->currentRevision->id)->toBe($revision->id)
            ->and($revision->fresh()->events->sole()->id)->toBe($event->id)
            ->and($budget->fresh()->events->sole()->id)->toBe($event->id);
    });

    it('allows multiple historical revisions but exactly one current revision per budget', function () {
        ['user' => $user, 'budget' => $budget] = budgetDomainContext();
        $first = draftRevision($budget, $user);
        $second = draftRevision($budget, $user, ['revision_number' => 2, 'is_current' => false]);
        $third = draftRevision($budget, $user, ['revision_number' => 3, 'is_current' => false]);

        expect(fn () => draftRevision($budget, $user, ['revision_number' => 4, 'is_current' => true]))
            ->toThrow(QueryException::class);

        $first->update(['is_current' => false, 'status' => BudgetRevision::STATUS_SUPERSEDED]);
        $fourth = draftRevision($budget, $user, ['revision_number' => 4, 'is_current' => true]);

        expect($budget->fresh()->currentRevision->id)->toBe($fourth->id)
            ->and($budget->revisions()->count())->toBe(4)
            ->and($second->fresh()->is_current)->toBeFalse()
            ->and($third->fresh()->is_current)->toBeFalse();

        expect(fn () => draftRevision($budget, $user, ['revision_number' => 3, 'is_current' => false]))
            ->toThrow(QueryException::class);
    });

    it('keeps the issued revision current while a replacement draft is prepared or abandoned', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $issued = draftRevision($budget, $user, [
            'status' => BudgetRevision::STATUS_ISSUED,
            'issued_at' => now(),
            'valid_until' => now($store->timezone)->addWeek()->toDateString(),
            'total' => '100.00',
        ]);
        $draft = draftRevision($budget, $user, [
            'revision_number' => 2,
            'is_current' => false,
            'total' => '125.00',
        ]);

        expect($budget->fresh()->currentIssuedRevision->id)->toBe($issued->id)
            ->and($issued->fresh()->isConvertible())->toBeTrue()
            ->and($draft->fresh()->isConvertible())->toBeFalse();

        $draft->update(['status' => BudgetRevision::STATUS_ABANDONED]);

        expect($budget->fresh()->currentIssuedRevision->id)->toBe($issued->id)
            ->and($issued->fresh()->total)->toBe('100.00');
    });

    it('can represent a newly issued revision only after the former issued revision is historical', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $first = draftRevision($budget, $user, [
            'status' => BudgetRevision::STATUS_ISSUED,
            'issued_at' => now(),
            'valid_until' => now($store->timezone)->addWeek()->toDateString(),
        ]);
        $second = draftRevision($budget, $user, ['revision_number' => 2, 'is_current' => false]);

        $first->update(['is_current' => false, 'status' => BudgetRevision::STATUS_SUPERSEDED]);
        $second->update([
            'is_current' => true,
            'status' => BudgetRevision::STATUS_ISSUED,
            'issued_at' => now(),
            'valid_until' => now($store->timezone)->addWeek()->toDateString(),
        ]);

        expect($budget->fresh()->currentIssuedRevision->id)->toBe($second->id)
            ->and($first->fresh()->isConvertible())->toBeFalse()
            ->and($second->fresh()->isConvertible())->toBeTrue();
    });

    it('rejects unsupported budget and revision states', function () {
        ['user' => $user, 'budget' => $budget] = budgetDomainContext();

        $invalidRevision = new BudgetRevision([
            'store_id' => $budget->store_id,
            'budget_id' => $budget->id,
            'revision_number' => 1,
            'status' => 'expired',
            'created_by' => $user->id,
        ]);

        expect(fn () => $budget->update(['status' => 'expired']))->toThrow(\InvalidArgumentException::class)
            ->and(fn () => $invalidRevision->save())->toThrow(\InvalidArgumentException::class);
    });
});

describe('budget snapshots and revision rules', function () {
    it('stores exact commercial snapshots without relying on live product or price-list values', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $category = Category::factory()->belongsToStore($store)->create();
        $product = Product::factory()->forStore($store)->create([
            'category_id' => $category->id,
            'name' => 'Cloro 1 L',
            'sku' => 'CLORO-1L',
            'stock' => '10.0000',
        ]);
        $list = PriceList::factory()->create(['store_id' => $store->id, 'name' => 'Mayorista']);
        $revision = draftRevision($budget, $user);
        $item = BudgetItem::factory()->forRevision($revision, $product)->create([
            'price_list_id' => $list->id,
            'price_list_name_snapshot' => 'Mayorista',
            'quantity' => '1.2500',
            'unit_price' => '1000.00',
            'subtotal' => '1250.00',
            'discount_percentage' => '10.00',
            'discount_amount' => '125.00',
            'tax_amount' => '0.00',
            'line_total' => '1125.00',
        ]);

        $product->update(['name' => 'Cloro actualizado', 'sku' => 'NUEVO-CODIGO', 'price' => '1500.00']);
        $list->update(['name' => 'Nueva lista', 'discount_percentage' => '20.00']);

        expect($item->fresh()->product_name_snapshot)->toBe('Cloro 1 L')
            ->and($item->fresh()->product_sku_snapshot)->toBe('CLORO-1L')
            ->and($item->fresh()->quantity)->toBe('1.2500')
            ->and($item->fresh()->unit_price)->toBe('1000.00')
            ->and($item->fresh()->line_total)->toBe('1125.00')
            ->and($item->fresh()->price_list_name_snapshot)->toBe('Mayorista');

        expect(CommercialOperation::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0)
            ->and($product->fresh()->stock)->toBe('10.0000')
            ->and($product->fresh()->stock_reserved)->toBe('0.0000');
    });

    it('allows an occasional customer and later links a registered customer without changing economics', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $revision = draftRevision($budget, $user, [
            'status' => BudgetRevision::STATUS_ISSUED,
            'issued_at' => now(),
            'occasional_customer_name' => 'María Gómez',
            'occasional_customer_phone' => '2615550101',
            'total' => '2345.67',
        ]);
        $customer = Customer::factory()->forStore($store)->create();

        $revision->update(['customer_id' => $customer->id, 'updated_by' => $user->id]);

        expect($revision->fresh()->customer_id)->toBe($customer->id)
            ->and($revision->fresh()->occasional_customer_name)->toBe('María Gómez')
            ->and($revision->fresh()->total)->toBe('2345.67');
    });

    it('does not permit changing economic fields or items of an issued revision', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $category = Category::factory()->belongsToStore($store)->create();
        $product = Product::factory()->forStore($store)->create(['category_id' => $category->id]);
        $revision = draftRevision($budget, $user);
        $item = BudgetItem::factory()->forRevision($revision, $product)->create();
        $revision->update(['status' => BudgetRevision::STATUS_ISSUED, 'issued_at' => now()]);

        $revision->total = '999.99';
        expect(fn () => $revision->save())->toThrow(LogicException::class);

        $item->quantity = '2.0000';
        expect(fn () => $item->save())->toThrow(LogicException::class);

        expect(fn () => BudgetItem::factory()->forRevision($revision, $product)->create())
            ->toThrow(LogicException::class)
            ->and(fn () => $item->delete())->toThrow(LogicException::class);

        expect(fn () => $revision->update(['status' => BudgetRevision::STATUS_DRAFT]))
            ->toThrow(LogicException::class);

        $revision->refresh();
        $revision->update(['status' => BudgetRevision::STATUS_SUPERSEDED, 'is_current' => false]);
        $item->quantity = '2.0000';

        expect(fn () => $item->save())->toThrow(LogicException::class);
    });

    it('makes abandoned revisions and their items permanently immutable', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $category = Category::factory()->belongsToStore($store)->create();
        $product = Product::factory()->forStore($store)->create(['category_id' => $category->id]);
        $revision = draftRevision($budget, $user, ['is_current' => false]);
        $item = BudgetItem::factory()->forRevision($revision, $product)->create();

        $revision->update(['status' => BudgetRevision::STATUS_ABANDONED, 'updated_by' => $user->id]);

        expect(fn () => $revision->update(['status' => BudgetRevision::STATUS_DRAFT]))->toThrow(LogicException::class)
            ->and(fn () => $revision->update(['total' => '999.99']))->toThrow(LogicException::class)
            ->and(fn () => $revision->update(['customer_display_name_snapshot' => 'Alterado']))->toThrow(LogicException::class);

        $item->quantity = '2.0000';
        expect(fn () => $item->save())->toThrow(LogicException::class)
            ->and(fn () => $item->delete())->toThrow(LogicException::class)
            ->and(fn () => BudgetItem::factory()->forRevision($revision, $product)->create())
            ->toThrow(LogicException::class);
    });

    it('derives expiry in the store timezone without persisting an expired state', function () {
        ['store' => $store, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-27 00:30:00', 'America/Argentina/Mendoza'));

        try {
            $expired = draftRevision($budget, $user, ['valid_until' => '2026-11-26']);
            $current = draftRevision(
                Budget::factory()->forStore($store)->create(['budget_number' => Budget::generateNumber($store->id)]),
                $user,
                ['valid_until' => '2026-11-27']
            );

            expect($expired->isExpired())->toBeTrue()
                ->and($current->isExpired())->toBeFalse()
                ->and($expired->status)->toBe(BudgetRevision::STATUS_DRAFT);
        } finally {
            CarbonImmutable::setTestNow();
        }
    });
});

describe('budget tenant and conversion foundations', function () {
    it('rejects cross-store customer, product and conversion references at the database boundary', function () {
        ['store' => $firstStore, 'user' => $user, 'budget' => $budget] = budgetDomainContext();
        $secondStore = Store::factory()->create();
        $secondUser = User::factory()->create(['store_id' => $secondStore->id]);
        $customer = Customer::factory()->forStore($secondStore)->create();

        expect(fn () => draftRevision($budget, $user, ['customer_id' => $customer->id]))
            ->toThrow(QueryException::class);

        $validRevision = draftRevision($budget, $user);
        $category = Category::factory()->belongsToStore($secondStore)->create();
        $product = Product::factory()->forStore($secondStore)->create(['category_id' => $category->id]);

        expect(fn () => BudgetItem::factory()->forRevision($validRevision, $product)->create())
            ->toThrow(QueryException::class);

        expect($budget->converted_operation_id)->toBeNull()
            ->and($budget->converted_revision_id)->toBeNull()
            ->and($budget->conversion_type)->toBeNull()
            ->and($budget->converted_by)->toBeNull();

        $otherBudget = Budget::factory()->forStore($firstStore)->create([
            'budget_number' => Budget::generateNumber($firstStore->id),
        ]);
        $otherRevision = draftRevision($otherBudget, $user);

        expect(fn () => $budget->update(['converted_revision_id' => $otherRevision->id]))
            ->toThrow(QueryException::class);
    });
});
