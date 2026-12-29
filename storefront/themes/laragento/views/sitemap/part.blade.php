@inject('shop', 'App\Shop')
<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">
@foreach ($urls as $one)
<url><loc>{{ $shop->address($one['url']) }}</loc>@if ($one['changed'])<lastmod>{{ $one['changed'] }}</lastmod>@endif<changefreq>{{ $one['often'] }}</changefreq><priority>{{ $one['priority'] }}</priority>@foreach ($one['images'] as $image)<image:image><image:loc>{{ url(app(App\Pictures::class)->url($image['image'])) }}</image:loc><image:title>{{ $image['title'] }}</image:title></image:image>@endforeach</url>
@endforeach
</urlset>
