@props(['name'])
{{-- what Content > Widgets puts here: <x-place name="content.top" />; what is inside the tag is shown when there is nothing --}}
@inject('widgets', 'App\Widgets')
@if ($parts = $widgets->take($name))<x-content :parts="$parts" />@else{{ $slot }}@endif
