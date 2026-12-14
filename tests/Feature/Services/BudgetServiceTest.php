<?php

use App\Models\Budget;
use App\Models\BudgetRevision;
use App\Models\Category;
use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\InventoryMovement;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\BudgetConversionService;
use App\Services\BudgetService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

function budgetServiceContext(): array
{
    $store = Store::factory()->create(['timezone' => 'America/Argentina/Mendoza']);
    $user = User::factory()->create(['store_id' => $store->id]);
    $category = Category::factory()->belongsToStore($store)->create();
    $product = Product::factory()->forStore($store)->create(['category_id' => $category->id, 'price' => '100.00', 'stock' => '0.0000', 'sale_quantity_step' => '0.2500']);

    return compact('store', 'user', 'product');
}

function issuedBudget(BudgetService $service, User $user, Product $product): Budget
{
    $budget = $service->create([
        'occasional_customer_name' => 'Cliente de prueba',
        'valid_until' => now('America/Argentina/Mendoza')->addDay()->toDateString(),
        'items' => [['product_id' => $product->id, 'quantity' => '1.0000']],
    ], $user);

    return $service->issue($budget, $user);
}

it('creates a draft with backend price snapshots without stock or operation effects', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $list = PriceList::factory()->create(['store_id' => $store->id, 'discount_percentage' => '12.50']);
    $budget = app(BudgetService::class)->create(['occasional_customer_name' => 'Mostrador', 'items' => [['product_id' => $product->id, 'quantity' => '1.2500', 'price_list_id' => $list->id]]], $user);
    $item = $budget->currentRevision->items()->sole();
    expect($item->unit_price)->toBe('100.00')->and($item->subtotal)->toBe('125.00')->and($item->discount_amount)->toBe('15.63')->and($item->line_total)->toBe('109.37')->and(CommercialOperation::count())->toBe(0)->and(InventoryMovement::count())->toBe(0)->and($product->fresh()->stock_reserved)->toBe('0.0000');
});

it('converts an issued customer budget using immutable line snapshots and reserves current stock', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $product->update(['stock' => '10.0000', 'price' => '100.00']);
    $customer = Customer::factory()->forStore($store)->create();
    $list = PriceList::factory()->create(['store_id' => $store->id, 'discount_percentage' => '12.50']);
    $budgets = app(BudgetService::class);
    $budget = $budgets->create([
        'customer_id' => $customer->id,
        'valid_until' => now($store->timezone)->addDay()->toDateString(),
        'items' => [['product_id' => $product->id, 'quantity' => '1.2500', 'price_list_id' => $list->id]],
    ], $user);
    $budget = $budgets->issue($budget, $user);
    $item = $budget->currentIssuedRevision->items()->sole();
    $product->update(['price' => '250.00']);
    $list->update(['discount_percentage' => '50.00', 'is_active' => false]);

    $result = app(BudgetConversionService::class)->convert($budget->id, now($store->timezone)->addDay()->toDateString(), $user);
    $operation = $result['operation']->fresh(['items']);
    $line = $operation->items->sole();

    expect($result['already_converted'])->toBeFalse()
        ->and($operation->type)->toBe('order')
        ->and($operation->status)->toBe('open')
        ->and($operation->total)->toBe($item->line_total)
        ->and($line->price)->toBe('100.00')
        ->and($line->discount_percentage)->toBe('12.50')
        ->and($line->discount_amount)->toBe($item->discount_amount)
        ->and($line->tax_amount)->toBe($item->tax_amount)
        ->and($product->fresh()->stock_reserved)->toBe('1.2500')
        ->and($budget->fresh()->status)->toBe(Budget::STATUS_CONVERTED)
        ->and($budget->fresh()->converted_revision_id)->toBe($budget->currentIssuedRevision->id)
        ->and($budget->events()->where('event_type', 'converted')->count())->toBe(1);

    $retry = app(BudgetConversionService::class)->convert($budget->id, now($store->timezone)->addDay()->toDateString(), $user);
    expect($retry['already_converted'])->toBeTrue()
        ->and($retry['operation']->id)->toBe($operation->id)
        ->and(CommercialOperation::count())->toBe(1);
});

it('rolls back budget conversion when aggregate stock is insufficient', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $product->update(['stock' => '1.0000']);
    $customer = Customer::factory()->forStore($store)->create();
    $budgets = app(BudgetService::class);
    $budget = $budgets->create([
        'customer_id' => $customer->id,
        'valid_until' => now($store->timezone)->addDay()->toDateString(),
        'items' => [['product_id' => $product->id, 'quantity' => '1.2500']],
    ], $user);
    $budget = $budgets->issue($budget, $user);

    expect(fn () => app(BudgetConversionService::class)->convert($budget->id, now($store->timezone)->addDay()->toDateString(), $user))
        ->toThrow(ValidationException::class);

    expect($budget->fresh()->status)->toBe(Budget::STATUS_ISSUED)
        ->and($budget->fresh()->converted_operation_id)->toBeNull()
        ->and(CommercialOperation::count())->toBe(0)
        ->and($product->fresh()->stock_reserved)->toBe('0.0000');
});

