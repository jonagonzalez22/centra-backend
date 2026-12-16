<?php

namespace App\Http\Controllers\Api\V1\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\Store\ConvertBudgetRequest;
use App\Http\Requests\Api\V1\Store\ConvertBudgetToSaleRequest;
use App\Http\Requests\Api\V1\Store\PreviewBudgetRequest;
use App\Http\Requests\Api\V1\Store\StoreBudgetRequest;
use App\Http\Requests\Api\V1\Store\UpdateBudgetRequest;
use App\Http\Resources\BudgetResource;
use App\Http\Resources\BudgetRevisionResource;
use App\Http\Resources\BudgetRevisionSummaryResource;
use App\Http\Resources\CommercialOperationResource;
use App\Models\Budget;
use App\Services\BudgetConversionService;
use App\Services\BudgetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BudgetController extends Controller
{
    public function preview(PreviewBudgetRequest $r, BudgetService $s): JsonResponse
    {
        $budget = $r->filled('budget_id')
          ? Budget::forStore($r->user()->store_id)->findOrFail($r->string('budget_id')->toString())
          : null;

        return response()->json([
            'status' => 'success',
            'message' => 'Previsualización calculada exitosamente.',
            'data' => $s->preview($r->validated(), $r->user(), $budget),
            'errors' => null,
        ]);
    }

    private function loaded(Budget $budget): Budget
    {
        return $budget->load([
            'currentRevision.items',
            'convertedOperation:id,store_id,operation_number,type',
            'convertedRevision:id,store_id,revision_number',
            'revisions' => fn ($q) => $q->where('status', 'draft')->with('items'),
        ]);
    }

    public function index(Request $r): JsonResponse
    {
        $r->validate(['status' => ['nullable', 'string'], 'search' => ['nullable', 'string'], 'date_from' => ['nullable', 'date'], 'date_to' => ['nullable', 'date'], 'customer_id' => ['nullable', 'uuid'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $q = Budget::forStore($r->user()->store_id)->with(['currentRevision.items', 'revisions' => fn ($q) => $q->where('status', 'draft')->with('items')])->when($r->filled('status'), fn ($q) => $q->where('status', $r->status))->when($r->filled('search'), fn ($q) => $q->where('budget_number', 'like', '%'.$r->search.'%'))->when($r->filled('customer_id'), fn ($q) => $q->whereHas('revisions', fn ($x) => $x->where('customer_id', $r->customer_id)))->when($r->filled('date_from'), fn ($q) => $q->whereDate('created_at', '>=', $r->date_from))->when($r->filled('date_to'), fn ($q) => $q->whereDate('created_at', '<=', $r->date_to))->latest();
        $p = $q->paginate($r->integer('per_page', 15));

        return response()->json(['status' => 'success', 'message' => 'Presupuestos obtenidos exitosamente.', 'data' => ['items' => BudgetResource::collection($p->items()), 'total' => $p->total(), 'per_page' => $p->perPage(), 'current_page' => $p->currentPage(), 'last_page' => $p->lastPage()], 'errors' => null]);
    }

    public function store(StoreBudgetRequest $r, BudgetService $s): JsonResponse
    {
        $b = $s->create($r->validated(), $r->user());

        return response()->json(['status' => 'success', 'message' => 'Presupuesto creado exitosamente.', 'data' => BudgetResource::make($this->loaded($b)), 'errors' => null], 201);
    }

    public function show(Request $r, string $budget): JsonResponse
    {
        $b = $this->findForStore($r, $budget);
        if (! $b) {
            return $this->notFound('Presupuesto no encontrado.');
        }

        return response()->json(['status' => 'success', 'message' => 'Presupuesto obtenido exitosamente.', 'data' => BudgetResource::make($this->loaded($b)), 'errors' => null]);
    }

    public function revisions(Request $r, string $budget): JsonResponse
    {
        $r->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $b = $this->findForStore($r, $budget);
        if (! $b) {
            return $this->notFound('Presupuesto no encontrado.');
        }

        $p = $b->revisions()
            ->forStore($r->user()->store_id)
            ->orderByDesc('revision_number')
            ->paginate($r->integer('per_page', 15));

        return response()->json(['status' => 'success', 'message' => 'Historial de versiones obtenido exitosamente.', 'data' => ['items' => BudgetRevisionSummaryResource::collection($p->items()), 'total' => $p->total(), 'per_page' => $p->perPage(), 'current_page' => $p->currentPage(), 'last_page' => $p->lastPage()], 'errors' => null]);
    }

    public function revision(Request $r, string $budget, string $revision): JsonResponse
    {
        $b = $this->findForStore($r, $budget);
        if (! $b) {
            return $this->notFound('Presupuesto no encontrado.');
        }

        $version = $b->revisions()
            ->forStore($r->user()->store_id)
            ->whereKey($revision)
            ->with(['items', 'store'])
            ->first();
        if (! $version) {
            return $this->notFound('Versión no encontrada.');
        }

        return response()->json(['status' => 'success', 'message' => 'Versión obtenida exitosamente.', 'data' => BudgetRevisionResource::make($version), 'errors' => null]);
    }

    public function update(UpdateBudgetRequest $r, BudgetService $s, string $budget): JsonResponse
    {
        $b = $this->find($r, $budget);

        return $this->ok($s->updateDraft($b, $r->validated(), $r->user()), $r, 'Presupuesto actualizado exitosamente.');
    }

    public function issue(Request $r, BudgetService $s, string $budget): JsonResponse
    {
        $b = $this->find($r, $budget);

        return $this->ok($s->issue($b, $r->user()), $r, 'Presupuesto emitido exitosamente.');
    }

    public function revise(Request $r, BudgetService $s, string $budget): JsonResponse
    {
        $b = $this->find($r, $budget);

        return $this->ok($s->revise($b, $r->user()), $r, 'Borrador de revisión creado exitosamente.');
    }

    public function abandon(Request $r, BudgetService $s, string $budget): JsonResponse
    {
        $b = $this->find($r, $budget);

        return $this->ok($s->abandon($b, $r->user()), $r, 'Borrador de revisión abandonado exitosamente.');
    }

    public function cancel(Request $r, BudgetService $s, string $budget): JsonResponse
    {
        $b = $this->find($r, $budget);

        return $this->ok($s->cancel($b, $r->user()), $r, 'Presupuesto cancelado exitosamente.');
    }

    public function associateCustomer(Request $r, BudgetService $s, string $budget): JsonResponse
    {
        $r->validate(['customer_id' => ['required', 'uuid']]);
        $b = $this->find($r, $budget);

        return $this->ok($s->associateCustomer($b, $r->string('customer_id')->toString(), $r->user()), $r, 'Cliente asociado exitosamente.');
    }

    public function convert(ConvertBudgetRequest $r, BudgetConversionService $s, string $budget): JsonResponse
    {
        $result = $s->convert($budget, $r->validated('requested_delivery_date'), $r->user());
        $convertedBudget = $this->loaded($result['budget']);
        $operation = $result['operation']->load(['customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod'])
            ->loadSum('activePayments', 'amount');

        return response()->json([
            'status' => 'success',
            'message' => $result['already_converted'] ? 'El presupuesto ya había sido convertido.' : 'Presupuesto convertido en pedido exitosamente.',
            'data' => [
                'budget' => BudgetResource::make($convertedBudget),
                'operation' => CommercialOperationResource::make($operation),
                'order_number' => $operation->operation_number,
                'order_id' => $operation->id,
                'already_converted' => $result['already_converted'],
            ],
            'errors' => null,
        ], $result['already_converted'] ? 200 : 201);
    }

    public function convertToSale(ConvertBudgetToSaleRequest $r, BudgetConversionService $s, string $budget): JsonResponse
    {
        $result = $s->convertToSale($budget, $r->validated('payments'), $r->user());
        $convertedBudget = $this->loaded($result['budget']);
        $operation = $result['operation']->load(['customer.addresses.locality', 'user', 'items.product', 'payments.storePaymentMethod.paymentMethod'])
            ->loadSum('activePayments', 'amount');

        return response()->json([
            'status' => 'success',
            'message' => $result['already_converted'] ? 'El presupuesto ya había sido convertido en venta.' : 'Presupuesto convertido en venta exitosamente.',
            'data' => [
                'budget' => BudgetResource::make($convertedBudget),
                'operation' => CommercialOperationResource::make($operation),
                'sale_number' => $operation->operation_number,
                'sale_id' => $operation->id,
                'already_converted' => $result['already_converted'],
            ],
            'errors' => null,
        ], $result['already_converted'] ? 200 : 201);
    }

    private function find(Request $r, string $id): Budget
    {
        return Budget::forStore($r->user()->store_id)->findOrFail($id);
    }

    private function findForStore(Request $r, string $id): ?Budget
    {
        return Budget::forStore($r->user()->store_id)->find($id);
    }

    private function notFound(string $message): JsonResponse
    {
        return response()->json(['status' => 'error', 'message' => $message, 'data' => null, 'errors' => null], 404);
    }

    private function ok(Budget $b, Request $r, string $m): JsonResponse
    {
        return response()->json(['status' => 'success', 'message' => $m, 'data' => BudgetResource::make($this->loaded($b)), 'errors' => null]);
    }
}
