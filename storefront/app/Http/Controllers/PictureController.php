<?php

namespace App\Http\Controllers;

use App\Pictures;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PictureController
{
    private const TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    /** The pictures of Magento, when it is on this computer */
    public function original(string $path): BinaryFileResponse
    {
        $isPicture = in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TYPES, true);
        $file = ($isPicture ? app(Pictures::class)->file($path) : null) ?? abort(404);

        return response()->file($file, ['Cache-Control' => 'public, max-age=86400']);
    }

    /** A smaller picture: /img/480/catalog/product/a/b/ab.jpg.avif. The next time the web server gives the file itself */
    public function resized(int $width, string $path): Response
    {
        $format = pathinfo($path, PATHINFO_EXTENSION);
        $bytes = (config('store.pictures') ? app(Pictures::class)->make(substr($path, 0, -strlen($format) - 1), $width, $format) : null) ?? abort(404);

        return response($bytes, 200, ['Content-Type' => "image/{$format}", 'Cache-Control' => 'public, max-age=2592000']);
    }
}
