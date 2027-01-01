<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Short, unguessable codes for invoice links sent to customers (one per invoice and bill type). */
    public function up(): void
    {
        Schema::create('invoice_share_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->cascadeOnDelete();
            $table->string('code', 16)->unique();
            $table->string('type', 10)->default('normal'); // normal | vat
            $table->timestamp('expires_at');
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamps();
            $table->unique(['invoice_id', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_share_links');
    }
};
