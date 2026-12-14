<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturas de membresia con saldo, sus notas credito y los datos con que se le factura a cada empresa.
 *
 * Una factura es lo que la plataforma le cobra a una empresa por un periodo. Los pagos (tarjeta,
 * pago en linea o registro manual) la van saldando y la nota credito la rebaja; lo que la nota
 * pase de lo que faltaba por pagar es plata por devolver. Las columnas de plata son el libro:
 * saldo = total − abonado − acreditado + devuelto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('membership_invoices', function (Blueprint $table) {
            $table->id();
            // Una factura es un documento contable: la empresa se desactiva, no se borra con sus facturas.
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('number', 20)->unique();
            $table->string('source', 20);
            $table->foreignId('membership_plan_id')->nullable()->constrained('membership_plans')->nullOnDelete();
            $table->foreignId('billing_cycle_id')->nullable()->constrained('billing_cycles')->nullOnDelete();
            $table->string('concept', 160);
            $table->dateTime('period_starts_at')->nullable();
            $table->dateTime('period_ends_at')->nullable();
            $table->string('currency', 3)->default('COP');
            // El precio del plan cuando se facturo; si el total es otro, `price_reason` dice por que.
            $table->bigInteger('list_price')->nullable();
            $table->string('price_reason')->nullable();
            $table->decimal('tax_rate', 5, 2)->default(0);
            $table->bigInteger('subtotal');
            $table->bigInteger('tax_total');
            $table->bigInteger('total');
            $table->bigInteger('paid_total')->default(0);
            $table->bigInteger('credited_total')->default(0);
            $table->bigInteger('refunded_total')->default(0);
            $table->string('status', 20);
            $table->dateTime('issued_at');
            $table->dateTime('due_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            // Cuando su pago renovo la membresia: una factura renueva una sola vez.
            $table->dateTime('renewed_at')->nullable();
            // La foto del adquirente cuando se facturo (`FiscalBuyerRules::snapshotFrom`).
            $table->json('buyer')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index('issued_at');
        });

        Schema::create('membership_credit_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('membership_invoice_id')->constrained('membership_invoices')->restrictOnDelete();
            $table->string('number', 20)->unique();
            $table->string('mode', 20);
            $table->string('reason');
            $table->unsignedInteger('unused_days')->nullable();
            $table->unsignedInteger('period_days')->nullable();
            $table->bigInteger('subtotal');
            $table->bigInteger('tax_total');
            $table->bigInteger('amount');
            // Lo que la nota salda de lo que faltaba por pagar, y lo que pasa de ahi: plata por devolver.
            $table->bigInteger('applied_to_balance')->default(0);
            $table->bigInteger('refund_amount')->default(0);
            $table->bigInteger('refunded_amount')->default(0);
            $table->string('refund_means', 5)->nullable();
            $table->string('refund_reference', 80)->nullable();
            $table->string('refund_note')->nullable();
            $table->string('refund_receipt_path')->nullable();
            $table->dateTime('refunded_at')->nullable();
            $table->foreignId('refunded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('cancels_membership')->default(false);
            $table->dateTime('issued_at');
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'issued_at']);
        });

        Schema::table('membership_charges', function (Blueprint $table) {
            $table->foreignId('membership_invoice_id')->nullable()->after('company_id')->constrained('membership_invoices')->nullOnDelete();
            // Medio DIAN con que entro la plata (`DianCatalog::PAYMENT_MEANS`).
            $table->string('payment_means', 5)->nullable()->after('method');
            $table->string('external_reference', 80)->nullable()->after('gateway_transaction_id');
            $table->string('receipt_path')->nullable()->after('external_reference');
            $table->string('note')->nullable()->after('receipt_path');
        });

        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->foreignId('membership_invoice_id')->nullable()->after('purchase_order_id')->constrained('membership_invoices')->nullOnDelete();
            $table->foreignId('membership_credit_note_id')->nullable()->after('membership_invoice_id')->constrained('membership_credit_notes')->nullOnDelete();
        });

        Schema::table('companies', function (Blueprint $table) {
            // Con que datos se le factura la membresia (claves de `FiscalBuyerRules`). Vacio = los de la empresa.
            $table->json('billing_data')->nullable();
            // La empresa desistio del plan: al vencer pasa a cancelada, no a gracia.
            $table->dateTime('membership_withdrawn_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->dropColumn(['billing_data', 'membership_withdrawn_at']);
        });

        Schema::table('fiscal_documents', function (Blueprint $table) {
            $table->dropConstrainedForeignId('membership_credit_note_id');
            $table->dropConstrainedForeignId('membership_invoice_id');
        });

        Schema::table('membership_charges', function (Blueprint $table) {
            $table->dropConstrainedForeignId('membership_invoice_id');
            $table->dropColumn(['payment_means', 'external_reference', 'receipt_path', 'note']);
        });

        Schema::dropIfExists('membership_credit_notes');
        Schema::dropIfExists('membership_invoices');
    }
};
