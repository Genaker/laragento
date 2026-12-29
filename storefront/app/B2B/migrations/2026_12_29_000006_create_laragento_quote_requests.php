<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Requests for a price, and the days when a price works */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_quote_request', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('customer_id')->index();
            $table->unsignedInteger('store_id');
            // waiting, answered or rejected
            $table->string('state', 10)->default('waiting')->index();
            $table->text('message')->nullable();
            $table->text('answer')->nullable();
            $table->date('valid_until')->nullable();
            // the admin
            $table->string('author', 64)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('decided_at')->nullable();
        });
        Schema::create('laragento_quote_request_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('request_id')->index();
            // what is sold: the variant of a configurable product
            $table->unsignedInteger('product_id');
            $table->string('name');
            $table->string('sku');
            $table->decimal('qty', 12, 4);
            // values of customizable options, as for a cart
            $table->text('custom');
            // in the base currency: what it cost then, and what is offered
            $table->decimal('usual', 20, 4);
            $table->decimal('price', 20, 4)->nullable();
        });
        Schema::table('laragento_price', function (Blueprint $table) {
            // both days are included; a price with dates replaces the one without them, and later that one is back
            $table->date('from_date')->default('1970-01-01');
            $table->date('to_date')->default('9999-12-31');
            $table->dropUnique('laragento_price_once');
            $table->unique(['owner', 'owner_id', 'website_id', 'scope', 'target_id', 'qty', 'from_date', 'to_date'], 'laragento_price_once');
        });
    }

    public function down(): void
    {
        Schema::table('laragento_price', function (Blueprint $table) {
            $table->dropUnique('laragento_price_once');
            $table->dropColumn(['from_date', 'to_date']);
        });
        Schema::dropIfExists('laragento_quote_request_item');
        Schema::dropIfExists('laragento_quote_request');
    }
};
