<?php

declare(strict_types=1);

use App\Http\Resources\CommercialOperationListResource;
use App\Http\Resources\CommercialOperationResource;
use App\Models\CommercialOperation;
use App\Models\Customer;
use App\Models\MeasurementUnit;
use App\Models\OperationItem;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(Tests\TestCase::class);
uses(RefreshDatabase::class);

describe('CommercialOperationResource', function () {
    test('returns requested_delivery_date from requested_delivery_date attribute', function () {
        $store = Store::factory()->create();
        $customer = Customer::factory()->create(['store_id' => $store->id]);
        $user = User::factory()->create(['store_id' => $store->id]);

        $operation = CommercialOperation::factory()->create([
            'store_id' => $store->id,
            'user_id' => $user->id,
            'customer_id' => $customer->id,
            'type' => 'order',
            'status' => 'open',
            'requested_delivery_date' => '2026-07-25',
        ]);

        $resource = CommercialOperationResource::make($operation);
        $data = $resource->toArray(new Request);

        expect($data)->toHaveKey('requested_delivery_date')
            ->and($data['requested_delivery_date'])->toBe('2026-07-25');
    });

    test('requested_delivery_date is null when requested_delivery_date is null', function () {
        $store = Store::factory()->create();
        $user = User::factory()->create(['store_id' => $store->id]);

        $operation = CommercialOperation::factory()->create([
            'store_id' => $store->id,
            'user_id' => $user->id,
            'type' => 'sale',
            'status' => 'confirmed',
            'requested_delivery_date' => null,
        ]);

        $resource = CommercialOperationResource::make($operation);
        $data = $resource->toArray(new Request);

        expect($data['requested_delivery_date'])->toBeNull();
    });

    test('omits zero quantity lines and combines equivalent current sale lines of the same product', function () {
        [$operation, $product] = commercialOperationWithProductItems([
            ['quantity' => 5, 'price' => 4800],
            ['quantity' => 3, 'price' => 4800],
            ['quantity' => 0, 'price' => 4800],
        ], 38400);
        $operation->update(['type' => 'sale']);
        $product->update([
            'stock_measurement_unit_id' => MeasurementUnit::query()->where('code', 'kg')->value('id'),
        ]);

        $data = CommercialOperationResource::make($operation->load('items.product.stockMeasurementUnit'))->toArray(new Request);

        expect($data['items'])->toHaveCount(1)
            ->and($data['items'][0]['id'])->toBe(OperationItem::where('operation_id', $operation->id)->orderBy('created_at')->firstOrFail()->id)
            ->and($data['items'][0]['product_id'])->toBe($product->id)
            ->and($data['items'][0]['quantity'])->toBe('8.0000')
            ->and($data['items'][0]['stock_measurement_unit']['symbol'])->toBe('kg')
            ->and($data['items'][0]['price'])->toBe(4800.0)
            ->and($data['items'][0]['subtotal'])->toBe(38400.0)
            ->and($data['total'])->toBe(38400.0);

        $listData = CommercialOperationListResource::make($operation->load('items'))->toArray(new Request);
        expect($listData['items_count'])->toBe(1);
    });

    test('preserves one response row per order item when physical snapshots differ', function () {
        [$operation, $product] = commercialOperationWithProductItems([
            ['quantity' => 2, 'price' => 4800],
            ['quantity' => 1, 'price' => 4800],
        ], 14400);
        $sourceA = Product::factory()->create(['store_id' => $operation->store_id]);
        $sourceB = Product::factory()->create(['store_id' => $operation->store_id]);
        $list = PriceList::factory()->create(['store_id' => $operation->store_id, 'name' => 'Histórica']);
        $lines = $operation->items()->orderBy('created_at')->orderBy('id')->get();
        $lines[0]->update([
            'stock_source_product_id' => $sourceA->id,
            'stock_consumption_quantity' => '2.0000',
            'discount_percentage' => '5.00',
            'discount_amount' => '480.00',
            'tax_amount' => '200.00',
        ]);
        $lines[1]->update([
            'stock_source_product_id' => $sourceB->id,
            'stock_consumption_quantity' => '3.0000',
            'price_list_id' => $list->id,
            'price_list_name' => $list->name,
            'discount_percentage' => '10.00',
            'discount_amount' => '480.00',
            'tax_amount' => '100.00',
        ]);
        $operation->update(['tax' => 300, 'discount' => 960, 'total' => 13740]);

        $data = CommercialOperationResource::make($operation->fresh()->load('items.product.stockMeasurementUnit'))
            ->toArray(new Request);

        expect($data['items'])->toHaveCount(2)
            ->and(collect($data['items'])->pluck('id')->sort()->values()->all())->toBe($lines->pluck('id')->sort()->values()->all())
            ->and(collect($data['items'])->pluck('product_id')->unique()->all())->toBe([$product->id])
            ->and(collect($data['items'])->pluck('quantity')->all())->toBe(['2.0000', '1.0000'])
            ->and(collect($data['items'])->pluck('price')->all())->toBe([4800.0, 4800.0])
            ->and(collect($data['items'])->pluck('subtotal')->all())->toBe([9600.0, 4800.0])
            ->and(collect($data['items'])->pluck('discount_percentage')->all())->toBe([5.0, 10.0])
            ->and(collect($data['items'])->pluck('discount_amount')->all())->toBe([480.0, 480.0])
            ->and(collect($data['items'])->pluck('tax_amount')->all())->toBe([200.0, 100.0])
            ->and(collect($data['items'])->pluck('price_list_id')->all())->toBe([null, $list->id])
            ->and($data['tax'])->toBe(300.0)
            ->and($data['discount'])->toBe(960.0)
            ->and($data['total'])->toBe(13740.0)
            ->and($operation->items()->orderBy('created_at')->orderBy('id')->pluck('stock_source_product_id')->all())->toBe([$sourceA->id, $sourceB->id]);
    });

    test('keeps lines with different commercial terms separate instead of exposing a false price', function () {
        [$operation] = commercialOperationWithProductItems([
            ['quantity' => 5, 'price' => 4800],
            ['quantity' => 3, 'price' => 5200],
        ], 39600);

        $data = CommercialOperationResource::make($operation->load('items.product.stockMeasurementUnit'))->toArray(new Request);

        expect($data['items'])->toHaveCount(2)
            ->and(collect($data['items'])->pluck('quantity')->all())->toBe(['5.0000', '3.0000'])
            ->and(collect($data['items'])->pluck('price')->all())->toBe([4800.0, 5200.0])
            ->and(collect($data['items'])->pluck('subtotal')->all())->toBe([24000.0, 15600.0])
            ->and($data['total'])->toBe(39600.0);

        $listData = CommercialOperationListResource::make($operation->load('items'))->toArray(new Request);
        expect($listData['items_count'])->toBe(1);
    });

    test('keeps common and a real zero percent price list as separate lines', function () {
        [$operation, $product] = commercialOperationWithProductItems([
            ['quantity' => 1, 'price' => 4800],
            ['quantity' => 1, 'price' => 4800],
        ], 9600);
        $list = PriceList::factory()->create(['store_id' => $operation->store_id, 'name' => 'Convenio', 'discount_percentage' => '0.00']);
        $listed = $operation->items()->orderBy('created_at')->get();
        $listed->last()->update(['price_list_id' => $list->id, 'price_list_name' => 'Convenio', 'discount_percentage' => '0.00']);

        $data = CommercialOperationResource::make($operation->fresh()->load('items.product.stockMeasurementUnit'))->toArray(new Request);

        expect($data['items'])->toHaveCount(2)
            ->and(collect($data['items'])->pluck('price_list_id')->all())->toContain(null, $list->id);
    });
});

function commercialOperationWithProductItems(array $items, float $total): array
{
    $store = Store::factory()->create();
    $customer = Customer::factory()->create(['store_id' => $store->id]);
    $user = User::factory()->create(['store_id' => $store->id]);
    $product = Product::factory()->create(['store_id' => $store->id, 'price' => 4800]);
    $operation = CommercialOperation::factory()->create([
        'store_id' => $store->id,
        'user_id' => $user->id,
        'customer_id' => $customer->id,
        'type' => 'order',
        'status' => 'open',
        'subtotal' => $total,
        'total' => $total,
    ]);

    foreach ($items as $item) {
        OperationItem::factory()->create([
            'operation_id' => $operation->id,
            'product_id' => $product->id,
            'product_name' => $product->name,
            'quantity' => $item['quantity'],
            'price' => $item['price'],
            'subtotal' => $item['quantity'] * $item['price'],
            'tax_amount' => 0,
            'discount_amount' => 0,
        ]);
    }

    return [$operation, $product];
}
