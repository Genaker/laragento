@props(['name', 'address', 'countries', 'isRequired' => true])
@php($value = fn (string $field) => is_array($text = old("{$name}.{$field}", $address[$field] ?? '')) ? implode(', ', array_filter($text, is_scalar(...))) : $text)
<div class="grid grid-cols-6 gap-3" x-data="address(@js((string) ($value('country_id') ?: 'US')), @js((string) $value('region_id')))">
    <label class="col-span-6">{{ __('Country') }}<select class="field" name="{{ $name }}[country_id]" x-model="country" autocomplete="{{ $name }} country" required>@foreach ($countries as $code => $country)<option value="{{ $code }}" @selected($code === ($value('country_id') ?: 'US'))>{{ $country['name'] }}</option>@endforeach</select></label>
    <label class="col-span-3">{{ __('First Name') }}<input class="field" name="{{ $name }}[firstname]" value="{{ $value('firstname') }}" autocomplete="given-name" required></label>
    <label class="col-span-3">{{ __('Last Name') }}<input class="field" name="{{ $name }}[lastname]" value="{{ $value('lastname') }}" autocomplete="family-name" required></label>
    <label class="col-span-6">{{ __('Company') }}<input class="field" name="{{ $name }}[company]" value="{{ $value('company') }}" autocomplete="organization"></label>
    <label class="col-span-6">{{ __('Street Address') }}<input class="field" name="{{ $name }}[street]" value="{{ str_replace("\n", ', ', $value('street')) }}" autocomplete="street-address" required></label>
    <label class="col-span-6 sm:col-span-2">{{ __('City') }}<input class="field" name="{{ $name }}[city]" value="{{ $value('city') }}" autocomplete="address-level2" required></label>
    <div class="col-span-3 sm:col-span-2">
        <label x-show="regions.length">{{ __('State/Province') }}<select class="field" name="{{ $name }}[region_id]" x-model="region" x-bind:disabled="!regions.length"><option value=""></option><template x-for="one in regions" x-bind:key="one[0]"><option x-bind:value="one[0]" x-text="one[1]" x-bind:selected="one[0] === region"></option></template></select></label>
        <label x-show="!regions.length" style="display:none">{{ __('State/Province') }}<input class="field" name="{{ $name }}[region]" value="{{ $value('region') }}" x-bind:disabled="regions.length > 0" autocomplete="address-level1"></label>
    </div>
    <label class="col-span-3 sm:col-span-2">{{ __('Zip/Postal Code') }}<input class="field" name="{{ $name }}[postcode]" value="{{ $value('postcode') }}" autocomplete="postal-code"></label>
    <label class="col-span-6">{{ __('Phone Number') }}<input class="field" type="tel" name="{{ $name }}[telephone]" value="{{ $value('telephone') }}" autocomplete="tel" required></label>
</div>
