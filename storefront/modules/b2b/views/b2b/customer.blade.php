{{-- in the slot admin.customer --}}
<div class="lg:col-span-3">@include('b2b.websites')</div>
<section class="rounded-2xl bg-white p-6 lg:col-span-3"><form method="post" action="{{ route('admin.companies.assign', $customer['id']) }}" class="flex max-w-xl items-end gap-2">@csrf @method('put')<label class="grow">{{ __('Company') }}<input class="field" name="company" value="{{ old('company', app(Laragento\B2B\Companies::class)->ofCustomer($customer['id'])?->name) }}"></label><button class="button-2">{{ __('Save') }}</button></form></section>
@if (app(Laragento\B2B\CustomerPrices::class)->isOn() && app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))@include('b2b.prices', ['owner' => 'customer', 'ownerId' => $customer['id']])@endif
@if (app(Laragento\B2B\CustomerCatalog::class)->isOn() && app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))@include('b2b.catalog', ['owner' => 'customer', 'ownerId' => $customer['id']])@endif
