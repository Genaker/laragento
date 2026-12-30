{{-- in the slot admin.product --}}
<div class="lg:col-span-3">@include('b2b.websites')</div>
@if (app(Laragento\B2B\CustomerPrices::class)->isOn() && app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))@include('b2b.prices', ['scope' => 'product', 'target' => $product['entity_id']])@endif
@if (app(Laragento\B2B\CustomerCatalog::class)->isOn() && app(App\Admin\Panel::class)->isAllowed('Magento_Catalog::products'))@include('b2b.catalog', ['target' => $product['entity_id']])@endif
