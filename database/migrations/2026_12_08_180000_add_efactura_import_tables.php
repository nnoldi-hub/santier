<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * e-Factura import:
 * - suppliers get a CUI, so an imported invoice finds its supplier;
 * - material invoices remember where they came from and keep the original file;
 * - invoices get lines (a real invoice has many);
 * - supplier product names/codes are mapped to the app's materials, learning
 *   from every confirmed import.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('cui', 20)->nullable()->after('name');
            $table->index(['tenant_id', 'cui']);
        });

        Schema::table('material_invoices', function (Blueprint $table) {
            $table->string('source', 20)->default('manual')->after('payment_status');
            $table->string('supplier_cui', 20)->nullable()->after('supplier_name');
            $table->string('currency', 3)->default('RON')->after('amount_total');
            $table->string('original_file_path')->nullable()->after('notes');
            $table->unique(['tenant_id', 'supplier_cui', 'invoice_no'], 'material_invoices_supplier_invoice_unique');
        });

        Schema::create('material_invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('material_invoice_id')->constrained('material_invoices')->cascadeOnDelete();
            $table->foreignId('material_id')->nullable()->constrained('materials')->nullOnDelete();
            $table->unsignedInteger('line_no')->default(1);
            $table->string('supplier_code', 100)->nullable();
            $table->string('description');
            $table->decimal('quantity', 14, 3)->default(0);
            $table->string('unit', 20)->nullable();
            $table->decimal('unit_price', 14, 4)->default(0);
            $table->decimal('amount_net', 14, 2)->default(0);
            $table->decimal('vat_pct', 5, 2)->nullable();
            $table->timestamps();

            $table->index(['material_invoice_id', 'line_no']);
        });

        Schema::create('supplier_product_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('supplier_cui', 20);
            $table->string('supplier_code', 100)->nullable();
            $table->string('description_key', 191);
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->unsignedInteger('times_confirmed')->default(1);
            $table->timestamp('last_confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'supplier_cui', 'description_key'], 'supplier_product_mappings_unique');
            $table->index(['tenant_id', 'supplier_cui', 'supplier_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_product_mappings');
        Schema::dropIfExists('material_invoice_lines');

        Schema::table('material_invoices', function (Blueprint $table) {
            $table->dropUnique('material_invoices_supplier_invoice_unique');
            $table->dropColumn(['source', 'supplier_cui', 'currency', 'original_file_path']);
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropIndex(['tenant_id', 'cui']);
            $table->dropColumn('cui');
        });
    }
};
