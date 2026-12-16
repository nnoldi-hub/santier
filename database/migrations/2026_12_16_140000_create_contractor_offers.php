<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offers from builders for an investment. An accepted offer is the contract:
 * its value is the budget of a phase (split between the halls of a site),
 * and the builder's invoices are counted against it.
 * Plus a cost-per-m2 benchmark for what has no offer yet.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contractor_offers')) {
            Schema::create('contractor_offers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
                $table->foreignId('project_group_id')->nullable()->constrained('project_groups')->cascadeOnDelete();
                $table->string('work');
                $table->string('contractor_name');
                $table->string('contractor_cui', 20)->nullable();
                $table->foreignId('contractor_id')->nullable()->constrained()->nullOnDelete();
                $table->string('currency', 3)->default('RON');
                $table->decimal('amount', 14, 2);
                $table->decimal('exchange_rate', 12, 4)->nullable();
                $table->date('offer_date')->nullable();
                $table->date('valid_until')->nullable();
                $table->string('status', 20)->default('received');
                $table->string('phase_name')->nullable();
                $table->string('category', 30)->default('subcontractors');
                $table->foreignId('allocation_key_id')->nullable()->constrained('allocation_keys')->nullOnDelete();
                $table->string('contract_no')->nullable();
                $table->date('accepted_on')->nullable();
                $table->text('notes')->nullable();
                $table->string('file_path')->nullable();
                $table->string('file_name')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['tenant_id', 'project_group_id']);
                $table->index(['tenant_id', 'project_id']);
                $table->index(['tenant_id', 'contractor_cui']);
            });
        }

        if (! Schema::hasTable('contractor_offer_amendments')) {
            Schema::create('contractor_offer_amendments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->foreignId('contractor_offer_id')->constrained()->cascadeOnDelete();
                $table->string('description');
                $table->decimal('amount', 14, 2);
                $table->date('signed_on')->nullable();
                $table->timestamps();
            });
        }

        foreach (['material_invoices', 'expenses', 'documents'] as $table) {
            if (! Schema::hasColumn($table, 'contractor_offer_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->foreignId('contractor_offer_id')->nullable()->constrained('contractor_offers')->nullOnDelete();
                });
            }
        }

        foreach (['projects', 'project_groups'] as $table) {
            if (! Schema::hasColumn($table, 'benchmark_eur_sqm')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->decimal('benchmark_eur_sqm', 12, 2)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['material_invoices', 'expenses', 'documents'] as $table) {
            if (Schema::hasColumn($table, 'contractor_offer_id')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropConstrainedForeignId('contractor_offer_id');
                });
            }
        }

        foreach (['projects', 'project_groups'] as $table) {
            if (Schema::hasColumn($table, 'benchmark_eur_sqm')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('benchmark_eur_sqm');
                });
            }
        }

        Schema::dropIfExists('contractor_offer_amendments');
        Schema::dropIfExists('contractor_offers');
    }
};
