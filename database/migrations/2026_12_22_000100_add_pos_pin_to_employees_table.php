<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PIN de caja en la ficha del empleado.
 *
 * `pos_pin` es el PIN de quien no tiene cuenta (con cuenta vive en `users.pos_pin`).
 * `pos_pin_digest` es la huella con llave del PIN de la persona, tenga cuenta o no: con ella la
 * caja encuentra al vendedor por su PIN sin probar bcrypt contra cada asesor, y el indice unico
 * impide que dos personas de la empresa compartan PIN. Ver `EmployeePinService`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('pos_pin')->nullable()->after('status');
            $table->char('pos_pin_digest', 64)->nullable()->after('pos_pin');
            $table->unique(['company_id', 'pos_pin_digest']);
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'pos_pin_digest']);
            $table->dropColumn(['pos_pin', 'pos_pin_digest']);
        });
    }
};
