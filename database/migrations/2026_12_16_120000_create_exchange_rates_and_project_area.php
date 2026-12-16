<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BNR reference rates (lei for one unit of currency), to show what an
 * investment cost in euro, each cost at the rate of its own day; and the
 * built area of a project, for the cost per m2.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exchange_rates')) {
            Schema::create('exchange_rates', function (Blueprint $table) {
                $table->id();
                $table->string('currency', 3);
                $table->date('rate_date');
                $table->decimal('rate', 12, 4);
                $table->timestamps();

                $table->unique(['currency', 'rate_date'], 'er_currency_date_uq');
            });
        }

        if (! Schema::hasColumn('projects', 'area_sqm')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->decimal('area_sqm', 12, 2)->nullable()->after('cost_center_code');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_rates');

        if (Schema::hasColumn('projects', 'area_sqm')) {
            Schema::table('projects', function (Blueprint $table) {
                $table->dropColumn('area_sqm');
            });
        }
    }
};
