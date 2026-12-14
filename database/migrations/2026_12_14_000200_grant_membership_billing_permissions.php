<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Reparte los permisos de Plataforma > Cobros de membresía y del emisor de la plataforma en las
 * bases que ya estaban en uso.
 *
 * Son de la plataforma: solo el super usuario. Se le dan al rol y a quien ya podia editar empresas
 * (que antes registraba los pagos a mano desde ahi). En una base recien creada los siembra
 * `PermissionSeeder` y se los da `UserSeeder`.
 */
return new class extends Migration
{
    protected const PERMISSIONS = [
        'platform.membership_billing.view',
        'platform.membership_billing.charge',
        'platform.membership_billing.pay',
        'platform.membership_billing.credit',
        'platform.membership_billing.refund',
        'platform.einvoicing.issuer',
    ];

    protected const BASED_ON = 'companies.index.edit';

    public function up(): void
    {
        $source = Permission::query()->where('name', self::BASED_ON)->where('guard_name', 'web')->first();

        if (! $source) {
            return;
        }

        $permissions = collect(self::PERMISSIONS)->map(
            fn (string $name) => Permission::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web'])
        );

        Role::query()->where('name', 'super_admin')->get()
            ->each(fn (Role $role) => $role->givePermissionTo($permissions));

        User::query()
            ->whereHas('permissions', fn ($query) => $query->where('name', self::BASED_ON))
            ->get()
            ->each(fn (User $user) => $user->givePermissionTo($permissions));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = Permission::query()->whereIn('name', self::PERMISSIONS)->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
