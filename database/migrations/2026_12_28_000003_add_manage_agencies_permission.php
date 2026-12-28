<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

return new class extends Migration
{
    /**
     * Make the permission assignable on existing instances without re-running the seeder.
     */
    public function up(): void
    {
        $permission = Permission::findOrCreate('manage-agencies', 'employee');

        Role::where('name', 'admin')->where('guard_name', 'employee')->first()?->givePermissionTo($permission);
    }

    public function down(): void
    {
        Permission::where('name', 'manage-agencies')->where('guard_name', 'employee')->first()?->delete();
    }
};
