<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A list that others may see too, see Laragento\ShoppingLists\SharingAsked */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('laragento_shopping_list', fn (Blueprint $table) => $table->boolean('is_shared')->default(false));
    }

    public function down(): void
    {
        Schema::table('laragento_shopping_list', fn (Blueprint $table) => $table->dropColumn('is_shared'));
    }
};
