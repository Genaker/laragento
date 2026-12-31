<?php

use App\Http\Middleware\AdminOnly;
use Illuminate\Support\Facades\Route;
use Laragento\Api;
use Laragento\Blog\Http\AdminBlogController;
use Laragento\Blog\Http\BlogController;

Route::controller(BlogController::class)->prefix(config('blog.path'))->group(function () {
    Route::get('/', 'index')->name('blog');
    Route::get('feed', 'feed')->name('blog.feed');
    Route::get('category/{key}', 'category')->where('key', '[a-z0-9-]+')->name('blog.category');
    Route::get('archive/{month}', 'archive')->where('month', '\d{4}-(0[1-9]|1[0-2])')->name('blog.archive');
    Route::get('tag/{key}', 'tag')->where('key', '[a-z0-9-]+')->name('blog.tag');
    Route::get('{key}', 'show')->where('key', '[a-z0-9-]+')->name('blog.post');
});

if (config('admin.path') !== '') {
    // the editor of the posts; the files are the same for everybody and are kept by the browser
    Route::get(config('admin.path').'/blog-files/{file}', fn (string $file) => response()->file(__DIR__."/assets/{$file}", [
        'Cache-Control' => 'public, max-age=604800', 'Content-Type' => ['js' => 'text/javascript', 'css' => 'text/css', 'txt' => 'text/plain'][pathinfo($file, PATHINFO_EXTENSION)].'; charset=utf-8',
    ]))
        ->whereIn('file', ['suneditor.min.js', 'suneditor.min.css', 'suneditor-LICENSE.txt', 'editor.js'])->name('admin.blog-files');
    Route::controller(AdminBlogController::class)->prefix(config('admin.path'))->middleware(AdminOnly::class)->group(function () {
        Route::post('blog-posts', 'createPost')->name('admin.blog-posts.create');
        Route::post('blog-posts/images', 'upload')->name('admin.blog-posts.upload');
        Route::put('blog-posts/{id}', 'savePost')->where('id', Api::ID)->name('admin.blog-posts.save');
        Route::delete('blog-posts/{id}', 'removePost')->where('id', Api::ID)->name('admin.blog-posts.remove');
        Route::post('blog-categories', 'createCategory')->name('admin.blog-categories.create');
        Route::put('blog-categories/{id}', 'saveCategory')->where('id', Api::ID)->name('admin.blog-categories.save');
        Route::delete('blog-categories/{id}', 'removeCategory')->where('id', Api::ID)->name('admin.blog-categories.remove');
    });
}
