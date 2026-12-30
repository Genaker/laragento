<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Who asks for an account, see Laragento\B2B\AccountRequests. Nothing of Magento is changed */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_account_request', function (Blueprint $table) {
            $table->id();
            // waiting, approved or rejected
            $table->string('state', 10)->default('waiting')->index();
            $table->string('email')->index();
            $table->string('firstname');
            $table->string('lastname');
            $table->string('company')->nullable();
            $table->string('telephone')->nullable();
            $table->text('message')->nullable();
            $table->unsignedInteger('store_id');
            $table->unsignedBigInteger('customer_id')->nullable();
            // what the customer was told, and by whom
            $table->text('answer')->nullable();
            $table->string('author')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('decided_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('laragento_account_request');
    }
};
