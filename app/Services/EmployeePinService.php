<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * El PIN de caja de una persona, tenga cuenta o no.
 *
 * Una persona tiene un solo PIN. Con cuenta vive en `users.pos_pin` (abrir caja, autorizar); sin
 * cuenta, en `employees.pos_pin`. La ficha guarda ademas `pos_pin_digest`, una huella HMAC con la
 * llave de la aplicacion: bcrypt tarda un cuarto de segundo por intento, y encontrar al vendedor
 * por su PIN probandolo contra cada asesor dejaria la caja esperando. La huella se busca en el
 * indice y el indice unico no deja que dos personas de la empresa compartan PIN.
 *
 * Una cuenta que ya tenia PIN antes de existir la huella no la tiene: la busqueda la prueba con
 * bcrypt entre las fichas de la sede y la completa al acertar. Rotar `APP_KEY` invalida todas las
 * huellas: los PIN de las cuentas se recuperan solos asi, pero los de las fichas sin cuenta hay
 * que definirlos otra vez.
 */
class EmployeePinService
{
    public function digest(int $companyId, string $pin): string
    {
        return hash_hmac('sha256', 'pos-pin|'.$companyId.'|'.$pin, (string) config('app.key'));
    }

    /**
     * Define o cambia el PIN: en la cuenta si la persona la tiene, en la ficha si no.
     *
     * @param  string  $field  campo del formulario donde se muestra el error
     */
    public function assign(Employee $employee, string $pin, string $field = 'pin'): void
    {
        $digest = $this->digest($employee->company_id, $pin);

        $this->assertAvailable($employee, $digest, $field);

        try {
            DB::transaction(function () use ($employee, $pin, $digest) {
                $hash = Hash::make($pin);
                $user = $employee->user;

                $user?->forceFill(['pos_pin' => $hash])->save();

                $employee->forceFill([
                    'pos_pin' => $user ? null : $hash,
                    'pos_pin_digest' => $digest,
                ])->save();
            });
        } catch (UniqueConstraintViolationException) {
            // Otra peticion le puso el mismo PIN a alguien mas entre la revision y el guardado.
            throw $this->taken($field);
        }
    }

    /**
     * La ficha acaba de quedar con una cuenta (creada o vinculada): el PIN pasa a ser el de la cuenta.
     *
     * Con PIN escrito, ese. Sin escribirlo: si la cuenta no tiene, hereda el de la ficha (el hash se
     * copia tal cual, es el mismo PIN, y la huella sigue valiendo); si la cuenta ya tiene uno, manda
     * el de la cuenta y la huella se borra porque ya no corresponde.
     */
    public function adoptAccount(Employee $employee, User $user, ?string $pin, string $field = 'pin'): void
    {
        $employee->setRelation('user', $user);

        if ($pin !== null && $pin !== '') {
            $this->assign($employee, $pin, $field);

            return;
        }

        if ($user->pos_pin === null && $employee->pos_pin !== null) {
            $user->forceFill(['pos_pin' => $employee->pos_pin])->save();
            $employee->forceFill(['pos_pin' => null])->save();

            return;
        }

        // La cuenta manda: con su PIN la huella ya no corresponde, y sin PIN en ninguna de las dos
        // (una huella que quedo de una cuenta borrada) tampoco.
        $this->clear($employee);
    }

    /** La ficha se queda sin PIN: al desvincular la cuenta (el PIN es de la cuenta) o al eliminarla. */
    public function clear(Employee $employee): void
    {
        $employee->forceFill(['pos_pin' => null, 'pos_pin_digest' => null])->save();
    }

    /**
     * El vendedor de la sede que tiene ese PIN.
     *
     * Si el PIN calza con dos personas no se elige ninguna: atribuirle la venta a quien no la hizo
     * es peor que pedir que le cambien el PIN a una.
     */
    public function identify(int $companyId, int $storeId, string $pin): Employee
    {
        $digest = $this->digest($companyId, $pin);

        $byDigest = Employee::sellersAt($companyId, $storeId)
            ->where('pos_pin_digest', $digest)
            ->get();

        $byAccount = Employee::sellersAt($companyId, $storeId)
            ->whereNull('pos_pin_digest')
            ->whereHas('user', fn ($query) => $query->whereNotNull('pos_pin'))
            ->with('user')
            ->get()
            ->filter(fn (Employee $employee) => Hash::check($pin, $employee->user->pos_pin));

        $found = $byDigest->concat($byAccount)->unique('id')->values();

        if ($found->count() > 1) {
            throw ValidationException::withMessages([
                'pin' => ['Ese PIN lo tienen dos personas de la sede. Pide que le cambien el PIN a una en Empleados.'],
            ]);
        }

        /** @var Employee|null $seller */
        $seller = $found->first();

        if (! $seller) {
            throw ValidationException::withMessages([
                'pin' => ['Ese PIN no es de ningún vendedor de esta sede.'],
            ]);
        }

        if ($seller->pos_pin_digest === null) {
            $this->backfill($seller, $digest);
        }

        return $seller;
    }

    protected function assertAvailable(Employee $employee, string $digest, string $field = 'pin'): void
    {
        $taken = Employee::query()
            ->withoutGlobalScopes()
            ->where('company_id', $employee->company_id)
            ->where('pos_pin_digest', $digest)
            ->whereKeyNot($employee->id)
            ->exists();

        if ($taken) {
            throw $this->taken($field);
        }
    }

    /** Completa la huella de una cuenta con PIN de antes; si otra ficha ya la tiene, la deja vacia. */
    protected function backfill(Employee $employee, string $digest): void
    {
        try {
            $this->assertAvailable($employee, $digest);
            $employee->forceFill(['pos_pin_digest' => $digest])->save();
        } catch (ValidationException|UniqueConstraintViolationException) {
            // Comparte PIN con alguien de otra sede: aqui se identifica igual, por bcrypt.
        }
    }

    protected function taken(string $field): ValidationException
    {
        return ValidationException::withMessages([
            $field => ['Ese PIN ya lo tiene otra persona de la empresa. Elige otro.'],
        ]);
    }
}
