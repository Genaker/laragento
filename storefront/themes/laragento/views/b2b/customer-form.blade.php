{{-- a new customer: empty, or with what the visitor has written ($request) --}}
@php($request ??= null)
<div class="grid items-end gap-3 md:grid-cols-3">
    @foreach (['firstname' => __('First Name'), 'lastname' => __('Last Name'), 'email' => __('Email')] as $field => $label)<label>{{ $label }}<input class="field" name="{{ $field }}" type="{{ $field === 'email' ? 'email' : 'text' }}" maxlength="255" value="{{ old($field, $request?->$field) }}" required></label>@endforeach
    <label>{{ __('Company') }}<input class="field" name="company" list="companies" maxlength="255" value="{{ old('company', $request?->company) }}"><datalist id="companies">@foreach (DB::table('laragento_company')->orderBy('name')->limit(1000)->pluck('name') as $company)<option value="{{ $company }}">@endforeach</datalist></label>
    <label>{{ __('Group') }}<select class="field" name="group">@foreach (DB::table('customer_group')->where('customer_group_id', '>', 0)->orderBy('customer_group_id')->pluck('customer_group_code', 'customer_group_id') as $id => $text)<option value="{{ $id }}" @selected((int) old('group', 1) === $id)>{{ $text }}</option>@endforeach</select></label>
    @if (! $request)<label>{{ __('Store view') }}<select class="field" name="store">@foreach (Laragento\Modules\Stores::make()->views() as $view)<option value="{{ $view['id'] }}" @selected((int) old('store') === $view['id'])>{{ $view['website'] }} / {{ $view['name'] }}</option>@endforeach</select></label>@endif
</div>
<p class="my-3 text-sm text-muted">{{ __('A company that is not there yet is made. The customer gets a letter with a link to set the password.') }}</p>
