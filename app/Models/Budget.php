<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class Budget extends Model
{
    use HasFactory, HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_CONVERTED = 'converted';

    public const STATUS_CANCELLED = 'cancelled';

    public const CONVERSION_TYPES = ['order', 'sale'];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'store_id', 'budget_number', 'status', 'converted_operation_id',
        'converted_revision_id', 'conversion_type', 'converted_at', 'converted_by',
    ];

    protected function casts(): array
    {
        return ['converted_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (self $budget) => $budget->id ??= (string) Str::uuid());
        static::saving(function (self $budget): void {
            if (! in_array($budget->status, [self::STATUS_DRAFT, self::STATUS_ISSUED, self::STATUS_CONVERTED, self::STATUS_CANCELLED], true)) {
                throw new InvalidArgumentException('El estado del presupuesto no es válido.');
            }

            if ($budget->conversion_type !== null && ! in_array($budget->conversion_type, self::CONVERSION_TYPES, true)) {
                throw new InvalidArgumentException('El tipo de conversión del presupuesto no es válido.');
            }
        });
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function revisions(): HasMany
    {
        return $this->hasMany(BudgetRevision::class);
    }

    public function currentRevision(): HasOne
    {
        return $this->hasOne(BudgetRevision::class)->where('is_current', true);
    }

    public function currentIssuedRevision(): HasOne
    {
        return $this->hasOne(BudgetRevision::class)
            ->where('is_current', true)
            ->where('status', BudgetRevision::STATUS_ISSUED);
    }

    public function events(): HasMany
    {
        return $this->hasMany(BudgetEvent::class);
    }

    public function convertedOperation(): BelongsTo
    {
        return $this->belongsTo(CommercialOperation::class, 'converted_operation_id');
    }

    public function convertedRevision(): BelongsTo
    {
        return $this->belongsTo(BudgetRevision::class, 'converted_revision_id');
    }

    public function convertedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'converted_by');
    }

    public function scopeForStore(Builder $query, string $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }

    /**
     * Allocates a stable commercial identity under the store-specific counter lock.
     * Callers creating a budget should invoke this inside their encompassing transaction.
     */
    public static function generateNumber(string $storeId): string
    {
        return DB::transaction(function () use ($storeId): string {
            $counter = BudgetCounter::where('store_id', $storeId)->lockForUpdate()->first();

            if (! $counter) {
                try {
                    $counter = BudgetCounter::create(['store_id' => $storeId, 'last_number' => 0]);
                } catch (\Illuminate\Database\QueryException $exception) {
                    if (($exception->errorInfo[1] ?? null) !== 1062) {
                        throw $exception;
                    }

                    $counter = BudgetCounter::where('store_id', $storeId)->lockForUpdate()->firstOrFail();
                }
            }

            $counter->increment('last_number');

            return 'PRES-'.str_pad((string) $counter->last_number, 6, '0', STR_PAD_LEFT);
        });
    }
}
