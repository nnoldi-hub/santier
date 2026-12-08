<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Tests run on SQLite, production on MySQL. These checks catch, on SQLite,
 * the schema problems that would only fail on the production server.
 */
class MigrationSafetyTest extends TestCase
{
    use RefreshDatabase;

    /**
     * MySQL refuses identifiers longer than 64 characters. Laravel builds
     * index names as table_columns_type, which easily runs over.
     */
    public function test_no_index_name_is_longer_than_mysql_allows(): void
    {
        $tooLong = collect(DB::select("select name, tbl_name from sqlite_master where type = 'index' and name not like 'sqlite_%'"))
            ->filter(fn ($index) => strlen($index->name) > 64)
            ->map(fn ($index) => $index->tbl_name . '.' . $index->name . ' (' . strlen($index->name) . ')')
            ->values()
            ->all();

        $this->assertSame([], $tooLong, 'Index names over 64 characters: ' . implode(', ', $tooLong));
    }

    public function test_no_table_name_is_longer_than_mysql_allows(): void
    {
        $tooLong = collect(Schema::getTableListing())
            ->map(fn ($table) => str_contains($table, '.') ? substr($table, strpos($table, '.') + 1) : $table)
            ->filter(fn ($table) => strlen($table) > 64)
            ->values()
            ->all();

        $this->assertSame([], $tooLong);
    }

    /**
     * The e-Factura migration must be able to run again over a database
     * where it already ran (fully or half way), as happened on MySQL.
     */
    public function test_efactura_migration_can_run_again_over_an_existing_schema(): void
    {
        $migration = require database_path('migrations/2026_12_08_180000_add_efactura_import_tables.php');

        // Simulate the half-applied state: one index missing.
        Schema::table('supplier_product_mappings', fn ($table) => $table->dropIndex('spm_supplier_code_idx'));

        $migration->up();
        $migration->up();

        $this->assertTrue(Schema::hasIndex('supplier_product_mappings', 'spm_supplier_code_idx'));
        $this->assertTrue(Schema::hasColumn('suppliers', 'cui'));
        $this->assertTrue(Schema::hasTable('material_invoice_lines'));
    }
}
