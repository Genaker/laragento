@props(['name'])
{{-- what Content > Widgets puts here: <x-place name="content.top" />; what is inside the tag is shown when there is nothing --}}
@inject('shop', 'App\Shop')
@if ($parts = $shop->place($name))<x-content :parts="$parts" />@else{{ $slot }}@endif
