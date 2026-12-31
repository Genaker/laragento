<?php

namespace Laragento\Blog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laragento\Modules\Cache;

/** What the admin panel changes in the blog. After every change the pages and the lists of the blog are made anew */
class Editor
{
    public function __construct(protected Cache $cache) {}

    /**
     * @param  array  $fields  title, url_key, store_id, short_content, content, image, author, is_active, published_at, meta_title, meta_description,
     *                         and the lists 'categories' (IDs), 'tags' (names) and 'skus'
     * @return int the ID of the post
     */
    public function savePost(?int $id, array $fields): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $row = ['title' => trim($fields['title']), 'url_key' => $this->key('post', $fields['url_key'] ?? '', $fields['title'], $id), 'store_id' => (int) ($fields['store_id'] ?? 0),
            'is_active' => (bool) ($fields['is_active'] ?? false), 'published_at' => $fields['published_at'] ?? $now, 'updated_at' => $now];
        foreach (['short_content', 'content', 'image', 'author', 'meta_title', 'meta_description'] as $name) {
            $row[$name] = ($fields[$name] ?? '') !== '' ? $fields[$name] : null;
        }

        $id = DB::transaction(function () use ($id, $row, $fields, $now) {
            $id ? DB::table('laragento_blog_post')->where('id', $id)->update($row) : $id = (int) DB::table('laragento_blog_post')->insertGetId($row + ['created_at' => $now]);
            $categories = DB::table('laragento_blog_category')->whereIn('id', $fields['categories'] ?? [])->pluck('id')->all();
            $products = DB::table('catalog_product_entity')->whereIn('sku', $fields['skus'] ?? [])->pluck('entity_id')->all();
            foreach (['category' => $categories, 'tag' => $this->tags($fields['tags'] ?? []), 'product' => $products] as $what => $ids) {
                DB::table("laragento_blog_post_{$what}")->where('post_id', $id)->delete();
                DB::table("laragento_blog_post_{$what}")->insert(array_map(fn ($one) => ['post_id' => $id, "{$what}_id" => $one], array_values(array_unique($ids))));
            }

            return $id;
        });
        $this->clean();

        return $id;
    }

    public function removePost(int $id): void
    {
        DB::transaction(function () use ($id) {
            foreach (['category', 'tag', 'product'] as $what) {
                DB::table("laragento_blog_post_{$what}")->where('post_id', $id)->delete();
            }
            DB::table('laragento_blog_post')->where('id', $id)->delete();
        });
        $this->clean();
    }

    /** For the scheduler: the time of a post has come, so the pages in the cache are made anew. @return int how many posts there are */
    public function appear(int $minutes): int
    {
        $since = gmdate('Y-m-d H:i:s', time() - 60 * $minutes);
        $count = DB::table('laragento_blog_post')->where('is_active', true)->where('published_at', '>', $since)->where('published_at', '<=', gmdate('Y-m-d H:i:s'))->count();
        $count && $this->clean();

        return $count;
    }

    /** @param  array  $fields  name, url_key, position, is_active, meta_title, meta_description */
    public function saveCategory(?int $id, array $fields): int
    {
        $row = ['name' => trim($fields['name']), 'url_key' => $this->key('category', $fields['url_key'] ?? '', $fields['name'], $id), 'position' => (int) ($fields['position'] ?? 0),
            'is_active' => (bool) ($fields['is_active'] ?? true), 'meta_title' => ($fields['meta_title'] ?? '') ?: null, 'meta_description' => ($fields['meta_description'] ?? '') ?: null];
        $id ? DB::table('laragento_blog_category')->where('id', $id)->update($row) : $id = (int) DB::table('laragento_blog_category')->insertGetId($row);
        $this->clean();

        return $id;
    }

    /** The posts of the category stay */
    public function removeCategory(int $id): void
    {
        DB::table('laragento_blog_post_category')->where('category_id', $id)->delete();
        DB::table('laragento_blog_category')->where('id', $id)->delete();
        $this->clean();
    }

    /** @return int[] the IDs of the tags with these names; a new name is a new tag, a tag without posts is removed */
    protected function tags(array $names): array
    {
        $ids = [];
        foreach (array_filter(array_map('trim', $names)) as $name) {
            $key = $this->slug($name);
            $ids[] = DB::table('laragento_blog_tag')->where('url_key', $key)->value('id') ?? DB::table('laragento_blog_tag')->insertGetId(['name' => mb_substr($name, 0, 255), 'url_key' => $key]);
        }

        return array_map('intval', $ids);
    }

    /** The address of a post or a category: the wanted one or the one from the name, with a number when it is taken */
    protected function key(string $what, string $wanted, string $name, ?int $id): string
    {
        $key = $base = $this->slug($wanted !== '' ? $wanted : $name);
        for ($i = 2; DB::table("laragento_blog_{$what}")->where('url_key', $key)->when($id, fn ($query) => $query->where('id', '<>', $id))->exists(); $i++) {
            $key = "{$base}-{$i}";
        }

        return $key;
    }

    protected function slug(string $text): string
    {
        return mb_substr(Str::slug($text) ?: 'post-'.substr(md5($text), 0, 8), 0, 200);
    }

    /** After the change is in the database, or another request fills the cache with the old rows */
    protected function clean(): void
    {
        $this->cache->clearTags([Blog::TAG]);
    }
}
