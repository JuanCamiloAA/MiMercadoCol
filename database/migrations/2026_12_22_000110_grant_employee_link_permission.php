<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reparte «Empleados › Vincular un usuario existente» en las bases que ya estaban en uso.
 *
 * Agregarlo al catalogo no se lo da a nadie: mandan los permisos directos. Vincular una cuenta a
 * una ficha deja que quien restablece claves desde Empleados toque esa cuenta, asi que va a los
 * roles de administracion y a quien ya administra cuentas (crea accesos de empleados y edita
 * usuarios). El supervisor no lo recibe, igual que no administra Usuarios. En una base recien
 * creada lo siembra `PermissionSeeder`.
 */
return new class extends Migration
{
    protected const PERMISSION = 'employees.access.link';

    public function up(): void
    {
        if (! Permission::query()->where('name', 'employees.access.create')->where('guard_name', 'web')->exists()) {
            return;
        }

        $permission = Permission::query()->firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::query()->whereIn('name', ['super_admin', 'admin'])->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        User::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'employees.access.create'))
            ->whereHas('permissions', fn ($query) => $query->where('name', 'users.index.edit'))
            ->get()
            ->each(fn (User $user) => $user->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = Permission::query()->where('name', self::PERMISSION)->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
