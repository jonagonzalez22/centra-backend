<?php

use App\Models\Budget;
use App\Models\BudgetRevision;
use App\Models\CashSession;
use App\Models\Category;
use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\Feature;
use App\Models\InventoryMovement;
use App\Models\OperationPayment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Store;
use App\Models\StorePaymentMethod;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

function budgetApiPayload(Product $product, array $overrides = []): array
{
    return array_merge([
        'occasional_customer_name' => 'Cliente ocasional',
        'valid_until' => now('America/Argentina/Mendoza')->addDay()->toDateString(),
        'items' => [['product_id' => $product->id, 'quantity' => '1.2500']],
    ], $overrides);
}

function budgetHistory(Budget $budget, User $user, Product $product): array
{
    $versions = [];
    foreach ([1, 2, 3, 4] as $number) {
        $revision = \App\Models\BudgetRevision::factory()->forBudget($budget, $user)->create([
            'revision_number' => $number,
            'is_current' => false,
            'occasional_customer_name' => "Destinatario V{$number}",
            'terms_snapshot' => "Condiciones V{$number}",
            'notes' => "Observaciones V{$number}",
            'valid_until' => '2026-12-31',
            'subtotal' => (string) ($number * 100).'.00',
            'discount' => '10.00',
            'tax' => '21.00',
            'total' => (string) ($number * 100 + 11).'.00',
        ]);
        \App\Models\BudgetItem::factory()->forRevision($revision, $product)->create([
            'product_name_snapshot' => "Producto histórico V{$number}",
            'product_sku_snapshot' => "HIST-V{$number}",
            'quantity' => '1.2500',
            'unit_price' => (string) ($number * 100).'.00',
            'subtotal' => (string) ($number * 125).'.00',
            'discount_amount' => '10.00',
            'tax_amount' => '21.00',
            'line_total' => (string) ($number * 125 + 11).'.00',
        ]);
        $versions[$number] = $revision;
    }

    $versions[1]->update(['status' => 'issued', 'issued_at' => now()]);
    $versions[1]->update(['status' => 'superseded', 'updated_by' => $user->id]);
    $versions[2]->update(['status' => 'abandoned', 'updated_by' => $user->id]);
    $versions[3]->update(['status' => 'abandoned', 'updated_by' => $user->id]);
    $versions[4]->update([
        'status' => 'issued',
        'is_current' => true,
        'issued_at' => now(),
        'updated_by' => $user->id,
    ]);

    return $versions;
}

function enableBudgetConversionAccess(object $test): void
{
    $orders = Feature::firstOrCreate(['code' => 'orders'], ['name' => 'Pedidos']);
    $test->store->plan->features()->syncWithoutDetaching([$orders->id => ['limit_value' => null]]);
    foreach (['budgets.convert', 'orders.create'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    $test->user->givePermissionTo(['budgets.convert', 'orders.create']);
    Store::clearFeatureCache();
    $test->store->unsetRelation('plan');
}

function enableBudgetSaleConversionAccess(object $test): void
{
    $pos = Feature::firstOrCreate(['code' => 'pos'], ['name' => 'Punto de venta']);
    $test->store->plan->features()->syncWithoutDetaching([$pos->id => ['limit_value' => null]]);
    foreach (['budgets.convert', 'pos.create'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    $test->user->givePermissionTo(['budgets.convert', 'pos.create']);
    Store::clearFeatureCache();
    $test->store->unsetRelation('plan');
}

function openBudgetSaleCash(object $test): StorePaymentMethod
{
    $method = PaymentMethod::factory()->create(['name' => 'Efectivo', 'code' => 'cash', 'is_active' => true]);
    $storeMethod = StorePaymentMethod::factory()->create([
        'store_id' => $test->store->id,
        'payment_method_id' => $method->id,
    ]);
    CashSession::create([
        'store_id' => $test->store->id,
        'user_id' => $test->user->id,
        'business_date' => now($test->store->timezone)->toDateString(),
        'status' => 'open',
        'opening_amount' => '0.00',
        'expected_amount' => '0.00',
        'opened_at' => now(),
    ]);

    return $storeMethod;
}

function issuedCustomerBudgetForConversion(object $test, array $overrides = []): Budget
{
    $test->product->update(['stock' => '10.0000']);
    $customer = Customer::factory()->forStore($test->store)->create();
    $payload = array_merge([
        'customer_id' => $customer->id,
        'valid_until' => now($test->store->timezone)->addDay()->toDateString(),
        'items' => [['product_id' => $test->product->id, 'quantity' => '1.2500']],
    ], $overrides);
    $created = $test->withToken($test->token)->postJson('/api/v1/store/budgets', $payload)->assertCreated();
    $budget = Budget::findOrFail($created->json('data.id'));
    $test->withToken($test->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")->assertOk();

    return $budget->fresh();
}

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Store::clearFeatureCache();
    Role::create(['name' => 'STORE_ADMIN', 'guard_name' => 'web']);
    foreach (['budgets.view', 'budgets.create', 'budgets.update', 'budgets.issue', 'budgets.cancel'] as $permission) {
        Permission::create(['name' => $permission, 'guard_name' => 'web']);
    }
    $this->store = Store::factory()->create(['timezone' => 'America/Argentina/Mendoza']);
    $plan = Plan::factory()->create();
    $this->store->update(['plan_id' => $plan->id]);
    $feature = Feature::firstOrCreate(['code' => 'budgets'], ['name' => 'Presupuestos']);
    $plan->features()->attach($feature, ['limit_value' => null]);
    Store::clearFeatureCache();
    $this->user = User::factory()->create(['store_id' => $this->store->id]);
    $this->user->assignRole('STORE_ADMIN');
    $this->user->givePermissionTo(['budgets.view', 'budgets.create', 'budgets.update', 'budgets.issue', 'budgets.cancel']);
    $this->token = $this->user->createToken('budgets')->plainTextToken;
    $category = Category::factory()->belongsToStore($this->store)->create();
    $this->product = Product::factory()->forStore($this->store)->create(['category_id' => $category->id, 'price' => '100.00', 'stock' => '0.0000', 'sale_quantity_step' => '0.2500']);
});

test('budget conversion endpoint creates an order and is idempotent over HTTP', function () {
    enableBudgetConversionAccess($this);
    $budget = issuedCustomerBudgetForConversion($this);
    $deliveryDate = now($this->store->timezone)->addDay()->toDateString();

    $first = $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", [
        'requested_delivery_date' => $deliveryDate,
    ])->assertCreated()
        ->assertJsonPath('data.already_converted', false)
        ->assertJsonPath('data.operation.type', 'order')
        ->assertJsonPath('data.operation.status', 'open')
        ->assertJsonPath('data.operation.requested_delivery_date', $deliveryDate)
        ->assertJsonPath('data.budget.status', 'converted');

    $orderId = $first->json('data.order_id');
    expect($first->json('data.order_number'))->toStartWith('P-');

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", [
        'requested_delivery_date' => $deliveryDate,
    ])->assertOk()
        ->assertJsonPath('data.already_converted', true)
        ->assertJsonPath('data.order_id', $orderId);

    expect(CommercialOperation::count())->toBe(1)
        ->and($budget->fresh()->converted_operation_id)->toBe($orderId)
        ->and($budget->events()->where('event_type', 'converted')->count())->toBe(1)
        ->and($this->product->fresh()->stock_reserved)->toBe('1.2500');

    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}")
        ->assertOk()
        ->assertJsonPath('data.converted_order.id', $orderId)
        ->assertJsonPath('data.converted_order.operation_number', $first->json('data.order_number'))
        ->assertJsonPath('data.converted_revision.id', $budget->fresh()->converted_revision_id)
        ->assertJsonPath('data.converted_revision.revision_number', 1);
});

