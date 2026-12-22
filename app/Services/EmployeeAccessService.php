<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Cuentas de acceso de los empleados.
 *
 * El empleado es la ficha laboral y el usuario es la llave de entrada: son cosas distintas
 * y se crean por separado. Este servicio es el unico sitio donde se enlazan.
 */
class EmployeeAccessService
{
    public function __construct(
        protected UserPermissionService $permissions,
        protected EmployeePinService $pins,
    ) {}

    /**
     * @return array{user: User, password: string}
     */
    public function createAccount(Employee $employee, string $email, string $roleName, User $actor, ?string $pin = null, string $pinField = 'pin'): array
    {
        if ($employee->user) {
            throw ValidationException::withMessages([
                'access_email' => ['Ese empleado ya tiene una cuenta de acceso.'],
            ]);
        }

        /** @var Role $role */
        $role = Role::query()
            ->where('company_id', $employee->company_id)
            ->where('name', $roleName)
            ->firstOr(fn () => throw ValidationException::withMessages([
                'access_role' => ['Ese rol no existe en la empresa.'],
            ]));

        $password = $this->temporaryPassword();

        $user = DB::transaction(function () use ($employee, $email, $role, $actor, $pin, $pinField, $password) {
            $user = User::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'name' => $employee->first_name,
                'last_name' => $employee->last_name,
                'email' => $email,
                'document' => $employee->document_number,
                'phone' => $employee->phone,
                'job_title' => $employee->position,
                'password' => Hash::make($password),
                'is_active' => true,
                // La contrasena temporal se cambia en el primer ingreso: nadie mas debe conocerla.
                'password_change_required' => true,
            ]);

            $user->syncRoles([$role]);
            $this->permissions->applyRoleTemplate($user, $role, $actor);
            $user->stores()->sync([$employee->store_id]);

            // El PIN que la ficha ya tenia pasa a la cuenta, salvo que se escriba otro.
            $this->pins->adoptAccount($employee, $user, $pin, $pinField);

            return $user;
        });

        return ['user' => $user, 'password' => $password];
    }

    /**
     * Enlaza la ficha con una cuenta que ya existe en la empresa.
     *
     * No toca el rol, los permisos ni las sedes de la cuenta: esos se administran en Usuarios.
     * Solo la ficha y el PIN (ver `EmployeePinService::adoptAccount`).
     */
    public function linkAccount(Employee $employee, int $userId, ?string $pin = null): User
    {
        return DB::transaction(function () use ($employee, $userId, $pin) {
            // Las dos filas bloqueadas: dos vinculaciones a la vez no pueden dejar una cuenta en dos fichas.
            $employee = Employee::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($employee->id);

            if (User::query()->where('employee_id', $employee->id)->exists()) {
                throw ValidationException::withMessages([
                    'user_id' => ['Ese empleado ya tiene una cuenta de acceso.'],
                ]);
            }

            /** @var User|null $user */
            $user = User::query()
                ->where('company_id', $employee->company_id)
                ->lockForUpdate()
                ->find($userId);

            if (! $user || $user->isSuperAdmin()) {
                throw ValidationException::withMessages([
                    'user_id' => ['Ese usuario no existe en la empresa.'],
                ]);
            }

            if ($user->employee_id !== null) {
                throw ValidationException::withMessages([
                    'user_id' => ['Ese usuario ya está vinculado a otro empleado.'],
                ]);
            }

            $user->forceFill(['employee_id' => $employee->id])->save();
            $this->pins->adoptAccount($employee, $user, $pin);

            return $user;
        });
    }

    /**
     * Separa la cuenta de la ficha. La cuenta sigue igual (rol, permisos, PIN); la ficha queda sin
     * PIN, porque el que tenia era el de la cuenta.
     */
    public function unlinkAccount(Employee $employee): void
    {
        $user = $this->requireUser($employee);

        DB::transaction(function () use ($employee, $user) {
            $user->forceFill(['employee_id' => null])->save();
            $employee->unsetRelation('user');
            $this->pins->clear($employee);
        });
    }

    public function toggle(Employee $employee): User
    {
        $user = $this->requireUser($employee);

        $user->update(['is_active' => ! $user->is_active]);

        return $user->refresh();
    }

    public function changeRole(Employee $employee, string $roleName, User $actor): User
    {
        $user = $this->requireUser($employee);

        /** @var Role $role */
        $role = Role::query()
            ->where('company_id', $employee->company_id)
            ->where('name', $roleName)
            ->firstOr(fn () => throw ValidationException::withMessages([
                'role' => ['Ese rol no existe en la empresa.'],
            ]));

        $user->syncRoles([$role]);
        $this->permissions->applyRoleTemplate($user, $role, $actor);

        return $user->refresh();
    }

    public function resetPassword(Employee $employee): string
    {
        $user = $this->requireUser($employee);
        $password = $this->temporaryPassword();

        $user->forceFill([
            'password' => Hash::make($password),
            'password_change_required' => true,
            'password_changed_at' => null,
        ])->save();

        return $password;
    }

    /** Con cuenta o sin ella: sin cuenta, el PIN sirve para identificarse como vendedor al cobrar. */
    public function setPin(Employee $employee, string $pin): void
    {
        $this->pins->assign($employee, $pin);
    }

    protected function requireUser(Employee $employee): User
    {
        $user = $employee->user;

        if (! $user) {
            throw ValidationException::withMessages([
                'user' => ['Ese empleado todavia no tiene cuenta de acceso.'],
            ]);
        }

        return $user;
    }

    /** Contrasena legible pero no adivinable: se dicta una vez y se cambia al entrar. */
    protected function temporaryPassword(): string
    {
        return Str::ucfirst(Str::lower(Str::random(6))).random_int(100, 999).'*';
    }
}
