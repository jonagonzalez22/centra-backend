<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class BudgetCounter extends Model
{
    use HasFactory, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['store_id', 'last_number'];

    protected $casts = ['last_number' => 'integer'];

    protected static function booted(): void
    {
        static::creating(fn (self $counter) => $counter->id ??= (string) Str::uuid());
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
