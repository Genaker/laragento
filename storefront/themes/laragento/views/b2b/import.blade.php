{{-- a CSV file for the list $file: for everybody, or only for this $owner and $ownerId --}}
@php($columns = app(config('b2b.files')[$file])->columns())
<form method="post" action="{{ route('admin.files.import', $file) }}" enctype="multipart/form-data" class="flex flex-wrap items-end gap-3">@csrf
    @isset($owner)<input type="hidden" name="owner" value="{{ $owner }}"><input type="hidden" name="owner_id" value="{{ $ownerId }}">@endisset
    <label>{{ __('CSV file') }}: <code>{{ implode(',', array_diff($columns, isset($owner) ? ['name'] : [])) }}</code><input class="field" type="file" name="file" accept=".csv,text/csv" required></label>
    <button class="button-2">{{ __('Import') }}</button>@empty($owner)<a class="link py-2" href="{{ route('admin.files.export', $file) }}">{{ __('Export') }}</a>@endempty</form>
<p class="mt-2 text-sm text-muted">{{ [
    'customer-prices' => __('The SKU * is all products. Without a price and a discount the row is removed.'),
    'customer-catalog' => __('The category is its ID or its path: Gear / Bags. "show" is yes or no; when it is empty the row is removed.').(isset($owner) ? '' : ' '.__('The name * is everyone.')),
    'baskets' => __('The category is its ID or its path: Gear / Bags. A new basket is made. With "yes" in "remove" the row is taken out.'),
    'units' => __('The price is of one piece; when it is empty the usual one is used. Without a quantity the unit is removed.'),
    'companies' => __('A new company is made. Without a company the customer is taken out of theirs.').' '.__('The role is supervisor, approver, buyer or viewer; when it is empty nothing changes.'),
][$file] }} {{ ! isset($owner) && in_array('name', $columns, true) ? __('The name is the email of a customer or a company.') : '' }} {{ __('What is not in the file stays. With one mistake nothing is saved.') }}</p>
