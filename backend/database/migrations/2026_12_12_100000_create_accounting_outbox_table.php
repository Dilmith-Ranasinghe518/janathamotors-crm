<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Invoice changes waiting to be sent to (or already received by) the accounting system. */
    public function up(): void
    {
        Schema::create('accounting_outbox', function (Blueprint $table) {
            $table->id(); // also the order in which changes happened
            $table->uuid('event_id')->unique();
            $table->string('event', 40);
            // No foreign key: the record must outlive a deleted invoice.
            $table->unsignedBigInteger('invoice_id')->index();
            $table->string('invoice_no');
            $table->longText('payload');
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_outbox');
    }
};
