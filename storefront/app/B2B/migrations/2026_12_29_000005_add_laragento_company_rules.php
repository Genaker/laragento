<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a company may do: the smallest order, paying later, approval of orders, and its addresses. Only tables of Laragento are changed */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laragento_company', function (Blueprint $table) {
            // all sums are in the base currency; nothing in min_order and approval_from is the general value of config/b2b.php
            $table->decimal('min_order', 20, 4)->nullable();
            // how many days there are to pay; nothing is no payment terms
            $table->unsignedSmallInteger('payment_days')->nullable();
            // how much can be not paid yet; nothing is without a limit
            $table->decimal('credit_limit', 20, 4)->nullable();
            // orders from this sum wait for a supervisor, 0 is every order
            $table->decimal('approval_from', 20, 4)->nullable();
        });
        Schema::create('laragento_company_address', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            // the person; without a name it is the one who orders
            $table->string('firstname')->nullable();
            $table->string('lastname')->nullable();
            $table->string('company')->nullable();
            $table->text('street');
            $table->string('city');
            $table->unsignedInteger('region_id')->nullable();
            $table->string('region')->nullable();
            $table->string('postcode')->nullable();
            $table->string('country_id', 2);
            $table->string('telephone');
        });
        Schema::create('laragento_order_approval', function (Blueprint $table) {
            // the number of the order in Magento, which is on hold
            $table->string('number', 50)->primary();
            $table->unsignedBigInteger('company_id')->index();
            // waiting, approved or rejected
            $table->string('state', 10)->default('waiting');
            $table->unsignedInteger('decided_by')->nullable();
            $table->text('comment')->nullable();
            $table->dateTime('created_at');
            $table->dateTime('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_order_approval');
        Schema::dropIfExists('laragento_company_address');
        Schema::table('laragento_company', fn (Blueprint $table) => $table->dropColumn(['min_order', 'payment_days', 'credit_limit', 'approval_from']));
    }
};
