<?php

use App\Http\Middleware\ClearCache;
use App\Http\Middleware\Compress;
use App\Http\Middleware\PageCache;
use App\Http\Middleware\UseStoreView;
use App\Overrides;
use App\Shop;
use App\Widgets;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laragento\Modules\Content;
use Laragento\Modules\ModuleException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

Overrides::from(dirname(__DIR__).'/overrides', __DIR__.'/cache/overrides');
Overrides::replace(require __DIR__.'/../config/overrides.php', dirname(__DIR__));

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(fn (Middleware $middleware) => $middleware
        ->prepend([Compress::class, ClearCache::class])
        ->web(append: [UseStoreView::class, PageCache::class]))
    ->withExceptions(function (Exceptions $exceptions): void {
        // the API answers with JSON also about mistakes, whatever the client accepts
        $isJson = fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson();
        $exceptions->shouldRenderJsonWhen($isJson);
        // "There are not enough 24-MB01": the visitor sees the reason, and nothing is broken
        $exceptions->dontReport(ModuleException::class);
        $exceptions->dontFlash(['details']);
        // the page "404 Not Found" of the admin panel
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isJson) {
            if (! $request->routeIs('page') || $isJson($request)) {
                return null;
            }
            $shop = app(Shop::class);
            app(Widgets::class)->on('cms_noroute_index');

            return response()->view('missing', ['page' => Content::notFound($shop->store(), $shop->group())], 404);
        });
        $exceptions->render(fn (ModuleException $e, Request $request) => $isJson($request)
            ? response()->json(['message' => __($e->getMessage())], 422)
            : back()->withInput($request->except(['password', 'password_confirmation', 'current_password', 'details']))->withErrors(__($e->getMessage())));
    })->create();
