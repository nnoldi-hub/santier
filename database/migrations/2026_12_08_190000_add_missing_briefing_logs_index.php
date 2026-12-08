<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The index on project_daily_briefing_logs (tenant, project, date) had a
 * default name of 68 characters, which MySQL refuses. On databases where
 * that migration stopped after creating the table, the index is missing.
 * This adds it under a short name when neither name exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('project_daily_briefing_logs')) {
            return;
        }

        $hasIndex = Schema::hasIndex('project_daily_briefing_logs', 'pdbl_tenant_project_date_idx')
            || Schema::hasIndex('project_daily_briefing_logs', 'project_daily_briefing_logs_tenant_id_project_id_briefing_date_index');

        if (! $hasIndex) {
            Schema::table('project_daily_briefing_logs', function (Blueprint $table) {
                $table->index(['tenant_id', 'project_id', 'briefing_date'], 'pdbl_tenant_project_date_idx');
            });
        }
    }

    public function down(): void
    {
        // Left in place: the index belongs to the table's original design.
    }
};
