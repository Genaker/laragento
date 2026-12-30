{{-- what is hidden and shown: on the page of a customer or a company ($owner, $ownerId), of a product ($target), and only the form ($isNew) --}}
@php($isOfOwner = isset($owner))
@php($rules = isset($isNew) ? [] : app(Laragento\B2B\CustomerCatalog::class)->list()->when($isOfOwner, fn ($query) => $query->where('owner', $owner)->where('owner_id', $ownerId), fn ($query) => $query->where('scope', 'product')->where('target_id', $target))->whereIn('website_id', [0, app(Laragento\B2B\Admin\Websites::class)->chosen()])->orderBy('scope')->orderBy('sku')->limit(500)->get())
@php($hasWebsites = count($websites = app(Laragento\B2B\Admin\Websites::class)->list()) > 2)
@php($categories = isset($target) ? [] : app(Laragento\B2B\Baskets::class)->allCategories())
<section id="catalog" class="overflow-x-auto rounded-2xl bg-white p-6 lg:col-span-3"><h2 class="font-semibold">{{ __('Hidden and shown products and categories') }}</h2>
    <p class="mb-3 text-sm text-muted">{{ __('The nearest one is used: of the customer, then of the company, then for everyone; for the product, then for its deepest category. A category is with everything that is in it and under it.') }}</p>
    @if (count($rules))<table class="mb-5 w-full"><tr class="border-b border-line text-left"><th class="py-2">{{ $isOfOwner ? __('For') : __('Customer') }}</th><th></th>@if ($hasWebsites)<th>{{ __('Website') }}</th>@endif<th class="pl-6">{{ __('Admin') }}</th><th></th></tr>
    @foreach ($rules as $one)<tr class="border-b border-line"><td class="py-2">@if (! $isOfOwner)@if ($one->owner === 'everyone')<b>{{ __('Everyone') }}</b>@else<a class="link" href="{{ route('admin.show', [$one->owner === 'company' ? 'companies' : 'customers', $one->owner_id]) }}">{{ $one->name }}</a>@endif @elseif ($one->scope === 'category'){{ __('Category') }} <b>{{ $categories[$one->target_id] ?? $one->target_id }}</b>@else<a class="link" href="{{ route('admin.show', ['products', $one->target_id]) }}">{{ $one->sku }}</a>@endif</td>
        <td><x-badge :tone="$one->is_shown ? 'good' : 'bad'">{{ $one->is_shown ? __('Shown') : __('Hidden') }}</x-badge></td>@if ($hasWebsites)<td>{{ $websites[$one->website_id] ?? $one->website }}</td>@endif
        <td class="pl-6 text-sm text-muted">{{ $one->author }}<br>{{ $format->time($one->updated_at) }}</td>
        <td class="text-right"><form method="post" action="{{ route('admin.catalog.remove', $one->id) }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form></td></tr>@endforeach</table>@endif
    <form method="post" action="{{ route('admin.catalog.save') }}" class="grid items-end gap-3 md:grid-cols-5">@csrf<input type="hidden" name="website" value="{{ app(Laragento\B2B\Admin\Websites::class)->chosen() }}">
        @if ($isOfOwner)<input type="hidden" name="owner" value="{{ $owner }}"><input type="hidden" name="owner_id" value="{{ $ownerId }}">
        @else<label>{{ __('Email or company; empty is everyone') }}<input class="field" name="for" value="{{ old('for') }}"></label>@endif
        @isset($target)<input type="hidden" name="what" value="{{ $product['sku'] }}">
        @else<label>SKU<input class="field" name="what" value="{{ old('what') }}"></label>
        <label class="md:col-span-2">{{ __('Categories') }}<select class="field" name="categories[]" multiple size="5">@foreach ($categories as $id => $text)<option value="{{ $id }}">{{ $text }}</option>@endforeach</select></label>@endisset
        <div class="flex gap-2"><button class="button" name="show" value="0">{{ __('Hide') }}</button><button class="button-2" name="show" value="1">{{ __('Show') }}</button></div></form>
    @if ($isOfOwner && $owner !== 'everyone')<div class="mt-6 border-t border-line pt-4">@include('b2b.import', ['file' => 'customer-catalog'])</div>@endif</section>
