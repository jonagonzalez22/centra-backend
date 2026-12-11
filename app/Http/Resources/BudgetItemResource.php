<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'product_id' => $this->product_id, 'product_name' => $this->product_name_snapshot, 'product_sku' => $this->product_sku_snapshot, 'quantity' => $this->quantity, 'measurement_unit' => ['code' => $this->measurement_unit_code_snapshot, 'symbol' => $this->measurement_unit_symbol_snapshot], 'sale_quantity_step' => $this->sale_quantity_step_snapshot, 'unit_price' => $this->unit_price, 'price_list_id' => $this->price_list_id, 'price_list_name' => $this->price_list_name_snapshot, 'discount_percentage' => $this->discount_percentage, 'discount_amount' => $this->discount_amount, 'subtotal' => $this->subtotal, 'tax_amount' => $this->tax_amount, 'line_total' => $this->line_total];
    }
}
