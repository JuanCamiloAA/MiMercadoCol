<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reparte los permisos de Facturacion electronica en las bases que ya estaban en uso.
 *
 * Agregarlos al catalogo no se los da a nadie: mandan los permisos directos. El modulo va a los
 * roles de administracion y a quien hoy administra la empresa (`settings.index.edit`). Registrar
 * los datos de facturacion del cliente desde la caja (`pos.sale.fiscal_buyer`) va a quien ya cobra.
 * Lo de la plataforma, al super usuario. Ningun plan lo recibe: eso lo decide la plataforma en
 * Planes. En una base recien creada los siembra `PermissionSeeder`.
 */
return new class extends Migration
{
    protected const MODULE = [
        'einvoicing.index.view',
        'einvoicing.index.activate',
        'einvoicing.setup.view',
        'einvoicing.setup.edit',
        'einvoicing.setup.connect',
        'einvoicing.setup.test',
        'einvoicing.documents.view',
        'einvoicing.documents.retry',
        'einvoicing.documents.download',
        'einvoicing.documents.resend',
    ];

    protected const POS = ['pos.sale.fiscal_buyer'];

    protected const PLATFORM = ['platform.einvoicing.view', 'platform.einvoicing.edit'];

    public function up(): void
    {
        if (! Permission::query()->where('name', 'settings.index.edit')->where('guard_name', 'web')->exists()) {
            return;
        }

        $create = fn (array $names) => collect($names)->map(fn (string $name) => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        $module = $create(self::MODULE);
        $pos = $create(self::POS);
        $platform = $create(self::PLATFORM);

        Role::query()->where('name', 'super_admin')->get()
            ->each(fn (Role $role) => $role->givePermissionTo([...$module, ...$pos, ...$platform]));

        Role::query()->where('name', 'admin')->get()
            ->each(fn (Role $role) => $role->givePermissionTo([...$module, ...$pos]));

        Role::query()->whereIn('name', ['supervisor', 'cajero'])->get()
            ->each(fn (Role $role) => $role->givePermissionTo($pos));

        User::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'settings.index.edit'))
            ->get()
            ->each(fn (User $user) => $user->givePermissionTo($module));

        User::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'pos.sale.create'))
            ->get()
            ->each(fn (User $user) => $user->givePermissionTo($pos));

        // Lo de la plataforma, a quien ya podia crear empresas (el super usuario).
        User::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', 'companies.index.create'))
            ->get()
            ->each(fn (User $user) => $user->givePermissionTo($platform));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('name', [...self::MODULE, ...self::POS, ...self::PLATFORM])->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
