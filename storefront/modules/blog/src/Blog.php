<?php

namespace Laragento\Blog;

use App\Shop;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laragento\Modules\Cache;

/**
 * What the pages of the blog show. Everything is read with a few queries and kept in the cache of the store with the tag "blog", and the
 * pages themselves are in the cache of whole pages with this tag; the Editor cleans it when something is saved.
 */
class Blog
{
    public const TAG = 'blog';

    private const LIST = ['p.id', 'p.title', 'p.url_key', 'p.short_content', 'p.image', 'p.author', 'p.published_at'];

    public function __construct(protected Shop $shop, protected Cache $cache) {}

    /** The address of a page of the blog: address('category/news') */
    public function address(string $rest = '', array $query = []): string
    {
        return $this->shop->address(trim(config('blog.path').'/'.$rest, '/'), $query);
    }

    /** The picture of a post: a whole address, or a path in the media folder of Magento */
    public function image(?string $image): ?string
    {
        return match (true) {
            $image === null || $image === '' => null,
            (bool) preg_match('~^(https?:)?/~', $image) => $image,
            default => '/media/'.ltrim($image, '/'),
        };
    }

    /** "29 December 2026" in the language of the page */
    public function day(string $time): string
    {
        return Carbon::parse($time, 'UTC')->translatedFormat('j F Y');
    }

    /**
     * A page of the list: all posts, the ones of a category or a tag, or the ones with some words
     *
     * @return array{posts: array, page: int, pages: int, total: int}
     */
    public function posts(int $page = 1, ?int $category = null, ?int $tag = null, string $search = '', ?string $month = null): array
    {
        $size = max(1, (int) config('blog.per_page'));
        $page = max(1, $page);
        $find = function () use ($page, $size, $category, $tag, $search, $month) {
            $query = $this->visible();
            if ($month !== null) {
                // "2026-12": from its first second to the first second of the next month
                $query->where('p.published_at', '>=', "{$month}-01 00:00:00")->where('p.published_at', '<', gmdate('Y-m-d H:i:s', strtotime("{$month}-01 00:00:00 UTC +1 month")));
            }
            foreach (['category' => $category, 'tag' => $tag] as $what => $id) {
                if ($id !== null) {
                    $query->whereIn('p.id', DB::table("laragento_blog_post_{$what}")->where("{$what}_id", $id)->select('post_id'));
                }
            }
            if ($search !== '') {
                $like = '%'.addcslashes(mb_strtolower($search), '%_\\').'%';
                $query->where(fn ($where) => $where->whereRaw('lower(p.title) like ?', [$like])->orWhereRaw('lower(p.short_content) like ?', [$like]));
            }
            $total = (clone $query)->count();

            return ['posts' => $total ? $this->rows($query->forPage($page, $size)) : [], 'page' => $page, 'pages' => (int) ceil($total / $size), 'total' => $total];
        };

        // what people look for has no end, so it is not kept
        return $search !== '' ? $find() : $this->remember("posts.{$page}.{$category}.{$tag}.{$month}", $find);
    }

    /** @return array|null a visible post with its 'categories', 'tags' and 'products' (IDs) */
    public function post(string $key): ?array
    {
        return $this->remember('post.'.md5($key), function () use ($key) {
            $post = $this->visible()->where('p.url_key', $key)->first();
            if (! $post) {
                return null;
            }
            $of = fn (string $what) => DB::table("laragento_blog_post_{$what} as l")->join("laragento_blog_{$what} as t", 't.id', '=', "l.{$what}_id")
                ->where('l.post_id', $post->id)->orderBy('t.name')->get(['t.id', 't.name', 't.url_key'])->map(fn ($row) => (array) $row)->all();

            return (array) $post + ['categories' => $of('category'), 'tags' => $of('tag'),
                'products' => DB::table('laragento_blog_post_product')->where('post_id', $post->id)->orderBy('product_id')->pluck('product_id')->all()];
        });
    }

    /** @return array the newest posts */
    public function recent(?int $limit = null): array
    {
        $limit ??= (int) config('blog.recent');

        return $limit > 0 ? $this->remember("recent.{$limit}", fn () => $this->rows($this->visible()->limit($limit))) : [];
    }

    /** @return array other posts of the same categories, the newest first */
    public function related(array $post, int $limit = 3): array
    {
        $categories = array_column($post['categories'], 'id');

        return $categories ? $this->remember("related.{$post['id']}.{$limit}", fn () => $this->rows($this->visible()->where('p.id', '<>', $post['id'])
            ->whereIn('p.id', DB::table('laragento_blog_post_category')->whereIn('category_id', $categories)->select('post_id'))->limit($limit))) : [];
    }

