<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The blog: posts with categories, tags and products. The tables of Magento stay as they are: only the IDs of stores and products are here */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('laragento_blog_post', function (Blueprint $table) {
            $table->id();
            // a store view of Magento, 0 is all of them
            $table->unsignedSmallInteger('store_id')->default(0);
            $table->string('title');
            $table->string('url_key')->unique();
            $table->text('short_content')->nullable();
            $table->longText('content')->nullable();
            // an address of a picture, or a path in the media folder of Magento
            $table->string('image', 500)->nullable();
            $table->string('author')->nullable();
            $table->boolean('is_active')->default(false);
            $table->dateTime('published_at');
            $table->string('meta_title')->nullable();
            $table->string('meta_description', 500)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('updated_at');
            // the list: the newest visible posts of a store view
            $table->index(['is_active', 'published_at']);
        });
        Schema::create('laragento_blog_category', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url_key')->unique();
            $table->integer('position')->default(0);
            $table->boolean('is_active')->default(true);
            $table->string('meta_title')->nullable();
            $table->string('meta_description', 500)->nullable();
        });
        Schema::create('laragento_blog_tag', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('url_key')->unique();
        });
        foreach (['category', 'tag', 'product'] as $what) {
            Schema::create("laragento_blog_post_{$what}", function (Blueprint $table) use ($what) {
                $table->unsignedBigInteger('post_id');
                $table->unsignedBigInteger("{$what}_id");
                $table->primary(['post_id', "{$what}_id"]);
                $table->index("{$what}_id");
            });
        }
    }

    public function down(): void
    {
        foreach (['post_product', 'post_tag', 'post_category', 'tag', 'category', 'post'] as $table) {
            Schema::dropIfExists("laragento_blog_{$table}");
        }
    }
};
