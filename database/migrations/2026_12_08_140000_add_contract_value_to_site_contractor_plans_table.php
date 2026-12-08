<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracted value (net, fara TVA) of a subcontractor on a project, so the
 * invoices received can be compared against it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_contractor_plans', function (Blueprint $table) {
            $table->decimal('contract_value', 14, 2)->nullable()->after('contract_status');
        });
    }

    public function down(): void
    {
        Schema::table('site_contractor_plans', function (Blueprint $table) {
            $table->dropColumn('contract_value');
        });
    }
};
