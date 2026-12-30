<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Roles in a company, its ways to pay and of delivery, prices of another company, the day of delivery of an order, units of sale. Only tables of Laragento are changed */
return new class extends Migration
{
    public function up(): void
    {
        // supervisor, approver, buyer or viewer, see Laragento\B2B\Role
        Schema::table('laragento_company_customer', fn (Blueprint $table) => $table->string('role', 20)->default('buyer'));
        DB::table('laragento_company_customer')->where('is_supervisor', true)->update(['role' => 'supervisor']);
        Schema::table('laragento_company_customer', fn (Blueprint $table) => $table->dropColumn('is_supervisor'));
        Schema::table('laragento_company', function (Blueprint $table) {
            // JSON lists of codes; nothing is all of them
            $table->text('payments')->nullable();
            $table->text('deliveries')->nullable();
            // the company whose prices are used where this one has none
            $table->unsignedBigInteger('prices_from')->nullable();
        });
        Schema::create('laragento_order_detail', function (Blueprint $table) {
            // the number of the order in Magento
            $table->string('number', 50)->primary();
            $table->date('delivery_date')->nullable();
        });
        Schema::create('laragento_unit', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('product_id');
            $table->string('name', 100);
            // how many pieces are in it
            $table->decimal('qty', 12, 4);
            // of one piece, in the base currency; nothing is the usual price
            $table->decimal('price', 20, 6)->nullable();
            $table->unique(['product_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_unit');
        Schema::dropIfExists('laragento_order_detail');
        Schema::table('laragento_company', fn (Blueprint $table) => $table->dropColumn(['payments', 'deliveries', 'prices_from']));
        Schema::table('laragento_company_customer', fn (Blueprint $table) => $table->boolean('is_supervisor')->default(false));
        DB::table('laragento_company_customer')->where('role', 'supervisor')->update(['is_supervisor' => true]);
        Schema::table('laragento_company_customer', fn (Blueprint $table) => $table->dropColumn('role'));
    }
};
