<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase "Documentatie si autorizare": the papers, studies, approvals and
 * fees needed before work can start, with what they cost.
 *
 * - project_phases.kind: 'documentation' marks that phase;
 * - cost_allocations.phase_kind: the shares of a split cost go on the phase
 *   of that kind in each project;
 * - permit_items: the checklist, for a project or for a whole site.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('project_phases', 'kind')) {
            Schema::table('project_phases', function (Blueprint $table) {
                $table->string('kind', 30)->nullable()->after('type');
            });
        }

        if (! Schema::hasColumn('cost_allocations', 'phase_kind')) {
            Schema::table('cost_allocations', function (Blueprint $table) {
                $table->string('phase_kind', 30)->nullable()->after('key_name');
            });
        }

        if (! Schema::hasTable('permit_items')) {
            Schema::create('permit_items', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('project_group_id')->nullable()->constrained('project_groups')->cascadeOnDelete();
                $table->string('name');
                $table->string('authority')->nullable();
                $table->string('status', 20)->default('todo');
                $table->boolean('required_before_start')->default(true);
                $table->date('submitted_on')->nullable();
                $table->date('obtained_on')->nullable();
                $table->date('expires_on')->nullable();
                $table->decimal('estimated_cost', 14, 2)->nullable();
                $table->string('document_no')->nullable();
                $table->string('cost_source_type')->nullable();
                $table->unsignedBigInteger('cost_source_id')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['tenant_id', 'project_id']);
                $table->index(['tenant_id', 'project_group_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('permit_items');

        if (Schema::hasColumn('cost_allocations', 'phase_kind')) {
            Schema::table('cost_allocations', function (Blueprint $table) {
                $table->dropColumn('phase_kind');
            });
        }

        if (Schema::hasColumn('project_phases', 'kind')) {
            Schema::table('project_phases', function (Blueprint $table) {
                $table->dropColumn('kind');
            });
        }
    }
};
