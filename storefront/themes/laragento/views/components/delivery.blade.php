@props(['totals'])
@inject('shop', 'App\Shop')
@forelse ($totals['methods'] as $method)
    <label class="choice"><input type="radio" name="method" value="{{ $method['code'] }}" @checked($method['code'] === $totals['method']) required> <span class="grow">{{ $method['title'] }}</span> <b>{{ $method['price_text'] ?? ($method['price'] > 0 ? $shop->money($method['price']) : __('Free')) }}</b></label>
@empty<p class="p-3 text-muted">{{ __('Sorry, no quotes are available for this order at this time') }}</p>@endforelse
