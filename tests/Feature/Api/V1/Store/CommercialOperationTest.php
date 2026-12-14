<?php

use App\Models\CashSession;
use App\Models\Category;
use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\MeasurementUnit;
use App\Models\OperationItem;
use App\Models\OperationPayment;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Store;
use App\Models\StorePaymentMethod;
use App\Models\User;
use App\Services\CashBusinessDateService;
use App\Support\PermissionFeatureResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Store::clearFeatureCache();
    PermissionFeatureResolver::clearCache();

    Role::create(['name' => 'STORE_ADMIN', 'guard_name' => 'web']);
    Role::create(['name' => 'STORE_USER', 'guard_name' => 'web']);
    Permission::findOrCreate('pos.view', 'web');
    Permission::findOrCreate('pos.create', 'web');
    foreach (['orders.view', 'orders.create', 'orders.edit', 'orders.cancel', 'orders.collect'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
    Role::findByName('STORE_ADMIN', 'web')->givePermissionTo(['pos.view', 'pos.create', 'orders.view', 'orders.create', 'orders.edit', 'orders.cancel', 'orders.collect']);

    $this->store = Store::factory()->create();
    $this->plan = Plan::factory()->create();
    $this->store->plan_id = $this->plan->id;
    $this->store->save();
    $this->plan->features()->attach([
        \App\Models\Feature::where('code', 'pos')->firstOrCreate(['code' => 'pos', 'name' => 'Punto de Venta'])->id => ['limit_value' => null],
        \App\Models\Feature::where('code', 'orders')->firstOrCreate(['code' => 'orders', 'name' => 'Ordenes'])->id => ['limit_value' => null],
    ]);

    $this->category = Category::factory()->create(['store_id' => $this->store->id]);
    $this->customer = Customer::factory()->create(['store_id' => $this->store->id]);

    $this->user = User::factory()->create(['store_id' => $this->store->id]);
    $this->user->assignRole('STORE_ADMIN');
    $this->token = $this->user->createToken('test-token')->plainTextToken;
    $this->cashSession = CashSession::create([
        'store_id' => $this->store->id,
        'user_id' => $this->user->id,
        'status' => 'open',
        'business_date' => app(CashBusinessDateService::class)->currentForStore($this->store),
        'opening_amount' => 1000,
        'expected_amount' => 1000,
        'opened_at' => now(),
    ]);

    $this->product = Product::factory()->create([
        'store_id' => $this->store->id,
        'category_id' => $this->category->id,
        'stock' => 10,
        'stock_reserved' => 0,
        'price' => 100.00,
    ]);
});

function createOperationForStore(Store $store, array $attributes = []): CommercialOperation
{
    $user = User::factory()->create(['store_id' => $store->id]);

    return CommercialOperation::factory()->create(array_merge([
        'store_id' => $store->id,
        'user_id' => $user->id,
    ], $attributes));
}

function listOperations(array $filters = []): \Illuminate\Testing\TestResponse
{
    $query = http_build_query($filters);

    return test()->withHeader('Authorization', 'Bearer '.test()->token)
        ->getJson('/api/v1/store/operations?'.$query);
}

function getOperation(string $id): \Illuminate\Testing\TestResponse
{
    return test()->withHeader('Authorization', 'Bearer '.test()->token)
        ->getJson('/api/v1/store/operations/'.$id);
}

function getOperationReceipt(string $id): \Illuminate\Testing\TestResponse
{
    return test()->withHeader('Authorization', 'Bearer '.test()->token)
        ->getJson('/api/v1/store/operations/'.$id.'/receipt');
}

function createOperation(array $data = []): \Illuminate\Testing\TestResponse
{
    return test()->withHeader('Authorization', 'Bearer '.test()->token)
        ->postJson('/api/v1/store/operations', $data);
}

function makePaymentMethodForStore(Store $store): StorePaymentMethod
{
    $paymentMethod = PaymentMethod::factory()->create();

    return StorePaymentMethod::factory()->create([
        'store_id' => $store->id,
        'payment_method_id' => $paymentMethod->id,
    ]);
}

test('commercial operation current payment metrics ignore reversed payments', function () {
    $operation = createOperationForStore($this->store, ['total' => 1000]);
    $method = makePaymentMethodForStore($this->store);

    OperationPayment::factory()->create([
        'operation_id' => $operation->id,
        'store_payment_method_id' => $method->id,
        'amount' => 400,
        'status' => 'active',
    ]);
    OperationPayment::factory()->create([
        'operation_id' => $operation->id,
        'store_payment_method_id' => $method->id,
        'amount' => 300,
        'status' => 'reversed',
    ]);

    expect($operation->fresh()->paid_amount)->toBe(400.0)
        ->and($operation->fresh()->pending_balance)->toBe(600.0);
});

