<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El documento fiscal: una foto con todo lo que la DIAN necesita, armada una sola vez. No se
 * vuelve a leer de la venta ni del maestro (una devolucion a credito le resta al total de la venta
 * original; lo enviado no cambia). `sales`, `sale_items` y `sale_payments` no cambian: el estado
 * fiscal lo mueve la cola y tocar `Sale` desde ahi recargaria la caja en todas las pestañas.
 *
 * El numero fiscal es otro que `sales.number` y vive aqui. Unico por empresa y ambiente; los
 * nulos (todavia sin numerar) se pueden repetir.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fiscal_documents', function (Blueprint $table) {
            $table->id();
            $table->char('uuid', 36)->unique();
            $table->unsignedSmallInteger('revision')->default(1);
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('register_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('corrects_document_id')->nullable()->constrained('fiscal_documents')->restrictOnDelete();
            $table->foreignId('provider_account_id')->constrained('fiscal_provider_accounts')->restrictOnDelete();
            $table->string('provider', 30);
            $table->string('environment', 12);
            $table->string('document_type', 20);
            $table->boolean('is_test')->default(false);
            $table->boolean('invoice_requested')->default(false);
            $table->string('correction_concept', 5)->nullable();
            $table->string('correction_reason', 255)->nullable();
            $table->foreignId('numbering_range_id')->nullable()->constrained('fiscal_numbering_ranges')->restrictOnDelete();
            $table->string('prefix', 10)->nullable();
            $table->unsignedBigInteger('number')->nullable();
            $table->string('full_number', 30)->nullable();
            $table->string('status', 12)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable();
            $table->dateTime('locked_until')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->dateTime('issued_at');
            $table->string('payment_form', 10);
            $table->date('due_date')->nullable();
            $table->string('currency', 3)->default('COP');
            $table->bigInteger('subtotal');
            $table->bigInteger('discount_total');
            $table->bigInteger('tax_total');
            $table->bigInteger('rounding_total');
            $table->bigInteger('total');
            $table->json('taxes');
            $table->json('payments');
            $table->json('issuer');
            $table->json('buyer');
            $table->json('pos')->nullable();
            $table->json('reference')->nullable();
            $table->json('meta')->nullable();
            $table->string('cufe', 128)->nullable();
            $table->text('qr_payload')->nullable();
            $table->string('provider_document_id', 120)->nullable();
            $table->dateTime('validated_at')->nullable();
            $table->string('xml_path')->nullable();
            $table->string('pdf_path')->nullable();
            $table->json('provider_messages')->nullable();
            $table->dateTime('emailed_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'environment', 'full_number'], 'fiscal_documents_number_unique');
            $table->unique(['sale_id', 'document_type'], 'fiscal_documents_sale_unique');
            $table->index(['company_id', 'status', 'next_attempt_at'], 'fiscal_documents_queue');
            $table->index(['company_id', 'issued_at']);
        });

        Schema::create('fiscal_document_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_document_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->foreignId('sale_item_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('service_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 60);
            $table->string('code_scheme', 10);
            $table->string('description', 255);
            $table->string('unit_code', 5);
            $table->decimal('quantity', 12, 3);
            $table->bigInteger('unit_price');
            $table->decimal('unit_price_base', 20, 6);
            $table->bigInteger('gross_total');
            $table->bigInteger('discount');
            $table->bigInteger('line_total');
            $table->bigInteger('discount_base');
            $table->bigInteger('base');
            $table->bigInteger('tax_total');
            $table->decimal('tax_rate', 5, 2);
            $table->string('vat_treatment', 10);
            $table->json('taxes');
            $table->timestamps();
        });

        Schema::create('fiscal_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fiscal_document_id')->constrained()->cascadeOnDelete();
            $table->string('action', 15);
            $table->string('outcome', 15);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('message', 500)->nullable();
            $table->json('payload')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_attempts');
        Schema::dropIfExists('fiscal_document_lines');
        Schema::dropIfExists('fiscal_documents');
    }
};
