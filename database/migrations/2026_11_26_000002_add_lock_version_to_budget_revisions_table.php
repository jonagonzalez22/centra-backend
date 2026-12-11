<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_revisions', function (Blueprint $table) {
            $table->unsignedInteger('lock_version')->default(0)->after('is_current');
        });
    }

    public function down(): void
    {
        Schema::table('budget_revisions', function (Blueprint $table) {
            $table->dropColumn('lock_version');
        });
    }
};