test('budget sale conversion preserves the issued snapshot, records payment and is idempotent', function () {
    enableBudgetSaleConversionAccess($this);
    $this->product->update(['stock' => '10.0000', 'price' => '100.00']);
    $budget = Budget::findOrFail($this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))->assertCreated()->json('data.id'));
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")->assertOk();
    $item = $budget->fresh('currentIssuedRevision.items')->currentIssuedRevision->items->sole();
    $this->product->update(['price' => '250.00']);
    $cash = openBudgetSaleCash($this);

    $first = $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", [
        'payments' => [['store_payment_method_id' => $cash->id, 'amount' => $item->line_total]],
    ])->assertCreated()
        ->assertJsonPath('data.already_converted', false)
        ->assertJsonPath('data.operation.type', 'sale')
        ->assertJsonPath('data.operation.status', 'confirmed')
        ->assertJsonPath('data.budget.conversion_type', 'sale');

    expect((float) $first->json('data.operation.total'))->toBe((float) $item->line_total);

    $saleId = $first->json('data.sale_id');
    $sale = CommercialOperation::findOrFail($saleId);
    expect($sale->items()->sole()->price)->toBe('100.00')
        ->and($sale->customer_id)->toBeNull()
        ->and($sale->customer_display_name)->toBe('Cliente ocasional')
        ->and($this->product->fresh()->stock)->toBe('8.7500')
        ->and(CashSession::query()->sole()->fresh()->expected_amount)->toBe($item->line_total);
    expect((float) $sale->payments()->sum('amount'))->toBe((float) $item->line_total);

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", [
        'payments' => [['store_payment_method_id' => $cash->id, 'amount' => $item->line_total]],
    ])->assertOk()
        ->assertJsonPath('data.already_converted', true)
        ->assertJsonPath('data.sale_id', $saleId);

    expect(CommercialOperation::where('type', 'sale')->count())->toBe(1)
        ->and(OperationPayment::count())->toBe(1)
        ->and($budget->fresh()->events()->where('event_type', 'converted')->count())->toBe(1);
});

test('budget sale conversion rejects a payment that does not exactly cover the snapshot total', function () {
    enableBudgetSaleConversionAccess($this);
    $this->product->update(['stock' => '10.0000']);
    $budget = Budget::findOrFail($this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))->assertCreated()->json('data.id'));
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")->assertOk();
    $cash = openBudgetSaleCash($this);

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", [
        'payments' => [['store_payment_method_id' => $cash->id, 'amount' => '1.00']],
    ])->assertUnprocessable()->assertJsonValidationErrors('payments');

    expect(CommercialOperation::count())->toBe(0)
        ->and(OperationPayment::count())->toBe(0)
        ->and($this->product->fresh()->stock)->toBe('10.0000')
        ->and($budget->fresh()->status)->toBe(Budget::STATUS_ISSUED);
});

test('budget sale conversion keeps the stock 422 contract without commercial side effects', function () {
    enableBudgetSaleConversionAccess($this);
    $this->product->update(['stock' => '1.0000']);
    $budget = Budget::findOrFail($this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))->assertCreated()->json('data.id'));
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")->assertOk();
    $cash = openBudgetSaleCash($this);
    $total = $budget->fresh('currentIssuedRevision')->currentIssuedRevision->total;

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", [
        'payments' => [['store_payment_method_id' => $cash->id, 'amount' => $total]],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('items')
        ->assertJsonPath('errors.stock_sources', [$this->product->name]);

    expect(CommercialOperation::count())->toBe(0)
        ->and(OperationPayment::count())->toBe(0)
        ->and($this->product->fresh()->stock)->toBe('1.0000')
        ->and($budget->fresh()->status)->toBe(Budget::STATUS_ISSUED);
});

