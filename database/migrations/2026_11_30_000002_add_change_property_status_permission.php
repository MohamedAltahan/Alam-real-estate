<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * «تغيير حالة العقار»: بدونها يُضاف العقار بحالة «قيد التدقيق» ولا تُغيَّر حالة أي عقار.
 * كل دور كان يختار الحالة (إضافة أو تعديل العقارات) يأخذها تلقائياً — فلا يتغيّر شيء حتى يلغيها المدير.
 */
return new class extends Migration
{
    private const PERMISSION = 'properties.change_status';

    private const BASES = ['properties.create', 'properties.edit'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::where('guard_name', 'web')->with('permissions')->get()
            ->filter(fn (Role $role) => $role->name === 'super-admin' || $role->permissions->whereIn('name', self::BASES)->isNotEmpty())
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'web')->where('name', self::PERMISSION)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
