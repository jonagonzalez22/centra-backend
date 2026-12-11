<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetRevisionSummaryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'revision_number' => $this->revision_number,
            'status' => $this->status,
            'is_current' => $this->is_current,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'valid_until' => $this->valid_until?->format('Y-m-d'),
            'recipient' => [
                'customer_id' => $this->customer_id,
                'display_name_snapshot' => $this->customer_display_name_snapshot,
                'occasional_name' => $this->occasional_customer_name,
                'occasional_phone' => $this->occasional_customer_phone,
            ],
            'total' => $this->total,
        ];
    }
}
