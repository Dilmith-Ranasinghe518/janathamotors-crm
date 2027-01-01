<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Bank transfers and cheques keep their reference (transfer reference or cheque number), the
     * bank, and for a cheque its date. "cheque" becomes a payment method of its own.
     */
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->string('method', 20)->default('cash')->change();
            $table->string('reference_no', 100)->nullable()->after('method');
            $table->string('bank_name', 100)->nullable()->after('reference_no');
            $table->date('cheque_date')->nullable()->after('bank_name');
        });
    }

    public function down(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['reference_no', 'bank_name', 'cheque_date']);
        });
    }
};
