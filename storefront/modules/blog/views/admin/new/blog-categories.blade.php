<details class="mb-5 rounded-2xl bg-white p-5 md:p-6" @if ($errors->any()) open @endif><summary class="cursor-pointer font-semibold">{{ __('New category') }}</summary>
    <form method="post" action="{{ route('admin.blog-categories.create') }}" class="mt-4 flex max-w-2xl items-end gap-3">@csrf
        <label class="grow">{{ __('Name') }}<input class="field" name="name" maxlength="255" value="{{ old('name') }}" required></label>
        <button class="button">{{ __('Create') }}</button></form></details>
