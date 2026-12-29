<?php

namespace App\Http\Middleware;

use App\Captcha;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ->middleware('captcha:contact'), see App\Captcha */
class CheckCaptcha
{
    public function __construct(protected Captcha $captcha) {}

    public function handle(Request $request, Closure $next, string $form): Response
    {
        $this->captcha->check($form, $request);

        return $next($request);
    }
}
