<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sites made of several cost centres (e.g. 11 halls), with allocation keys
 * for the costs they share:
 *
 * - project_groups + projects.project_group_id: the site and its halls;
 * - allocation_keys / allocation_key_lines: a named key (by area, by
 *   percentages, equal shares) with one weight per hall;
 * - cost_allocations / cost_allocation_lines: the shares a cost (invoice,
 *   document, expense) was split with, frozen when it was split;
 * - expenses: costs without a supplier invoice (permit tax, fees);
 * - cost_entries.split_no: one ledger row per share of a split cost.
 *
 * Idempotent: MySQL DDL is not transactional.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('project_groups')) {
            Schema::create('project_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('name');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index('tenant_id', 'pg_tenant_idx');
            });
        }

        if (! Schema::hasColumn('projects', 'project_group_id')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->foreignId('project_group_id')->nullable()->after('client_id')->constrained('project_groups')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('allocation_keys')) {
            Schema::create('allocation_keys', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('project_group_id')->constrained('project_groups')->cascadeOnDelete();
                $table->string('name');
                $table->string('method', 20);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('allocation_key_lines')) {
            Schema::create('allocation_key_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('allocation_key_id')->constrained('allocation_keys')->cascadeOnDelete();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->decimal('weight', 14, 4);
                $table->timestamps();

                $table->unique(['allocation_key_id', 'project_id'], 'akl_key_project_uq');
            });
        }

        if (! Schema::hasTable('cost_allocations')) {
            Schema::create('cost_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('source_type');
                $table->unsignedBigInteger('source_id');
                $table->unsignedBigInteger('allocation_key_id')->nullable();
                $table->string('key_name');
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['source_type', 'source_id'], 'ca_source_uq');
            });
        }

        if (! Schema::hasTable('cost_allocation_lines')) {
            Schema::create('cost_allocation_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('cost_allocation_id')->constrained('cost_allocations')->cascadeOnDelete();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->decimal('share', 12, 10);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('expenses')) {
            Schema::create('expenses', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('project_id')->nullable()->constrained('projects')->nullOnDelete();
                $table->foreignId('phase_id')->nullable()->constrained('project_phases')->nullOnDelete();
                $table->string('category', 30)->default('other');
                $table->string('description');
                $table->string('payee')->nullable();
                $table->string('document_no', 100)->nullable();
                $table->date('incurred_on');
                $table->decimal('amount_net', 14, 2);
                $table->decimal('amount_vat', 14, 2)->nullable();
                $table->string('file_path')->nullable();
                $table->string('file_name')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['tenant_id', 'incurred_on'], 'exp_tenant_date_idx');
            });
        }

        if (! Schema::hasColumn('cost_entries', 'split_no')) {
            Schema::table('cost_entries', function (Blueprint $table) {
                $table->unsignedSmallInteger('split_no')->default(0)->after('source_id');
            });
        }

        if (Schema::hasIndex('cost_entries', 'cost_entries_source_type_source_id_unique')) {
            Schema::table('cost_entries', function (Blueprint $table) {
                $table->dropUnique('cost_entries_source_type_source_id_unique');
            });
        }

        if (! Schema::hasIndex('cost_entries', 'ce_source_split_uq')) {
            Schema::table('cost_entries', function (Blueprint $table) {
                $table->unique(['source_type', 'source_id', 'split_no'], 'ce_source_split_uq');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('cost_entries', 'ce_source_split_uq')) {
            Schema::table('cost_entries', function (Blueprint $table) {
                $table->dropUnique('ce_source_split_uq');
            });
        }

        if (Schema::hasColumn('cost_entries', 'split_no')) {
            Schema::table('cost_entries', function (Blueprint $table) {
                $table->dropColumn('split_no');
            });
        }

        Schema::dropIfExists('expenses');
        Schema::dropIfExists('cost_allocation_lines');
        Schema::dropIfExists('cost_allocations');
        Schema::dropIfExists('allocation_key_lines');
        Schema::dropIfExists('allocation_keys');

        if (Schema::hasColumn('projects', 'project_group_id')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->dropConstrainedForeignId('project_group_id');
            });
        }

        Schema::dropIfExists('project_groups');
    }
};
