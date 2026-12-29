<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pages and JSON go to the browser compressed, also when the web server does not do it. A web server that compresses leaves
 * such an answer as it is. STORE_GZIP=false switches it off.
 */
class Compress
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $content = $response instanceof BinaryFileResponse || $response instanceof StreamedResponse ? false : $response->getContent();
        $isText = preg_match('#^(text/|application/(json|vnd\.api\+json|xml|javascript))#', (string) $response->headers->get('Content-Type', 'text/html'));
        if (config('store.gzip') && is_string($content) && strlen($content) > 1024 && $isText && ! $response->headers->has('Content-Encoding')
            && in_array('gzip', $request->getEncodings(), true)) {
            $response->setContent(gzencode($content, 6));
            $response->headers->add(['Content-Encoding' => 'gzip', 'Content-Length' => (string) strlen($response->getContent())]);
            $response->setVary('Accept-Encoding', false);
        }

        return $response;
    }
}