it('preserves repeated budget lines with different historical prices and aggregates their stock reservation', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $product->update(['stock' => '2.5000']);
    $customer = Customer::factory()->forStore($store)->create();
    $list = PriceList::factory()->create(['store_id' => $store->id, 'discount_percentage' => '0.00']);
    $service = app(BudgetService::class);
    $budget = $service->create([
        'customer_id' => $customer->id,
        'valid_until' => now($store->timezone)->addDay()->toDateString(),
        'items' => [
            ['product_id' => $product->id, 'quantity' => '1.2500'],
            ['product_id' => $product->id, 'quantity' => '1.2500', 'price_list_id' => $list->id],
        ],
    ], $user);
    $revision = $budget->currentRevision;
    $historical = $revision->items()->where('price_list_id', $list->id)->sole();
    $historical->update(['unit_price' => '120.00', 'subtotal' => '150.00', 'discount_amount' => '0.00', 'tax_amount' => '0.00', 'line_total' => '150.00']);
    $revision->update(['subtotal' => '275.00', 'tax' => '0.00', 'discount' => '0.00', 'total' => '275.00']);
    $budget = $service->issue($budget, $user);

    $operation = app(BudgetConversionService::class)->convert($budget->id, now($store->timezone)->addDay()->toDateString(), $user)['operation'];
    $lines = $operation->items()->orderBy('price')->get();

    expect($lines)->toHaveCount(2)
        ->and($lines->pluck('price')->all())->toBe(['100.00', '120.00'])
        ->and($operation->total)->toBe('275.00')
        ->and($product->fresh()->stock_reserved)->toBe('2.5000');
});

it('rolls back operation, reservation, budget state and event when an enclosing conversion transaction fails', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $product->update(['stock' => '2.0000']);
    $customer = Customer::factory()->forStore($store)->create();
    $service = app(BudgetService::class);
    $budget = $service->issue($service->create([
        'customer_id' => $customer->id,
        'valid_until' => now($store->timezone)->addDay()->toDateString(),
        'items' => [['product_id' => $product->id, 'quantity' => '1.0000']],
    ], $user), $user);

    expect(fn () => DB::transaction(function () use ($budget, $store, $user): void {
        app(BudgetConversionService::class)->convert($budget->id, now($store->timezone)->addDay()->toDateString(), $user);
        throw new RuntimeException('Simulated failure after conversion work.');
    }))->toThrow(RuntimeException::class);

    expect(CommercialOperation::count())->toBe(0)
        ->and($budget->fresh()->status)->toBe(Budget::STATUS_ISSUED)
        ->and($budget->fresh()->converted_operation_id)->toBeNull()
        ->and($budget->events()->where('event_type', 'converted')->count())->toBe(0)
        ->and($product->fresh()->stock_reserved)->toBe('0.0000');
});

it('keeps historical unit price when a draft quantity changes and resolves new items at current price', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create(['items' => [['product_id' => $product->id, 'quantity' => '1.0000']]], $user);
    $item = $budget->currentRevision->items()->sole();
    $product->update(['price' => '250.00']);
    $service->updateDraft($budget, ['revision_lock_version' => $budget->currentRevision->lock_version, 'items' => [['id' => $item->id, 'quantity' => '2.0000']]], $user);
    expect($item->fresh()->unit_price)->toBe('100.00')->and($item->fresh()->subtotal)->toBe('200.00');
});

