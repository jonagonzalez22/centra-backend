<?php

use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\DeliveryRoute;
use App\Models\Feature;
use App\Models\OperationPayment;
use App\Models\Plan;
use App\Models\RouteStop;
use App\Models\RouteStopCollection;
use App\Models\Store;
use App\Models\StorePaymentMethod;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ReceivedPaymentVisibilityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Role::create(['name' => 'STORE_ADMIN', 'guard_name' => 'web']);
    Role::create(['name' => 'STORE_USER', 'guard_name' => 'web']);
    Permission::create(['name' => 'payments.view', 'guard_name' => 'web']);

    $plan = Plan::factory()->create();
    $pos = Feature::firstOrCreate(['code' => 'pos'], ['name' => 'Punto de Venta']);
    $plan->features()->attach($pos->id);
    $this->store = Store::factory()->create(['plan_id' => $plan->id]);
    $this->user = User::factory()->create(['store_id' => $this->store->id]);
    $this->user->assignRole('STORE_ADMIN');
    $this->user->givePermissionTo('payments.view');
    $this->method = StorePaymentMethod::factory()->forStore($this->store)->create();
});

function receivedPaymentOperation(Store $store, array $attributes = []): CommercialOperation
{
    return CommercialOperation::factory()->forStore($store)->create(array_merge([
        'user_id' => User::factory()->create(['store_id' => $store->id])->id,
        'operation_number' => 'V-'.fake()->unique()->numerify('######'),
    ], $attributes));
}

function receivedPayment(CommercialOperation $operation, StorePaymentMethod $method, array $attributes = []): OperationPayment
{
    return OperationPayment::factory()->create(array_merge([
        'operation_id' => $operation->id,
        'store_payment_method_id' => $method->id,
        'registered_by' => null,
        'status' => 'active',
    ], $attributes));
}

test('lists POS, order deposit and manual collection payments with their normalized origins', function (): void {
    $sale = receivedPaymentOperation($this->store, ['operation_number' => 'V-000010']);
    $order = receivedPaymentOperation($this->store, ['type' => 'order', 'operation_number' => 'P-000022']);

    $cash = receivedPayment($sale, $this->method, ['amount' => 100, 'payment_details' => ['origin' => 'pos_sale']]);
    $transfer = receivedPayment($sale, $this->method, ['amount' => 200, 'payment_details' => ['origin' => 'pos_sale']]);
    $deposit = receivedPayment($order, $this->method, ['payment_details' => ['origin' => 'order_deposit']]);
    $manual = receivedPayment($order, $this->method, ['payment_details' => ['origin' => 'manual_collection'], 'registered_by' => $this->user->id]);

    $response = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?per_page=20');

    $response->assertOk()
        ->assertJsonPath('data.total', 4)
        ->assertJsonFragment(['id' => $cash->id, 'origin' => 'pos_sale'])
        ->assertJsonFragment(['id' => $transfer->id, 'origin' => 'pos_sale'])
        ->assertJsonFragment(['id' => $deposit->id, 'origin' => 'order_deposit'])
        ->assertJsonFragment(['id' => $manual->id, 'origin' => 'manual_collection'])
        ->assertJsonFragment(['operation_number' => 'V-000010'])
        ->assertJsonFragment(['operation_number' => 'P-000022']);
});

test('preserves cents in the received payment response', function (): void {
    $operation = receivedPaymentOperation($this->store, ['operation_number' => 'V-000031']);
    $payment = receivedPayment($operation, $this->method, [
        'amount' => 869.25,
        'payment_details' => ['origin' => 'pos_sale'],
    ]);

    $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/store/received-payments?per_page=20')
        ->assertOk()
        ->assertJsonFragment(['id' => $payment->id, 'amount' => 869.25]);
});

