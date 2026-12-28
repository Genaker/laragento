<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(web: __DIR__.'/../routes/web.php', api: __DIR__.'/../routes/api.php', commands: __DIR__.'/../routes/console.php')
    ->withMiddleware(fn (Middleware $middleware) => $middleware
        ->prepend(App\Http\Middleware\ClearCache::class)
        ->web(append: [App\Http\Middleware\UseStoreView::class, App\Http\Middleware\PageCache::class]))
    ->withExceptions(function (Exceptions $exceptions): void {
        // "There are not enough 24-MB01": the visitor sees the reason, and nothing is broken
        $exceptions->dontReport(ModuleException::class);
        $exceptions->render(fn (ModuleException $e, Request $request) => $request->expectsJson()
            ? response()->json(['message' => __($e->getMessage())], 422)
            : back()->withInput($request->except(['password', 'current_password']))->withErrors(__($e->getMessage())));
    })->create();
