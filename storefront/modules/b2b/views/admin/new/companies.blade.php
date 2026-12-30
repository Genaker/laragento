<form method="post" action="{{ route('admin.companies.create') }}" class="mb-5 flex max-w-xl items-end gap-3">@csrf
    <label class="grow">{{ __('New company') }}<input class="field" name="name" maxlength="255" value="{{ old('name') }}" required></label><button class="button">{{ __('Create') }}</button></form>
<section class="mb-5 rounded-2xl bg-white p-5 md:p-6">@include('b2b.import', ['file' => 'companies'])</section>