test('only verified route collections with an operation payment appear as route payments', function (): void {
    $operation = receivedPaymentOperation($this->store, ['type' => 'order']);
    $driver = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Chofer Ruta']);
    $declaredBy = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Declarante']);
    $verifiedBy = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Conciliador']);
    $route = DeliveryRoute::factory()->create([
        'store_id' => $this->store->id,
        'vehicle_id' => Vehicle::factory()->forStore($this->store),
        'driver_id' => $driver->id,
    ]);
    $stop = RouteStop::factory()->create(['route_id' => $route->id, 'order_id' => $operation->id]);
    $declared = RouteStopCollection::factory()->declared()->create([
        'store_id' => $this->store->id, 'route_stop_id' => $stop->id, 'commercial_operation_id' => $operation->id,
        'store_payment_method_id' => $this->method->id, 'declared_by' => $declaredBy->id, 'declared_at' => now()->subHour(),
    ]);
    $rejected = RouteStopCollection::factory()->create([
        'store_id' => $this->store->id, 'route_stop_id' => $stop->id, 'commercial_operation_id' => $operation->id,
        'store_payment_method_id' => $this->method->id, 'status' => 'rejected', 'declared_by' => $declaredBy->id,
        'declared_at' => now()->subHour(),
    ]);
    $payment = receivedPayment($operation, $this->method, ['payment_details' => ['route_stop_collection_id' => 'legacy-id']]);
    $verified = RouteStopCollection::factory()->create([
        'store_id' => $this->store->id, 'route_stop_id' => $stop->id, 'commercial_operation_id' => $operation->id,
        'store_payment_method_id' => $this->method->id, 'status' => 'verified', 'declared_by' => $declaredBy->id,
        'declared_at' => now()->subHour(), 'verified_by' => $verifiedBy->id, 'verified_at' => now(), 'operation_payment_id' => $payment->id,
    ]);

    $response = $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?origin=route_collection');

    $response->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.items.0.id', $payment->id)
        ->assertJsonPath('data.items.0.origin', 'route_collection')
        ->assertJsonPath('data.items.0.route.id', $route->id)
        ->assertJsonPath('data.items.0.route.route_stop_id', $stop->id)
        ->assertJsonPath('data.items.0.route.route_stop_collection_id', $verified->id)
        ->assertJsonPath('data.items.0.route.declared_by.id', $declaredBy->id)
        ->assertJsonPath('data.items.0.route.verified_by.id', $verifiedBy->id)
        ->assertJsonPath('data.items.0.route.driver.id', $driver->id)
        ->assertJsonMissing(['id' => $declared->id])
        ->assertJsonMissing(['id' => $rejected->id]);
});

test('includes reversed payments and supports all received payment filters', function (): void {
    $customer = Customer::factory()->create(['store_id' => $this->store->id, 'display_name' => 'Cliente Real']);
    $registeredBy = User::factory()->create(['store_id' => $this->store->id]);
    $operation = receivedPaymentOperation($this->store, ['customer_id' => $customer->id, 'operation_number' => 'P-000022']);
    $reversed = receivedPayment($operation, $this->method, [
        'reference' => 'transfer-001', 'registered_by' => $registeredBy->id, 'status' => 'reversed',
        'reversed_at' => now(), 'reversed_by' => $this->user->id, 'payment_details' => ['origin' => 'manual_collection'],
        'created_at' => now()->subDay(),
    ]);
    $fallbackOperation = receivedPaymentOperation($this->store, ['customer_display_name' => 'Mostrador Ana']);
    $fallback = receivedPayment($fallbackOperation, $this->method, ['payment_details' => ['origin' => 'pos_sale']]);
    $unknownOperation = receivedPaymentOperation($this->store);
    $unknown = receivedPayment($unknownOperation, $this->method, ['payment_details' => ['origin' => 'legacy']]);

    $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/store/received-payments?date_from='.now()->subDays(2)->format('Y-m-d').'&date_to='.now()->format('Y-m-d').'&operation_number=P-000022&customer=Cliente%20Real&store_payment_method_id='.$this->method->id.'&origin=manual_collection&status=reversed&collected_by='.$registeredBy->id)
        ->assertOk()
        ->assertJsonPath('data.total', 1)
        ->assertJsonPath('data.items.0.id', $reversed->id)
        ->assertJsonPath('data.items.0.reversed_by.id', $this->user->id)
        ->assertJsonPath('data.items.0.customer.id', $customer->id)
        ->assertJsonPath('data.items.0.customer.display_name', 'Cliente Real');

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?customer=Mostrador%20Ana')
        ->assertOk()->assertJsonPath('data.items.0.id', $fallback->id)
        ->assertJsonPath('data.items.0.customer.display_name', 'Mostrador Ana');

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?origin=unknown')
        ->assertOk()->assertJsonFragment(['id' => $unknown->id, 'origin' => 'unknown'])
        ->assertJsonPath('data.items.0.customer.id', null)
        ->assertJsonPath('data.items.0.customer.display_name', null);
});

