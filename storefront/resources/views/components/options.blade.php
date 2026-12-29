@props(['options', 'price'])
{{-- customizable options of a product; the price of the page is counted from data-price and data-percent, see "extra" in store.js --}}
@php($shop = app(App\Shop::class))
@php($cost = fn ($one) => $one['percent'] ? '+'.(float) $one['percent'].'%' : ((float) $one['price'] ? ($one['price'] > 0 ? '+' : '').$shop->money($one['price']) : ''))
@php($data = fn ($one) => new Illuminate\Support\HtmlString('data-price="'.(float) $one['price'].'" data-percent="'.(float) $one['percent'].'"'))
@foreach ($options as $option)
    @php($name = "custom[{$option['id']}]")
    @if ($option['type'] === 'file')@if ($option['is_required'])<p class="note">{{ __('This product can be bought only in Magento.') }}</p>@endif
    @elseif (in_array($option['type'], ['radio', 'checkbox'], true))
        <fieldset class="mb-5"><legend class="mb-2"><b>{{ $option['title'] }}</b> @if ($option['is_required'])<span class="text-accent" title="{{ __('Required') }}">*</span>@endif</legend>
            <div class="choices">
                @if ($option['type'] === 'radio' && ! $option['is_required'])<label class="choice"><input type="radio" name="{{ $name }}" value="" checked> {{ __('None') }}</label>@endif
                @foreach ($option['values'] as $value)<label class="choice"><input type="{{ $option['type'] }}" name="{{ $name }}{{ $option['type'] === 'checkbox' ? '[]' : '' }}" value="{{ $value['id'] }}" {{ $data($value) }} @required($option['is_required'] && $option['type'] === 'radio')> <span class="grow">{{ $value['title'] }}</span> <span class="text-muted">{{ $cost($value) }}</span></label>@endforeach
            </div></fieldset>
    @else
        <label class="mb-5 block"><span class="mb-2 block"><b>{{ $option['title'] }}</b> @if ($option['is_required'])<span class="text-accent" title="{{ __('Required') }}">*</span>@endif @if (! $option['values'])<span class="text-muted">{{ $cost($option) }}</span>@endif</span>
            @switch($option['type'])
                @case('drop_down') @case('multiple')
                    <select class="field" name="{{ $name }}{{ $option['type'] === 'multiple' ? '[]' : '' }}" @if ($option['type'] === 'multiple') multiple size="{{ min(6, count($option['values'])) }}" @endif @required($option['is_required'])>
                        @if ($option['type'] === 'drop_down')<option value="">{{ __('Please select') }}</option>@endif
                        @foreach ($option['values'] as $value)<option value="{{ $value['id'] }}" {{ $data($value) }}>{{ $value['title'] }} {{ $cost($value) }}</option>@endforeach</select>
                    @break
                @case('area')<textarea class="field" rows="3" name="{{ $name }}" {{ $data($option) }} @if ($option['max']) maxlength="{{ $option['max'] }}" @endif @required($option['is_required'])></textarea>@break
                @default<input class="field" type="{{ ['date' => 'date', 'date_time' => 'datetime-local', 'time' => 'time'][$option['type']] ?? 'text' }}" name="{{ $name }}" {{ $data($option) }} @if ($option['max']) maxlength="{{ $option['max'] }}" @endif @required($option['is_required'])>
            @endswitch
        </label>
    @endif
@endforeach
