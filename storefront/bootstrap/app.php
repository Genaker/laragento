<?php

use App\Http\Middleware\AskPage;
use App\Http\Middleware\CheckCaptcha;
use App\Http\Middleware\ClearCache;
use App\Http\Middleware\Compress;
use App\Http\Middleware\KeepPage;
use App\Http\Middleware\PageCache;
use App\Http\Middleware\ReadableInput;
use App\Http\Middleware\UseStoreView;
use App\Http\Middleware\VisitorSession;
use App\Shop;
use App\Widgets;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Laragento\Modules\Content;
use Laragento\Modules\ModuleException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(fn (Middleware $middleware) => $middleware
        ->prepend([Compress::class, KeepPage::class, ClearCache::class])
        ->append(ReadableInput::class)
        ->web(append: [UseStoreView::class, AskPage::class, PageCache::class], replace: [StartSession::class => VisitorSession::class])
        ->encryptCookies(except: [VisitorSession::COOKIE, VisitorSession::VARY])
        ->alias(['captcha' => CheckCaptcha::class]))
    ->withExceptions(function (Exceptions $exceptions): void {
        // the API answers with JSON also about mistakes, whatever the client accepts
        $isJson = fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson();
        $exceptions->shouldRenderJsonWhen($isJson);
        // "There are not enough 24-MB01": the visitor sees the reason, and nothing is broken
        $exceptions->dontReport(ModuleException::class);
        $exceptions->dontFlash(['details']);
        // $request->string('q') of "?q[]=bag": the request is wrong, not the store
        $exceptions->map(fn (ErrorException $e) => $e->getMessage() === 'Array to string conversion' && str_ends_with($e->getFile(), 'Support/Stringable.php')
            ? new BadRequestHttpException('A text is expected, not a list', $e) : $e);
        // the page "404 Not Found" of the admin panel
        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($isJson) {
            if (! $request->routeIs('page') || $isJson($request)) {
                return null;
            }
            $shop = app(Shop::class);
            app(Widgets::class)->on('cms_noroute_index');

            return response()->view('missing', ['page' => Content::make()->notFound($shop->store(), $shop->group())], 404);
        });
        $exceptions->render(fn (ModuleException $e, Request $request) => match (true) {
            $isJson($request) => response()->json(['message' => __($e->getMessage())], 422),
            // "back" from a page that cannot be shown would come to this page again and again
            $request->isMethodSafe() => response()->view('problem', ['message' => __($e->getMessage())], 422),
            default => back()->withInput($request->except(['password', 'password_confirmation', 'current_password', 'details']))->withErrors(__($e->getMessage())),
        });
    })->create();
