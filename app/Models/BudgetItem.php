<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use LogicException;

class BudgetItem extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'store_id', 'budget_revision_id', 'product_id', 'price_list_id', 'product_name_snapshot',
        'product_sku_snapshot', 'measurement_unit_code_snapshot', 'measurement_unit_symbol_snapshot',
        'sale_quantity_step_snapshot', 'quantity', 'unit_price', 'price_list_name_snapshot',
        'discount_percentage', 'discount_amount', 'subtotal', 'tax_amount', 'line_total',
    ];

    protected function casts(): array
    {
        return [
            'sale_quantity_step_snapshot' => 'decimal:4',
            'quantity' => 'decimal:4',
            'unit_price' => 'decimal:2',
            'discount_percentage' => 'decimal:2',
            'discount_amount' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'tax_amount' => 'decimal:2',
            'line_total' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $item) => $item->id ??= (string) Str::uuid());
        static::saving(fn (self $item) => $item->assertRevisionMutable());
        static::deleting(fn (self $item) => $item->assertRevisionMutable());
    }

    public function revision(): BelongsTo
    {
        return $this->belongsTo(BudgetRevision::class, 'budget_revision_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function priceList(): BelongsTo
    {
        return $this->belongsTo(PriceList::class);
    }

    public function scopeForStore(Builder $query, string $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }

    private function assertRevisionMutable(): void
    {
        $status = BudgetRevision::query()
            ->whereKey($this->budget_revision_id)
            ->value('status');

        if (in_array($status, [
            BudgetRevision::STATUS_ISSUED,
            BudgetRevision::STATUS_SUPERSEDED,
            BudgetRevision::STATUS_ABANDONED,
        ], true)) {
            throw new LogicException('No se pueden modificar ítems de una revisión histórica.');
        }
    }
}
