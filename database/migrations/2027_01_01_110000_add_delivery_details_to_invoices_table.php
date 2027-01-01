<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Delivery note details edited for one invoice. Empty = use the invoice / WhatsApp order / customer details.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->string('delivery_name')->nullable();
            $table->text('delivery_address')->nullable();
            $table->string('delivery_phone', 50)->nullable();
            $table->string('delivery_via')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropColumn(['delivery_name', 'delivery_address', 'delivery_phone', 'delivery_via']);
        });
    }
};
