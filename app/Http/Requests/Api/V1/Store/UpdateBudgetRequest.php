<?php

namespace App\Http\Requests\Api\V1\Store;

class UpdateBudgetRequest extends StoreBudgetRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            'revision_lock_version' => ['required', 'integer', 'min:0'],
            'items' => ['sometimes', 'array'],
            'items.*.id' => ['nullable', 'uuid', 'distinct'],
        ]);
    }
}
