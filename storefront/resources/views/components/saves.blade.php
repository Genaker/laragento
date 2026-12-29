@props(['id'])
{{-- the heart and the comparison; what is saved already is known only in the browser, because the page is the same for everybody --}}
<form method="post" {{ $attributes }}>@csrf
    @foreach (['wish' => ['heart', route('wishlist.add', $id), __('Add to Wish List')], 'compare' => ['compare', route('compare.add', $id), __('Add to Compare')]] as $action => [$icon, $url, $label])
        <button class="save" formaction="{{ $url }}" x-on:click="$store.saved.{{ $action }}($event, {{ $id }})" x-bind:aria-pressed="$store.saved.has('{{ $action }}', {{ $id }})" x-bind:disabled="$store.saved.isBusy" title="{{ $label }}" aria-label="{{ $label }}"><x-icon :name="$icon" /><span class="save-label">{{ $label }}</span></button>
    @endforeach
</form>
