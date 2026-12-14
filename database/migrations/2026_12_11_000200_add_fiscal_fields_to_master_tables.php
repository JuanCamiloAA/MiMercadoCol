<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los datos que pide la DIAN y que los maestros no tenian.
 *
 * - Clientes: DV, tipo de persona, nombres y apellidos, responsabilidades, municipio DANE, codigo
 *   postal y correo de facturacion. Todo nulo; no se rellena nada.
 * - Articulos, familias y servicios: `vat_treatment` (gravado, exento o excluido). Hasta hoy la
 *   pantalla rotulaba el 0 % como «Exento», asi que eso queda: `exempt` donde la tarifa es cero.
 * - Medios de pago: el medio DIAN, con lo que no tiene duda (efectivo 10, transferencia 47). Lo
 *   demas lo elige la empresa antes de activar.
 * - Sedes y cajas: municipio, codigo postal, identificacion y ubicacion de la caja.
 * - Pedidos: la foto de los datos de facturacion que pidio el cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->string('check_digit', 1)->nullable()->after('document_number');
            $table->string('person_type', 10)->nullable()->after('check_digit');
            $table->string('first_names', 120)->nullable()->after('name');
            $table->string('last_names', 120)->nullable()->after('first_names');
            $table->boolean('vat_responsible')->nullable();
            $table->json('responsibilities')->nullable();
            $table->string('municipality_code', 5)->nullable();
            $table->string('postal_code', 10)->nullable();
            $table->string('invoice_email')->nullable();
        });

        foreach (['products', 'product_families', 'services'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('vat_treatment', 10)->default('taxed')->after('tax_rate');
            });

            DB::table($name)->where('tax_rate', '<=', 0)->update(['vat_treatment' => 'exempt']);
        }

        Schema::table('payment_methods', function (Blueprint $table) {
            $table->string('dian_means_code', 5)->nullable();
        });

        DB::table('payment_methods')->where('kind', 'cash')->update(['dian_means_code' => '10']);
        DB::table('payment_methods')->where('kind', 'transfer')->update(['dian_means_code' => '47']);

        Schema::table('stores', function (Blueprint $table) {
            $table->string('municipality_code', 5)->nullable();
            $table->string('postal_code', 10)->nullable();
        });

        Schema::table('registers', function (Blueprint $table) {
            $table->string('terminal_code', 30)->nullable();
            $table->string('terminal_location', 120)->nullable();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->json('invoice_data')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('invoice_data'));
        Schema::table('registers', fn (Blueprint $table) => $table->dropColumn(['terminal_code', 'terminal_location']));
        Schema::table('stores', fn (Blueprint $table) => $table->dropColumn(['municipality_code', 'postal_code']));
        Schema::table('payment_methods', fn (Blueprint $table) => $table->dropColumn('dian_means_code'));

        foreach (['products', 'product_families', 'services'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('vat_treatment'));
        }

        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn([
            'check_digit', 'person_type', 'first_names', 'last_names', 'vat_responsible', 'responsibilities',
            'municipality_code', 'postal_code', 'invoice_email',
        ]));
    }
};
