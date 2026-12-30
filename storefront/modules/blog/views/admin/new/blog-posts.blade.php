<details class="mb-5 rounded-2xl bg-white p-5 md:p-6" @if ($errors->any()) open @endif><summary class="cursor-pointer font-semibold">{{ __('New post') }}</summary>
    <form method="post" action="{{ route('admin.blog-posts.create') }}" class="mt-4 flex max-w-2xl items-end gap-3">@csrf
        <label class="grow">{{ __('Title') }}<input class="field" name="title" maxlength="255" value="{{ old('title') }}" required></label>
        <button class="button">{{ __('Create') }}</button></form>
    <p class="mt-2 text-sm text-muted">{{ __('The post is made as disabled: write it, then enable it.') }}</p></details>
