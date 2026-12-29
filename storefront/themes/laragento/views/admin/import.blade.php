{{-- a CSV file with prices: for everybody, or only for this $owner and $ownerId --}}
<form method="post" action="{{ route('admin.prices.import') }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">@csrf
    @isset($owner)<input type="hidden" name="owner" value="{{ $owner }}"><input type="hidden" name="owner_id" value="{{ $ownerId }}">@endisset
    <label>{{ __('CSV file') }}: <code>{{ isset($owner) ? 'sku,qty,price' : 'name,sku,qty,price' }}</code><input class="field" type="file" name="file" accept=".csv,text/csv" required></label>
    <button class="button-2">{{ __('Import') }}</button></form>
<p class="mt-2 text-sm text-muted">{{ isset($owner) ? '' : __('The name is the email of a customer or a company.') }} {{ __('Without a price the row is removed. What is not in the file stays. With one mistake nothing is saved.') }}</p>
