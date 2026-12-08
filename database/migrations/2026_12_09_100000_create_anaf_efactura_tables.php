<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic download of received invoices from SPV (RO e-Factura).
 *
 * - anaf_connections: the OAuth tokens of an account (one per account; the
 *   token covers every CUI the certificate holder has SPV rights for).
 * - efactura_inbox_messages: the "FACTURA PRIMITA" messages listed by ANAF,
 *   with the downloaded ZIP and a short summary for the list page.
 *
 * Idempotent: MySQL DDL is not transactional, so a half-run migration must
 * be able to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('anaf_connections')) {
            Schema::create('anaf_connections', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('access_token');
                $table->text('refresh_token')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->text('last_error')->nullable();
                $table->timestamps();

                $table->unique('tenant_id', 'anaf_conn_tenant_uq');
            });
        }

        if (! Schema::hasTable('efactura_inbox_messages')) {
            Schema::create('efactura_inbox_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('anaf_id', 40);
                $table->string('upload_index', 40)->nullable();
                $table->string('cui', 20);
                $table->timestamp('anaf_created_at')->nullable();
                $table->string('status', 20)->default('pending');
                $table->string('file_path')->nullable();
                $table->string('supplier_cui', 20)->nullable();
                $table->string('supplier_name')->nullable();
                $table->string('invoice_no', 100)->nullable();
                $table->date('issue_date')->nullable();
                $table->decimal('total', 14, 2)->nullable();
                $table->string('currency', 3)->nullable();
                $table->string('document_type', 20)->nullable();
                $table->foreignId('material_invoice_id')->nullable()->constrained('material_invoices')->nullOnDelete();
                $table->text('error')->nullable();
                $table->timestamps();

                $table->unique(['tenant_id', 'anaf_id'], 'efim_tenant_anaf_uq');
                $table->index(['tenant_id', 'status'], 'efim_tenant_status_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('efactura_inbox_messages');
        Schema::dropIfExists('anaf_connections');
    }
};
