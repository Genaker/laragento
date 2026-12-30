<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Lists of products with a name, several for a customer, see Laragento\ShoppingLists\ShoppingLists. Nothing of Magento is changed */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_shopping_list', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('customer_id')->index();
            $table->string('name');
            $table->timestamp('updated_at')->nullable();
        });
        Schema::create('laragento_shopping_list_item', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('list_id');
            $table->unsignedInteger('product_id');
            $table->decimal('qty', 12, 4);
            // the color, the size and the options of the customer
            $table->text('choice');
            // the same product with the same choice is one row
            $table->char('mark', 40);
            $table->unique(['list_id', 'product_id', 'mark'], 'laragento_shopping_list_row');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_shopping_list_item');
        Schema::dropIfExists('laragento_shopping_list');
    }
};