it('requires recipient and validity on issue and preserves an issued revision while preparing a revision draft', function () {
    ['store' => $store, 'user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create(['items' => [['product_id' => $product->id, 'quantity' => '1.0000']]], $user);
    try {
        $service->issue($budget, $user);
        $this->fail('La emisión sin fecha de validez debía rechazarse.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['recipient'][0])
            ->toBe('Indicá un cliente registrado o un destinatario ocasional.');
    }
    $customer = Customer::factory()->forStore($store)->create();
    $service->updateDraft($budget, ['revision_lock_version' => $budget->fresh()->currentRevision->lock_version, 'customer_id' => $customer->id], $user);
    try {
        $service->issue($budget, $user);
        $this->fail('La emisión sin fecha de validez debía rechazarse.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['valid_until'][0])
            ->toBe('No podés emitir este presupuesto porque no tiene una fecha de validez. Completá la fecha para continuar.');
    }
    $service->updateDraft($budget, ['revision_lock_version' => $budget->fresh()->currentRevision->lock_version, 'customer_id' => $customer->id, 'valid_until' => now($store->timezone)->addDay()->toDateString()], $user);
    $service->issue($budget, $user);
    $issued = Budget::find($budget->id)->currentIssuedRevision;
    $service->revise($budget, $user);
    $fresh = Budget::find($budget->id);
    expect($issued->isConvertible())->toBeTrue()->and($fresh->currentIssuedRevision->id)->toBe($issued->id)->and($fresh->revisions()->where('status', BudgetRevision::STATUS_DRAFT)->count())->toBe(1);
});

it('rejects an expired draft using the store business date without changing its snapshots', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Argentina/Mendoza'));
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create([
        'occasional_customer_name' => 'Cliente de prueba',
        'valid_until' => '2026-12-09',
        'items' => [['product_id' => $product->id, 'quantity' => '1.0000']],
    ], $user);
    $draft = $budget->currentRevision;
    $item = $draft->items()->sole();

    try {
        $service->issue($budget, $user);
        $this->fail('La emisión de un presupuesto vencido debía rechazarse.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['valid_until'][0])
            ->toBe('No podés emitir este presupuesto porque su fecha de validez venció. Modificá la fecha para continuar.');
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($draft->fresh()->status)->toBe(BudgetRevision::STATUS_DRAFT)
        ->and($draft->fresh()->total)->toBe('100.00')
        ->and($item->fresh()->unit_price)->toBe('100.00')
        ->and(CommercialOperation::count())->toBe(0)
        ->and(InventoryMovement::count())->toBe(0);
});

it('allows issuing a draft valid on the current store business date', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Argentina/Mendoza'));
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create([
        'occasional_customer_name' => 'Cliente de prueba',
        'valid_until' => '2026-12-10',
        'items' => [['product_id' => $product->id, 'quantity' => '1.0000']],
    ], $user);

    try {
        $issued = $service->issue($budget, $user);
    } finally {
        CarbonImmutable::setTestNow();
    }

    expect($issued->status)->toBe(Budget::STATUS_ISSUED)
        ->and($issued->currentIssuedRevision->valid_until->format('Y-m-d'))->toBe('2026-12-10');
});

it('assigns the next historical number after an abandoned revision and preserves the full lifecycle', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = issuedBudget($service, $user, $product);
    $first = $budget->currentIssuedRevision;

    $service->revise($budget, $user);
    $second = $budget->fresh()->revisions()->where('revision_number', 2)->sole();
    $service->abandon($budget, $user);
    $service->revise($budget, $user);
    $third = $budget->fresh()->revisions()->where('revision_number', 3)->sole();

    expect($budget->fresh()->revisions()->orderBy('revision_number')->pluck('revision_number')->all())->toBe([1, 2, 3])
        ->and($second->fresh()->status)->toBe(BudgetRevision::STATUS_ABANDONED)
        ->and($budget->fresh()->currentIssuedRevision->id)->toBe($first->id)
        ->and($third->status)->toBe(BudgetRevision::STATUS_DRAFT)
        ->and($third->items()->sole()->unit_price)->toBe($first->items()->sole()->unit_price);

    $service->updateDraft($budget, [
        'revision_lock_version' => $third->lock_version,
        'notes' => 'Versión tres editada',
        'valid_until' => now('America/Argentina/Mendoza')->addDay()->toDateString(),
    ], $user);
    $service->issue($budget, $user);

    expect($first->fresh()->status)->toBe(BudgetRevision::STATUS_SUPERSEDED)
        ->and($second->fresh()->status)->toBe(BudgetRevision::STATUS_ABANDONED)
        ->and($third->fresh()->status)->toBe(BudgetRevision::STATUS_ISSUED)
        ->and($budget->fresh()->currentIssuedRevision->id)->toBe($third->id)
        ->and(CommercialOperation::count())->toBe(0)
        ->and(InventoryMovement::count())->toBe(0);
});

it('uses every persisted revision, including superseded and abandoned revisions, to calculate the next number', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = issuedBudget($service, $user, $product);

    $service->revise($budget, $user);
    $service->issue($budget, $user);
    $service->revise($budget, $user);
    $third = $budget->fresh()->revisions()->where('revision_number', 3)->sole();
    $service->abandon($budget, $user);
    $service->revise($budget, $user);

    expect($third->fresh()->status)->toBe(BudgetRevision::STATUS_ABANDONED)
        ->and($budget->fresh()->revisions()->orderBy('revision_number')->pluck('revision_number')->all())->toBe([1, 2, 3, 4])
        ->and($budget->fresh()->revisions()->where('revision_number', 4)->sole()->status)->toBe(BudgetRevision::STATUS_DRAFT);
});

it('rejects another revision while a draft is active without creating partial records', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = issuedBudget($service, $user, $product);

    $service->revise($budget, $user);

    expect(fn () => $service->revise($budget, $user))->toThrow(ValidationException::class)
        ->and($budget->fresh()->revisions()->count())->toBe(2)
        ->and($budget->fresh()->revisions()->where('status', BudgetRevision::STATUS_DRAFT)->count())->toBe(1);
});

