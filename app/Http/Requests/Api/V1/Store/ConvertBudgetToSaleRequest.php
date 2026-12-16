<?php

namespace App\Http\Requests\Api\V1\Store;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

class ConvertBudgetToSaleRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $payments = $this->input('payments');

        if (is_array($payments)) {
            $this->merge([
                'payments' => array_map(function ($payment) {
                    if (is_array($payment) && array_key_exists('amount', $payment)) {
                        $payment['amount'] = (string) $payment['amount'];
                    }

                    return $payment;
                }, $payments),
            ]);
        }
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $storeId = $this->user()->store_id;

        return [
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.store_payment_method_id' => [
                'required',
                'uuid',
                Rule::exists('store_payment_methods', 'id')->where(
                    fn ($query) => $query->where('store_id', $storeId)
                ),
            ],
            'payments.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01'],
            'payments.*.reference' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'status' => 'error', 'message' => 'Error de validación.', 'data' => null, 'errors' => $validator->errors(),
        ], 422));
    }
}