test('budget sale conversion rolls back when cash is not open or a payment reference is missing', function () {
    enableBudgetSaleConversionAccess($this);
    $this->product->update(['stock' => '10.0000']);
    $budget = Budget::findOrFail($this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))->assertCreated()->json('data.id'));
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")->assertOk();
    $total = $budget->fresh('currentIssuedRevision')->currentIssuedRevision->total;
    $transfer = PaymentMethod::factory()->create(['code' => 'transfer', 'is_active' => true]);
    $method = StorePaymentMethod::factory()->requiresReference()->create([
        'store_id' => $this->store->id,
        'payment_method_id' => $transfer->id,
    ]);

    $payload = ['payments' => [['store_payment_method_id' => $method->id, 'amount' => $total]]];
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('cash_session');

    CashSession::create([
        'store_id' => $this->store->id,
        'user_id' => $this->user->id,
        'business_date' => now($this->store->timezone)->toDateString(),
        'status' => 'open',
        'opening_amount' => '0.00',
        'expected_amount' => '0.00',
        'opened_at' => now(),
    ]);
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('reference');

    expect(CommercialOperation::count())->toBe(0)
        ->and(OperationPayment::count())->toBe(0)
        ->and($this->product->fresh()->stock)->toBe('10.0000')
        ->and($budget->fresh()->status)->toBe(Budget::STATUS_ISSUED);
});

test('budget sale conversion rejects a budget already converted to an order', function () {
    enableBudgetConversionAccess($this);
    enableBudgetSaleConversionAccess($this);
    $budget = issuedCustomerBudgetForConversion($this);
    $deliveryDate = now($this->store->timezone)->addDay()->toDateString();
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", [
        'requested_delivery_date' => $deliveryDate,
    ])->assertCreated();
    $cash = openBudgetSaleCash($this);

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert-to-sale", [
        'payments' => [['store_payment_method_id' => $cash->id, 'amount' => '125.00']],
    ])->assertUnprocessable()->assertJsonValidationErrors('budget');

    expect(CommercialOperation::count())->toBe(1)
        ->and(OperationPayment::count())->toBe(0)
        ->and($budget->fresh()->conversion_type)->toBe('order');
});

test('budget conversion endpoint rejects invalid delivery dates and keeps the budget unchanged', function () {
    enableBudgetConversionAccess($this);
    $budget = issuedCustomerBudgetForConversion($this);

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", [
        'requested_delivery_date' => now($this->store->timezone)->subDay()->toDateString(),
    ])->assertUnprocessable()->assertJsonValidationErrors('requested_delivery_date');

    expect($budget->fresh()->status)->toBe('issued')->and(CommercialOperation::count())->toBe(0);
});

test('budget conversion endpoint rejects expired budgets, drafts, occasional recipients and insufficient stock', function () {
    enableBudgetConversionAccess($this);
    $date = now($this->store->timezone)->addDay()->toDateString();
    $expired = issuedCustomerBudgetForConversion($this, ['valid_until' => now($this->store->timezone)->toDateString()]);
    CarbonImmutable::setTestNow(now($this->store->timezone)->addDay());
    try {
        $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$expired->id}/convert", ['requested_delivery_date' => now($this->store->timezone)->addDay()->toDateString()])
            ->assertUnprocessable()->assertJsonValidationErrors('budget');
    } finally {
        CarbonImmutable::setTestNow();
    }

    $draft = issuedCustomerBudgetForConversion($this);
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$draft->id}/revise")->assertOk();
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$draft->id}/convert", ['requested_delivery_date' => $date])
        ->assertUnprocessable()->assertJsonValidationErrors('revision');

    enableBudgetSaleConversionAccess($this);
    $this->user->unsetRelation('store');
    $this->app['auth']->forgetGuards();
    $cash = openBudgetSaleCash($this);
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$draft->id}/convert-to-sale", [
        'payments' => [['store_payment_method_id' => $cash->id, 'amount' => '125.00']],
    ])->assertUnprocessable()->assertJsonValidationErrors('revision');
    expect(CommercialOperation::count())->toBe(0)
        ->and(OperationPayment::count())->toBe(0)
        ->and($draft->fresh()->status)->toBe(Budget::STATUS_ISSUED)
        ->and($this->product->fresh()->stock)->toBe('10.0000')
        ->and($this->product->fresh()->stock_reserved)->toBe('0.0000');

    $occasional = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product, [
        'valid_until' => $date,
    ]))->assertCreated();
    $occasionalId = $occasional->json('data.id');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$occasionalId}/issue")->assertOk();
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$occasionalId}/convert", ['requested_delivery_date' => $date])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_id');

    $insufficient = issuedCustomerBudgetForConversion($this);
    $this->product->update(['stock' => '1.0000']);
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$insufficient->id}/convert", ['requested_delivery_date' => $date])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items')
        ->assertJsonPath('errors.stock_sources', [$this->product->name]);
    expect(CommercialOperation::count())->toBe(0)->and($this->product->fresh()->stock_reserved)->toBe('0.0000');
});

test('budget conversion endpoint enforces features, permissions and tenant scope', function () {
    $budget = issuedCustomerBudgetForConversion($this);
    $date = now($this->store->timezone)->addDay()->toDateString();
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", ['requested_delivery_date' => $date])->assertForbidden();

    enableBudgetConversionAccess($this);
    $this->user->revokePermissionTo('budgets.convert');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", ['requested_delivery_date' => $date])->assertForbidden();
    $this->user->givePermissionTo('budgets.convert');
    $this->user->revokePermissionTo('orders.create');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", ['requested_delivery_date' => $date])->assertForbidden();

});

test('budget conversion endpoint does not disclose a budget from another store', function () {
    enableBudgetConversionAccess($this);
    $otherStore = Store::factory()->create();
    $otherBudget = Budget::factory()->forStore($otherStore)->create();

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$otherBudget->id}/convert", [
        'requested_delivery_date' => now($this->store->timezone)->addDay()->toDateString(),
    ])->assertNotFound();
});