    /** @return array the posts about a product, for its page */
    public function ofProduct(int $product, ?int $limit = null): array
    {
        $limit ??= (int) config('blog.on_product');

        return $limit > 0 ? $this->remember("product.{$product}.{$limit}", fn () => $this->rows($this->visible()
            ->whereIn('p.id', DB::table('laragento_blog_post_product')->where('product_id', $product)->select('post_id'))->limit($limit))) : [];
    }

    /** @return array{older: array|null, newer: array|null} the posts before and after this one */
    public function neighbours(array $post): array
    {
        return $this->remember("neighbours.{$post['id']}", fn () => [
            'older' => $this->rows($this->visible()->where('p.published_at', '<', $post['published_at'])->limit(1))[0] ?? null,
            'newer' => $this->rows($this->visible()->where('p.published_at', '>', $post['published_at'])->reorder('p.published_at')->limit(1))[0] ?? null,
        ]);
    }

    /** @return array<string, int> "2026-12" => how many posts, the newest month first */
    public function months(int $limit = 12): array
    {
        return $this->remember("months.{$limit}", fn () => array_slice(array_count_values(
            $this->visible()->limit(5000)->pluck('p.published_at')->map(fn ($time) => substr((string) $time, 0, 7))->all()
        ), 0, $limit, true));
    }

    /** "December 2026" in the language of the page */
    public function month(string $month): string
    {
        return Str::ucfirst(Carbon::parse("{$month}-01", 'UTC')->translatedFormat('F Y'));
    }

    /** @return array the categories that are on, by their position */
    public function categories(): array
    {
        return $this->remember('categories', fn () => DB::table('laragento_blog_category')->where('is_active', true)->orderBy('position')->orderBy('name')
            ->get(['id', 'name', 'url_key', 'meta_title', 'meta_description'])->map(fn ($row) => (array) $row)->all());
    }

    /** @return array the tags that visible posts have, the most used first */
    public function tags(int $limit = 30): array
    {
        return $this->remember("tags.{$limit}", fn () => DB::table('laragento_blog_tag as t')->join('laragento_blog_post_tag as l', 'l.tag_id', '=', 't.id')
            ->whereIn('l.post_id', $this->visible()->reorder()->select('p.id'))->groupBy('t.id', 't.name', 't.url_key')
            ->orderByRaw('count(*) desc')->orderBy('t.name')->limit($limit)->get(['t.id', 't.name', 't.url_key'])->map(fn ($row) => (array) $row)->all());
    }

    public function category(string $key): ?array
    {
        return collect($this->categories())->firstWhere('url_key', $key);
    }

    public function tag(string $key): ?array
    {
        return $this->remember('tag.'.md5($key), fn () => ($tag = DB::table('laragento_blog_tag')->where('url_key', $key)->first(['id', 'name', 'url_key'])) ? (array) $tag : null);
    }

    /** @return array for sitemap.xml: every visible post, the list and the categories */
    public function sitemap(): array
    {
        return $this->remember('sitemap', function () {
            $url = fn (string $rest, ?string $changed, string $priority) => ['url' => trim(config('blog.path').'/'.$rest, '/'), 'changed' => $changed ? substr($changed, 0, 10) : null,
                'often' => 'weekly', 'priority' => $priority, 'images' => []];

            return [$url('', null, '0.5'), ...array_map(fn ($category) => $url("category/{$category['url_key']}", null, '0.4'), $this->categories()),
                ...$this->visible()->limit(5000)->get(['p.url_key', 'p.updated_at'])->map(fn ($post) => $url($post->url_key, $post->updated_at, '0.5'))->all()];
        });
    }

    /** The posts that visitors of this store view see now, the newest first */
    protected function visible(): Builder
    {
        return DB::table('laragento_blog_post as p')->where('p.is_active', true)->where('p.published_at', '<=', gmdate('Y-m-d H:i:s'))
            ->whereIn('p.store_id', [0, $this->shop->store()])->orderByDesc('p.published_at')->orderByDesc('p.id');
    }

    protected function rows(Builder $query): array
    {
        return $query->get(self::LIST)->map(fn ($row) => (array) $row)->all();
    }

    protected function remember(string $key, \Closure $make): mixed
    {
        // a page with something of the blog is cleaned with the blog
        $this->cache->tag(self::TAG);

        return $this->cache->remember(Cache::DATA, "blog.{$this->shop->store()}.{$key}", $make, [self::TAG]);
    }
}
