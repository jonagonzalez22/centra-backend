<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\BudgetRevision;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetRevisionFactory extends Factory
{
    protected $model = BudgetRevision::class;

    public function definition(): array
    {
        return [
            'budget_id' => Budget::factory(),
            'store_id' => null,
            'revision_number' => 1,
            'status' => BudgetRevision::STATUS_DRAFT,
            'is_current' => true,
            'subtotal' => '0.00',
            'tax' => '0.00',
            'discount' => '0.00',
            'total' => '0.00',
            'created_by' => User::factory(),
        ];
    }

    public function forBudget(Budget $budget, User $user): static
    {
        return $this->state(fn (): array => [
            'budget_id' => $budget->id,
            'store_id' => $budget->store_id,
            'created_by' => $user->id,
        ]);
    }

    public function forCustomer(Customer $customer): static
    {
        return $this->state(fn (): array => [
            'customer_id' => $customer->id,
            'customer_display_name_snapshot' => $customer->display_name,
        ]);
    }
}
