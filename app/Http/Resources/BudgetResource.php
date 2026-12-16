<?php

namespace App\Http\Resources;

use App\Models\BudgetRevision;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $current = $this->whenLoaded('currentRevision');
        $draft = $this->whenLoaded('revisions') ? $this->revisions->firstWhere('status', BudgetRevision::STATUS_DRAFT) : null;
        $hasDraft = $draft !== null;
        $isCancelledOrConverted = in_array($this->status, ['cancelled', 'converted'], true);
        $user = $request->user();
        $convertedOperation = $this->resource->relationLoaded('convertedOperation')
            ? $this->resource->convertedOperation
            : null;
        $convertedRevision = $this->resource->relationLoaded('convertedRevision')
            ? $this->resource->convertedRevision
            : null;
        $canConvert = $this->status === 'issued' && ! $hasDraft && $current && $current->isConvertible()
          && (bool) $current->customer_id && $user?->can('budgets.convert') && $user?->can('orders.create')
          && $user?->store?->hasFeature('budgets') && $user?->store?->hasFeature('orders');

        return ['id' => $this->id, 'budget_number' => $this->budget_number, 'status' => $this->status, 'converted_at' => $this->converted_at?->toIso8601String(), 'converted_operation_id' => $this->converted_operation_id, 'converted_revision_id' => $this->converted_revision_id, 'conversion_type' => $this->conversion_type, 'converted_order' => $convertedOperation && $convertedOperation->store_id === $this->store_id && $convertedOperation->type === 'order' ? ['id' => $convertedOperation->id, 'operation_number' => $convertedOperation->operation_number] : null, 'converted_sale' => $convertedOperation && $convertedOperation->store_id === $this->store_id && $convertedOperation->type === 'sale' ? ['id' => $convertedOperation->id, 'operation_number' => $convertedOperation->operation_number] : null, 'converted_revision' => $convertedRevision && $convertedRevision->store_id === $this->store_id ? ['id' => $convertedRevision->id, 'revision_number' => $convertedRevision->revision_number] : null, 'current_revision' => $current ? BudgetRevisionResource::make($current) : null, 'draft_revision' => $draft ? BudgetRevisionResource::make($draft) : null, 'available_actions' => ['update_draft' => $hasDraft && ! $isCancelledOrConverted && $user?->can('budgets.update'), 'issue' => $hasDraft && ! $isCancelledOrConverted && $user?->can('budgets.issue'), 'revise' => $this->status === 'issued' && ! $hasDraft && $user?->can('budgets.update'), 'abandon_revision' => $hasDraft && $this->status === 'issued' && $user?->can('budgets.update'), 'cancel' => ! $isCancelledOrConverted && $user?->can('budgets.cancel'), 'convert' => $canConvert], 'created_at' => $this->created_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String()];
    }
}