describe('GET /api/v1/store/operations', function () {
    test('requires the POS feature even when pos.view is granted', function () {
        $planWithoutPos = Plan::factory()->create();
        $storeWithoutPos = Store::factory()->create(['plan_id' => $planWithoutPos->id]);
        $userWithView = User::factory()->create(['store_id' => $storeWithoutPos->id]);
        $userWithView->assignRole('STORE_USER');
        $userWithView->givePermissionTo('pos.view');
        expect($userWithView->hasPermissionTo('pos.view'))->toBeTrue()
            ->and($storeWithoutPos->hasFeature('pos'))->toBeFalse();

        $sale = createOperationForStore($storeWithoutPos, ['type' => 'sale']);
        $this->actingAs($userWithView, 'sanctum')
            ->getJson('/api/v1/store/operations?type=sale')
            ->assertForbidden()
            ->assertJsonPath('message', 'La tienda no tiene habilitada esta funcionalidad.');

        $this->getJson('/api/v1/store/operations')->assertForbidden();

        $this->getJson('/api/v1/store/operations/'.$sale->id)->assertForbidden();
    });

    test('lists only operation types enabled for the store plan', function () {
        $ordersFeature = \App\Models\Feature::firstOrCreate(['code' => 'orders', 'name' => 'Ordenes']);
        $ordersOnlyPlan = Plan::factory()->create();
        $ordersOnlyPlan->features()->attach($ordersFeature->id, ['limit_value' => null]);
        $ordersOnlyStore = Store::factory()->create(['plan_id' => $ordersOnlyPlan->id]);
        $user = User::factory()->create(['store_id' => $ordersOnlyStore->id]);
        $user->assignRole('STORE_USER');
        $user->givePermissionTo('orders.view');
        $order = createOperationForStore($ordersOnlyStore, ['type' => 'order']);
        createOperationForStore($ordersOnlyStore, ['type' => 'sale']);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/v1/store/operations');

        $response->assertOk();
        expect(collect($response->json('data.items'))->pluck('id')->all())->toBe([$order->id]);
    });

    test('STORE_DRIVER cannot access commercial operations', function () {
        Role::create(['name' => 'STORE_DRIVER', 'guard_name' => 'web']);
        $driver = User::factory()->create(['store_id' => $this->store->id]);
        $driver->assignRole('STORE_DRIVER');

        $this->actingAs($driver, 'sanctum')
            ->getJson('/api/v1/store/operations')
            ->assertForbidden();
    });

    test('requires pos.view to list commercial operations', function () {
        $userWithoutPermission = User::factory()->create(['store_id' => $this->store->id]);
        $userWithoutPermission->assignRole('STORE_USER');

        $this->actingAs($userWithoutPermission, 'sanctum')
            ->getJson('/api/v1/store/operations')
            ->assertForbidden();
    });

    test('returns operations for the authenticated user store', function () {
        $operation = createOperationForStore($this->store, [
            'type' => 'sale',
            'status' => 'closed',
        ]);

        $response = listOperations();

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.items.0.id', $operation->id);
    });

    test('users can only list operations from their own store', function () {
        $otherStore = Store::factory()->create();
        $otherPlan = Plan::factory()->create();
        $otherStore->plan_id = $otherPlan->id;
        $otherStore->save();
        $otherPlan->features()->attach(
            \App\Models\Feature::where('code', 'pos')->firstOrCreate(['code' => 'pos', 'name' => 'Punto de Venta']),
            ['limit_value' => null]
        );

        $myOperation = createOperationForStore($this->store);
        $otherOperation = createOperationForStore($otherStore);

        $response = listOperations();

        $response->assertStatus(200);
        $ids = collect($response->json('data.items'))->pluck('id')->toArray();
        expect($ids)->toContain($myOperation->id)
            ->not()->toContain($otherOperation->id);
    });

    test('filters by type work correctly', function () {
        $sale = createOperationForStore($this->store, ['type' => 'sale']);
        $order = createOperationForStore($this->store, ['type' => 'order']);

        $response = listOperations(['type' => 'sale']);

        $response->assertStatus(200);
        $ids = collect($response->json('data.items'))->pluck('id')->toArray();
        expect($ids)->toContain($sale->id)
            ->not()->toContain($order->id);
    });

    test('filters by status work correctly', function () {
        $open = createOperationForStore($this->store, ['status' => 'open']);
        $closed = createOperationForStore($this->store, ['status' => 'closed']);

        $response = listOperations(['status' => 'closed']);

        $response->assertStatus(200);
        $ids = collect($response->json('data.items'))->pluck('id')->toArray();
        expect($ids)->toContain($closed->id)
            ->not()->toContain($open->id);
    });

    test('filters by customer_id work correctly', function () {
        $customer2 = Customer::factory()->create(['store_id' => $this->store->id]);
        $op1 = createOperationForStore($this->store, ['customer_id' => $this->customer->id]);
        $op2 = createOperationForStore($this->store, ['customer_id' => $customer2->id]);

        $response = listOperations(['customer_id' => $this->customer->id]);

        $response->assertStatus(200);
        $ids = collect($response->json('data.items'))->pluck('id')->toArray();
        expect($ids)->toContain($op1->id)
            ->not()->toContain($op2->id);
    });

    test('filters by date_from and date_to work correctly', function () {
        $oldOperation = createOperationForStore($this->store);
        $oldOperation->created_at = now()->subDays(10);
        $oldOperation->save();

        $newOperation = createOperationForStore($this->store);
        $newOperation->created_at = now()->subDays(2);
        $newOperation->save();

        $response = listOperations([
            'date_from' => now()->subDays(5)->format('Y-m-d'),
            'date_to' => now()->format('Y-m-d'),
        ]);

        $response->assertStatus(200);
        $ids = collect($response->json('data.items'))->pluck('id')->toArray();
        expect($ids)->toContain($newOperation->id)
            ->not()->toContain($oldOperation->id);
    });

    test('unauthenticated request returns 401', function () {
        $response = $this->getJson('/api/v1/store/operations');
        $response->assertStatus(401);
    });
});