test('paginates newest first and cannot expose another store payments', function (): void {
    $older = receivedPayment(receivedPaymentOperation($this->store), $this->method, ['created_at' => now()->subDay(), 'payment_details' => ['origin' => 'pos_sale']]);
    $newer = receivedPayment(receivedPaymentOperation($this->store), $this->method, ['created_at' => now(), 'payment_details' => ['origin' => 'pos_sale']]);
    $otherStore = Store::factory()->create();
    $otherMethod = StorePaymentMethod::factory()->forStore($otherStore)->create();
    $other = receivedPayment(receivedPaymentOperation($otherStore), $otherMethod, ['payment_details' => ['origin' => 'pos_sale']]);

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?per_page=1')
        ->assertOk()
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.per_page', 1)
        ->assertJsonPath('data.items.0.id', $newer->id)
        ->assertJsonMissing(['id' => $older->id])
        ->assertJsonMissing(['id' => $other->id]);
});

test('requires payments view permission', function (): void {
    $this->user->revokePermissionTo('payments.view');

    $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/store/received-payments')
        ->assertForbidden();
});

test('store user with payments view permission can consult received payments', function (): void {
    $viewer = User::factory()->create(['store_id' => $this->store->id]);
    $viewer->assignRole('STORE_USER');
    $viewer->givePermissionTo('payments.view');

    $this->actingAs($viewer, 'sanctum')
        ->getJson('/api/v1/store/received-payments')
        ->assertOk();
});

test('non administrators only see payments they registered, including their own reversed payments', function (): void {
    $userA = User::factory()->create(['store_id' => $this->store->id]);
    $userA->assignRole('STORE_USER');
    $userA->givePermissionTo('payments.view');
    $userB = User::factory()->create(['store_id' => $this->store->id]);
    $userB->assignRole('STORE_USER');
    $userB->givePermissionTo('payments.view');
    $userC = User::factory()->create(['store_id' => $this->store->id]);
    $userC->assignRole('STORE_USER');
    $userC->givePermissionTo('payments.view');

    $operationByA = receivedPaymentOperation($this->store, ['user_id' => $userA->id, 'type' => 'order']);
    $paymentB = receivedPayment($operationByA, $this->method, ['registered_by' => $userB->id, 'payment_details' => ['origin' => 'order_deposit']]);
    $paymentC = receivedPayment($operationByA, $this->method, ['registered_by' => $userC->id, 'payment_details' => ['origin' => 'manual_collection']]);
    $reversedB = receivedPayment($operationByA, $this->method, [
        'registered_by' => $userB->id,
        'status' => 'reversed',
        'reversed_by' => $userC->id,
        'reversed_at' => now(),
        'payment_details' => ['origin' => 'manual_collection'],
    ]);
    $unknownOwner = receivedPayment(receivedPaymentOperation($this->store), $this->method, ['registered_by' => null]);

    $this->actingAs($userB, 'sanctum')->getJson('/api/v1/store/received-payments?per_page=1&page=1')
        ->assertOk()
        ->assertJsonPath('data.total', 2)
        ->assertJsonPath('data.last_page', 2);
    $this->actingAs($userB, 'sanctum')->getJson('/api/v1/store/received-payments?per_page=20')
        ->assertOk()
        ->assertJsonFragment(['id' => $paymentB->id])
        ->assertJsonMissing(['id' => $paymentC->id])
        ->assertJsonMissing(['id' => $unknownOwner->id]);
    $this->actingAs($userB, 'sanctum')->getJson('/api/v1/store/received-payments?status=reversed')
        ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.id', $reversedB->id);
    $this->actingAs($userC, 'sanctum')->getJson('/api/v1/store/received-payments')
        ->assertOk()->assertJsonPath('data.total', 1)
        ->assertJsonMissing(['id' => $paymentB->id]);
    $this->actingAs($userA, 'sanctum')->getJson('/api/v1/store/received-payments')
        ->assertOk()->assertJsonPath('data.total', 0);

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?per_page=20')
        ->assertOk()->assertJsonPath('data.total', 4)
        ->assertJsonFragment(['id' => $paymentB->id])
        ->assertJsonFragment(['id' => $paymentC->id])
        ->assertJsonFragment(['id' => $unknownOwner->id]);
});

