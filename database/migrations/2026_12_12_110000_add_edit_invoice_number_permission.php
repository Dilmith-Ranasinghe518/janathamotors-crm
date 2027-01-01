<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/* Changing an invoice's number: Admin only to begin with; give it to others in Roles & Permissions. */
return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'edit_invoice_number', 'guard_name' => 'web']);
        Role::where('name', 'Admin')->first()?->givePermissionTo('edit_invoice_number');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::where('name', 'edit_invoice_number')->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};
