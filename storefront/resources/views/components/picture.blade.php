@props(['url', 'widths' => [480], 'sizes' => null, 'bind' => null])
{{-- A picture of Magento in AVIF and WebP, in the widths of this place; the original is for a browser that knows neither.
     bind is a value of Alpine with another picture for the same place, for example the photo of the chosen color --}}
@php($path = config('store.pictures') ? App\Pictures::path($url) : null)
@php($original = App\Shop::picture($url))
@if ($path)<picture>@foreach (App\Pictures::FORMATS as $format => $quality)@php($set = App\Pictures::set($path, $widths, $format))<source type="image/{{ $format }}" srcset="{{ $set }}" @if ($sizes) sizes="{{ $sizes }}" @endif @if ($bind) x-bind:srcset="sized({{ $bind }} || @js($original), '{{ $format }}', [{{ implode(',', $widths) }}])" @endif>@endforeach<img src="{{ $original }}" {{ $attributes }} @if ($bind) x-bind:src="{{ $bind }} || @js($original)" @endif></picture>@else<img src="{{ $original }}" {{ $attributes }} @if ($bind) x-bind:src="{{ $bind }} || @js($original)" @endif>@endif
