@props(['title', 'description' => null])
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ $title }}</title>
@if ($description)<meta name="description" content="{{ $description }}">@endif
<link rel="preload" href="/fonts/onest-latin.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/css/store.css">
<script defer src="/js/store.js"></script>
<script defer src="/js/alpine-3.17.6.min.js"></script>
