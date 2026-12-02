<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * export-id-cards: download the staff ID card list with each card's code (StaffIdCardExportController). Given to no
 * role: super-admin passes every permission check (AppServiceProvider), and it can be given to one person (the ID
 * card office) without a role.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Permission::query()->where('name', 'export-id-cards')->where('guard_name', 'web')->exists()) {
            $permission = new Permission();
            $permission->name = 'export-id-cards';
            $permission->guard_name = 'web';
            $permission->group = 'Employee';
            $permission->uuid = (string) Str::uuid();
            $permission->save();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Permission::query()->where('name', 'export-id-cards')->where('guard_name', 'web')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
