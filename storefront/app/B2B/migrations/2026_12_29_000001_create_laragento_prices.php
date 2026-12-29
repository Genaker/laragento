<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Companies with their customers, baskets of products, and prices for one customer or company. The tables of Magento stay as they are: only their IDs are here, without foreign keys */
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
            // sees the orders of the company, adds and removes its customers
            $table->boolean('is_supervisor')->default(false);
        });
        // a group of products with one price or discount
        Schema::create('laragento_basket', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->dateTime('created_at');
        });
        Schema::create('laragento_basket_product', function (Blueprint $table) {
            $table->unsignedBigInteger('basket_id');
            $table->unsignedInteger('product_id')->index();
            $table->primary(['basket_id', 'product_id']);
        });
        // with everything that is in it now, and in its subcategories
        Schema::create('laragento_basket_category', function (Blueprint $table) {
            $table->unsignedBigInteger('basket_id');
            $table->unsignedInteger('category_id')->index();
            $table->primary(['basket_id', 'category_id']);
        });
        Schema::create('laragento_price', function (Blueprint $table) {
            $table->id();
            // "customer" or "company", and its ID
            $table->string('owner', 10);
            $table->unsignedBigInteger('owner_id');
            // "product", "basket" or "all", and its ID; 0 for all
            // 0 is all websites, as in Magento
            $table->unsignedInteger('website_id')->default(0);
            $table->string('scope', 10);
            $table->unsignedBigInteger('target_id')->default(0);
            // from this quantity
            $table->decimal('qty', 12, 4)->default(1);
            // one of them: a price in the base currency, or a discount in percent of the usual price
            $table->decimal('price', 20, 4)->nullable();
            $table->decimal('percent', 7, 4)->nullable();
            // the admin
            $table->string('author', 64)->nullable();
            $table->dateTime('updated_at');
            $table->unique(['owner', 'owner_id', 'website_id', 'scope', 'target_id', 'qty'], 'laragento_price_once');
            $table->index(['scope', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_price');
        Schema::dropIfExists('laragento_basket_category');
        Schema::dropIfExists('laragento_basket_product');
        Schema::dropIfExists('laragento_basket');
        Schema::dropIfExists('laragento_company_customer');
        Schema::dropIfExists('laragento_company');
    }
};
