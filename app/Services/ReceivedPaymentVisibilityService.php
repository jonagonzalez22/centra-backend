<?php

namespace App\Services;

use App\Models\OperationPayment;
use App\Models\RouteStopCollection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ReceivedPaymentVisibilityService
{
    /**
     * Store isolation is always applied through the associated commercial operation.
     * Non-administrators then see only payments whose resolved collector is the actor.
     *
     * @return Builder<OperationPayment>
     */
    public function queryFor(User $actor): Builder
    {
        $query = OperationPayment::query()
            ->whereHas('operation', fn (Builder $operation) => $operation->forStore($actor->store_id));

        $this->applyActorOwnership($query, $actor);

        return $query;
    }

    public function findFor(User $actor, string $paymentId): ?OperationPayment
    {
        return $this->queryFor($actor)->find($paymentId);
    }

    /**
     * Apply ownership in SQL so counts, pagination and all caller filters use the authorized set.
     * A direct route link wins over a legacy route collection ID stored in payment_details.
     *
     * @param  Builder<OperationPayment>  $query
     */
    public function applyActorOwnership(Builder $query, User $actor): void
    {
        if ($actor->hasRole('STORE_ADMIN')) {
            return;
        }

        $query->where(function (Builder $scope) use ($actor): void {
            $scope->where(function (Builder $normalPayment) use ($actor): void {
                $normalPayment->where('operation_payments.registered_by', $actor->id)
                    ->whereDoesntHave('routeStopCollection')
                    ->whereNull('operation_payments.payment_details->route_stop_collection_id');
            })
                ->orWhereHas('routeStopCollection', fn (Builder $route) => $route
                    ->where('store_id', $actor->store_id)
                    ->where('declared_by', $actor->id))
                ->orWhere(function (Builder $legacyRoute) use ($actor): void {
                    $legacyRoute->whereDoesntHave('routeStopCollection')
                        ->whereIn(
                            'operation_payments.payment_details->route_stop_collection_id',
                            RouteStopCollection::query()
                                ->forStore($actor->store_id)
                                ->where('declared_by', $actor->id)
                                ->select('id')
                        );
                });
        });
    }

    /**
     * Resolve the optional "collected by" filter using the same precedence as ownership.
     *
     * @param  Builder<OperationPayment>  $query
     */
    public function applyCollectorFilter(Builder $query, string $collectorId, string $storeId): void
    {
        $query->where(function (Builder $scope) use ($collectorId, $storeId): void {
            $scope->where(function (Builder $normalPayment) use ($collectorId): void {
                $normalPayment->where('operation_payments.registered_by', $collectorId)
                    ->whereDoesntHave('routeStopCollection')
                    ->whereNull('operation_payments.payment_details->route_stop_collection_id');
            })
                ->orWhereHas('routeStopCollection', fn (Builder $route) => $route
                    ->where('store_id', $storeId)
                    ->where('declared_by', $collectorId))
                ->orWhere(function (Builder $legacyRoute) use ($collectorId, $storeId): void {
                    $legacyRoute->whereDoesntHave('routeStopCollection')
                        ->whereIn(
                            'operation_payments.payment_details->route_stop_collection_id',
                            RouteStopCollection::query()
                                ->forStore($storeId)
                                ->where('declared_by', $collectorId)
                                ->select('id')
                        );
                });
        });
    }

    /**
     * Lock any direct or legacy route collection links for payments being mutated.
     * Keys include payment IDs for direct links and collection IDs for legacy links.
     *
     * @param  Collection<int, OperationPayment>  $payments
     * @return Collection<string, RouteStopCollection>
     */
    public function lockRouteCollections(Collection $payments): Collection
    {
        $paymentIds = $payments->pluck('id');
        $legacyIds = $payments
            ->map(fn (OperationPayment $payment) => data_get($payment->payment_details, 'route_stop_collection_id'))
            ->filter()
            ->unique();

        if ($paymentIds->isEmpty() && $legacyIds->isEmpty()) {
            return collect();
        }

        $collections = RouteStopCollection::query()
            ->where(function (Builder $query) use ($paymentIds, $legacyIds): void {
                if ($paymentIds->isNotEmpty()) {
                    $query->whereIn('operation_payment_id', $paymentIds);
                }
                if ($legacyIds->isNotEmpty()) {
                    $method = $paymentIds->isNotEmpty() ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('id', $legacyIds);
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $indexed = collect();
        foreach ($collections as $collection) {
            if ($collection->operation_payment_id) {
                $indexed->put($collection->operation_payment_id, $collection);
            }
            $indexed->put($collection->id, $collection);
        }

        return $indexed;
    }

    public function routeCollectionForUpdate(OperationPayment $payment): ?RouteStopCollection
    {
        $direct = RouteStopCollection::query()
            ->where('operation_payment_id', $payment->id)
            ->lockForUpdate()
            ->first();

        if ($direct) {
            return $direct;
        }

        $legacyId = data_get($payment->payment_details, 'route_stop_collection_id');
        if (blank($legacyId)) {
            return null;
        }

        return RouteStopCollection::query()->whereKey($legacyId)->lockForUpdate()->first();
    }

    public function ownerIdFor(
        OperationPayment $payment,
        ?RouteStopCollection $routeCollection,
        string $storeId
    ): ?string {
        if ($routeCollection || filled(data_get($payment->payment_details, 'route_stop_collection_id'))) {
            if (! $routeCollection || $routeCollection->store_id !== $storeId) {
                return null;
            }

            return $routeCollection->declared_by;
        }

        return $payment->registered_by;
    }

    public function isOwnedBy(
        OperationPayment $payment,
        ?RouteStopCollection $routeCollection,
        User $actor
    ): bool {
        return $this->ownerIdFor($payment, $routeCollection, $actor->store_id) === $actor->id;
    }
}
