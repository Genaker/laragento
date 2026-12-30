<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** For which company an order was made: it stays so when the customer leaves the company. Only a table of Laragento */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_company_order', function (Blueprint $table) {
            // entity_id of the order in Magento
            $table->unsignedInteger('order_id')->primary();
            $table->unsignedBigInteger('company_id')->index();
        });
        // the orders made before: for the company in which the customer is now
        DB::table('laragento_company_order')->insertUsing(['order_id', 'company_id'], DB::table('sales_order as o')
            ->join('laragento_company_customer as m', 'm.customer_id', '=', 'o.customer_id')->select(['o.entity_id', 'm.company_id']));
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_company_order');
    }
};
