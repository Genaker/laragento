@inject('panel', 'App\Admin\Panel')
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <link rel="icon" href="{{ app(App\Theme::class)->icon() }}">
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
    <title>@yield('title') — {{ config('app.name') }}</title>
    <link rel="stylesheet" href="{{ app(App\Theme::class)->url('css/store.css') }}">
    @stack('head')
    <link rel="stylesheet" href="/admin-files/admin.css">
</head>
<body class="bg-soft">
@if ($panel->admin())
<header class="bg-ink text-white"><div class="flex flex-wrap items-center gap-x-6 gap-y-2 px-4 py-3 md:px-8">
    <a href="{{ route('admin') }}" class="text-xl font-extrabold tracking-tighter hover:no-underline">laragento<span class="text-accent">.</span></a>
    <nav class="order-last -mx-1 flex w-full gap-1 overflow-x-auto md:order-none md:w-auto md:grow">@foreach ($panel->grids() as $key => $one)<a href="{{ route('admin.grid', $key) }}" @class(['whitespace-nowrap rounded-full px-4 py-1.5 hover:no-underline', 'bg-white font-semibold text-ink' => ($name ?? '') === $key]) @if (($name ?? '') === $key) aria-current="page" @endif>{{ $one->title() }}</a>@endforeach</nav>
    <form method="post" action="{{ route('admin.logout') }}" class="ml-auto flex items-center gap-4 text-sm">@csrf<span class="hidden sm:inline">{{ $panel->admin()->username }}</span><button class="underline underline-offset-4">{{ __('Sign Out') }}</button></form>
</div></header>
@endif
<main class="px-4 py-6 md:px-8">
    @if (session('message'))<p class="note note-good" role="status">{{ session('message') }}</p>@endif
    @foreach ($errors->all() as $error)<p class="note note-bad" role="alert">{{ $error }}</p>@endforeach
    @yield('content')
</main>
</body>
</html>