test('budget conversion endpoint requires both enabled commercial features', function () {
    $budget = issuedCustomerBudgetForConversion($this);
    $date = now($this->store->timezone)->addDay()->toDateString();
    Permission::firstOrCreate(['name' => 'budgets.convert', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'orders.create', 'guard_name' => 'web']);
    $this->user->givePermissionTo(['budgets.convert', 'orders.create']);
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", ['requested_delivery_date' => $date])->assertForbidden();

    enableBudgetConversionAccess($this);
    $this->store->plan->features()->detach(Feature::where('code', 'budgets')->value('id'));
    Store::clearFeatureCache();
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", ['requested_delivery_date' => $date])->assertForbidden();
});

test('budget conversion ignores injected HTTP money, items and revision values', function () {
    enableBudgetConversionAccess($this);
    $budget = issuedCustomerBudgetForConversion($this);
    $revision = $budget->currentIssuedRevision;
    $item = $revision->items()->sole();
    $this->product->update(['price' => '999.99']);

    $response = $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/convert", [
        'requested_delivery_date' => now($this->store->timezone)->addDay()->toDateString(),
        'revision_id' => fake()->uuid(),
        'items' => [['product_id' => fake()->uuid(), 'quantity' => '99.0000']],
        'price' => '0.01', 'discount_amount' => '999.99', 'tax_amount' => '999.99',
    ])->assertCreated();

    $line = CommercialOperation::findOrFail($response->json('data.order_id'))->items()->sole();
    expect($line->product_id)->toBe($item->product_id)
        ->and($line->price)->toBe($item->unit_price)
        ->and($line->subtotal)->toBe($item->subtotal)
        ->and($line->discount_amount)->toBe($item->discount_amount)
        ->and($line->tax_amount)->toBe($item->tax_amount);
});

test('budget endpoints manage the draft revision lifecycle without commercial side effects', function () {
    $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))
        ->assertCreated()
        ->assertJsonPath('status', 'success')
        ->assertJsonPath('data.current_revision.items.0.quantity', '1.2500');
    $budgetId = $created->json('data.id');
    $version = $created->json('data.current_revision.lock_version');

    $this->withToken($this->token)->getJson('/api/v1/store/budgets')->assertOk()->assertJsonPath('data.total', 1);
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budgetId}")->assertOk()
        ->assertJsonStructure(['data' => ['budget_number', 'status', 'current_revision', 'draft_revision']]);

    $updated = $this->withToken($this->token)->putJson("/api/v1/store/budgets/{$budgetId}", budgetApiPayload($this->product, [
        'revision_lock_version' => $version,
        'notes' => 'Entrega coordinada',
    ]))->assertOk()->assertJsonPath('data.current_revision.items.0.unit_price', '100.00');

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budgetId}/issue")->assertOk()
        ->assertJsonPath('data.status', 'issued')
        ->assertJsonPath('data.current_revision.status', 'issued');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budgetId}/revise")->assertOk()
        ->assertJsonPath('data.draft_revision.status', 'draft');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budgetId}/revise")->assertUnprocessable()
        ->assertJsonValidationErrors('revision')
        ->assertDontSee('SQLSTATE')
        ->assertDontSee('budget_revisions');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budgetId}/abandon")->assertOk()
        ->assertJsonPath('data.current_revision.status', 'issued');
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budgetId}/revise")->assertOk()
        ->assertJsonPath('data.draft_revision.revision_number', 3)
        ->assertJsonPath('data.current_revision.revision_number', 1);
    $customer = Customer::factory()->forStore($this->store)->create();
    $budget = Budget::findOrFail($budgetId);
    $issuedTotal = $budget->currentIssuedRevision->total;
    $this->withToken($this->token)->patchJson("/api/v1/store/budgets/{$budgetId}/customer", ['customer_id' => $customer->id])->assertOk()
        ->assertJsonPath('data.current_revision.recipient.customer_id', $customer->id);
    expect($budget->fresh()->currentIssuedRevision->total)->toBe($issuedTotal);
    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budgetId}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect(CommercialOperation::count())->toBe(0)
        ->and(InventoryMovement::count())->toBe(0)
        ->and(OperationPayment::count())->toBe(0)
        ->and($this->product->fresh()->stock)->toBe('0.0000')
        ->and($this->product->fresh()->stock_reserved)->toBe('0.0000');
});

test('issuing an expired budget returns a controlled validation response and preserves the draft', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 10:00:00', 'America/Argentina/Mendoza'));

    try {
        $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product, [
            'valid_until' => '2026-12-09',
        ]))->assertCreated();
        $budget = Budget::findOrFail($created->json('data.id'));
        $draft = $budget->currentRevision;
        $item = $draft->items()->sole();

        $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('valid_until')
            ->assertJsonPath('errors.valid_until.0', 'No podés emitir este presupuesto porque su fecha de validez venció. Modificá la fecha para continuar.')
            ->assertDontSee('SQLSTATE');

        expect($draft->fresh()->status)->toBe('draft')
            ->and($draft->fresh()->total)->toBe('125.00')
            ->and($item->fresh()->unit_price)->toBe('100.00')
            ->and(CommercialOperation::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('issuing a budget without a validity date returns a controlled validation response and preserves the draft', function () {
    $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product, [
        'valid_until' => null,
    ]))->assertCreated();
    $budget = Budget::findOrFail($created->json('data.id'));
    $draft = $budget->currentRevision;
    $item = $draft->items()->sole();

    $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'No podés emitir este presupuesto porque no tiene una fecha de validez. Completá la fecha para continuar.')
        ->assertJsonValidationErrors('valid_until')
        ->assertJsonPath('errors.valid_until.0', 'No podés emitir este presupuesto porque no tiene una fecha de validez. Completá la fecha para continuar.')
        ->assertDontSee('SQLSTATE');

    expect($draft->fresh()->status)->toBe(BudgetRevision::STATUS_DRAFT)
        ->and($draft->fresh()->valid_until)->toBeNull()
        ->and($draft->fresh()->total)->toBe('125.00')
        ->and($item->fresh()->unit_price)->toBe('100.00')
        ->and(CommercialOperation::count())->toBe(0)
        ->and(InventoryMovement::count())->toBe(0);
});

