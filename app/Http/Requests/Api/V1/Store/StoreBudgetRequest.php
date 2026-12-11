<?php

namespace App\Http\Requests\Api\V1\Store;

use App\Http\Requests\Concerns\NormalizesDecimalQuantities;
use App\Rules\DecimalQuantity;
use Illuminate\Foundation\Http\FormRequest;

class StoreBudgetRequest extends FormRequest
{
    use NormalizesDecimalQuantities;

    protected function prepareForValidation(): void
    {
        $this->normalizeDecimalQuantities(['items.*.quantity']);
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['customer_id' => ['nullable', 'uuid'], 'occasional_customer_name' => ['nullable', 'string', 'max:255'], 'occasional_customer_phone' => ['nullable', 'string', 'max:100'], 'valid_until' => ['nullable', 'date_format:Y-m-d'], 'notes' => ['nullable', 'string'], 'terms' => ['nullable', 'string'], 'items' => ['nullable', 'array'], 'items.*.id' => ['nullable', 'uuid'], 'items.*.product_id' => ['nullable', 'uuid'], 'items.*.quantity' => ['required', DecimalQuantity::positive()], 'items.*.price_list_id' => ['nullable', 'uuid'], 'items.*.price_list_changed' => ['nullable', 'boolean']];
    }
}
