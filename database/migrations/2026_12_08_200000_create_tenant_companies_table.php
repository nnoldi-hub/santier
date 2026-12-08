<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The legal entities (CUI) of an account. A construction group can have
 * several. Used to check that an imported e-Factura is addressed to one of
 * them, and later to hold the ANAF authorisation per CUI.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenant_companies')) {
            return;
        }

        Schema::create('tenant_companies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->string('cui', 20);
            $table->timestamps();

            $table->unique(['tenant_id', 'cui'], 'tenant_companies_tenant_cui_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_companies');
    }
};
