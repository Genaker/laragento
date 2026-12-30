<?php

namespace Laragento\Blog;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The pictures that an admin uploads for the posts: on a disk of Laravel, "public" by default (storage/app/public, php artisan storage:link) */
class Images
{
    /** What a browser shows as a picture and nothing else: no SVG, it can carry a script */
    public const RULE = 'file|mimes:jpg,jpeg,png,webp,gif,avif|max:8192';

    /** @return string the address of the picture for a page of the store, such as /storage/blog/2026/12/bag-x7Kq2a.jpg */
    public function store(UploadedFile $file): string
    {
        $name = (Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME)) ?: 'picture').'-'.Str::random(6).'.'.$file->extension();
        $disk = Storage::disk(config('blog.disk'));
        $path = $file->storeAs(trim(config('blog.folder'), '/').'/'.gmdate('Y/m'), $name, ['disk' => config('blog.disk')]);
        $url = $disk->url($path);

        // a disk of the shop itself gives an address without a host: the same post works on every domain of the shop
        return config('filesystems.disks.'.config('blog.disk').'.driver') === 'local' ? (string) parse_url($url, PHP_URL_PATH) : $url;
    }
}