describe('GET /api/v1/store/operations/{id}', function () {
    test('requires pos.view to inspect an operation or its receipt', function () {
        $operation = createOperationForStore($this->store, ['type' => 'sale']);
        $userWithoutPermission = User::factory()->create(['store_id' => $this->store->id]);
        $userWithoutPermission->assignRole('STORE_USER');

        $this->actingAs($userWithoutPermission, 'sanctum')
            ->getJson("/api/v1/store/operations/{$operation->id}")
            ->assertForbidden();
        $this->actingAs($userWithoutPermission, 'sanctum')
            ->getJson("/api/v1/store/operations/{$operation->id}/receipt")
            ->assertForbidden();
    });

    test('returns operation when it belongs to user store', function () {
        $operation = createOperationForStore($this->store, [
            'customer_id' => $this->customer->id,
        ]);

        OperationItem::factory()->create([
            'operation_id' => $operation->id,
            'product_id' => $this->product->id,
            'product_name' => $this->product->name,
        ]);

        $paymentMethod = PaymentMethod::factory()->create();
        $storePaymentMethod = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id,
            'payment_method_id' => $paymentMethod->id,
        ]);
        OperationPayment::factory()->create([
            'operation_id' => $operation->id,
            'store_payment_method_id' => $storePaymentMethod->id,
        ]);

        $response = getOperation($operation->id);

        $response->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.id', $operation->id)
            ->assertJsonPath('data.operation_number', $operation->operation_number);
    });

    test('returns 404 when operation does not belong to user store', function () {
        $otherStore = Store::factory()->create();
        $otherOperation = createOperationForStore($otherStore);

        $response = getOperation($otherOperation->id);

        $response->assertStatus(404)
            ->assertJsonPath('status', 'error');
    });

    test('returns 404 for non-existent operation', function () {
        $fakeId = \Illuminate\Support\Str::uuid();
        $response = getOperation($fakeId);

        $response->assertStatus(404)
            ->assertJsonPath('status', 'error');
    });

    test('unauthenticated request returns 401', function () {
        $operation = createOperationForStore($this->store);
        $response = $this->getJson('/api/v1/store/operations/'.$operation->id);
        $response->assertStatus(401);
    });
});

