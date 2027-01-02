<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/* Category and brand names sent by Janatha Accounts, used for parts the CRM adds as new products. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts_dispatch_items', function (Blueprint $table) {
            $table->string('category')->nullable()->after('quantity');
            $table->string('brand')->nullable()->after('category');
        });
    }

    public function down(): void
    {
        Schema::table('accounts_dispatch_items', function (Blueprint $table) {
            $table->dropColumn(['category', 'brand']);
        });
    }
};