test('an issued budget expires by the store calendar without writes or snapshot changes', function () {
    $budget = Budget::factory()->forStore($this->store)->create([
        'budget_number' => 'PRES-000004',
        'status' => Budget::STATUS_ISSUED,
    ]);
    $revision = \App\Models\BudgetRevision::factory()->forBudget($budget, $this->user)->create([
        'is_current' => true,
        'valid_until' => '2026-12-31',
        'occasional_customer_name' => 'Cliente QA P8-B',
        'subtotal' => '4000.00',
        'tax' => '0.00',
        'discount' => '0.00',
        'total' => '4000.00',
    ]);
    $item = \App\Models\BudgetItem::factory()->forRevision($revision, $this->product)->create([
        'product_name_snapshot' => 'Jabón Ariel',
        'quantity' => '2.0000',
        'unit_price' => '2000.00',
        'subtotal' => '4000.00',
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'line_total' => '4000.00',
    ]);
    $revision->update([
        'status' => 'issued',
        'issued_at' => CarbonImmutable::parse('2026-12-20 10:00:00', $this->store->timezone),
        'updated_by' => $this->user->id,
    ]);
    $rawSnapshot = fn ($model, array $fields): array => collect($fields)
        ->mapWithKeys(fn (string $field) => [$field => $model->getRawOriginal($field)])
        ->all();
    $budgetFields = ['status', 'updated_at'];
    $revisionFields = [
        'status', 'is_current', 'issued_at', 'valid_until', 'customer_display_name_snapshot',
        'occasional_customer_name', 'subtotal', 'tax', 'discount', 'total', 'updated_at',
    ];
    $itemFields = [
        'product_name_snapshot', 'quantity', 'unit_price', 'subtotal', 'tax_amount',
        'discount_amount', 'line_total', 'updated_at',
    ];
    $before = [
        'budget' => $rawSnapshot($budget->fresh(), $budgetFields),
        'revision' => $rawSnapshot($revision->fresh(), $revisionFields),
        'item' => $rawSnapshot($item->fresh(), $itemFields),
        'revisions' => $budget->revisions()->count(),
        'events' => $budget->events()->count(),
        'operations' => CommercialOperation::count(),
        'payments' => OperationPayment::count(),
        'inventory' => InventoryMovement::count(),
    ];

    $assertReadState = function (CarbonImmutable $at, bool $expired) use ($budget): void {
        CarbonImmutable::setTestNow($at);

        $this->withToken($this->token)->getJson('/api/v1/store/budgets')
            ->assertOk()
            ->assertJsonPath('data.items.0.status', 'issued')
            ->assertJsonPath('data.items.0.current_revision.is_expired', $expired)
            ->assertJsonPath('data.items.0.current_revision.total', '4000.00');
        $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.current_revision.is_expired', $expired)
            ->assertJsonPath('data.current_revision.recipient.occasional_name', 'Cliente QA P8-B')
            ->assertJsonPath('data.current_revision.items.0.unit_price', '2000.00');
    };
    try {
        // A and B: the full final local calendar day remains valid.
        $assertReadState(CarbonImmutable::parse('2026-12-30 12:00:00', $this->store->timezone), false);
        $assertReadState(CarbonImmutable::parse('2026-12-31 23:59:59', $this->store->timezone), false);
        // C: the first instant of the following local day is expired.
        $assertReadState(CarbonImmutable::parse('2027-01-01 00:00:00', $this->store->timezone), true);
        // D: this is already 2027-01-01 UTC but still 2026-12-31 in Mendoza.
        $assertReadState(CarbonImmutable::parse('2027-01-01 00:30:00', 'UTC'), false);
        // E: midnight in Mendoza is 03:00 UTC; the same commercial date is now expired.
        $assertReadState(CarbonImmutable::parse('2027-01-01 03:00:00', 'UTC'), true);

        $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions")
            ->assertOk()
            ->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.items.0.status', 'issued')
            ->assertJsonPath('data.items.0.valid_until', '2026-12-31');
        $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions/{$revision->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.valid_until', '2026-12-31')
            ->assertJsonPath('data.is_expired', true)
            ->assertJsonPath('data.items.0.product_name', 'Jabón Ariel');

        expect($rawSnapshot($budget->fresh(), $budgetFields))->toBe($before['budget'])
            ->and($rawSnapshot($revision->fresh(), $revisionFields))->toBe($before['revision'])
            ->and($rawSnapshot($item->fresh(), $itemFields))->toBe($before['item'])
            ->and($budget->revisions()->count())->toBe($before['revisions'])
            ->and($budget->events()->count())->toBe($before['events'])
            ->and(CommercialOperation::count())->toBe($before['operations'])
            ->and(OperationPayment::count())->toBe($before['payments'])
            ->and(InventoryMovement::count())->toBe($before['inventory']);
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('an expired issued budget can be revised with historical snapshots and reissued after extending validity', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 10:00:00', $this->store->timezone));
    $this->product->update([
        'name' => 'Jabón Ariel',
        'sku' => 'ARIEL-2L',
        'price' => '2000.00',
    ]);

    try {
        $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product, [
            'occasional_customer_name' => 'Cliente ocasional QA',
            'valid_until' => '2026-12-10',
            'items' => [['product_id' => $this->product->id, 'quantity' => '2.0000']],
        ]))->assertCreated();
        $budget = Budget::findOrFail($created->json('data.id'));

        $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")
            ->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.current_revision.revision_number', 1)
            ->assertJsonPath('data.current_revision.total', '4000.00');
        $v1 = $budget->fresh()->currentIssuedRevision;
        $v1Item = $v1->items()->sole();
        $v1Snapshot = $v1Item->only([
            'product_name_snapshot', 'product_sku_snapshot', 'measurement_unit_code_snapshot',
            'measurement_unit_symbol_snapshot', 'sale_quantity_step_snapshot', 'quantity', 'unit_price',
            'price_list_id', 'price_list_name_snapshot', 'discount_percentage', 'discount_amount',
            'subtotal', 'tax_amount', 'line_total',
        ]);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 10:00:00', $this->store->timezone));
        $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.current_revision.status', 'issued')
            ->assertJsonPath('data.current_revision.is_expired', true)
            ->assertJsonPath('data.current_revision.items.0.unit_price', '2000.00');

        // A catalog change after V1 expired must not affect the cloned commercial snapshot.
        $this->product->update(['price' => '9999.00']);
        $revised = $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/revise")
            ->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.current_revision.revision_number', 1)
            ->assertJsonPath('data.current_revision.is_expired', true)
            ->assertJsonPath('data.draft_revision.revision_number', 2)
            ->assertJsonPath('data.draft_revision.status', 'draft')
            ->assertJsonPath('data.draft_revision.valid_until', '2026-12-10')
            ->assertJsonPath('data.draft_revision.items.0.unit_price', '2000.00')
            ->assertJsonPath('data.draft_revision.total', '4000.00');
        $v2 = $budget->fresh()->revisions()->where('revision_number', 2)->sole();

        $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('valid_until')
            ->assertJsonPath('errors.valid_until.0', 'No podés emitir este presupuesto porque su fecha de validez venció. Modificá la fecha para continuar.')
            ->assertDontSee('SQLSTATE');
        expect($v1->fresh()->status)->toBe(BudgetRevision::STATUS_ISSUED)
            ->and($v2->fresh()->status)->toBe(BudgetRevision::STATUS_DRAFT)
            ->and($v2->fresh()->items()->sole()->only(array_keys($v1Snapshot)))->toBe($v1Snapshot);

        $this->withToken($this->token)->putJson("/api/v1/store/budgets/{$budget->id}", [
            'revision_lock_version' => $v2->fresh()->lock_version,
            'valid_until' => '2026-12-20',
        ])->assertOk()
            ->assertJsonPath('data.draft_revision.valid_until', '2026-12-20')
            ->assertJsonPath('data.draft_revision.items.0.unit_price', '2000.00')
            ->assertJsonPath('data.draft_revision.total', '4000.00');
        $issued = $this->withToken($this->token)->postJson("/api/v1/store/budgets/{$budget->id}/issue")
            ->assertOk()
            ->assertJsonPath('data.status', 'issued')
            ->assertJsonPath('data.current_revision.revision_number', 2)
            ->assertJsonPath('data.current_revision.status', 'issued')
            ->assertJsonPath('data.current_revision.valid_until', '2026-12-20')
            ->assertJsonPath('data.current_revision.is_expired', false)
            ->assertJsonPath('data.current_revision.total', '4000.00');

        $v2 = $budget->fresh()->currentIssuedRevision;
        expect($v1->fresh()->status)->toBe(BudgetRevision::STATUS_SUPERSEDED)
            ->and($v1->fresh()->is_current)->toBeFalse()
            ->and($v1->fresh()->valid_until->format('Y-m-d'))->toBe('2026-12-10')
            ->and($v1->fresh()->items()->sole()->only(array_keys($v1Snapshot)))->toBe($v1Snapshot)
            ->and($v2->revision_number)->toBe(2)
            ->and($v2->issued_at->equalTo(now()))->toBeTrue()
            ->and($v2->items()->sole()->only(array_keys($v1Snapshot)))->toBe($v1Snapshot)
            ->and($budget->fresh()->revisions()->count())->toBe(2)
            ->and(CommercialOperation::count())->toBe(0)
            ->and(OperationPayment::count())->toBe(0)
            ->and(InventoryMovement::count())->toBe(0);

        $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions")
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.items.0.revision_number', 2)
            ->assertJsonPath('data.items.1.revision_number', 1)
            ->assertJsonPath('data.items.1.status', 'superseded');
        $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions/{$v1->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'superseded')
            ->assertJsonPath('data.valid_until', '2026-12-10')
            ->assertJsonPath('data.items.0.unit_price', '2000.00');
    } finally {
        CarbonImmutable::setTestNow();
    }
});

test('budget revision history lists every status in descending order and returns selected snapshots', function () {
    $budget = Budget::factory()->forStore($this->store)->create([
        'budget_number' => 'PRES-000002',
        'status' => Budget::STATUS_ISSUED,
    ]);
    $versions = budgetHistory($budget, $this->user, $this->product);
    $abandonedBeforeRead = [
        'status' => $versions[2]->fresh()->status,
        'total' => $versions[2]->fresh()->total,
        'updated_at' => $versions[2]->fresh()->updated_at?->toIso8601String(),
    ];
    $this->product->update(['name' => 'Producto actual', 'sku' => 'ACTUAL', 'price' => '9999.00']);

    $list = $this->withToken($this->token)
        ->getJson("/api/v1/store/budgets/{$budget->id}/revisions?per_page=2&page=1")
        ->assertOk()
        ->assertJsonPath('data.total', 4)
        ->assertJsonPath('data.per_page', 2)
        ->assertJsonPath('data.current_page', 1)
        ->assertJsonPath('data.last_page', 2)
        ->assertJsonPath('data.items.0.revision_number', 4)
        ->assertJsonPath('data.items.0.status', 'issued')
        ->assertJsonPath('data.items.1.revision_number', 3)
        ->assertJsonPath('data.items.1.status', 'abandoned');
    expect(array_key_exists('items', $list->json('data.items.0')))->toBeFalse();

    $this->withToken($this->token)
        ->getJson("/api/v1/store/budgets/{$budget->id}/revisions?page=2&per_page=2")
        ->assertOk()
        ->assertJsonPath('data.items.0.revision_number', 2)
        ->assertJsonPath('data.items.0.status', 'abandoned')
        ->assertJsonPath('data.items.1.revision_number', 1)
        ->assertJsonPath('data.items.1.status', 'superseded');

    foreach ([1 => 'superseded', 2 => 'abandoned', 3 => 'abandoned', 4 => 'issued'] as $number => $status) {
        $this->withToken($this->token)
            ->getJson("/api/v1/store/budgets/{$budget->id}/revisions/{$versions[$number]->id}")
            ->assertOk()
            ->assertJsonPath('data.revision_number', $number)
            ->assertJsonPath('data.status', $status)
            ->assertJsonPath('data.recipient.occasional_name', "Destinatario V{$number}")
            ->assertJsonPath('data.terms', "Condiciones V{$number}")
            ->assertJsonPath('data.items.0.product_name', "Producto histórico V{$number}")
            ->assertJsonPath('data.items.0.product_sku', "HIST-V{$number}")
            ->assertJsonPath('data.items.0.quantity', '1.2500')
            ->assertJsonPath('data.items.0.unit_price', (string) ($number * 100).'.00')
            ->assertJsonPath('data.total', (string) ($number * 100 + 11).'.00');
    }

    expect($versions[2]->fresh()->status)->toBe('abandoned')
        ->and($versions[3]->fresh()->status)->toBe('abandoned')
        ->and([
            'status' => $versions[2]->fresh()->status,
            'total' => $versions[2]->fresh()->total,
            'updated_at' => $versions[2]->fresh()->updated_at?->toIso8601String(),
        ])->toBe($abandonedBeforeRead);
});

test('budget revision history is tenant-scoped and requires the existing read controls', function () {
    $budget = Budget::factory()->forStore($this->store)->create(['status' => Budget::STATUS_ISSUED]);
    $versions = budgetHistory($budget, $this->user, $this->product);
    $otherBudget = Budget::factory()->forStore($this->store)->create();
    $otherStore = Store::factory()->create();
    $otherCategory = Category::factory()->belongsToStore($otherStore)->create();
    $otherProduct = Product::factory()->forStore($otherStore)->create(['category_id' => $otherCategory->id]);
    $otherUser = User::factory()->create(['store_id' => $otherStore->id]);
    $otherBudgetInTenant = Budget::factory()->forStore($otherStore)->create(['status' => Budget::STATUS_ISSUED]);
    $otherVersions = budgetHistory($otherBudgetInTenant, $otherUser, $otherProduct);

    $this->getJson("/api/v1/store/budgets/{$budget->id}/revisions")->assertUnauthorized();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions?page=0")->assertUnprocessable();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions?per_page=101")->assertUnprocessable();
    $this->withToken($this->token)->getJson('/api/v1/store/budgets/00000000-0000-4000-8000-000000000000/revisions')->assertNotFound();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$otherBudget->id}/revisions/{$versions[4]->id}")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$otherBudgetInTenant->id}/revisions")->assertNotFound();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions/{$otherVersions[4]->id}")->assertNotFound();

    $this->user->revokePermissionTo('budgets.view');
    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions")->assertForbidden();
    $this->user->givePermissionTo('budgets.view');
    $this->store->plan->features()->detach(Feature::where('code', 'budgets')->sole()->id);
    Store::clearFeatureCache();
    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budget->id}/revisions/{$versions[4]->id}")->assertForbidden();
});

