<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Single cost ledger: one row per actual cost (material invoice, cost
 * document, timesheet entry), normalised to project, phase, category and
 * net amount. Every cost screen reads from here, so they always agree.
 *
 * Rows are kept in sync by model observers and can be rebuilt at any time
 * from the source records with `php artisan costs:rebuild-ledger`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cost_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->foreignId('phase_id')->nullable()->constrained('project_phases')->nullOnDelete();
            $table->string('category', 30);
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');
            $table->decimal('amount_net', 14, 2);
            $table->decimal('vat_amount', 14, 2)->nullable();
            $table->date('incurred_on')->nullable();
            $table->unsignedBigInteger('contractor_id')->nullable();
            $table->string('description')->nullable();
            $table->timestamps();

            $table->unique(['source_type', 'source_id']);
            $table->index(['tenant_id', 'project_id', 'phase_id']);
            $table->index(['project_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cost_entries');
    }
};
