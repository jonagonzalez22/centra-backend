<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetRevisionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'revision_number' => $this->revision_number, 'status' => $this->status, 'is_current' => $this->is_current, 'lock_version' => $this->lock_version, 'is_expired' => $this->isExpired(), 'is_convertible' => $this->isConvertible(), 'issued_at' => $this->issued_at?->toIso8601String(), 'valid_until' => $this->valid_until?->format('Y-m-d'), 'updated_at' => $this->updated_at?->toIso8601String(), 'recipient' => ['customer_id' => $this->customer_id, 'display_name_snapshot' => $this->customer_display_name_snapshot, 'occasional_name' => $this->occasional_customer_name, 'occasional_phone' => $this->occasional_customer_phone], 'notes' => $this->notes, 'terms' => $this->terms_snapshot, 'subtotal' => $this->subtotal, 'tax' => $this->tax, 'discount' => $this->discount, 'total' => $this->total, 'items' => BudgetItemResource::collection($this->whenLoaded('items'))];
    }
}
