<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cost budget per project, broken down by phase and cost category.
 *
 * A project can have several budget versions (one per regeneration from an
 * accepted quote, or manual); exactly one is active and is what cost
 * tracking compares actual costs against. All amounts are net (fara TVA).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->string('source', 30)->default('accepted_quote');
            $table->foreignId('quote_id')->nullable()->constrained('quotes')->nullOnDelete();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'is_active']);
            $table->unique(['project_id', 'version']);
        });

        Schema::create('project_budget_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_budget_id')->constrained('project_budgets')->cascadeOnDelete();
            $table->foreignId('phase_id')->nullable()->constrained('project_phases')->nullOnDelete();
            $table->string('stage_name')->nullable();
            $table->string('category', 30);
            $table->string('description')->nullable();
            $table->decimal('amount', 14, 2)->default(0);
            $table->timestamps();

            $table->index(['project_budget_id', 'phase_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_budget_lines');
        Schema::dropIfExists('project_budgets');
    }
};
