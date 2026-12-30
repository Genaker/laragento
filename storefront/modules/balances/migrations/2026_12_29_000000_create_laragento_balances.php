<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Gift cards, store credit and points. The tables of Magento stay as they are: only their IDs are here, without foreign keys */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_balance', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            // of a gift card; for a customer it is "points-17", so nobody has two
            $table->string('code', 64)->unique();
            $table->unsignedInteger('customer_id')->nullable()->index();
            // cents of the base currency, or points
            $table->bigInteger('amount')->default(0);
            $table->boolean('is_active')->default(true);
            $table->dateTime('expires_at')->nullable();
            $table->string('email')->nullable();
            // the item of the order that has bought the card, so it is made once
            $table->string('source', 64)->nullable()->unique();
            $table->dateTime('created_at');
            $table->index(['kind', 'id']);
        });
        Schema::create('laragento_balance_change', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('balance_id');
            $table->bigInteger('amount');
            // after the change
            $table->bigInteger('left');
            // given, changed, spent, returned, earned or taken
            $table->string('reason', 20);
            $table->unsignedInteger('cart_id')->nullable()->index();
            $table->unsignedInteger('order_id')->nullable();
            $table->string('comment')->nullable();
            // the admin
            $table->string('author', 64)->nullable();
            $table->dateTime('created_at');
            // points for an order are given once, and a credit comes back once
            $table->unique(['balance_id', 'reason', 'order_id'], 'laragento_balance_change_once');
            $table->index('order_id');
        });
        Schema::create('laragento_balance_cart', function (Blueprint $table) {
            $table->unsignedInteger('cart_id');
            $table->unsignedBigInteger('balance_id');
            $table->primary(['cart_id', 'balance_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_balance_cart');
        Schema::dropIfExists('laragento_balance_change');
        Schema::dropIfExists('laragento_balance');
    }
};
