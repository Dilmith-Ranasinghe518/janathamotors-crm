<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A star to pick out invoices that need attention, and a short remark, shown in the invoice list. */
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->boolean('is_starred')->default(false)->index();
            $table->string('remark', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['is_starred']);
            $table->dropColumn(['is_starred', 'remark']);
        });
    }
};
