<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Composite keys make every cross-store reference below database-enforced.
        Schema::table('customers', fn (Blueprint $table) => $table->unique(['store_id', 'id'], 'customers_store_id_id_unique'));
        Schema::table('products', fn (Blueprint $table) => $table->unique(['store_id', 'id'], 'products_store_id_id_unique'));
        Schema::table('price_lists', fn (Blueprint $table) => $table->unique(['store_id', 'id'], 'price_lists_store_id_id_unique'));
        Schema::table('users', fn (Blueprint $table) => $table->unique(['store_id', 'id'], 'users_store_id_id_unique'));
        Schema::table('commercial_operations', fn (Blueprint $table) => $table->unique(['store_id', 'id'], 'commercial_operations_store_id_id_unique'));

        Schema::create('budget_counters', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_id');
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->restrictOnDelete();
            $table->unique('store_id');
        });

        Schema::create('budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_id');
            $table->string('budget_number', 20);
            $table->string('status', 20)->default('draft');
            $table->uuid('converted_operation_id')->nullable();
            $table->uuid('converted_revision_id')->nullable();
            $table->string('conversion_type', 20)->nullable();
            $table->timestamp('converted_at')->nullable();
            $table->uuid('converted_by')->nullable();
            $table->timestamps();

            $table->foreign('store_id')->references('id')->on('stores')->restrictOnDelete();
            $table->unique(['store_id', 'id'], 'budgets_store_id_id_unique');
            $table->unique(['store_id', 'budget_number']);
            $table->unique('converted_operation_id');
            $table->index(['store_id', 'status']);
        });

        Schema::create('budget_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_id');
            $table->uuid('budget_id');
            $table->unsignedInteger('revision_number');
            $table->string('status', 20)->default('draft');
            $table->boolean('is_current')->default(false);
            // MySQL unique indexes allow many NULL values. This generated key is
            // therefore populated only for the current revision, allowing any
            // number of historical false rows and exactly one current row.
            $table->string('current_budget_id', 36)
                ->storedAs('case when `is_current` = 1 then `budget_id` else null end');
            $table->uuid('customer_id')->nullable();
            $table->string('customer_display_name_snapshot', 255)->nullable();
            $table->string('occasional_customer_name', 255)->nullable();
            $table->string('occasional_customer_phone', 100)->nullable();
            $table->text('notes')->nullable();
            $table->text('terms_snapshot')->nullable();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->timestamp('issued_at')->nullable();
            $table->date('valid_until')->nullable();
            $table->uuid('created_by');
            $table->uuid('updated_by')->nullable();
            $table->timestamps();

            $table->foreign(['store_id', 'budget_id'], 'budget_revisions_budget_store_foreign')
                ->references(['store_id', 'id'])->on('budgets')->restrictOnDelete();
            $table->foreign(['store_id', 'customer_id'], 'budget_revisions_customer_store_foreign')
                ->references(['store_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['store_id', 'created_by'], 'budget_revisions_creator_store_foreign')
                ->references(['store_id', 'id'])->on('users')->restrictOnDelete();
            $table->foreign(['store_id', 'updated_by'], 'budget_revisions_updater_store_foreign')
                ->references(['store_id', 'id'])->on('users')->restrictOnDelete();
            $table->unique(['budget_id', 'revision_number']);
            $table->unique('current_budget_id', 'budget_revisions_one_current_per_budget_unique');
            $table->unique(['store_id', 'id'], 'budget_revisions_store_id_id_unique');
            $table->unique(['store_id', 'budget_id', 'id'], 'budget_revisions_store_budget_id_unique');
            $table->index(['store_id', 'status']);
            $table->index(['store_id', 'valid_until']);
        });

        Schema::table('budgets', function (Blueprint $table) {
            $table->foreign(['store_id', 'converted_operation_id'], 'budgets_converted_operation_store_foreign')
                ->references(['store_id', 'id'])->on('commercial_operations')->restrictOnDelete();
            $table->foreign(['store_id', 'id', 'converted_revision_id'], 'budgets_converted_revision_store_foreign')
                ->references(['store_id', 'budget_id', 'id'])->on('budget_revisions')->restrictOnDelete();
            $table->foreign(['store_id', 'converted_by'], 'budgets_converter_store_foreign')
                ->references(['store_id', 'id'])->on('users')->restrictOnDelete();
        });

        Schema::create('budget_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_id');
            $table->uuid('budget_revision_id');
            $table->uuid('product_id');
            $table->uuid('price_list_id')->nullable();
            $table->string('product_name_snapshot', 255);
            $table->string('product_sku_snapshot', 100)->nullable();
            $table->string('measurement_unit_code_snapshot', 50);
            $table->string('measurement_unit_symbol_snapshot', 50);
            $table->decimal('sale_quantity_step_snapshot', 18, 4);
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_price', 12, 2);
            $table->string('price_list_name_snapshot', 100)->nullable();
            $table->decimal('discount_percentage', 5, 2)->default(0);
            $table->decimal('discount_amount', 12, 2)->default(0);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('line_total', 12, 2);
            $table->timestamps();

            $table->foreign(['store_id', 'budget_revision_id'], 'budget_items_revision_store_foreign')
                ->references(['store_id', 'id'])->on('budget_revisions')->restrictOnDelete();
            $table->foreign(['store_id', 'product_id'], 'budget_items_product_store_foreign')
                ->references(['store_id', 'id'])->on('products')->restrictOnDelete();
            $table->foreign(['store_id', 'price_list_id'], 'budget_items_price_list_store_foreign')
                ->references(['store_id', 'id'])->on('price_lists')->restrictOnDelete();
            $table->index(['budget_revision_id', 'product_id']);
        });

        Schema::create('budget_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('store_id');
            $table->uuid('budget_id');
            $table->uuid('budget_revision_id')->nullable();
            $table->string('event_type', 50);
            $table->json('metadata')->nullable();
            $table->uuid('user_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->foreign(['store_id', 'budget_id'], 'budget_events_budget_store_foreign')
                ->references(['store_id', 'id'])->on('budgets')->restrictOnDelete();
            $table->foreign(['store_id', 'budget_revision_id'], 'budget_events_revision_store_foreign')
                ->references(['store_id', 'id'])->on('budget_revisions')->restrictOnDelete();
            $table->foreign(['store_id', 'user_id'], 'budget_events_user_store_foreign')
                ->references(['store_id', 'id'])->on('users')->restrictOnDelete();
            $table->index(['store_id', 'budget_id', 'created_at']);
            $table->index(['store_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_events');
        Schema::dropIfExists('budget_items');

        Schema::table('budgets', function (Blueprint $table) {
            $table->dropForeign('budgets_converted_operation_store_foreign');
            $table->dropForeign('budgets_converted_revision_store_foreign');
            $table->dropForeign('budgets_converter_store_foreign');
        });
        Schema::dropIfExists('budget_revisions');
        Schema::dropIfExists('budgets');
        Schema::dropIfExists('budget_counters');

        Schema::table('commercial_operations', fn (Blueprint $table) => $table->dropUnique('commercial_operations_store_id_id_unique'));
        Schema::table('users', fn (Blueprint $table) => $table->dropUnique('users_store_id_id_unique'));
        Schema::table('price_lists', fn (Blueprint $table) => $table->dropUnique('price_lists_store_id_id_unique'));
        Schema::table('products', fn (Blueprint $table) => $table->dropUnique('products_store_id_id_unique'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropUnique('customers_store_id_id_unique'));
    }
};
