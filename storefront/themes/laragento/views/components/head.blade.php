@props(['title', 'description' => null, 'seo' => []])
@inject('shop', 'App\Shop')
{{-- a page that tells nothing about itself is not for search engines: the cart, the checkout, the account --}}
@php($seo += ['robots' => 'NOINDEX,FOLLOW', 'canonical' => null, 'languages' => [], 'image' => null, 'type' => 'website', 'data' => []])
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $title }}</title>
@if ($description)<meta name="description" content="{{ $description }}">@endif
<meta name="robots" content="{{ $seo['robots'] }}">
@if ($seo['canonical'])<link rel="canonical" href="{{ $seo['canonical'] }}">
@foreach ($seo['languages'] as $language => $address)
<link rel="alternate" hreflang="{{ $language }}" href="{{ $address }}">
@endforeach
<meta property="og:type" content="{{ $seo['type'] }}">
<meta property="og:title" content="{{ $title }}">
<meta property="og:url" content="{{ $seo['canonical'] }}">
<meta property="og:locale" content="{{ $shop->view()['locale'] }}">
@if ($description)<meta property="og:description" content="{{ $description }}">@endif
@if ($seo['image'])<meta property="og:image" content="{{ $seo['image'] }}">@endif
@endif
@foreach ($seo['data'] as $data)
<script type="application/ld+json">{!! Laragento\Modules\Seo::make()->json($data) !!}</script>
@endforeach
<link rel="icon" href="{{ app(App\Theme::class)->icon($shop->store()) }}">
<link rel="preload" href="/fonts/onest-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="{{ app(App\Theme::class)->url('css/store.css') }}">
{{ app(App\Theme::class)->css() }}
<script defer src="{{ app(App\Theme::class)->url('js/store.js') }}"></script>
<script defer src="/js/alpine-3.17.6.min.js"></script>
@slots('head')
@stack('head')
