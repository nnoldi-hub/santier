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
 *
 * Every step checks whether it already ran. The first version of this
 * migration stopped half way on MySQL (an index name longer than 64
 * characters) and MySQL does not roll back schema changes, so a re-run
 * must pick up where it stopped. Index names are explicit and short.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('suppliers', 'cui')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->string('cui', 20)->nullable()->after('name');
            });
        }
        if (! Schema::hasIndex('suppliers', 'suppliers_tenant_id_cui_index')) {
            Schema::table('suppliers', function (Blueprint $table) {
                $table->index(['tenant_id', 'cui'], 'suppliers_tenant_id_cui_index');
            });
        }

        Schema::table('material_invoices', function (Blueprint $table) {
            if (! Schema::hasColumn('material_invoices', 'source')) {
                $table->string('source', 20)->default('manual')->after('payment_status');
            }
            if (! Schema::hasColumn('material_invoices', 'supplier_cui')) {
                $table->string('supplier_cui', 20)->nullable()->after('supplier_name');
            }
            if (! Schema::hasColumn('material_invoices', 'currency')) {
                $table->string('currency', 3)->default('RON')->after('amount_total');
            }
            if (! Schema::hasColumn('material_invoices', 'original_file_path')) {
                $table->string('original_file_path')->nullable()->after('notes');
            }
        });
        if (! Schema::hasIndex('material_invoices', 'material_invoices_supplier_invoice_unique')) {
            Schema::table('material_invoices', function (Blueprint $table) {
                $table->unique(['tenant_id', 'supplier_cui', 'invoice_no'], 'material_invoices_supplier_invoice_unique');
            });
        }

        if (! Schema::hasTable('material_invoice_lines')) {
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
            });
        }
        // The first run may have created this index under Laravel's default name.
        if (! Schema::hasIndex('material_invoice_lines', 'mil_invoice_line_idx')
            && ! Schema::hasIndex('material_invoice_lines', 'material_invoice_lines_material_invoice_id_line_no_index')) {
            Schema::table('material_invoice_lines', function (Blueprint $table) {
                $table->index(['material_invoice_id', 'line_no'], 'mil_invoice_line_idx');
            });
        }

        if (! Schema::hasTable('supplier_product_mappings')) {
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
            });
        }
        if (! Schema::hasIndex('supplier_product_mappings', 'supplier_product_mappings_unique')) {
            Schema::table('supplier_product_mappings', function (Blueprint $table) {
                $table->unique(['tenant_id', 'supplier_cui', 'description_key'], 'supplier_product_mappings_unique');
            });
        }
        if (! Schema::hasIndex('supplier_product_mappings', 'spm_supplier_code_idx')) {
            Schema::table('supplier_product_mappings', function (Blueprint $table) {
                $table->index(['tenant_id', 'supplier_cui', 'supplier_code'], 'spm_supplier_code_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_product_mappings');
        Schema::dropIfExists('material_invoice_lines');

        if (Schema::hasIndex('material_invoices', 'material_invoices_supplier_invoice_unique')) {
            Schema::table('material_invoices', function (Blueprint $table) {
                $table->dropUnique('material_invoices_supplier_invoice_unique');
            });
        }

        foreach (['source', 'supplier_cui', 'currency', 'original_file_path'] as $column) {
            if (Schema::hasColumn('material_invoices', $column)) {
                Schema::table('material_invoices', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }

        if (Schema::hasIndex('suppliers', 'suppliers_tenant_id_cui_index')) {
            Schema::table('suppliers', fn (Blueprint $table) => $table->dropIndex('suppliers_tenant_id_cui_index'));
        }
        if (Schema::hasColumn('suppliers', 'cui')) {
            Schema::table('suppliers', fn (Blueprint $table) => $table->dropColumn('cui'));
        }
    }
};
