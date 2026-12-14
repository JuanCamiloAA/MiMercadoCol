<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que la empresa conecta para facturar: su cuenta en el proveedor tecnologico, la numeracion
 * que le autorizo la DIAN y las equivalencias con los IDs del proveedor.
 *
 * «Una cuenta en uso por ambiente» no cabe en un indice (no sabria dejar las demas en falso): lo
 * hace cumplir `FiscalActivation::useAccount()` dentro de una transaccion. Igual con los rangos
 * que no se pueden solapar: lo revisa su FormRequest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_provider_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('environment', 12);
            $table->string('label')->nullable();
            $table->json('public_fields')->nullable();
            $table->text('secret_fields')->nullable();
            $table->string('webhook_token', 64)->unique();
            $table->boolean('is_current')->default(false);
            $table->dateTime('verified_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'environment', 'is_current']);
        });

        Schema::create('fiscal_numbering_ranges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->string('environment', 12);
            $table->string('document_type', 20);
            $table->foreignId('store_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('register_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('resolution_number', 40)->nullable();
            $table->date('resolution_date')->nullable();
            $table->string('prefix', 10);
            $table->unsignedBigInteger('from_number');
            $table->unsignedBigInteger('to_number');
            $table->date('valid_from')->nullable();
            $table->date('valid_to')->nullable();
            $table->text('technical_key')->nullable();
            $table->string('provider_reference', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'environment', 'document_type', 'is_active'], 'fiscal_ranges_lookup');
        });

        Schema::create('fiscal_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('provider_account_id')->constrained('fiscal_provider_accounts')->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('local_key', 60);
            $table->string('remote_value', 120);
            $table->string('remote_label')->nullable();
            $table->timestamps();

            $table->unique(['provider_account_id', 'type', 'local_key'], 'fiscal_mappings_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_mappings');
        Schema::dropIfExists('fiscal_numbering_ranges');
        Schema::dropIfExists('fiscal_provider_accounts');
    }
};
