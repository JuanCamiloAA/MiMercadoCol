<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La plataforma como emisor de sus facturas de membresia: una fila de `companies` marcada, que la
 * facturacion electronica usa como a cualquier empresa (perfil, cuentas, numeracion, documentos).
 *
 * Va con fecha vieja a proposito: `Company` la esconde con un alcance global que lee esta columna,
 * y dos migraciones posteriores (`seed_storefronts_from_legacy_blocks`, `seed_default_payment_methods`)
 * consultan empresas por el modelo. Si la columna llegara despues, esas reventarian en una base nueva.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('companies', 'is_platform_issuer')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->boolean('is_platform_issuer')->default(false)->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('companies', 'is_platform_issuer')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex(['is_platform_issuer']);
            $table->dropColumn('is_platform_issuer');
        });
    }
};
