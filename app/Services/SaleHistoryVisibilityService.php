<?php

namespace App\Services;

use App\Models\CommercialOperation;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class SaleHistoryVisibilityService
{
    /**
     * @return Builder<CommercialOperation>
     */
    public function queryFor(User $actor): Builder
    {
        $query = CommercialOperation::forStore($actor->store_id)->byType('sale');

        if (! $actor->hasRole('STORE_ADMIN')) {
            $query->where('user_id', $actor->id);
        }

        return $query;
    }

    public function findFor(User $actor, string $id, array $with = []): ?CommercialOperation
    {
        return $this->queryFor($actor)
            ->with($with)
            ->find($id);
    }
}
