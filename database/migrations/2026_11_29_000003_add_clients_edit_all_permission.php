<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * «تعديل كل العملاء»: بدونها يعدّل المستخدم عملاءه فقط.
 * كل دور يملك «العملاء: تعديل» يأخذها تلقائياً — فلا يتغيّر شيء حتى يلغيها المدير من المصفوفة.
 */
return new class extends Migration
{
    private const PERMISSION = 'clients.edit_all';

    private const BASE = 'clients.edit';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::firstOrCreate(['name' => self::PERMISSION, 'guard_name' => 'web']);

        Role::where('guard_name', 'web')->with('permissions')->get()
            ->filter(fn (Role $role) => $role->name === 'super-admin' || $role->permissions->contains('name', self::BASE))
            ->each(fn (Role $role) => $role->givePermissionTo($permission));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'web')->where('name', self::PERMISSION)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
