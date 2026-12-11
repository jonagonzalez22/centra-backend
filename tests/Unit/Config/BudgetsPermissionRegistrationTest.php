<?php

declare(strict_types=1);

test('budgets permissions are registered independently under the budgets feature', function () {
    $registry = require __DIR__.'/../../../config/permission_registry.php';
    $catalog = require __DIR__.'/../../../config/permissions_catalog.php';

    expect($registry['permissions']['budgets.override_expiration']['feature'])->toBe('budgets')
        ->and($registry['permissions']['budgets.override_expiration']['delegable'])->toBeTrue()
        ->and(collect($catalog['Presupuestos'])->pluck('name')->all())
        ->toContain(
            'budgets.view', 'budgets.create', 'budgets.update', 'budgets.issue',
            'budgets.cancel', 'budgets.convert', 'budgets.print', 'budgets.override_expiration'
        );
});
