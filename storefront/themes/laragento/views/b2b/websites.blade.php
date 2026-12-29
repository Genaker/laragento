{{-- the switcher of websites, when there are several --}}
@php($websites = App\B2B\Admin\Websites::list())
@if (count($websites) > 2)<form method="get" action="{{ url()->current() }}" class="mb-4 flex items-center gap-2"><label>{{ __('Website') }} <select class="field inline-block w-auto" name="website" onchange="this.form.submit()">@foreach ($websites as $id => $text)<option value="{{ $id }}" @selected($id === App\B2B\Admin\Websites::chosen())>{{ $text }}</option>@endforeach</select></label><noscript><button class="button-2">{{ __('Show') }}</button></noscript></form>@endif
