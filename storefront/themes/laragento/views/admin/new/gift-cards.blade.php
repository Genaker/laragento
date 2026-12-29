<details class="mb-5 rounded-2xl bg-white p-5 md:p-6" @if ($errors->any()) open @endif><summary class="cursor-pointer font-semibold">{{ __('New gift card') }}</summary>
    <form method="post" action="{{ route('admin.gift-cards.create') }}" class="mt-4 grid items-end gap-3 md:grid-cols-5">@csrf
        <label>{{ __('Amount') }}, {{ Laragento\Modules\Currencies::make()->base() }}<input class="field" name="amount" type="number" step="0.01" min="0.01" value="{{ old('amount') }}" required></label>
        <label>{{ __('Send to this email') }}<input class="field" name="email" type="email" value="{{ old('email') }}"></label>
        <label>{{ __('Until') }}<input class="field" name="until" type="date" value="{{ old('until') }}"></label>
        <label>{{ __('Comment') }}<input class="field" name="comment" maxlength="255" value="{{ old('comment') }}"></label>
        <button class="button">{{ __('Create') }}</button></form></details>