describe('GET /api/v1/store/operations/{id}/receipt', function () {
    test('returns persisted sale receipt data in the store timezone', function () {
        $this->store->update([
            'name' => 'Ferretería Ejemplo',
            'cuit' => '20123456789',
            'address' => 'San Martín 123',
            'city' => 'Mendoza',
            'state' => 'Mendoza',
            'timezone' => 'America/Argentina/Mendoza',
        ]);
        $this->user->update(['name' => 'Jonathan Caja']);
        $this->customer->update(['display_name' => 'Nombre actual del cliente']);

        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => $this->customer->id,
            'customer_display_name' => 'Nombre al momento de cobrar',
            'operation_number' => 'V-000123',
            'type' => 'sale',
            'status' => 'confirmed',
            'subtotal' => 30000,
            'tax' => 150,
            'discount' => 1000,
            'total' => 29150,
        ]);
        $operation->forceFill(['created_at' => '2026-09-19 13:35:00'])->save();

        OperationItem::factory()->create([
            'operation_id' => $operation->id,
            'product_id' => $this->product->id,
            'product_name' => 'Martillo Stanley histórico',
            'quantity' => 2,
            'price' => 15000,
            'subtotal' => 30000,
            'tax_amount' => 150,
            'discount_amount' => 1000,
        ]);
        $this->product->update(['name' => 'Martillo Stanley actualizado', 'price' => 99999]);

        $cashMethod = PaymentMethod::factory()->create(['name' => 'Efectivo', 'code' => 'cash']);
        $transferMethod = PaymentMethod::factory()->create(['name' => 'Transferencia', 'code' => 'transfer']);
        $storeCashMethod = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id,
            'payment_method_id' => $cashMethod->id,
        ]);
        $storeTransferMethod = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id,
            'payment_method_id' => $transferMethod->id,
            'custom_name' => 'Transferencia bancaria',
        ]);
        OperationPayment::factory()->create([
            'operation_id' => $operation->id,
            'store_payment_method_id' => $storeCashMethod->id,
            'amount' => 20000,
        ]);
        OperationPayment::factory()->create([
            'operation_id' => $operation->id,
            'store_payment_method_id' => $storeTransferMethod->id,
            'amount' => 9150,
            'status' => 'reversed',
        ]);

        $this->customer->update(['display_name' => 'Nombre cambiado después de cobrar']);

        getOperationReceipt($operation->id)
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.store.name', 'Ferretería Ejemplo')
            ->assertJsonPath('data.store.cuit', '20123456789')
            ->assertJsonPath('data.store.address', 'San Martín 123')
            ->assertJsonPath('data.store.city', 'Mendoza')
            ->assertJsonPath('data.store.state', 'Mendoza')
            ->assertJsonPath('data.store.timezone', 'America/Argentina/Mendoza')
            ->assertJsonPath('data.operation.id', $operation->id)
            ->assertJsonPath('data.operation.operation_number', 'V-000123')
            ->assertJsonPath('data.operation.type', 'sale')
            ->assertJsonPath('data.operation.status', 'confirmed')
            ->assertJsonPath('data.operation.occurred_at', '2026-09-19T13:35:00-03:00')
            ->assertJsonPath('data.operation.cashier.id', $this->user->id)
            ->assertJsonPath('data.operation.cashier.name', 'Jonathan Caja')
            ->assertJsonPath('data.customer.display_name', 'Nombre al momento de cobrar')
            ->assertJsonPath('data.items.0.product_name', 'Martillo Stanley histórico')
            ->assertJsonPath('data.items.0.quantity', '2.0000')
            ->assertJsonPath('data.items.0.unit_price', 15000)
            ->assertJsonPath('data.items.0.subtotal', 30000)
            ->assertJsonPath('data.items.0.discount_amount', 1000)
            ->assertJsonPath('data.items.0.tax_amount', 150)
            ->assertJsonPath('data.totals.subtotal', 30000)
            ->assertJsonPath('data.totals.tax', 150)
            ->assertJsonPath('data.totals.discount', 1000)
            ->assertJsonPath('data.totals.total', 29150)
            ->assertJsonPath('data.totals.paid_amount', 20000)
            ->assertJsonPath('data.totals.pending_amount', 9150)
            ->assertJsonPath('data.payments.0.method_name', 'Efectivo')
            ->assertJsonPath('data.payments.0.amount', 20000)
            ->assertJsonPath('data.payments.0.status', 'active')
            ->assertJsonPath('data.payments.1.method_name', 'Transferencia bancaria')
            ->assertJsonPath('data.payments.1.amount', 9150)
            ->assertJsonPath('data.payments.1.status', 'reversed')
            ->assertJsonCount(2, 'data.payments');
    });

    test('uses the complete operation item commercial snapshot in a receipt after the product changes', function () {
        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => $this->customer->id,
            'type' => 'sale',
        ]);
        OperationItem::factory()->create([
            'operation_id' => $operation->id,
            'product_id' => $this->product->id,
            'measurement_unit_code' => 'kg',
            'measurement_unit_symbol' => 'kg',
            'sale_quantity_step' => '0.2500',
        ]);

        $this->product->update([
            'stock_measurement_unit_id' => MeasurementUnit::query()->where('code', 'l')->value('id'),
            'sale_quantity_step' => '0.5000',
        ]);

        getOperationReceipt($operation->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.measurement_unit.code', 'kg')
            ->assertJsonPath('data.items.0.measurement_unit.symbol', 'kg')
            ->assertJsonPath('data.items.0.sale_quantity_step', '0.2500');
    });

    test('uses persisted price-list snapshots in a historical receipt after the live list changes', function () {
        $priceList = PriceList::factory()->create([
            'store_id' => $this->store->id,
            'name' => 'Mayorista',
            'discount_percentage' => '10.00',
        ]);
        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => $this->customer->id,
            'type' => 'sale',
            'subtotal' => '1200.00',
            'tax' => '0.00',
            'discount' => '120.00',
            'total' => '1080.00',
        ]);
        OperationItem::factory()->create([
            'operation_id' => $operation->id,
            'product_id' => $this->product->id,
            'product_name' => 'Esponja cocina',
            'quantity' => '2.0000',
            'price' => '600.00',
            'subtotal' => '1200.00',
            'price_list_id' => $priceList->id,
            'price_list_name' => 'Mayorista',
            'discount_percentage' => '10.00',
            'discount_amount' => '120.00',
            'tax_amount' => '0.00',
        ]);

        $priceList->update(['name' => 'Lista actualizada', 'discount_percentage' => '25.00', 'is_active' => false]);
        $this->product->update(['price' => '999.00']);

        getOperationReceipt($operation->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.unit_price', 600)
            ->assertJsonPath('data.items.0.subtotal', 1200)
            ->assertJsonPath('data.items.0.price_list_name', 'Mayorista')
            ->assertJsonPath('data.items.0.discount_percentage', 10)
            ->assertJsonPath('data.items.0.discount_amount', 120)
            ->assertJsonPath('data.totals.total', 1080);
    });

    test('falls back to the current product commercial configuration for a pre-B6 receipt item', function () {
        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => $this->customer->id,
            'type' => 'sale',
        ]);
        $this->product->update([
            'stock_measurement_unit_id' => MeasurementUnit::query()->where('code', 'l')->value('id'),
            'sale_quantity_step' => '0.5000',
        ]);
        OperationItem::factory()->create([
            'operation_id' => $operation->id,
            'product_id' => $this->product->id,
            'measurement_unit_code' => null,
            'measurement_unit_symbol' => null,
            'sale_quantity_step' => null,
        ]);

        getOperationReceipt($operation->id)
            ->assertOk()
            ->assertJsonPath('data.items.0.measurement_unit.code', 'l')
            ->assertJsonPath('data.items.0.measurement_unit.symbol', 'L')
            ->assertJsonPath('data.items.0.sale_quantity_step', '0.5000');
    });

    test('does not expose another store sale receipt', function () {
        $otherStore = Store::factory()->create();
        $otherOperation = createOperationForStore($otherStore, ['type' => 'sale']);

        getOperationReceipt($otherOperation->id)
            ->assertNotFound()
            ->assertJsonPath('status', 'error');
    });

    test('represents an anonymous sale customer as null', function () {
        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => null,
            'customer_display_name' => null,
            'type' => 'sale',
        ]);

        getOperationReceipt($operation->id)
            ->assertOk()
            ->assertJsonPath('data.customer', null);
    });

    test('falls back to the current customer name only for historical operations without a snapshot', function () {
        $this->customer->update(['display_name' => 'Cliente histórico actual']);
        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => $this->customer->id,
            'customer_display_name' => null,
            'type' => 'sale',
        ]);

        getOperationReceipt($operation->id)
            ->assertOk()
            ->assertJsonPath('data.customer.display_name', 'Cliente histórico actual');
    });

    test('returns 404 for a missing sale receipt', function () {
        getOperationReceipt((string) \Illuminate\Support\Str::uuid())
            ->assertNotFound()
            ->assertJsonPath('status', 'error');
    });

    test('rejects order receipts explicitly', function () {
        $operation = CommercialOperation::factory()->create([
            'store_id' => $this->store->id,
            'user_id' => $this->user->id,
            'customer_id' => $this->customer->id,
            'type' => 'order',
        ]);

        getOperationReceipt($operation->id)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('operation');
    });
});

