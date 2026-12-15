<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The code of the project in the accounting program's cost centres (e.g.
 * H01), so the accountant export can be filtered or imported by it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('projects', 'cost_center_code')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->string('cost_center_code', 50)->nullable()->after('name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('projects', 'cost_center_code')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->dropColumn('cost_center_code');
            });
        }
    }
};
