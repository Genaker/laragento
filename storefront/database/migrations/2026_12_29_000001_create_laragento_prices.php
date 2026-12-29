<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Companies with their customers, and prices for one customer or company. The tables of Magento stay as they are: only their IDs are here, without foreign keys */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_company', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->dateTime('created_at');
        });
        Schema::create('laragento_company_customer', function (Blueprint $table) {
            // a customer is in one company
            $table->unsignedInteger('customer_id')->primary();
            $table->unsignedBigInteger('company_id')->index();
        });
        Schema::create('laragento_price', function (Blueprint $table) {
            $table->id();
            // "customer" or "company", and its ID
            $table->string('owner', 10);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedInteger('product_id')->index();
            // from this quantity
            $table->decimal('qty', 12, 4)->default(1);
            // in the base currency
            $table->decimal('price', 20, 4);
            // the admin
            $table->string('author', 64)->nullable();
            $table->dateTime('updated_at');
            $table->unique(['owner', 'owner_id', 'product_id', 'qty'], 'laragento_price_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_price');
        Schema::dropIfExists('laragento_company_customer');
        Schema::dropIfExists('laragento_company');
    }
};
