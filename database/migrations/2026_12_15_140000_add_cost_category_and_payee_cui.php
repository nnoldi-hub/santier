<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - material_invoices.cost_category: an invoice from the e-Factura import can
 *   be for services (topography, design), not only materials;
 * - expenses.payee_cui: the CUI of whoever was paid, for the accountant.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('material_invoices', 'cost_category')) {
            Schema::table('material_invoices', function (Blueprint $table) {
                $table->string('cost_category', 30)->default('materials')->after('source');
            });
        }

        if (! Schema::hasColumn('expenses', 'payee_cui')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->string('payee_cui', 20)->nullable()->after('payee');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('material_invoices', 'cost_category')) {
            Schema::table('material_invoices', function (Blueprint $table) {
                $table->dropColumn('cost_category');
            });
        }

        if (Schema::hasColumn('expenses', 'payee_cui')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->dropColumn('payee_cui');
            });
        }
    }
};
