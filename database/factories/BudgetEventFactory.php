<?php

namespace Database\Factories;

use App\Models\Budget;
use App\Models\BudgetEvent;
use App\Models\BudgetRevision;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class BudgetEventFactory extends Factory
{
    protected $model = BudgetEvent::class;

    public function definition(): array
    {
        return [
            'budget_id' => Budget::factory(),
            'store_id' => null,
            'event_type' => 'created',
            'metadata' => null,
        ];
    }

    public function forBudget(Budget $budget, ?BudgetRevision $revision = null, ?User $user = null): static
    {
        return $this->state(fn (): array => [
            'store_id' => $budget->store_id,
            'budget_id' => $budget->id,
            'budget_revision_id' => $revision?->id,
            'user_id' => $user?->id,
        ]);
    }
}
