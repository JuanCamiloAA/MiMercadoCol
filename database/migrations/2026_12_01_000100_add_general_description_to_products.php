<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * La descripcion general del articulo: un resumen corto, aparte del nombre y de la descripcion
 * larga que sale en la tienda. En un articulo con subarticulos vive en la familia y
 * `ProductFamilyService` la copia a cada subarticulo, como la marca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('general_description', 250)->nullable()->after('name');
        });

        Schema::table('product_families', function (Blueprint $table) {
            $table->string('general_description', 250)->nullable()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('general_description');
        });

        Schema::table('product_families', function (Blueprint $table) {
            $table->dropColumn('general_description');
        });
    }
};
