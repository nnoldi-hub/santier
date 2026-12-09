<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Material stock on each site, as movements:
 * - receipt: from a material invoice line with a material (automatic;
 *   credit notes give negative receipts);
 * - consumption: bon de consum, per phase;
 * - return: back to the supplier or the warehouse;
 * - transfer_out / transfer_in: between sites (same transfer_group).
 *
 * quantity and amount_net are signed: stock = SUM(quantity).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('site_stock_movements')) {
            return;
        }

        Schema::create('site_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedBigInteger('phase_id')->nullable();
            $table->foreignId('material_id')->constrained('materials')->cascadeOnDelete();
            $table->string('unit', 30)->default('');
            $table->string('type', 20);
            $table->decimal('quantity', 14, 3);
            $table->decimal('unit_price', 14, 4)->nullable();
            $table->decimal('amount_net', 14, 2)->default(0);
            $table->date('moved_on');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->uuid('transfer_group')->nullable();
            $table->unsignedBigInteger('counterpart_project_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'project_id', 'material_id'], 'ssm_project_material_idx');
            $table->index(['source_type', 'source_id'], 'ssm_source_idx');
            $table->index('transfer_group', 'ssm_transfer_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_stock_movements');
    }
};
