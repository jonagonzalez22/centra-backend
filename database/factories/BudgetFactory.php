<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\Store;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetFactory extends Factory
{
    protected $model = Budget::class;

    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'budget_number' => 'PRES-'.$this->faker->unique()->numerify('######'),
            'status' => Budget::STATUS_DRAFT,
        ];
    }

    public function forStore(Store $store): static
    {
        return $this->state(fn (): array => ['store_id' => $store->id]);
    }
}
