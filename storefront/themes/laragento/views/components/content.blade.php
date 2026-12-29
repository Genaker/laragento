@props(['parts', 'first' => false])
{{-- texts of the admin panel; see Laragento\Modules\Content --}}
@foreach ($parts as $part)
    @if ($part['type'] === 'html')<div class="prose">{!! app(App\Pictures::class)->html($part['html'], $first) !!}</div>@php($first = $first && ! str_contains($part['html'], '<img'))
    @else
        @if ($part['title'])<h2 class="mb-6 text-2xl font-bold md:text-3xl">{{ $part['title'] }}</h2>@endif
        <ul class="mb-14 grid grid-cols-2 gap-x-4 gap-y-10 md:gap-x-6 lg:grid-cols-4" x-data="swatches">@foreach ($part['items'] as $item)<x-card :item="$item" />@endforeach</ul>
    @endif
@endforeach
