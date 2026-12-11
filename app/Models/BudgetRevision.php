<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class BudgetRevision extends Model
{
    use HasFactory, HasUuids;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ISSUED = 'issued';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_ABANDONED = 'abandoned';

    private const IMMUTABLE_ISSUED_FIELDS = [
        'customer_display_name_snapshot', 'occasional_customer_name',
        'occasional_customer_phone', 'notes', 'terms_snapshot', 'subtotal', 'tax',
        'discount', 'total', 'issued_at', 'valid_until',
    ];

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'store_id', 'budget_id', 'revision_number', 'status', 'is_current', 'lock_version', 'customer_id',
        'customer_display_name_snapshot', 'occasional_customer_name', 'occasional_customer_phone',
        'notes', 'terms_snapshot', 'subtotal', 'tax', 'discount', 'total', 'issued_at',
        'valid_until', 'created_by', 'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_current' => 'boolean',
            'lock_version' => 'integer',
            'subtotal' => 'decimal:2',
            'tax' => 'decimal:2',
            'discount' => 'decimal:2',
            'total' => 'decimal:2',
            'issued_at' => 'datetime',
            'valid_until' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $revision): void {
            $revision->id ??= (string) Str::uuid();
        });

        static::updating(function (self $revision): void {
            if (! in_array($revision->status, [self::STATUS_DRAFT, self::STATUS_ISSUED, self::STATUS_SUPERSEDED, self::STATUS_ABANDONED], true)) {
                throw new InvalidArgumentException('El estado de la revisión no es válido.');
            }

            $originalStatus = $revision->getOriginal('status');
            if ($originalStatus === self::STATUS_ABANDONED) {
                throw new LogicException('Una revisión descartada es inmutable.');
            }

            if ($revision->status === self::STATUS_ABANDONED) {
                $allowed = ['status', 'updated_by', 'updated_at'];
                $changed = array_keys($revision->getDirty());

                if (array_diff($changed, $allowed) !== []) {
                    throw new LogicException('Al descartar una revisión no se pueden modificar sus datos comerciales.');
                }
            }

            if (! in_array($originalStatus, [self::STATUS_ISSUED, self::STATUS_SUPERSEDED], true)) {
                return;
            }

            if ($revision->isDirty('status')
                && ! ($originalStatus === self::STATUS_ISSUED && $revision->status === self::STATUS_SUPERSEDED)) {
                throw new LogicException('Una revisión emitida sólo puede pasar a histórica al emitir una nueva revisión.');
            }

            foreach (self::IMMUTABLE_ISSUED_FIELDS as $field) {
                if ($revision->isDirty($field)) {
                    throw new LogicException('Una revisión emitida es inmutable; creá una nueva revisión en borrador.');
                }
            }
        });

        static::creating(function (self $revision): void {
            if (! in_array($revision->status, [self::STATUS_DRAFT, self::STATUS_ISSUED, self::STATUS_SUPERSEDED, self::STATUS_ABANDONED], true)) {
                throw new InvalidArgumentException('El estado de la revisión no es válido.');
            }
        });
    }

    public function budget(): BelongsTo
    {
        return $this->belongsTo(Budget::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BudgetItem::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(BudgetEvent::class);
    }

    public function scopeForStore(Builder $query, string $storeId): Builder
    {
        return $query->where('store_id', $storeId);
    }

    public function scopeCurrent(Builder $query): Builder
    {
        return $query->where('is_current', true);
    }

    public function isExpired(?string $timezone = null): bool
    {
        if (! $this->valid_until) {
            return false;
        }

        $timezone ??= $this->store?->timezone ?: config('app.timezone', 'UTC');

        return CarbonImmutable::parse($this->valid_until->format('Y-m-d'), $timezone)
            ->lt(CarbonImmutable::now($timezone)->startOfDay());
    }

    public function isConvertible(?string $timezone = null): bool
    {
        return $this->status === self::STATUS_ISSUED
            && $this->is_current
            && ! $this->isExpired($timezone);
    }
}