describe('operation_items table structure', function () {
    test('operation_items do not contain store_id', function () {
        $operation = createOperationForStore($this->store);
        $item = OperationItem::factory()->create(['operation_id' => $operation->id]);

        expect($item)->not()->toHaveProperty('store_id');
        expect(Schema::hasColumn('operation_items', 'store_id'))->toBeFalse();
    });
});

describe('operation_payments table structure', function () {
    test('operation_payments do not contain store_id', function () {
        $operation = createOperationForStore($this->store);
        $paymentMethod = PaymentMethod::factory()->create();
        $storePaymentMethod = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id,
            'payment_method_id' => $paymentMethod->id,
        ]);
        $payment = OperationPayment::factory()->create([
            'operation_id' => $operation->id,
            'store_payment_method_id' => $storePaymentMethod->id,
        ]);

        expect($payment)->not()->toHaveProperty('store_id');
        expect(Schema::hasColumn('operation_payments', 'store_id'))->toBeFalse();
    });
});

describe('CommercialOperation::generateNumber()', function () {
    test('generates V-000001 for first sale', function () {
        $number = CommercialOperation::generateNumber('sale', $this->store->id);
        expect($number)->toBe('V-000001');
    });

    test('generates P-000001 for first order', function () {
        $number = CommercialOperation::generateNumber('order', $this->store->id);
        expect($number)->toBe('P-000001');
    });

    test('second sale in same store generates V-000002', function () {
        CommercialOperation::generateNumber('sale', $this->store->id);
        $number = CommercialOperation::generateNumber('sale', $this->store->id);
        expect($number)->toBe('V-000002');
    });

    test('sale in different store starts at V-000001 again', function () {
        CommercialOperation::generateNumber('sale', $this->store->id);

        $otherStore = Store::factory()->create();
        $otherNumber = CommercialOperation::generateNumber('sale', $otherStore->id);

        expect($otherNumber)->toBe('V-000001');
    });

    test('throws exception for invalid type', function () {
        expect(fn () => CommercialOperation::generateNumber('invalid', $this->store->id))
            ->toThrow(\InvalidArgumentException::class);
    });

    test('sale and order counters are independent', function () {
        $saleNumber = CommercialOperation::generateNumber('sale', $this->store->id);
        $orderNumber = CommercialOperation::generateNumber('order', $this->store->id);

        expect($saleNumber)->toBe('V-000001');
        expect($orderNumber)->toBe('P-000001');
    });
});