it('keeps revision creation isolated per budget and store', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $firstBudget = issuedBudget($service, $user, $product);
    $secondBudget = issuedBudget($service, $user, $product);
    $other = budgetServiceContext();
    $thirdBudget = issuedBudget($service, $other['user'], $other['product']);

    $service->revise($firstBudget, $user);
    $service->revise($thirdBudget, $other['user']);

    expect($firstBudget->fresh()->revisions()->max('revision_number'))->toBe(2)
        ->and($secondBudget->fresh()->revisions()->max('revision_number'))->toBe(1)
        ->and($thirdBudget->fresh()->revisions()->max('revision_number'))->toBe(2)
        ->and($thirdBudget->store_id)->not->toBe($firstBudget->store_id);
});

it('rolls back a failed revision transaction without leaving a revision, items, or events behind', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = issuedBudget($service, $user, $product);
    $eventsBefore = $budget->events()->count();

    expect(fn () => DB::transaction(function () use ($service, $budget, $user): void {
        $service->revise($budget, $user);

        throw new RuntimeException('Simulated revision creation failure.');
    }))->toThrow(RuntimeException::class);

    expect($budget->fresh()->revisions()->count())->toBe(1)
        ->and($budget->fresh()->events()->count())->toBe($eventsBefore)
        ->and(CommercialOperation::count())->toBe(0)
        ->and(InventoryMovement::count())->toBe(0);
});

it('rejects stale draft writes and leaves the newer draft intact', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create(['items' => [['product_id' => $product->id, 'quantity' => '1.0000']]], $user);
    $revision = $budget->currentRevision;

    $service->updateDraft($budget, ['revision_lock_version' => $revision->lock_version, 'notes' => 'Primera edición'], $user);

    expect(fn () => $service->updateDraft($budget, ['revision_lock_version' => $revision->lock_version, 'notes' => 'Edición obsoleta'], $user))
        ->toThrow(ValidationException::class);

    expect($revision->fresh()->notes)->toBe('Primera edición')
        ->and($revision->fresh()->lock_version)->toBe($revision->lock_version + 1);
});

it('blocks changes requiring an unknown historical tax recalculation without changing the item', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create(['items' => [['product_id' => $product->id, 'quantity' => '1.0000']]], $user);
    $revision = $budget->currentRevision;
    $item = $revision->items()->sole();
    $item->update(['tax_amount' => '21.00', 'line_total' => '121.00']);

    expect(fn () => $service->updateDraft($budget, [
        'revision_lock_version' => $revision->lock_version,
        'items' => [['id' => $item->id, 'quantity' => '2.0000']],
    ], $user))->toThrow(ValidationException::class);

    expect($item->fresh()->quantity)->toBe('1.0000')
        ->and($item->fresh()->tax_amount)->toBe('21.00');
});

it('rejects a foreign item id atomically', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $budget = $service->create(['items' => [['product_id' => $product->id, 'quantity' => '1.0000']]], $user);
    $item = $budget->currentRevision->items()->sole();
    $other = $service->create(['items' => [['product_id' => $product->id, 'quantity' => '1.0000']]], $user);

    expect(fn () => $service->updateDraft($budget, [
        'revision_lock_version' => $budget->currentRevision->lock_version,
        'items' => [
            ['id' => $item->id, 'quantity' => '2.0000'],
            ['id' => $other->currentRevision->items()->sole()->id, 'quantity' => '1.0000'],
        ],
    ], $user))->toThrow(ValidationException::class);

    expect($item->fresh()->quantity)->toBe('1.0000')
        ->and($budget->currentRevision->items()->count())->toBe(1);
});

it('previews exact budget totals without persisting a budget or commercial effects', function () {
    ['user' => $user, 'product' => $product] = budgetServiceContext();
    $service = app(BudgetService::class);
    $preview = $service->preview(['items' => [['product_id' => $product->id, 'quantity' => '1.2500']]], $user);

    expect($preview['subtotal'])->toBe('125.00')
        ->and($preview['total'])->toBe('125.00')
        ->and($preview['items'][0]['quantity'])->toBe('1.2500')
        ->and(Budget::count())->toBe(0)
        ->and(CommercialOperation::count())->toBe(0)
        ->and(InventoryMovement::count())->toBe(0);
});
