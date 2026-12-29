@props(['form'])
@if ($service = app(App\Captcha::class)->service($form))<div {{ $attributes }} data-captcha="{{ $service['object'] }}" data-key="{{ $service['key'] }}" data-script="{{ $service['script'] }}"></div>@endif
