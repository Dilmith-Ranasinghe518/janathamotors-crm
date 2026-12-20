<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Stock In: a stock list of its own, kept apart from Inventory (products). Each item has a QR label;
 * staff scan it with their phones and record what came in. Every entry is kept; the item's quantity
 * is the sum of its entries.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_in_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 50)->unique();
            $table->string('name');
            $table->string('unit', 30)->default('pcs');
            $table->string('location')->nullable();
            $table->text('notes')->nullable();
            $table->integer('quantity')->default(0);
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('name');
        });

        Schema::create('stock_in_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_in_item_id')->constrained()->restrictOnDelete();
            $table->integer('quantity'); // positive = stock in, negative = correction
            $table->integer('balance_after');
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['stock_in_item_id', 'id']);
            $table->index('created_at');
        });

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        $record = Permission::firstOrCreate(['name' => 'stock_in', 'guard_name' => 'web']);
        $manage = Permission::firstOrCreate(['name' => 'manage_stock_in', 'guard_name' => 'web']);
        Role::where('name', 'Admin')->first()?->givePermissionTo([$record, $manage]);
        foreach (['Manager', 'Inventory Clerk'] as $role) {
            Role::where('name', $role)->first()?->givePermissionTo([$record, $manage]);
        }
        foreach (['Cashier', 'Staff'] as $role) {
            Role::where('name', $role)->first()?->givePermissionTo($record);
        }
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        DB::table('settings')->insertOrIgnore(['key' => 'stock_in_enabled', 'value' => 'true', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_in_entries');
        Schema::dropIfExists('stock_in_items');
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        Permission::whereIn('name', ['stock_in', 'manage_stock_in'])->delete();
        app()[PermissionRegistrar::class]->forgetCachedPermissions();
        DB::table('settings')->where('key', 'stock_in_enabled')->delete();
    }
};
