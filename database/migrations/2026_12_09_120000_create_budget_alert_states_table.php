<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The last budget status seen for each project and phase, so an alert goes
 * out once when the status worsens, not on every check.
 *
 * scope_key: "project" or "phase:{id}" (a nullable phase_id cannot be part
 * of a unique index on MySQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('budget_alert_states')) {
            return;
        }

        Schema::create('budget_alert_states', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
            $table->unsignedBigInteger('phase_id')->nullable();
            $table->string('scope_key', 40);
            $table->string('status', 20);
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();

            $table->unique(['project_id', 'scope_key'], 'bas_project_scope_uq');
            $table->index('tenant_id', 'bas_tenant_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budget_alert_states');
    }
};
