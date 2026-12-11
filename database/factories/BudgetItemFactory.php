<?php

namespace Database\Factories;

use App\Models\BudgetItem;
use App\Models\BudgetRevision;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetItemFactory extends Factory
{
    protected $model = BudgetItem::class;

    public function definition(): array
    {
        return [
            'budget_revision_id' => BudgetRevision::factory(),
            'store_id' => null,
            'product_id' => Product::factory(),
            'product_name_snapshot' => $this->faker->words(3, true),
            'product_sku_snapshot' => $this->faker->bothify('SKU-####'),
            'measurement_unit_code_snapshot' => 'unit',
            'measurement_unit_symbol_snapshot' => 'unid.',
            'sale_quantity_step_snapshot' => '1.0000',
            'quantity' => '1.0000',
            'unit_price' => '100.00',
            'discount_percentage' => '0.00',
            'discount_amount' => '0.00',
            'subtotal' => '100.00',
            'tax_amount' => '0.00',
            'line_total' => '100.00',
        ];
    }

    public function forRevision(BudgetRevision $revision, Product $product): static
    {
        return $this->state(fn (): array => [
            'budget_revision_id' => $revision->id,
            'store_id' => $revision->store_id,
            'product_id' => $product->id,
            'product_name_snapshot' => $product->name,
            'product_sku_snapshot' => $product->sku,
        ]);
    }
}
