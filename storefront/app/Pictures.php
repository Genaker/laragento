<?php

namespace App;

use Illuminate\Support\Facades\Http;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Laragento\Modules\Urls;

/**
 * The pictures of Magento in the size of the place where they are shown, as AVIF and WebP. A picture is made at its first request
 * and kept in public/img, so the web server gives it the next time. To make them again, delete that folder.
 */
class Pictures
{
    public const WIDTHS = [80, 160, 240, 320, 480, 640, 800, 1200, 1600];

    /** The best one is first: a browser takes the first that it knows */
    public const FORMATS = ['avif' => 50, 'webp' => 78];

    /** catalog/product/a/b/ab.jpg of https://shop.example.com/media/catalog/product/a/b/ab.jpg; null is "not a picture that can be resized" */
    public static function path(?string $url): ?string
    {
        $at = strpos((string) $url, '/media/');

        return $at !== false && preg_match('/\.(jpe?g|png)$/i', $url) && ! str_contains($url, '..') ? substr($url, $at + 7) : null;
    }

    public static function address(string $path, int $width, string $format): string
    {
        return "/img/{$width}/{$path}.{$format}";
    }

    /** For srcset: every width of the place */
    public static function set(string $path, array $widths, string $format): string
    {
        return implode(', ', array_map(fn ($width) => static::address($path, $width, $format)." {$width}w", $widths));
    }

    /** @return string|null the bytes of the picture; null when there is no such picture, width or format */
    public static function make(string $path, int $width, string $format): ?string
    {
        if (! in_array($width, self::WIDTHS, true) || ! isset(self::FORMATS[$format]) || static::path("/media/{$path}") === null) {
            return null;
        }
        $source = static::source($path);
        if ($source === null) {
            return null;
        }
        // a small picture stays as it is
        $bytes = ImageManager::usingDriver(\Intervention\Image\Drivers\Gd\Driver::class)->decodeBinary($source)->scaleDown(width: $width)
            ->encodeUsingFormat($format === 'avif' ? Format::AVIF : Format::WEBP, quality: self::FORMATS[$format])->toString();
        $file = public_path(static::address($path, $width, $format));
        // a folder that cannot be written is not a reason to show nothing
        if (is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true) || is_dir(dirname($file))) {
            $part = $file.'.'.getmypid();
            @file_put_contents($part, $bytes) !== false && @rename($part, $file);
        }

        return $bytes;
    }

    /** From the folder of Magento on this computer, or from its address */
    private static function source(string $path): ?string
    {
        $root = config('store.root') ? realpath(config('store.root').'/pub/media') : false;
        $file = $root ? realpath("{$root}/{$path}") : false;
        if ($file && str_starts_with($file, $root.DIRECTORY_SEPARATOR)) {
            return file_get_contents($file);
        }
        $base = config('store.media') ?: Urls::media('');
        if (! preg_match('#^https?://#', (string) $base)) {
            return null;
        }
        $answer = Http::timeout(10)->get(rtrim($base, '/').'/'.$path);

        return $answer->successful() ? $answer->body() : null;
    }
}
