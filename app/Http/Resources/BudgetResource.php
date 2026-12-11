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

        return ['id' => $this->id, 'budget_number' => $this->budget_number, 'status' => $this->status, 'converted_at' => $this->converted_at?->toIso8601String(), 'current_revision' => $current ? BudgetRevisionResource::make($current) : null, 'draft_revision' => $draft ? BudgetRevisionResource::make($draft) : null, 'available_actions' => ['update_draft' => $hasDraft && ! $isCancelledOrConverted && $user?->can('budgets.update'), 'issue' => $hasDraft && ! $isCancelledOrConverted && $user?->can('budgets.issue'), 'revise' => $this->status === 'issued' && ! $hasDraft && $user?->can('budgets.update'), 'abandon_revision' => $hasDraft && $this->status === 'issued' && $user?->can('budgets.update'), 'cancel' => ! $isCancelledOrConverted && $user?->can('budgets.cancel')], 'created_at' => $this->created_at?->toIso8601String(), 'updated_at' => $this->updated_at?->toIso8601String()];
    }
}
