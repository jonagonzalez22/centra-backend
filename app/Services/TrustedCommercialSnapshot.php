<?php

namespace App\Services;

/**
 * Money and commercial lines read from an immutable, issued domain snapshot.
 *
 * This deliberately has no public request representation.  Only a domain
 * service can construct it after locking and validating an issued budget.
 */
final class TrustedCommercialSnapshot
{
    /**
     * @param  array<int, array<string, string|null>>  $items
     */
    public function __construct(
        public readonly array $items,
        public readonly string $subtotal,
        public readonly string $tax,
        public readonly string $discount,
        public readonly string $total,
    ) {}
}