test('route collection declarant owns direct and legacy linked payments instead of registrar or verifier', function (): void {
    $registrar = User::factory()->create(['store_id' => $this->store->id]);
    $declarant = User::factory()->create(['store_id' => $this->store->id]);
    $verifier = User::factory()->create(['store_id' => $this->store->id]);
    foreach ([$registrar, $declarant, $verifier] as $actor) {
        $actor->assignRole('STORE_USER');
        $actor->givePermissionTo('payments.view');
    }
    $operation = receivedPaymentOperation($this->store, ['type' => 'order']);
    $route = DeliveryRoute::factory()->create(['store_id' => $this->store->id, 'vehicle_id' => Vehicle::factory()->forStore($this->store)]);
    $stop = RouteStop::factory()->create(['route_id' => $route->id, 'order_id' => $operation->id]);
    $direct = receivedPayment($operation, $this->method, ['registered_by' => $registrar->id]);
    RouteStopCollection::factory()->create([
        'store_id' => $this->store->id,
        'route_stop_id' => $stop->id,
        'commercial_operation_id' => $operation->id,
        'store_payment_method_id' => $this->method->id,
        'operation_payment_id' => $direct->id,
        'declared_by' => $declarant->id,
        'verified_by' => $verifier->id,
        'declared_at' => now(),
        'verified_at' => now(),
    ]);
    $legacyCollection = RouteStopCollection::factory()->create([
        'store_id' => $this->store->id,
        'route_stop_id' => $stop->id,
        'commercial_operation_id' => $operation->id,
        'store_payment_method_id' => $this->method->id,
        'declared_by' => $declarant->id,
        'verified_by' => $verifier->id,
        'declared_at' => now(),
        'verified_at' => now(),
    ]);
    $legacy = receivedPayment($operation, $this->method, [
        'registered_by' => $registrar->id,
        'payment_details' => ['route_stop_collection_id' => $legacyCollection->id],
    ]);

    $this->actingAs($registrar, 'sanctum')->getJson('/api/v1/store/received-payments')
        ->assertOk()->assertJsonPath('data.total', 0);
    $this->actingAs($declarant, 'sanctum')->getJson('/api/v1/store/received-payments?per_page=20')
        ->assertOk()->assertJsonPath('data.total', 2)
        ->assertJsonFragment(['id' => $direct->id])
        ->assertJsonFragment(['id' => $legacy->id]);
    $this->actingAs($verifier, 'sanctum')->getJson('/api/v1/store/received-payments')
        ->assertOk()->assertJsonPath('data.total', 0);
});

test('a linked route collection with no declarant never falls back to registered_by', function (): void {
    $actor = User::factory()->create(['store_id' => $this->store->id]);
    $payment = new OperationPayment([
        'registered_by' => $actor->id,
        'payment_details' => ['route_stop_collection_id' => 'historical-collection'],
    ]);
    $collection = new RouteStopCollection([
        'store_id' => $this->store->id,
        'declared_by' => null,
    ]);

    expect(app(ReceivedPaymentVisibilityService::class)->ownerIdFor($payment, $collection, $this->store->id))
        ->toBeNull()
        ->and(app(ReceivedPaymentVisibilityService::class)->isOwnedBy($payment, $collection, $actor))
        ->toBeFalse();
});

test('lists enabled and historically used payment methods only for the current store', function (): void {
    $enabled = StorePaymentMethod::factory()->forStore($this->store)->create(['custom_name' => 'Efectivo tienda']);
    $historic = StorePaymentMethod::factory()->forStore($this->store)->disabled()->create(['custom_name' => 'Mercado Pago']);
    $unused = StorePaymentMethod::factory()->forStore($this->store)->disabled()->create(['custom_name' => 'Sin uso']);
    $otherStore = Store::factory()->create();
    $otherMethod = StorePaymentMethod::factory()->forStore($otherStore)->disabled()->create(['custom_name' => 'Otra tienda']);

    receivedPayment(receivedPaymentOperation($this->store), $historic);
    receivedPayment(receivedPaymentOperation($otherStore), $otherMethod);

    $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/store/received-payments/filter-options')
        ->assertOk()
        ->assertJsonFragment(['id' => $enabled->id, 'name' => 'Efectivo tienda', 'is_enabled' => true])
        ->assertJsonFragment(['id' => $historic->id, 'name' => 'Mercado Pago', 'is_enabled' => false])
        ->assertJsonMissing(['id' => $unused->id])
        ->assertJsonMissing(['id' => $otherMethod->id]);
});

test('filter options require payments view permission', function (): void {
    $this->user->revokePermissionTo('payments.view');

    $this->actingAs($this->user, 'sanctum')
        ->getJson('/api/v1/store/received-payments/filter-options')
        ->assertForbidden();
});