test('budget endpoints require authentication, enabled feature and the matching permission', function () {
    $this->getJson('/api/v1/store/budgets')->assertUnauthorized();

    $this->store->plan->features()->detach(Feature::where('code', 'budgets')->sole()->id);
    Store::clearFeatureCache();
    $this->withToken($this->token)->getJson('/api/v1/store/budgets')->assertForbidden();

    $this->store->plan->features()->attach(Feature::where('code', 'budgets')->sole()->id, ['limit_value' => null]);
    Store::clearFeatureCache();
    $this->user->revokePermissionTo('budgets.view');
    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->getJson('/api/v1/store/budgets')->assertForbidden();
    $this->user->givePermissionTo('budgets.view');
    $this->user->revokePermissionTo('budgets.create');
    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))->assertForbidden();
});

test('budget HTTP validation rejects cross-store references, stale writes and malformed item collections', function () {
    $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))->assertCreated();
    $budget = Budget::findOrFail($created->json('data.id'));
    $item = $budget->currentRevision->items()->sole();
    $otherStore = Store::factory()->create();
    $otherCategory = Category::factory()->belongsToStore($otherStore)->create();
    $otherProduct = Product::factory()->forStore($otherStore)->create(['category_id' => $otherCategory->id]);
    $disabledProduct = Product::factory()->forStore($this->store)->create(['category_id' => Category::factory()->belongsToStore($this->store)->create()->id, 'is_active' => false]);
    $otherList = PriceList::factory()->create(['store_id' => $otherStore->id]);
    $otherCustomer = Customer::factory()->forStore($otherStore)->create();

    $this->withToken($this->token)->getJson('/api/v1/store/budgets/00000000-0000-4000-8000-000000000000')->assertNotFound();
    $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($otherProduct))->assertUnprocessable();
    $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($disabledProduct))->assertUnprocessable();
    $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product, ['items' => [['product_id' => $this->product->id, 'quantity' => '1.0000', 'price_list_id' => $otherList->id]]]))->assertUnprocessable();
    $this->withToken($this->token)->patchJson("/api/v1/store/budgets/{$budget->id}/customer", ['customer_id' => $otherCustomer->id])->assertUnprocessable();
    $this->withToken($this->token)->putJson("/api/v1/store/budgets/{$budget->id}", [
        'revision_lock_version' => $budget->currentRevision->lock_version,
        'items' => [['id' => $item->id, 'product_id' => $otherProduct->id, 'quantity' => '1.0000']],
    ])->assertUnprocessable();
    $this->withToken($this->token)->putJson("/api/v1/store/budgets/{$budget->id}", [
        'revision_lock_version' => $budget->currentRevision->lock_version,
        'items' => [['id' => $item->id, 'quantity' => '1.0000'], ['id' => $item->id, 'quantity' => '1.0000']],
    ])->assertUnprocessable();

    $this->withToken($this->token)->putJson("/api/v1/store/budgets/{$budget->id}", [
        'revision_lock_version' => $budget->currentRevision->lock_version + 1,
        'items' => [['id' => $item->id, 'quantity' => '2.0000']],
    ])->assertUnprocessable()->assertJsonValidationErrors('revision_lock_version');

    expect($item->fresh()->quantity)->toBe('1.2500');
});

