<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cimientos de la facturacion electronica: los municipios del DANE y el perfil fiscal de cada
 * empresa.
 *
 * Sin fila en `fiscal_profiles` la empresa no factura electronicamente: el modulo es opcional y
 * viene apagado. La fila nace cuando alguien pulsa «Empezar», no al aprovisionar la empresa.
 * La lista de municipios no se escribe aqui: la carga `fiscal:import-municipalities` desde el
 * archivo oficial de DIVIPOLA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dane_municipalities', function (Blueprint $table) {
            $table->string('code', 5)->primary();
            $table->string('name', 120);
            $table->string('department_code', 2);
            $table->string('department_name', 80);
            $table->index('name');
        });

        Schema::create('fiscal_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 10)->default('off');
            $table->string('person_type', 10)->nullable();
            $table->string('tax_number', 20)->nullable();
            $table->string('check_digit', 1)->nullable();
            $table->boolean('vat_responsible')->nullable();
            $table->json('responsibilities')->nullable();
            $table->string('economic_activity', 10)->nullable();
            $table->string('commercial_registration', 30)->nullable();
            $table->string('municipality_code', 5)->nullable();
            $table->string('address')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->dateTime('status_changed_at')->nullable();
            $table->foreignId('status_changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('activated_at')->nullable();
            $table->foreignId('activated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_profiles');
        Schema::dropIfExists('dane_municipalities');
    }
};