describe('POST /api/v1/store/operations - Stock', function () {
    test('requires pos.create to register a commercial operation', function () {
        $userWithoutPermission = User::factory()->create(['store_id' => $this->store->id]);
        $userWithoutPermission->assignRole('STORE_USER');

        $this->actingAs($userWithoutPermission, 'sanctum')
            ->postJson('/api/v1/store/operations', [
                'type' => 'sale',
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 1],
                ],
                'payments' => [],
            ])
            ->assertForbidden();

        expect(CommercialOperation::query()->count())->toBe(0);
    });

    test('pos.view alone cannot register a commercial operation', function () {
        $userWithViewOnly = User::factory()->create(['store_id' => $this->store->id]);
        $userWithViewOnly->assignRole('STORE_USER');
        $userWithViewOnly->givePermissionTo('pos.view');

        $this->actingAs($userWithViewOnly, 'sanctum')
            ->postJson('/api/v1/store/operations', [
                'type' => 'sale',
                'items' => [
                    ['product_id' => $this->product->id, 'quantity' => 1],
                ],
                'payments' => [],
            ])
            ->assertForbidden();

        expect(CommercialOperation::query()->count())->toBe(0);
    });

    test('rejects a quantity that is not a multiple of the product sale step', function () {
        $this->product->update(['sale_quantity_step' => '0.2500']);

        $response = createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => '1.3000', 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity']);

        expect($response->json('errors')['items.0.quantity'][0])
            ->toBe('La cantidad debe ser múltiplo de 0,25.');
    });

    test('accepts a quantity that is an exact multiple of the product sale step', function () {
        $this->product->update(['sale_quantity_step' => '0.2500']);

        createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => '1.2500', 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertCreated();

        expect($this->product->fresh()->stock_reserved)->toBe('1.2500');
    });

    test('sale reduces stock only', function () {
        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100.00],
            ],
            'payments' => [],
            'customer_id' => $this->customer->id,
        ]);

        $response->assertStatus(201);

        $this->product->refresh();
        expect($this->product->stock)->toBe('8.0000');
        expect($this->product->stock_reserved)->toBe('0.0000');
    });

    test('order increases reserved only', function () {
        $response = createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100.00],
            ],
            'payments' => [],
        ]);

        $response->assertStatus(201);

        $this->product->refresh();
        expect($this->product->stock)->toBe('10.0000');
        expect($this->product->stock_reserved)->toBe('2.0000');
    });

    test('insufficient aggregated stock returns 422 with an items error', function () {
        $this->product->stock_reserved = 5;
        $this->product->save();

        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 8, 'price' => 100.00],
            ],
            'payments' => [],
            'customer_id' => $this->customer->id,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        expect($response->json('errors.items.0'))
            ->toContain('Stock insuficiente para los productos que consumen');
    });

    test('rejects direct sales and orders for a non-sellable product', function () {
        $this->product->update(['is_sellable' => false]);

        createOperation([
            'type' => 'sale',
            'customer_id' => $this->customer->id,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id']);

        createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id']);

        expect($this->product->fresh()->stock)->toBe('10.0000')
            ->and($this->product->fresh()->stock_reserved)->toBe('0.0000');
    });
});