test('budget mutation endpoints reject users missing their specific permission', function () {
    $budget = Budget::factory()->forStore($this->store)->create();

    foreach ([
        ['budgets.update', 'put', "/api/v1/store/budgets/{$budget->id}", ['revision_lock_version' => 0]],
        ['budgets.issue', 'post', "/api/v1/store/budgets/{$budget->id}/issue", []],
        ['budgets.cancel', 'post', "/api/v1/store/budgets/{$budget->id}/cancel", []],
    ] as [$permission, $method, $url, $payload]) {
        $this->user->revokePermissionTo($permission);
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token)->json($method, $url, $payload)->assertForbidden();
        $this->user->givePermissionTo($permission);
    }
});

test('available actions include both lifecycle state and the authenticated users permissions', function () {
    $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))
        ->assertCreated();
    $budgetId = $created->json('data.id');

    $this->user->revokePermissionTo(['budgets.create', 'budgets.update', 'budgets.issue', 'budgets.cancel']);
    $this->app['auth']->forgetGuards();

    $this->withToken($this->token)->getJson("/api/v1/store/budgets/{$budgetId}")
        ->assertOk()
        ->assertJsonPath('data.available_actions.update_draft', false)
        ->assertJsonPath('data.available_actions.issue', false)
        ->assertJsonPath('data.available_actions.revise', false)
        ->assertJsonPath('data.available_actions.abandon_revision', false)
        ->assertJsonPath('data.available_actions.cancel', false);
});

