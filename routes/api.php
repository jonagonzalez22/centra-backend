<?php

use App\Http\Controllers\Api\V1\Admin\BusinessTypeController;
use App\Http\Controllers\Api\V1\Admin\DashboardController;
use App\Http\Controllers\Api\V1\Admin\FeatureController;
use App\Http\Controllers\Api\V1\Admin\PaymentMethodController as AdminPaymentMethodController;
use App\Http\Controllers\Api\V1\Admin\PermissionController;
use App\Http\Controllers\Api\V1\Admin\PlanController;
use App\Http\Controllers\Api\V1\Admin\RoleController;
use App\Http\Controllers\Api\V1\Admin\StoreController;
use App\Http\Controllers\Api\V1\Admin\UserController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CatalogsController;
use App\Http\Controllers\Api\V1\Driver\DriverExecutionController;
use App\Http\Controllers\Api\V1\Driver\DriverExtraSaleController;
use App\Http\Controllers\Api\V1\Driver\DriverRouteController;
use App\Http\Controllers\Api\V1\Driver\DriverStopController;
use App\Http\Controllers\Api\V1\GeocodingController;
use App\Http\Controllers\Api\V1\Store\BrandController;
use App\Http\Controllers\Api\V1\Store\BudgetController;
use App\Http\Controllers\Api\V1\Store\CashSessionController;
use App\Http\Controllers\Api\V1\Store\CategoryController;
use App\Http\Controllers\Api\V1\Store\CommercialOperationController;
use App\Http\Controllers\Api\V1\Store\CommercialProductCatalogController;
use App\Http\Controllers\Api\V1\Store\CommercialProductDetailController;
use App\Http\Controllers\Api\V1\Store\CustomerAddressController;
use App\Http\Controllers\Api\V1\Store\CustomerContactController;
use App\Http\Controllers\Api\V1\Store\CustomerController;
use App\Http\Controllers\Api\V1\Store\DriverController;
use App\Http\Controllers\Api\V1\Store\FinancialIncidentController;
use App\Http\Controllers\Api\V1\Store\GenerateSkuController;
use App\Http\Controllers\Api\V1\Store\InventoryController;
use App\Http\Controllers\Api\V1\Store\MeasurementUnitController;
use App\Http\Controllers\Api\V1\Store\OrderController;
use App\Http\Controllers\Api\V1\Store\OrderPaymentController;
use App\Http\Controllers\Api\V1\Store\PaymentMethodController as StorePaymentMethodController;
use App\Http\Controllers\Api\V1\Store\PermissionCatalogController;
use App\Http\Controllers\Api\V1\Store\PriceListController;
use App\Http\Controllers\Api\V1\Store\ProductController;
use App\Http\Controllers\Api\V1\Store\ProductSearchController;
use App\Http\Controllers\Api\V1\Store\PurchaseController;
use App\Http\Controllers\Api\V1\Store\PurchaseDocumentController;
use App\Http\Controllers\Api\V1\Store\PurchaseReceiptController;
use App\Http\Controllers\Api\V1\Store\ReceivedPaymentController;
use App\Http\Controllers\Api\V1\Store\RejectionReasonController;
use App\Http\Controllers\Api\V1\Store\ReportsAnalyticsController;
use App\Http\Controllers\Api\V1\Store\ReportsSummaryController;
use App\Http\Controllers\Api\V1\Store\RouteController;
use App\Http\Controllers\Api\V1\Store\SaleHistoryController;
use App\Http\Controllers\Api\V1\Store\StoreUserController;
use App\Http\Controllers\Api\V1\Store\StoreUserPermissionController;
use App\Http\Controllers\Api\V1\Store\SupplierController;
use App\Http\Controllers\Api\V1\Store\SupplierProductController;
use App\Http\Controllers\Api\V1\Store\VehicleCatalogController;
use App\Http\Controllers\Api\V1\Store\VehicleController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    Route::middleware('throttle:auth')->group(function () {
        Route::post('login', [AuthController::class, 'login']);
    });

    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
        Route::post('logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        // Geocoding is an auxiliary operation of customer-address editing. It
        // must not be available to drivers, backoffice users, or read-only users.
        Route::post('geocoding/search', [GeocodingController::class, 'search'])
            ->middleware([
                'role:STORE_ADMIN|STORE_USER',
                'feature:customers',
                'permission:customer_addresses.create|customer_addresses.edit',
                'throttle:geocoding',
            ])
            ->name('geocoding.search');
    });

    // Driver Execution API — authenticated drivers complete their assigned deliveries
    Route::middleware(['auth:sanctum', 'role:STORE_DRIVER', 'feature:deliveries'])->prefix('driver')->group(function () {
        Route::get('active-route', [DriverExecutionController::class, 'activeRoute']);
        Route::post('stops/{stop}/arrive', [DriverExecutionController::class, 'arrive']);
        Route::post('stops/{stop}/complete', [DriverExecutionController::class, 'complete']);
        Route::post('stops/{stop}/collection-preview', [DriverExecutionController::class, 'collectionPreview']);
        Route::get('routes/{route}/stops', [DriverRouteController::class, 'stops']);
        Route::get('stops/{stop}', [DriverStopController::class, 'show']);
        Route::get('routes/{route}/available-surplus', [DriverExtraSaleController::class, 'availableSurplus']);
        Route::post('stops/{stop}/extra-sales', [DriverExtraSaleController::class, 'addExtraSale']);
        Route::get('payment-methods', [DriverExecutionController::class, 'paymentMethods'])
            ->name('store.payment-methods.index');
        Route::get('rejection-reasons', [RejectionReasonController::class, 'index'])
            ->name('store.logistics.rejection-reasons.index');
    });

    Route::prefix('admin')
        ->middleware(['auth:sanctum', 'throttle:api'])
        ->group(function () {

            Route::middleware('role:SUPER_ADMIN|BACKOFFICE_USER')->group(function () {

                Route::get('dashboard', [DashboardController::class, '__invoke']);

                Route::get('stores/filter-options', [StoreController::class, 'filterOptions'])
                    ->middleware('permission:stores.view');

                Route::get('stores', [StoreController::class, 'index'])
                    ->middleware('permission:stores.view');

                Route::post('stores', [StoreController::class, 'store'])
                    ->middleware('permission:stores.create');

                Route::get('stores/{id}', [StoreController::class, 'show'])
                    ->middleware('permission:stores.view');

                Route::put('stores/{id}', [StoreController::class, 'update'])
                    ->middleware('permission:stores.edit');

                Route::delete('stores/{id}', [StoreController::class, 'destroy'])
                    ->middleware('permission:stores.delete');

                // Backoffice users can consult these global catalogs, but only
                // platform administrators may change them.
                Route::apiResource('business-types', BusinessTypeController::class)
                    ->only(['index', 'show']);

                Route::apiResource('features', FeatureController::class)
                    ->only(['index', 'show']);

                Route::get('payment-methods', [AdminPaymentMethodController::class, 'index'])
                    ->middleware('permission:payment_methods.view');
                Route::post('payment-methods', [AdminPaymentMethodController::class, 'store'])
                    ->middleware('permission:payment_methods.create');
                Route::get('payment-methods/{id}', [AdminPaymentMethodController::class, 'show'])
                    ->middleware('permission:payment_methods.view');
                Route::put('payment-methods/{id}', [AdminPaymentMethodController::class, 'update'])
                    ->middleware('permission:payment_methods.edit');
                Route::delete('payment-methods/{id}', [AdminPaymentMethodController::class, 'destroy'])
                    ->middleware('permission:payment_methods.delete');
            });

            Route::middleware('role:SUPER_ADMIN')->group(function () {
                Route::apiResource('business-types', BusinessTypeController::class)
                    ->only(['store', 'update', 'destroy']);

                Route::apiResource('features', FeatureController::class)
                    ->only(['store', 'update', 'destroy']);

                Route::apiResource('plans', PlanController::class);
                Route::post('plans/{plan}/sync-features', [PlanController::class, 'syncFeatures']);

                Route::apiResource('roles', RoleController::class);
                Route::post('roles/{role}/sync-permissions', [RoleController::class, 'syncPermissions']);
                Route::get('permissions', [PermissionController::class, 'index']);
            });

            Route::middleware('role:SUPER_ADMIN')->group(function () {
                Route::get('users/filter-options', [UserController::class, 'filterOptions']);
                Route::apiResource('users', UserController::class);
            });
        });

    Route::prefix('catalogs')
        ->middleware(['auth:sanctum', 'throttle:api'])
        ->group(function () {
            Route::get('document-types', [CatalogsController::class, 'documentTypes'])
                ->name('catalogs.document-types');
            Route::get('provinces', [CatalogsController::class, 'provinces'])
                ->name('catalogs.provinces');
            Route::get('provinces/{province}/localities', [CatalogsController::class, 'localities'])
                ->name('catalogs.provinces.localities');
        });

    Route::prefix('store')
        ->middleware(['auth:sanctum', 'throttle:api', 'role:STORE_ADMIN|STORE_USER'])
        ->group(function () {
            Route::middleware('feature:inventory')->group(function () {
                Route::get('products/category-options', [CategoryController::class, 'operationalOptions'])
                    ->middleware('permission:inventory.create|inventory.edit|inventory.view')
                    ->name('store.products.category-options');
                Route::get('categories', [CategoryController::class, 'index'])->middleware('permission:categories.view')->name('store.categories.index');
                Route::get('categories/{category}', [CategoryController::class, 'show'])->middleware('permission:categories.view')->name('store.categories.show');
                Route::post('categories', [CategoryController::class, 'store'])->middleware('permission:categories.create')->name('store.categories.store');
                Route::put('categories/{category}', [CategoryController::class, 'update'])->middleware('permission:categories.edit')->name('store.categories.update');
                Route::delete('categories/{category}', [CategoryController::class, 'destroy'])->middleware('permission:categories.delete')->name('store.categories.destroy');
            });
            Route::middleware('feature:inventory')->group(function () {
                Route::get('products/brand-options', [BrandController::class, 'operationalOptions'])
                    ->middleware('permission:inventory.create|inventory.edit|inventory.view')
                    ->name('store.products.brand-options');
                Route::get('brands', [BrandController::class, 'index'])->middleware('permission:brands.view')->name('store.brands.index');
                Route::get('brands/{brand}', [BrandController::class, 'show'])->middleware('permission:brands.view')->name('store.brands.show');
                Route::post('brands', [BrandController::class, 'store'])->middleware('permission:brands.create')->name('store.brands.store');
                Route::put('brands/{brand}', [BrandController::class, 'update'])->middleware('permission:brands.edit')->name('store.brands.update');
                Route::delete('brands/{brand}', [BrandController::class, 'destroy'])->middleware('permission:brands.delete')->name('store.brands.destroy');
            });
            Route::get('received-payments', [ReceivedPaymentController::class, 'index'])
                ->middleware('permission:payments.view')
                ->name('store.received-payments.index');
            Route::get('received-payments/filter-options', [ReceivedPaymentController::class, 'filterOptions'])
                ->middleware('permission:payments.view')
                ->name('store.received-payments.filter-options');
            Route::post('received-payments/{payment}/reverse', [ReceivedPaymentController::class, 'reverse'])
                ->middleware('permission:payments.reverse')
                ->name('store.received-payments.reverse');
            Route::middleware('feature:purchases')->group(function () {
                Route::get('purchases/supplier-options', [SupplierController::class, 'operationalOptions'])
                    ->middleware('permission:purchases.create|purchases.edit|suppliers.edit');
                Route::get('purchases/suppliers/{supplier}/products', [SupplierProductController::class, 'index'])
                    ->middleware('permission:purchases.create|purchases.edit');
                Route::get('purchases/suppliers/{supplier}/products/candidates', [SupplierProductController::class, 'candidates'])
                    ->middleware('permission:purchases.create|purchases.edit');
                Route::get('purchases', [PurchaseController::class, 'index'])->middleware('permission:purchases.view');
                Route::get('products/{product}/purchase-price-history', [ProductController::class, 'purchasePriceHistory'])->middleware('permission:purchases.view');
                Route::post('purchases', [PurchaseController::class, 'store'])->middleware('permission:purchases.create');
                Route::get('purchases/{purchase}', [PurchaseController::class, 'show'])->middleware('permission:purchases.view');
                Route::get('purchases/{purchase}/pdf', [PurchaseController::class, 'pdf'])->middleware('permission:purchases.view');
                Route::get('purchases/{purchase}/documents', [PurchaseDocumentController::class, 'index'])->middleware('permission:purchases.view');
                Route::post('purchases/{purchase}/documents', [PurchaseDocumentController::class, 'store'])->middleware('permission:purchases.edit');
                Route::put('purchases/{purchase}/documents/{document}', [PurchaseDocumentController::class, 'update'])->middleware('permission:purchases.edit');
                Route::delete('purchases/{purchase}/documents/{document}', [PurchaseDocumentController::class, 'destroy'])->middleware('permission:purchases.edit');
                Route::put('purchases/{purchase}', [PurchaseController::class, 'update'])->middleware('permission:purchases.edit');
                Route::post('purchases/{purchase}/order', [PurchaseController::class, 'order'])->middleware('permission:purchases.edit');
                Route::post('purchases/{purchase}/receipts', [PurchaseReceiptController::class, 'store'])->middleware('permission:purchases.receive');
                Route::post('purchases/{purchase}/close', [PurchaseController::class, 'close'])->middleware('permission:purchases.close');
                Route::post('purchases/{purchase}/cancel', [PurchaseController::class, 'cancel'])->middleware('permission:purchases.cancel');
                Route::get('suppliers', [SupplierController::class, 'index'])->middleware('permission:suppliers.view');
                Route::get('suppliers/{supplier}/products', [SupplierProductController::class, 'index'])->middleware('permission:suppliers.view');
                Route::post('suppliers/{supplier}/products', [SupplierProductController::class, 'store'])->middleware('permission:suppliers.edit');
                Route::get('suppliers/{supplier}/products/candidates', [SupplierProductController::class, 'candidates'])->middleware('permission:suppliers.view');
                Route::post('suppliers/{supplier}/products/bulk', [SupplierProductController::class, 'bulk'])->middleware('permission:suppliers.edit');
                Route::put('suppliers/{supplier}/products/{supplierProduct}', [SupplierProductController::class, 'update'])->middleware('permission:suppliers.edit');
                Route::delete('suppliers/{supplier}/products/{supplierProduct}', [SupplierProductController::class, 'destroy'])->middleware('permission:suppliers.edit');
                Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])->middleware('permission:suppliers.view');
                Route::post('suppliers', [SupplierController::class, 'store'])->middleware('permission:suppliers.create');
                Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])->middleware('permission:suppliers.edit');
                Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])->middleware('permission:suppliers.delete');
            });

            Route::get('inventory/movements', [InventoryController::class, 'index'])
                ->middleware(['feature:inventory', 'permission:inventory.view'])
                ->name('store.inventory.movements');
            Route::post('inventory/adjust', [InventoryController::class, 'adjust'])
                ->middleware('permission:inventory.adjust')
                ->name('store.inventory.adjust');

            Route::middleware('feature:inventory')->group(function () {
                Route::get('products', [ProductController::class, 'index'])->middleware('permission:inventory.view')->name('store.products.index');
                Route::get('products/search', [ProductSearchController::class, '__invoke'])
                    ->middleware('permission:inventory.view')
                    ->name('store.products.search');
                Route::get('products/generate-sku', [GenerateSkuController::class, '__invoke'])
                    ->middleware('permission:inventory.create')
                    ->name('store.products.generate-sku');
                Route::get('products/{product}', [ProductController::class, 'show'])->middleware('permission:inventory.view')->name('store.products.show');
                Route::post('products', [ProductController::class, 'store'])->middleware('permission:inventory.create')->name('store.products.store');
                Route::put('products/{product}', [ProductController::class, 'update'])->middleware('permission:inventory.edit')->name('store.products.update');
                Route::delete('products/{product}', [ProductController::class, 'destroy'])->middleware('permission:inventory.delete')->name('store.products.destroy');
            });
            Route::get('measurement-units', [MeasurementUnitController::class, 'index'])
                ->name('store.measurement-units.index');

            Route::get('permissions/catalog', [PermissionCatalogController::class, 'index'])->name('store.permissions.catalog');

            Route::middleware('feature:budgets')->prefix('budgets')->group(function () {
                Route::post('preview', [BudgetController::class, 'preview'])->middleware('permission:budgets.create|budgets.update');
                Route::get('', [BudgetController::class, 'index'])->middleware('permission:budgets.view');
                Route::post('', [BudgetController::class, 'store'])->middleware('permission:budgets.create');
                Route::get('{budget}/revisions', [BudgetController::class, 'revisions'])->middleware('permission:budgets.view');
                Route::get('{budget}/revisions/{revision}', [BudgetController::class, 'revision'])->middleware('permission:budgets.view');
                Route::get('{budget}', [BudgetController::class, 'show'])->middleware('permission:budgets.view');
                Route::put('{budget}', [BudgetController::class, 'update'])->middleware('permission:budgets.update');
                Route::post('{budget}/issue', [BudgetController::class, 'issue'])->middleware('permission:budgets.issue');
                Route::post('{budget}/convert', [BudgetController::class, 'convert'])
                    ->middleware(['feature:orders', 'permission:budgets.convert', 'permission:orders.create']);
                Route::post('{budget}/convert-to-sale', [BudgetController::class, 'convertToSale'])
                    ->middleware(['feature:pos', 'permission:budgets.convert', 'permission:pos.create']);
                Route::post('{budget}/revise', [BudgetController::class, 'revise'])->middleware('permission:budgets.update');
                Route::post('{budget}/abandon', [BudgetController::class, 'abandon'])->middleware('permission:budgets.update');
                Route::patch('{budget}/customer', [BudgetController::class, 'associateCustomer'])->middleware('permission:budgets.update');
                Route::post('{budget}/cancel', [BudgetController::class, 'cancel'])->middleware('permission:budgets.cancel');
            });

            Route::get('reports/summary', ReportsSummaryController::class)
                ->middleware('feature:reports')
                ->middleware('permission:reports.view')
                ->name('store.reports.summary');
            Route::get('reports/analytics', ReportsAnalyticsController::class)
                ->middleware('feature:reports')
                ->middleware('permission:reports.view')
                ->name('store.reports.analytics');

            Route::get('price-lists/active', [PriceListController::class, 'active'])
                ->middleware('permission:pos.view|orders.create|orders.edit')
                ->name('store.price-lists.active');

            Route::middleware('feature:pos')->group(function () {
                Route::get('price-lists', [PriceListController::class, 'index'])->middleware('permission:price_lists.view')->name('store.price-lists.index');
                Route::post('price-lists/export-data', [PriceListController::class, 'exportData'])->middleware('permission:price_lists.export')->name('store.price-lists.export-data');
                Route::get('price-lists/{price_list}', [PriceListController::class, 'show'])->middleware('permission:price_lists.view')->name('store.price-lists.show');
                Route::post('price-lists', [PriceListController::class, 'store'])->middleware('permission:price_lists.create')->name('store.price-lists.store');
                Route::put('price-lists/{price_list}', [PriceListController::class, 'update'])->middleware('permission:price_lists.edit')->name('store.price-lists.update');
                Route::delete('price-lists/{price_list}', [PriceListController::class, 'destroy'])->middleware('permission:price_lists.delete')->name('store.price-lists.destroy');
            });

            Route::middleware('feature:cash')->group(function () {
                Route::get('cash/current', [CashSessionController::class, 'current'])->name('store.cash.current');
                Route::get('cash/overview', [CashSessionController::class, 'overview'])->name('store.cash.overview');
                Route::get('cash/pending-reconciliation', [CashSessionController::class, 'pendingReconciliation'])->name('store.cash.pending-reconciliation');
                Route::post('cash/open', [CashSessionController::class, 'open'])->name('store.cash.open');
                Route::post('cash/{cashSession}/submit', [CashSessionController::class, 'submit'])->name('store.cash.submit');
                Route::get('cash/{cashSession}/reconciliation', [CashSessionController::class, 'reconciliation'])->name('store.cash.reconciliation');
                Route::get('cash/{cashSession}/reconciliation/payment-methods/{storePaymentMethod}/payments', [CashSessionController::class, 'reconciliationPayments'])->name('store.cash.reconciliation.payments');
                Route::post('cash/{cashSession}/close', [CashSessionController::class, 'close'])->name('store.cash.close');
            });

            Route::middleware('feature:financial_incidents')->prefix('financial-incidents')->group(function () {
                Route::get('', [FinancialIncidentController::class, 'index'])->middleware('permission:financial_incidents.view');
                Route::get('counters', [FinancialIncidentController::class, 'counters'])->middleware('permission:financial_incidents.view');
                Route::get('assignees', [FinancialIncidentController::class, 'assignees'])->middleware('permission:financial_incidents.view|financial_incidents.manage');
                Route::get('{sourceType}/{sourceId}', [FinancialIncidentController::class, 'show'])->middleware('permission:financial_incidents.view');
                Route::get('{sourceType}/{sourceId}/history', [FinancialIncidentController::class, 'history'])->middleware('permission:financial_incidents.view');
                Route::post('{sourceType}/{sourceId}/start-review', [FinancialIncidentController::class, 'startReview'])->middleware('permission:financial_incidents.view|financial_incidents.manage');
                Route::post('{sourceType}/{sourceId}/assign', [FinancialIncidentController::class, 'assign'])->middleware('permission:financial_incidents.view|financial_incidents.manage');
                Route::post('{sourceType}/{sourceId}/comments', [FinancialIncidentController::class, 'comment'])->middleware('permission:financial_incidents.view|financial_incidents.manage');
                Route::post('{sourceType}/{sourceId}/resolve', [FinancialIncidentController::class, 'resolve'])->middleware('permission:financial_incidents.view|financial_incidents.manage');
                Route::post('{sourceType}/{sourceId}/dismiss', [FinancialIncidentController::class, 'dismiss'])->middleware('permission:financial_incidents.view|financial_incidents.manage');
            });

            Route::middleware('feature:pos')->group(function () {
                Route::get('sales', [SaleHistoryController::class, 'index'])
                    ->middleware('permission:sales_history.view')
                    ->name('store.sales.index');
                Route::get('sales/{id}', [SaleHistoryController::class, 'show'])
                    ->middleware('permission:sales_history.view')
                    ->name('store.sales.show');
                Route::get('sales/{id}/receipt', [SaleHistoryController::class, 'receipt'])
                    ->middleware('permission:sales_history.print')
                    ->name('store.sales.receipt');
                Route::put('sales/{id}/cancel', [SaleHistoryController::class, 'cancel'])
                    ->middleware('permission:sales.cancel')
                    ->name('store.sales.cancel');
            });

            // Shared commercial catalogues are authorized by the operation the
            // caller can perform. They deliberately do not grant inventory,
            // customer or price-list administration.
            Route::get('operations/products/search', CommercialProductCatalogController::class)
                ->middleware('permission:pos.view|orders.create|orders.edit|budgets.create|budgets.update')
                ->name('store.operations.products.search');
            Route::get('operations/products/{id}', CommercialProductDetailController::class)
                ->middleware('permission:pos.view|orders.create|orders.edit|budgets.create|budgets.update')
                ->name('store.operations.products.show');
            Route::get('operations/payment-methods', [StorePaymentMethodController::class, 'commercialIndex'])
                ->middleware('permission:pos.create|orders.collect')
                ->name('store.operations.payment-methods.index');

            Route::middleware('feature:orders')->group(function () {
                Route::get('orders', [OrderController::class, 'index'])
                    ->middleware('permission:orders.view')
                    ->name('store.orders.index');
                Route::get('orders/{id}', [OrderController::class, 'show'])
                    ->middleware('permission:orders.view')
                    ->name('store.orders.show');
                Route::get('orders/{id}/share-message', [OrderController::class, 'shareMessage'])
                    ->middleware('permission:orders.view')
                    ->name('store.orders.share-message');
                Route::get('orders/{id}/editability', [OrderController::class, 'editability'])
                    ->middleware('permission:orders.edit')
                    ->name('store.orders.editability');
                Route::put('orders/{id}', [OrderController::class, 'update'])
                    ->middleware('permission:orders.edit')
                    ->name('store.orders.update-items');
                Route::post('orders/{id}/items', [OrderController::class, 'addItem'])
                    ->middleware('permission:orders.edit')
                    ->name('store.orders.items.store');
                Route::patch('orders/{id}/items/{item}', [OrderController::class, 'updateItemQuantity'])
                    ->middleware('permission:orders.edit')->name('store.orders.items.update');
                Route::delete('orders/{id}/items/{item}', [OrderController::class, 'deleteItem'])
                    ->middleware('permission:orders.edit')->name('store.orders.items.delete');
                Route::patch('orders/{id}/items/{item}/price-list', [OrderController::class, 'changeItemPriceList'])
                    ->middleware('permission:orders.edit')
                    ->name('store.orders.items.price-list.update');
                Route::post('orders/{order}/payments', [OrderPaymentController::class, 'store'])
                    ->middleware('permission:orders.collect')
                    ->name('store.orders.payments.store');
                Route::put('operations/{operation}/reschedule', [CommercialOperationController::class, 'reschedule'])
                    ->middleware('permission:orders.edit')
                    ->name('store.operations.reschedule');
                Route::put('operations/{operation}/cancel', [CommercialOperationController::class, 'cancel'])
                    ->middleware('permission:orders.cancel')
                    ->name('store.operations.cancel');
                Route::post('operations/{operation}/cancel-pending-delivery', [CommercialOperationController::class, 'cancelPendingDelivery'])
                    ->middleware('permission:orders.cancel')
                    ->name('store.operations.cancel-pending-delivery');
            });

            // Authorization for these generic endpoints is selected from the
            // persisted operation type inside the controller, never from a
            // client-supplied query parameter alone.
            Route::get('operations', [CommercialOperationController::class, 'index'])->name('store.operations.index');
            Route::get('operations/{operation}', [CommercialOperationController::class, 'show'])->name('store.operations.show');
            Route::get('operations/{operation}/receipt', [CommercialOperationController::class, 'receipt'])
                ->middleware(['feature:pos', 'permission:pos.view'])
                ->name('store.operations.receipt');
            Route::post('operations', [CommercialOperationController::class, 'store'])->name('store.operations.store');

            Route::middleware('feature:customers')->group(function () {
                // Commercial selection is intentionally separate from customer
                // administration: POS/order users do not gain customers.view.
                Route::get('operations/customers/search', [CustomerController::class, 'commercialSearch'])
                    ->middleware('permission:pos.view|orders.create|orders.edit')
                    ->name('store.operations.customers.search');

                Route::get('customers', [CustomerController::class, 'index'])->middleware('permission:customers.view')->name('store.customers.index');
                Route::get('customers/{customer}', [CustomerController::class, 'show'])->middleware('permission:customers.view')->name('store.customers.show');
                Route::post('customers', [CustomerController::class, 'store'])->middleware('permission:customers.create')->name('store.customers.store');
                Route::put('customers/{customer}', [CustomerController::class, 'update'])->middleware('permission:customers.edit')->name('store.customers.update');
                Route::delete('customers/{customer}', [CustomerController::class, 'destroy'])->middleware('permission:customers.delete')->name('store.customers.destroy');

                Route::get('customers/{customer}/addresses', [CustomerAddressController::class, 'index'])->middleware('permission:customer_addresses.view')->name('store.customers.addresses.index');
                Route::post('customers/{customer}/addresses', [CustomerAddressController::class, 'store'])->middleware('permission:customer_addresses.create')->name('store.customers.addresses.store');
                Route::get('customers/{customer}/addresses/{address}', [CustomerAddressController::class, 'show'])->middleware('permission:customer_addresses.view')->name('store.customers.addresses.show');
                Route::put('customers/{customer}/addresses/{address}', [CustomerAddressController::class, 'update'])->middleware('permission:customer_addresses.edit')->name('store.customers.addresses.update');
                Route::delete('customers/{customer}/addresses/{address}', [CustomerAddressController::class, 'destroy'])->middleware('permission:customer_addresses.delete')->name('store.customers.addresses.destroy');

                Route::get('customers/{customer}/contacts', [CustomerContactController::class, 'index'])->middleware('permission:customer_contacts.view')->name('store.customers.contacts.index');
                Route::post('customers/{customer}/contacts', [CustomerContactController::class, 'store'])->middleware('permission:customer_contacts.create')->name('store.customers.contacts.store');
                Route::get('customers/{customer}/contacts/{contact}', [CustomerContactController::class, 'show'])->middleware('permission:customer_contacts.view')->name('store.customers.contacts.show');
                Route::put('customers/{customer}/contacts/{contact}', [CustomerContactController::class, 'update'])->middleware('permission:customer_contacts.edit')->name('store.customers.contacts.update');
                Route::delete('customers/{customer}/contacts/{contact}', [CustomerContactController::class, 'destroy'])->middleware('permission:customer_contacts.delete')->name('store.customers.contacts.destroy');
            });

            Route::middleware(['role:STORE_ADMIN', 'feature:multi_user'])->group(function () {
                Route::get('users/filter-options', [StoreUserController::class, 'filterOptions'])->name('store.users.filter-options');
                Route::get('users', [StoreUserController::class, 'index'])->name('store.users.index');
                Route::get('users/{user}', [StoreUserController::class, 'show'])->name('store.users.show');
                Route::post('users', [StoreUserController::class, 'store'])->name('store.users.store');
                Route::put('users/{user}', [StoreUserController::class, 'update'])->name('store.users.update');
                Route::delete('users/{user}', [StoreUserController::class, 'destroy'])->name('store.users.destroy');

                Route::get('users/{user}/permissions', [StoreUserPermissionController::class, 'show'])->name('store.users.permissions.show');
                Route::post('users/{user}/permissions', [StoreUserPermissionController::class, 'update'])->name('store.users.permissions.update');
            });

            Route::middleware('feature:deliveries')->group(function () {
                // Rejection reasons — CRUD (global + store-specific)
                Route::get('logistics/rejection-reasons', [RejectionReasonController::class, 'index'])
                    ->name('store.logistics.rejection-reasons.index');
                Route::post('logistics/rejection-reasons', [RejectionReasonController::class, 'store'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.logistics.rejection-reasons.store');
                Route::put('logistics/rejection-reasons/{id}', [RejectionReasonController::class, 'update'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.logistics.rejection-reasons.update');
                Route::delete('logistics/rejection-reasons/{id}', [RejectionReasonController::class, 'destroy'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.logistics.rejection-reasons.destroy');

                // Catalog routes — MUST be before {vehicle} to avoid capture
                Route::get('vehicles/catalogs/types', [VehicleCatalogController::class, 'types'])
                    ->middleware('permission:vehicles.view')
                    ->name('store.vehicles.catalogs.types');
                Route::get('vehicles/catalogs/reasons', [VehicleCatalogController::class, 'reasons'])
                    ->middleware('permission:vehicles.view')
                    ->name('store.vehicles.catalogs.reasons');

                // Vehicle CRUD
                Route::get('vehicles', [VehicleController::class, 'index'])
                    ->middleware('permission:vehicles.view')
                    ->name('store.vehicles.index');
                Route::post('vehicles', [VehicleController::class, 'store'])
                    ->middleware('permission:vehicles.create')
                    ->name('store.vehicles.store');
                Route::get('vehicles/{vehicle}', [VehicleController::class, 'show'])
                    ->middleware('permission:vehicles.view')
                    ->name('store.vehicles.show');
                Route::put('vehicles/{vehicle}', [VehicleController::class, 'update'])
                    ->middleware('permission:vehicles.edit')
                    ->name('store.vehicles.update');
                Route::delete('vehicles/{vehicle}', [VehicleController::class, 'destroy'])
                    ->middleware('permission:vehicles.delete')
                    ->name('store.vehicles.destroy');
                Route::patch('vehicles/{vehicle}/toggle-active', [VehicleController::class, 'toggleActive'])
                    ->middleware('permission:vehicles.edit')
                    ->name('store.vehicles.toggle-active');

                // Driver listing
                Route::get('drivers', [DriverController::class, 'index'])
                    ->middleware('permission:drivers.view')
                    ->name('store.drivers.index');

                // Route Management — eligible-orders BEFORE parameterized routes
                Route::get('routes/eligible-orders', [RouteController::class, 'eligibleOrders'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.eligible-orders');
                Route::get('routes/eligible-orders/localities', [RouteController::class, 'eligibleOrderLocalities'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.eligible-orders.localities');

                Route::get('routes', [RouteController::class, 'index'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.index');

                Route::post('routes', [RouteController::class, 'store'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.store');

                Route::get('routes/{route}', [RouteController::class, 'show'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.show');

                Route::get('routes/{route}/map-geometry', [RouteController::class, 'mapGeometry'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.map-geometry');

                Route::put('routes/{route}', [RouteController::class, 'update'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.update');

                Route::post('routes/{route}/stops', [RouteController::class, 'addStop'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.stops.store');

                Route::delete('routes/{route}/stops/{stop}', [RouteController::class, 'removeStop'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.stops.destroy');

                Route::put('routes/{route}/stops/reorder', [RouteController::class, 'reorderStops'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.stops.reorder');

                Route::post('routes/{route}/plan', [RouteController::class, 'plan'])
                    ->middleware('permission:logistics.routes.plan')
                    ->name('store.routes.plan');

                Route::post('routes/{route}/revert', [RouteController::class, 'revert'])
                    ->middleware('permission:logistics.routes.revert')
                    ->name('store.routes.revert');

                Route::post('routes/{route}/cancel', [RouteController::class, 'cancel'])
                    ->middleware('permission:logistics.routes.cancel')
                    ->name('store.routes.cancel');

                Route::post('routes/{route}/recalculate', [RouteController::class, 'recalculate'])
                    ->middleware('permission:logistics.routes.plan')
                    ->name('store.routes.recalculate');

                Route::post('routes/{route}/optimize', [RouteController::class, 'optimize'])
                    ->middleware('permission:logistics.routes.plan')
                    ->name('store.routes.optimize');

                // Execution endpoints
                Route::post('routes/{route}/stops/{stop}/items', [RouteController::class, 'assignItems'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.stops.items.store');

                Route::get('routes/{route}/load-sheet', [RouteController::class, 'loadSheet'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.load-sheet');

                Route::post('routes/{route}/confirm-load', [RouteController::class, 'confirmLoad'])
                    ->middleware('permission:logistics.routes.load')
                    ->name('store.routes.confirm-load');

                Route::post('routes/{route}/adjust-items', [RouteController::class, 'adjustItems'])
                    ->middleware('permission:logistics.routes.load')
                    ->name('store.routes.adjust-items');

                Route::patch('route-stops/{stop}/notified', [RouteController::class, 'markStopNotified'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.route-stops.notified');

                Route::post('routes/{route}/bulk-load', [RouteController::class, 'bulkLoad'])
                    ->middleware('permission:logistics.routes.load')
                    ->name('store.routes.bulk-load');

                Route::post('routes/{route}/dispatch', [RouteController::class, 'dispatch'])
                    ->middleware('permission:logistics.routes.dispatch')
                    ->name('store.routes.dispatch');

                Route::post('routes/{route}/process-deliveries', [RouteController::class, 'processDeliveries'])
                    ->middleware('permission:logistics.routes.manage')
                    ->name('store.routes.process-deliveries');

                // Reconciliation endpoints
                Route::get('routes/{route}/reconciliation', [RouteController::class, 'reconciliation'])
                    ->middleware('permission:logistics.routes.view')
                    ->name('store.routes.reconciliation');

                Route::post('routes/{route}/collections/{collection}/verify', [RouteController::class, 'verifyCollection'])
                    ->middleware('permission:logistics.routes.reconcile')
                    ->name('store.routes.collections.verify');

                Route::post('routes/{route}/collection-groups/{storePaymentMethod}/verify', [RouteController::class, 'verifyCollectionGroup'])
                    ->middleware('permission:logistics.routes.reconcile')
                    ->name('store.routes.collection-groups.verify');

                Route::post('routes/{route}/collections/{collection}/reject', [RouteController::class, 'rejectCollection'])
                    ->middleware('permission:logistics.routes.reconcile')
                    ->name('store.routes.collections.reject');

                Route::post('routes/{route}/discrepancies', [RouteController::class, 'resolveDiscrepancy'])
                    ->middleware('permission:logistics.routes.reconcile')
                    ->name('store.routes.discrepancies.resolve');

                Route::post('routes/{route}/reconciliation/batch', [RouteController::class, 'resolveDiscrepanciesBatch'])
                    ->middleware('permission:logistics.routes.reconcile')
                    ->name('store.routes.reconciliation.batch');

                Route::post('routes/{route}/finalize-reconciliation', [RouteController::class, 'finalizeReconciliation'])
                    ->middleware('permission:logistics.routes.reconcile')
                    ->name('store.routes.finalize-reconciliation');
            });

            Route::middleware('feature:store_settings')->group(function () {
                Route::get('payment-methods', [StorePaymentMethodController::class, 'index'])
                    ->middleware('permission:store_payment_methods.view')
                    ->name('store.payment-methods.index');
                Route::patch('payment-methods/{paymentMethod}', [StorePaymentMethodController::class, 'update'])
                    ->middleware('permission:store_payment_methods.configure')
                    ->name('store.payment-methods.update');
            });
        });
});
