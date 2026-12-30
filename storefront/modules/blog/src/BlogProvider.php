<?php

namespace Laragento\Blog;

use App\Events\SitemapAsked;
use App\Features;
use App\Slots;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Laragento\Blog\Admin\CategoryGrid;
use Laragento\Blog\Admin\PostGrid;

/** "blog" in STORE_ENTERPRISE: posts, categories and tags, edited in the admin panel of the store. The Composer package genaker/laragento-blog */
class BlogProvider extends ServiceProvider
{
    public const FEATURE = 'blog';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/blog.php', 'blog');
        $this->app->scoped(Blog::class);
        config([
            'enterprise.features' => array_values(array_unique([...config('enterprise.features'), self::FEATURE])),
            // the pages of the blog are the same for everybody: they are in the cache of whole pages
            'store.cached_routes' => array_values(array_unique([...config('store.cached_routes', []), 'blog', 'blog.category', 'blog.tag', 'blog.archive', 'blog.post'])),
            'store.module_namespaces' => array_values(array_unique([...config('store.module_namespaces', []), 'Laragento\\Blog\\', 'Laragento\\Blog\\Http\\'])),
        ]);
    }

    public function boot(Slots $slots, Features $features): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../migrations');
        $this->loadJsonTranslationsFrom(__DIR__.'/../lang');
        View::addLocation(__DIR__.'/../views');
        if (! $features->isOn(self::FEATURE)) {
            return;
        }
        $slots->add('footer', 'blog.footer');
        $slots->add('product.bottom', 'blog.product');
        $slots->add('home.bottom', 'blog.home');
        config(['admin.grids' => config('admin.grids') + ['blog-posts' => PostGrid::class, 'blog-categories' => CategoryGrid::class]]);
        Event::listen(function (SitemapAsked $asked) {
            $asked->part === null ? $asked->parts[] = 'blog' : null;
            $asked->part === 'blog' ? $asked->urls = $this->app->make(Blog::class)->sitemap() : null;
        });
        // after the routes of the store
        $this->app->booted(function () {
            if (! $this->app->routesAreCached()) {
                Route::middleware('web')->group(__DIR__.'/../routes.php');
                Route::getRoutes()->refreshNameLookups();
                Route::getRoutes()->refreshActionLookups();
            }
        });
    }
}
