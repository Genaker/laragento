<?php

namespace App;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Intervention\Image\Drivers\Gd\Driver;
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

    /**
     * /media/... of Magento, or the address from the settings. With a width it is the address of a smaller picture:
     * app(Pictures::class)->url($item['image'], width: 480), app(Pictures::class)->url($item['image'], width: 480, format: 'avif')
     */
    public function url(?string $url, ?int $width = null, string $format = 'webp'): ?string
    {
        $path = $width !== null && config('store.pictures') ? $this->path($url) : null;
        if ($path !== null) {
            return app(Pictures::class)->address($path, $width, $format);
        }
        $media = config('store.media');

        return $url !== null && $media ? preg_replace('~^'.$this->ofMagento().'~', rtrim($media, '/').'/', $url) : $url;
    }

    /** For a regular expression: how the addresses of the pictures begin in the database */
    protected function ofMagento(): string
    {
        return '(?:'.preg_quote(Urls::make()->media(''), '~').'|/media/)';
    }

    /**
     * HTML of the admin panel with the addresses of its pictures. The pictures wait until they are near the screen;
     * with $first the first one is loaded at once, as the biggest thing at the top of the page.
     */
    public function html(string $html, bool $first = false): string
    {
        $html = preg_replace_callback('~(?<=["\'(])'.$this->ofMagento().'[^"\')]+~', fn ($found) => $this->url($found[0]), $html);
        $sized = config('store.pictures') && ! str_contains($html, '<picture');

        return preg_replace_callback('~<img\b[^>]*>~i', function ($found) use (&$first, $sized) {
            $tag = $found[0];
            if (! preg_match('~\s(loading|fetchpriority)=~i', $tag)) {
                $tag = substr_replace($tag, $first ? ' fetchpriority="high"' : ' loading="lazy" decoding="async"', 4, 0);
            }
            $first = false;
            // a picture of a text can be as wide as the page
            $path = $sized && preg_match('~\ssrc=(["\'])(.*?)\1~i', $tag, $source) && ! preg_match('~\ssrcset=~i', $tag) ? $this->path($source[2]) : null;
            $sources = $path === null ? '' : implode('', array_map(fn ($format) => '<source type="image/'.$format.'" srcset="'
                .e($this->set($path, [480, 800, 1200, 1600], $format)).'" sizes="100vw">', array_keys(self::FORMATS)));

            return $path === null ? $tag : "<picture>{$sources}{$tag}</picture>";
        }, $html);
    }

    /** Folders of pub/media that the web server of Magento does not give either: files of customers and of imports */
    protected const CLOSED = '#^(customer|customer_address|downloadable|import|custom_options|tmp)[/\\\\]#';

    /** catalog/product/a/b/ab.jpg of https://shop.example.com/media/catalog/product/a/b/ab.jpg; null is "not a picture that can be resized" */
    public function path(?string $url): ?string
    {
        $at = strpos((string) $url, '/media/');

        // "?" and "%": the same picture must not have endless names, each of them resized and kept
        return $at !== false && preg_match('/\.(jpe?g|png)$/i', $url) && ! preg_match('/\.\.|[?#%\\\\]/', $url) ? substr($url, $at + 7) : null;
    }

    public function address(string $path, int $width, string $format): string
    {
        return "/img/{$width}/{$path}.{$format}";
    }

    /** For srcset: every width of the place */
    public function set(string $path, array $widths, string $format): string
    {
        return implode(', ', array_map(fn ($width) => $this->address($path, $width, $format)." {$width}w", $widths));
    }

    /** @return string|null the bytes of the picture; null when there is no such picture, width or format */
    public function make(string $path, int $width, string $format): ?string
    {
        if (! in_array($width, self::WIDTHS, true) || ! isset(self::FORMATS[$format]) || $this->path("/media/{$path}") === null) {
            return null;
        }
        $source = $this->source($path);
        if ($source === null) {
            return null;
        }
        // a small picture stays as it is
        $bytes = ImageManager::usingDriver(Driver::class)->decodeBinary($source)->scaleDown(width: $width)
            ->encodeUsingFormat($format === 'avif' ? Format::AVIF : Format::WEBP, quality: self::FORMATS[$format])->toString();
        $this->keep(public_path($this->address($path, $width, $format)), $bytes);

        return $bytes;
    }

    /** A folder that cannot be written is not a reason to show nothing */
    protected function keep(string $file, string $bytes): void
    {
        if (is_dir(dirname($file)) || @mkdir(dirname($file), 0775, true) || is_dir(dirname($file))) {
            $part = $file.'.'.getmypid();
            @file_put_contents($part, $bytes) !== false && @rename($part, $file);
        }
    }

    /** The original in the folder of Magento, when it is on this computer; never a file from outside of pub/media */
    public function file(string $path): ?string
    {
        $root = config('store.root') ? realpath(config('store.root').'/pub/media') : false;
        $file = $root ? realpath("{$root}/{$path}") : false;

        return $file && str_starts_with($file, $root.DIRECTORY_SEPARATOR) && ! preg_match(self::CLOSED, substr($file, strlen($root) + 1)) ? $file : null;
    }

    /** From the folder of Magento, or from its address */
    protected function source(string $path): ?string
    {
        if ($file = $this->file($path)) {
            return file_get_contents($file);
        }
        $base = config('store.media') ?: Urls::make()->media('');
        if (! preg_match('#^https?://#', (string) $base)) {
            return null;
        }
        try {
            $answer = Http::timeout(10)->get(rtrim($base, '/').'/'.$path);
        } catch (ConnectionException) {
            // Magento is away: there is no picture now, the page works
            return null;
        }

        return $answer->successful() ? $answer->body() : null;
    }
}