test('filters normal payments by registrar and route payments only by declarant', function (): void {
    $sebastian = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Sebastian Rodriguez']);
    $hector = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Hector Videla']);
    $pos = receivedPayment(receivedPaymentOperation($this->store), $this->method, [
        'registered_by' => $sebastian->id, 'payment_details' => ['origin' => 'pos_sale'],
    ]);
    $manual = receivedPayment(receivedPaymentOperation($this->store), $this->method, [
        'registered_by' => $sebastian->id, 'payment_details' => ['origin' => 'manual_collection'],
    ]);
    $operation = receivedPaymentOperation($this->store);
    $routePayment = receivedPayment($operation, $this->method, [
        'registered_by' => $sebastian->id, 'payment_details' => ['route_stop_collection_id' => 'route-collection'],
    ]);
    $route = DeliveryRoute::factory()->create(['store_id' => $this->store->id, 'vehicle_id' => Vehicle::factory()->forStore($this->store)]);
    $stop = RouteStop::factory()->create(['route_id' => $route->id, 'order_id' => $operation->id]);
    RouteStopCollection::factory()->create([
        'store_id' => $this->store->id, 'route_stop_id' => $stop->id, 'commercial_operation_id' => $operation->id,
        'store_payment_method_id' => $this->method->id, 'operation_payment_id' => $routePayment->id,
        'declared_by' => $hector->id, 'declared_at' => now()->subHour(), 'verified_by' => $sebastian->id,
    ]);

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?collected_by='.$sebastian->id)
        ->assertOk()->assertJsonFragment(['id' => $pos->id])->assertJsonFragment(['id' => $manual->id])
        ->assertJsonMissing(['id' => $routePayment->id]);
    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments?collected_by='.$hector->id)
        ->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.id', $routePayment->id);
});

test('filter options expose only distinct historical collectors for the current store', function (): void {
    $sebastian = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Sebastian Rodriguez']);
    $hector = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Hector Videla', 'is_active' => false]);
    $verifier = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Only verifier']);
    receivedPayment(receivedPaymentOperation($this->store), $this->method, ['registered_by' => $sebastian->id]);
    $operation = receivedPaymentOperation($this->store);
    $routePayment = receivedPayment($operation, $this->method);
    $route = DeliveryRoute::factory()->create(['store_id' => $this->store->id, 'vehicle_id' => Vehicle::factory()->forStore($this->store)]);
    $stop = RouteStop::factory()->create(['route_id' => $route->id, 'order_id' => $operation->id]);
    RouteStopCollection::factory()->create(['store_id' => $this->store->id, 'route_stop_id' => $stop->id, 'commercial_operation_id' => $operation->id, 'store_payment_method_id' => $this->method->id, 'operation_payment_id' => $routePayment->id, 'declared_by' => $hector->id, 'declared_at' => now()->subHour(), 'verified_by' => $verifier->id]);
    $otherStore = Store::factory()->create();
    $otherMethod = StorePaymentMethod::factory()->forStore($otherStore)->create();
    $outsider = User::factory()->create(['store_id' => $otherStore->id, 'name' => 'Otra tienda']);
    receivedPayment(receivedPaymentOperation($otherStore), $otherMethod, ['registered_by' => $outsider->id]);

    $this->actingAs($this->user, 'sanctum')->getJson('/api/v1/store/received-payments/filter-options')
        ->assertOk()->assertJsonFragment(['id' => $sebastian->id, 'name' => 'Sebastian Rodriguez'])
        ->assertJsonFragment(['id' => $hector->id, 'name' => 'Hector Videla'])
        ->assertJsonMissing(['id' => $verifier->id])->assertJsonMissing(['id' => $outsider->id]);
});

test('non administrators receive no collector options while payment method options remain available', function (): void {
    $viewer = User::factory()->create(['store_id' => $this->store->id]);
    $viewer->assignRole('STORE_USER');
    $viewer->givePermissionTo('payments.view');
    $method = StorePaymentMethod::factory()->forStore($this->store)->create(['custom_name' => 'Método habilitado']);
    $other = User::factory()->create(['store_id' => $this->store->id, 'name' => 'Cobrador ajeno']);
    receivedPayment(receivedPaymentOperation($this->store), $method, ['registered_by' => $other->id]);

    $this->actingAs($viewer, 'sanctum')->getJson('/api/v1/store/received-payments/filter-options')
        ->assertOk()
        ->assertJsonPath('data.collectors', [])
        ->assertJsonFragment(['id' => $method->id, 'name' => 'Método habilitado', 'is_enabled' => true]);
});