describe('POST /api/v1/store/operations - Business Rules', function () {
    test('sale with a registered customer persists its display name snapshot', function () {
        $this->customer->update(['display_name' => 'Juan Pérez']);

        createOperation([
            'type' => 'sale',
            'customer_id' => $this->customer->id,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertCreated()
            ->assertJsonPath('data.customer_display_name', 'Juan Pérez');

        $operation = CommercialOperation::sole();
        expect($operation->customer_id)->toBe($this->customer->id)
            ->and($operation->customer_display_name)->toBe('Juan Pérez');
    });

    test('sale persists a trimmed manual customer display name', function () {
        $spm = makePaymentMethodForStore($this->store);

        createOperation([
            'type' => 'sale',
            'customer_display_name' => '  Federico  ',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 100.00],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.customer_display_name', 'Federico');

        $operation = CommercialOperation::sole();
        expect($operation->customer_id)->toBeNull()
            ->and($operation->customer_display_name)->toBe('Federico');
    });

    test('anonymous sale persists no customer display name', function () {
        $spm = makePaymentMethodForStore($this->store);

        createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 100.00],
            ],
        ])->assertCreated()
            ->assertJsonPath('data.customer_display_name', null);

        $operation = CommercialOperation::sole();
        expect($operation->customer_id)->toBeNull()
            ->and($operation->customer_display_name)->toBeNull();
    });

    test('sale rejects a registered customer with a manual display name', function () {
        createOperation([
            'type' => 'sale',
            'customer_id' => $this->customer->id,
            'customer_display_name' => 'Federico',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('customer_display_name');
    });

    test('sale rejects a customer from another store when creating a snapshot', function () {
        $otherCustomer = Customer::factory()->create(['store_id' => Store::factory()->create()->id]);

        createOperation([
            'type' => 'sale',
            'customer_id' => $otherCustomer->id,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('customer_id');
    });

    test('sale rejects a manual display name longer than 100 characters', function () {
        $spm = makePaymentMethodForStore($this->store);

        createOperation([
            'type' => 'sale',
            'customer_display_name' => str_repeat('a', 101),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 100.00],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('customer_display_name');
    });

    test('sale normalizes a whitespace-only display name to null', function () {
        $spm = makePaymentMethodForStore($this->store);

        createOperation([
            'type' => 'sale',
            'customer_display_name' => '   ',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 100.00],
            ],
        ])->assertCreated();

        expect(CommercialOperation::sole()->customer_display_name)->toBeNull();
    });

    test('order requires customer_id and requested_delivery_date', function () {
        $response = createOperation([
            'type' => 'order',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id', 'requested_delivery_date']);
    });

    test('manual display name does not replace the required customer for an order', function () {
        createOperation([
            'type' => 'order',
            'customer_display_name' => 'Federico',
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('customer_id');
    });

    test('order with a registered customer persists its display name snapshot', function () {
        $this->customer->update(['display_name' => 'Cliente Pedido']);

        createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertCreated();

        expect(CommercialOperation::sole()->customer_display_name)->toBe('Cliente Pedido');
    });

    test('customer display name snapshot remains after the customer is renamed or deleted', function () {
        $this->customer->update(['display_name' => 'Nombre Original']);

        createOperation([
            'type' => 'sale',
            'customer_id' => $this->customer->id,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ])->assertCreated();

        $operation = CommercialOperation::sole();
        $this->customer->update(['display_name' => 'Nombre Actualizado']);

        expect($operation->fresh()->customer_display_name)->toBe('Nombre Original');

        $this->customer->delete();

        expect($operation->fresh()->customer_id)->toBeNull()
            ->and($operation->fresh()->customer_display_name)->toBe('Nombre Original');
    });

    test('sale prohibits requested_delivery_date', function () {
        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['requested_delivery_date']);
    });

    test('sale with partial payment requires customer_id', function () {
        $spm = makePaymentMethodForStore($this->store);

        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 50.00],
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);
    });

    test('sale with full payment does not require customer_id', function () {
        $spm = makePaymentMethodForStore($this->store);

        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 200.00],
            ],
        ]);

        $response->assertStatus(201);
    });

    test('order always requires customer_id', function () {
        $response = createOperation([
            'type' => 'order',
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);
    });
});

describe('POST /api/v1/store/operations - Payments', function () {
    test('cash payment is linked to open session and increments expected amount', function () {
        $method = PaymentMethod::factory()->create(['code' => 'cash', 'is_active' => true]);
        $spm = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id, 'payment_method_id' => $method->id,
        ]);
        createOperation([
            'type' => 'sale',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['store_payment_method_id' => $spm->id, 'amount' => 100]],
        ])->assertCreated();

        $payment = OperationPayment::sole();
        expect($payment->cash_session_id)->toBe($this->cashSession->id)
            ->and($payment->registered_by)->toBe($this->user->id)
            ->and($payment->payment_details['origin'])->toBe('pos_sale')
            ->and((float) $this->cashSession->fresh()->expected_amount)->toBe(1100.0);
    });

    test('non cash order deposit is linked without incrementing expected amount', function () {
        $method = PaymentMethod::factory()->create(['code' => 'transfer', 'is_active' => true]);
        $spm = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id, 'payment_method_id' => $method->id,
        ]);
        createOperation([
            'type' => 'order', 'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100]],
            'payments' => [['store_payment_method_id' => $spm->id, 'amount' => 50]],
        ])->assertCreated();

        expect(OperationPayment::sole()->cash_session_id)->toBe($this->cashSession->id)
            ->and(OperationPayment::sole()->payment_details['origin'])->toBe('order_deposit')
            ->and((float) $this->cashSession->fresh()->expected_amount)->toBe(1000.0);
    });

    test('payment requires open cash session but order without payment does not', function () {
        $this->cashSession->update(['status' => 'closed', 'closed_at' => now()]);
        $spm = makePaymentMethodForStore($this->store);
        createOperation([
            'type' => 'sale', 'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['store_payment_method_id' => $spm->id, 'amount' => 100]],
        ])->assertUnprocessable()->assertJsonValidationErrors('cash_session');

        createOperation([
            'type' => 'order', 'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100]],
            'payments' => [],
        ])->assertCreated();
    });

    test('initial payment rejects stale and pending cash sessions', function (array $sessionState) {
        if (($sessionState['business_date'] ?? null) === 'previous-business-day') {
            $sessionState['business_date'] = \Carbon\CarbonImmutable::parse(
                app(CashBusinessDateService::class)->currentForStore($this->store)
            )->subDay()->toDateString();
        }

        $this->cashSession->update($sessionState);
        $spm = makePaymentMethodForStore($this->store);

        createOperation([
            'type' => 'sale',
            'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['store_payment_method_id' => $spm->id, 'amount' => 100]],
        ])->assertUnprocessable()->assertJsonValidationErrors('cash_session');
    })->with([
        'stale open' => [['business_date' => 'previous-business-day']],
        'pending reconciliation' => [[
            'status' => 'pending_reconciliation',
            'declared_amount' => 1000,
            'submitted_at' => now(),
        ]],
    ]);

    test('store payment method rules apply to initial payments', function () {
        $method = PaymentMethod::factory()->create(['code' => 'transfer', 'is_active' => true]);
        $spm = StorePaymentMethod::factory()->create([
            'store_id' => $this->store->id,
            'payment_method_id' => $method->id,
            'is_enabled' => true,
            'requires_reference' => true,
        ]);
        createOperation([
            'type' => 'sale', 'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['store_payment_method_id' => $spm->id, 'amount' => 100]],
        ])->assertUnprocessable()->assertJsonValidationErrors('reference');

        $spm->update(['requires_reference' => false, 'is_enabled' => false]);
        createOperation([
            'type' => 'sale', 'customer_id' => $this->customer->id,
            'items' => [['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100]],
            'payments' => [['store_payment_method_id' => $spm->id, 'amount' => 100]],
        ])->assertUnprocessable();
    });

    test('payment exceeds total returns 422', function () {
        $spm = makePaymentMethodForStore($this->store);

        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 150.00],
            ],
            'customer_id' => $this->customer->id,
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['payments']);
    });

    test('zero payment is allowed for sale', function () {
        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
            'customer_id' => $this->customer->id,
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect($operation->payments()->count())->toBe(0);
    });

    test('zero payment is allowed for order', function () {
        $response = createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect($operation->payments()->count())->toBe(0);
    });

    test('partial payment is allowed for sale', function () {
        $spm = makePaymentMethodForStore($this->store);

        $response = createOperation([
            'type' => 'sale',
            'customer_id' => $this->customer->id,
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 50.00],
            ],
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect((float) $operation->total)->toBe(200.00);
    });
});

