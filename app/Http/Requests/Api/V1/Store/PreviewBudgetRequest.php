<?php

namespace App\Http\Requests\Api\V1\Store;

class PreviewBudgetRequest extends StoreBudgetRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'budget_id' => ['nullable', 'uuid'],
        ]);
    }
}
