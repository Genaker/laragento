<?php

namespace Laragento\Blog\Http;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laragento\Blog\Blog;
use Laragento\Blog\Content;
use Laragento\Modules\Products;

class BlogController
{
    public function __construct(protected Blog $blog, protected Shop $shop, protected Content $content) {}

    public function index(Request $request): View
    {
        $search = mb_substr(trim($request->string('q')->toString()), 0, 100);

        return $this->list($request, ['title' => __(config('blog.title')), 'description' => (string) config('blog.description'), 'search' => $search, 'query' => array_filter(['q' => $search])],
            fn (int $page) => $this->blog->posts($page, search: $search));
    }

    public function category(Request $request, string $key): View
    {
        $category = $this->blog->category($key) ?? abort(404);

        return $this->list($request, ['title' => $category['meta_title'] ?: $category['name'], 'heading' => $category['name'], 'description' => (string) $category['meta_description'],
            'path' => "category/{$key}"], fn (int $page) => $this->blog->posts($page, category: $category['id']));
    }

    public function tag(Request $request, string $key): View
    {
        $tag = $this->blog->tag($key) ?? abort(404);

        return $this->list($request, ['title' => $tag['name'], 'heading' => __('Tag').': '.$tag['name'], 'path' => "tag/{$key}"], fn (int $page) => $this->blog->posts($page, tag: $tag['id']));
    }

    public function archive(Request $request, string $month): View
    {
        abort_unless(checkdate((int) substr($month, 5), 1, (int) substr($month, 0, 4)), 404);

        return $this->list($request, ['title' => $this->blog->month($month), 'path' => "archive/{$month}"], fn (int $page) => $this->blog->posts($page, month: $month));
    }

    public function show(string $key): View
    {
        $post = $this->blog->post($key) ?? abort(404);

        return view('blog.post', $this->content->of((string) $post['content']) + ['post' => $post, 'related' => $this->blog->related($post), 'neighbours' => $this->blog->neighbours($post),
            // without the ones that the text shows already
            'products' => $post['products'] ? array_values(array_filter(Products::make()->cards($post['products'], $this->shop->group(), $this->shop->store()),
                fn ($card) => ! in_array($card['sku'], $this->content->skus((string) $post['content']), true))) : []]);
    }

    public function feed(): Response
    {
        abort_unless(config('blog.feed'), 404);

        return response('<?xml version="1.0" encoding="UTF-8"?>'."\n".view('blog.feed', ['posts' => $this->blog->posts()['posts']])->render())
            ->header('Content-Type', 'application/rss+xml; charset=utf-8');
    }

    protected function list(Request $request, array $about, \Closure $find): View
    {
        $found = $find(max(1, min(100000, $request->integer('p', 1))));
        // a page after the last one
        abort_if($found['page'] > max(1, $found['pages']), 404);

        return view('blog.index', $found + $about + ['heading' => $about['title'], 'description' => '', 'search' => '', 'path' => '', 'query' => []]);
    }
}
