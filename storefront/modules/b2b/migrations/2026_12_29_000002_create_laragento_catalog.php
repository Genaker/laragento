<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What is hidden or shown for everyone, a company or a customer, see Laragento\B2B\CustomerCatalog. Nothing of Magento is changed */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_catalog', function (Blueprint $table) {
            $table->id();
            // everyone, company or customer
            $table->string('owner', 10);
            $table->unsignedBigInteger('owner_id')->default(0);
            // 0 is all websites, as in Magento
            $table->unsignedInteger('website_id')->default(0);
            // product or category
            $table->string('scope', 10);
            $table->unsignedInteger('target_id');
            $table->boolean('is_shown');
            $table->string('author')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unique(['owner', 'owner_id', 'website_id', 'scope', 'target_id'], 'laragento_catalog_row');
            $table->index(['scope', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_catalog');
    }
};
