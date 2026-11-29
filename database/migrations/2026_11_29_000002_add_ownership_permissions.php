<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * صلاحيات الملكية: تعديل كل العقارات · تغيير مندوب العقار · عرض مالك العقار · عرض كل الزيارات الميدانية · عرض كل المهام.
 * كل دور يملك الصلاحية الأساسية يأخذ الجديدة تلقائياً — فلا يتغيّر شيء حتى يلغيها المدير من المصفوفة.
 * «عرض كل المهام» كانت لمدير النظام وحده، فتبقى له فقط.
 */
return new class extends Migration
{
    /** الصلاحية الجديدة => الصلاحية الأساسية (null: مدير النظام فقط) */
    private const PERMISSIONS = [
        'properties.edit_all' => 'properties.edit',
        'properties.assign' => 'properties.edit',
        'properties.view_owner' => 'properties.view',
        'field_owners.view_all' => 'field_owners.view',
        'tasks.view_all' => null,
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roles = Role::where('guard_name', 'web')->with('permissions')->get();

        foreach (self::PERMISSIONS as $name => $base) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            $roles->filter(fn (Role $role) => $role->name === 'super-admin' || ($base && $role->permissions->contains('name', $base)))
                ->each(fn (Role $role) => $role->givePermissionTo($permission));
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::where('guard_name', 'web')
            ->whereIn('name', array_keys(self::PERMISSIONS))
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