test('a fully authorized user cannot discover or mutate another stores budget through any budget route', function () {
    $created = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product))
        ->assertCreated();
    $budget = Budget::findOrFail($created->json('data.id'));
    $revision = $budget->currentRevision;
    $before = [
        'status' => $budget->status,
        'revision_status' => $revision->status,
        'revisions' => $budget->revisions()->count(),
        'events' => $budget->events()->count(),
    ];

    $otherStore = Store::factory()->create(['plan_id' => $this->store->plan_id]);
    $otherUser = User::factory()->create(['store_id' => $otherStore->id]);
    $otherUser->assignRole('STORE_ADMIN');
    $otherUser->givePermissionTo(['budgets.view', 'budgets.create', 'budgets.update', 'budgets.issue', 'budgets.cancel']);
    $otherToken = $otherUser->createToken('other-store-budgets')->plainTextToken;
    $this->app['auth']->forgetGuards();

    $this->withToken($otherToken)->getJson('/api/v1/store/budgets')
        ->assertOk()->assertJsonPath('data.total', 0);
    $this->withToken($otherToken)->getJson("/api/v1/store/budgets/{$budget->id}")->assertNotFound();
    $this->withToken($otherToken)->getJson("/api/v1/store/budgets/{$budget->id}/revisions")->assertNotFound();
    $this->withToken($otherToken)->getJson("/api/v1/store/budgets/{$budget->id}/revisions/{$revision->id}")->assertNotFound();
    $this->withToken($otherToken)->putJson("/api/v1/store/budgets/{$budget->id}", ['revision_lock_version' => 0])->assertNotFound();
    $this->withToken($otherToken)->postJson("/api/v1/store/budgets/{$budget->id}/issue")->assertNotFound();
    $this->withToken($otherToken)->postJson("/api/v1/store/budgets/{$budget->id}/revise")->assertNotFound();
    $this->withToken($otherToken)->postJson("/api/v1/store/budgets/{$budget->id}/abandon")->assertNotFound();
    $this->withToken($otherToken)->patchJson("/api/v1/store/budgets/{$budget->id}/customer", ['customer_id' => (string) \Illuminate\Support\Str::uuid()])->assertNotFound();
    $this->withToken($otherToken)->postJson("/api/v1/store/budgets/{$budget->id}/cancel")->assertNotFound();

    expect($budget->fresh()->status)->toBe($before['status'])
        ->and($revision->fresh()->status)->toBe($before['revision_status'])
        ->and($budget->revisions()->count())->toBe($before['revisions'])
        ->and($budget->events()->count())->toBe($before['events']);
});

test('client supplied internal budget fields cannot override server-owned tenant, lifecycle, or snapshots', function () {
    $otherStore = Store::factory()->create();
    $response = $this->withToken($this->token)->postJson('/api/v1/store/budgets', budgetApiPayload($this->product, [
        'store_id' => $otherStore->id,
        'status' => 'cancelled',
        'is_current' => false,
        'revision_number' => 999,
        'subtotal' => '0.01',
        'total' => '0.01',
        'terms_snapshot' => 'payload internals',
        'permissions' => ['budgets.cancel'],
        'items' => [[
            'product_id' => $this->product->id,
            'quantity' => '1.2500',
            'unit_price' => '0.01',
            'line_total' => '0.01',
            'product_name_snapshot' => 'payload internals',
        ]],
    ]))->assertCreated();

    $budget = Budget::findOrFail($response->json('data.id'));
    $revision = $budget->currentRevision;
    $item = $revision->items()->sole();

    expect($budget->store_id)->toBe($this->store->id)
        ->and($budget->status)->toBe(Budget::STATUS_DRAFT)
        ->and($revision->revision_number)->toBe(1)
        ->and($revision->is_current)->toBeTrue()
        ->and($revision->total)->toBe('125.00')
        ->and($item->unit_price)->toBe('100.00')
        ->and($item->line_total)->toBe('125.00')
        ->and($item->product_name_snapshot)->toBe($this->product->name);
});
