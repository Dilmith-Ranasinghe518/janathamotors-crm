<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Stock sent from Janatha Accounts. It waits here until someone in the CRM checks the goods and
 * receives it (stock is added) or rejects it (Accounts takes the stock back).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('accounts_dispatches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique(); // chosen by Accounts, so a repeated send is recognised
            $table->string('dispatch_no', 40);
            $table->foreignId('store_id')->constrained('stores');
            $table->string('status', 20)->default('pending')->index(); // pending | received | rejected
            $table->text('notes')->nullable();
            $table->string('sent_by')->nullable();
            $table->dateTime('sent_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('decided_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('accounts_dispatch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('accounts_dispatch_id')->constrained('accounts_dispatches')->cascadeOnDelete();
            $table->string('part_no');
            $table->string('name');
            $table->string('unit', 20)->nullable();
            $table->decimal('cost_price', 12, 2)->default(0);
            $table->decimal('selling_price', 12, 2)->nullable();
            $table->unsignedInteger('quantity');
            // Filled in when received: the CRM product the stock went to, and whether it was new.
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->boolean('created_product')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounts_dispatch_items');
        Schema::dropIfExists('accounts_dispatches');
    }
};