describe('POST /api/v1/store/operations - Totals', function () {
    test('totals match sum of items', function () {
        $spm = makePaymentMethodForStore($this->store);

        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 2, 'price' => 100.00],
            ],
            'payments' => [
                ['store_payment_method_id' => $spm->id, 'amount' => 200.00],
            ],
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect((float) $operation->subtotal)->toBe(200.00);
        expect((float) $operation->total)->toBe(200.00);
    });

    test('sale is created with status confirmed', function () {
        $response = createOperation([
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
            'customer_id' => $this->customer->id,
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect($operation->status)->toBe('confirmed');
    });

    test('order is created with status open', function () {
        $response = createOperation([
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect($operation->status)->toBe('open');
    });

    test('status is never accepted from payload', function () {
        $response = createOperation([
            'type' => 'sale',
            'status' => 'open',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
            'customer_id' => $this->customer->id,
        ]);

        $response->assertStatus(201);

        $operation = CommercialOperation::first();
        expect($operation->status)->toBe('confirmed');
    });

    test('unauthenticated request returns 401', function () {
        $response = $this->postJson('/api/v1/store/operations', [
            'type' => 'sale',
            'items' => [
                ['product_id' => $this->product->id, 'quantity' => 1, 'price' => 100.00],
            ],
            'payments' => [],
        ]);

        $response->assertStatus(401);
    });
});

describe('POS and orders authorization boundaries', function () {
    test('a POS-only employee cannot read or create orders through generic operations', function () {
        $order = createOperationForStore($this->store, ['type' => 'order']);
        $cashier = User::factory()->create(['store_id' => $this->store->id]);
        $cashier->assignRole('STORE_USER');
        $cashier->givePermissionTo(['pos.view', 'pos.create']);

        $this->actingAs($cashier, 'sanctum')->getJson('/api/v1/store/operations')
            ->assertOk()
            ->assertJsonMissing(['id' => $order->id]);
        $this->actingAs($cashier, 'sanctum')->getJson("/api/v1/store/operations/{$order->id}")
            ->assertForbidden();
        $this->actingAs($cashier, 'sanctum')->postJson('/api/v1/store/operations', [
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'payments' => [],
        ])->assertForbidden();
    });

    test('an order creator cannot create sales or collect an initial payment without collect permission', function () {
        $user = User::factory()->create(['store_id' => $this->store->id]);
        $user->assignRole('STORE_USER');
        $user->givePermissionTo('orders.create');
        $orderPayload = [
            'type' => 'order',
            'customer_id' => $this->customer->id,
            'requested_delivery_date' => now()->addDay()->format('Y-m-d'),
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ];

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/store/operations', $orderPayload + ['payments' => []])
            ->assertCreated();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/store/operations', [
            'type' => 'sale', 'items' => [['product_id' => $this->product->id, 'quantity' => 1]], 'payments' => [],
        ])->assertForbidden();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/store/operations', $orderPayload + [
            'payments' => [['store_payment_method_id' => makePaymentMethodForStore($this->store)->id, 'amount' => 1]],
        ])->assertForbidden();
    });
});
