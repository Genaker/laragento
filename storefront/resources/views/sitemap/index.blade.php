<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
@foreach ($addresses as $address)
<sitemap><loc>{{ $address }}</loc></sitemap>
@endforeach
</sitemapindex>
