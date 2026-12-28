@props(['name', 'label', 'chosen', 'options'])
<form method="post" action="{{ route('change') }}" data-switcher="{{ $name }}">
    @csrf
    <input type="hidden" name="path" value="{{ request()->path() === '/' ? '' : ltrim(request()->getRequestUri(), '/') }}">
    <select name="{{ $name }}" aria-label="{{ $label }}" class="cursor-pointer bg-transparent [&>option]:text-ink" onchange="this.form.submit()">
        @foreach ($options as $value => $text)<option value="{{ $value }}" @selected($value === $chosen)>{{ $text }}</option>@endforeach
    </select>
    <noscript><button>OK</button></noscript>
</form>
