<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El numero que un documento traia en el sistema anterior, para lo que entra por la carga masiva
 * (ventas, devoluciones, saldos iniciales y ordenes de compra abiertas).
 *
 * El numero propio sigue saliendo del consecutivo: si el importado ocupara `number` o `code`, el
 * dia que el consecutivo llegara a ese mismo numero la venta o la orden nueva reventaria. Unico por
 * empresa para que volver a subir el mismo archivo no duplique nada; los nulos se pueden repetir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->string('legacy_number', 40)->nullable()->after('number');
            $table->unique(['company_id', 'legacy_number']);
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('legacy_number', 40)->nullable()->after('code');
            $table->unique(['company_id', 'legacy_number']);
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'legacy_number']);
            $table->dropColumn('legacy_number');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'legacy_number']);
            $table->dropColumn('legacy_number');
        });
    }
};
