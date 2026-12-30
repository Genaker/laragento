{{-- the page of a customer in the admin panel: to the store credit and the points of this customer --}}
@if ($kinds = array_filter(['store-credit', 'points'], app(Laragento\Balances\Balances::class)->isOn(...)))<section class="flex flex-wrap items-center gap-3 rounded-2xl bg-white p-6 lg:col-span-3"><h2 class="font-semibold">{{ __('Balances') }}</h2>
    @foreach ($kinds as $kind)<form method="post" action="{{ route('admin.balances.customer', [$customer['id'], $kind]) }}">@csrf<button class="button-2">{{ $kind === 'points' ? __('Points') : __('Store credit') }}</button></form>@endforeach
</section>@endif
