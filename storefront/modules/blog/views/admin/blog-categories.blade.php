@extends('admin.layout')
@section('title', $title)
@section('content')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Blog categories') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
@if ($errors->any())<ul class="mb-4 text-accent" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<form method="post" action="{{ route('admin.blog-categories.save', $category->id) }}" class="max-w-2xl space-y-4 rounded-2xl bg-white p-6">@csrf @method('put')
    <label class="block">{{ __('Name') }}<input class="field" name="name" maxlength="255" value="{{ old('name', $category->name) }}" required></label>
    <label class="block">{{ __('URL key') }}<input class="field" name="url_key" maxlength="200" value="{{ old('url_key', $category->url_key) }}"></label>
    <div class="grid grid-cols-2 gap-4">
        <label class="block">{{ __('Status') }}<select class="field" name="is_active"><option value="1" @selected($category->is_active)>{{ __('Enabled') }}</option><option value="0" @selected(! $category->is_active)>{{ __('Disabled') }}</option></select></label>
        <label class="block">{{ __('Position') }}<input class="field" type="number" name="position" value="{{ old('position', $category->position) }}" required></label>
    </div>
    <label class="block">{{ __('Meta Title') }}<input class="field" name="meta_title" maxlength="255" value="{{ old('meta_title', $category->meta_title) }}"></label>
    <label class="block">{{ __('Meta Description') }}<textarea class="field" name="meta_description" rows="2" maxlength="500">{{ old('meta_description', $category->meta_description) }}</textarea></label>
    <button class="button">{{ __('Save') }}</button>
</form>
<form class="mt-5" method="post" action="{{ route('admin.blog-categories.remove', $category->id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove the category? Its posts stay.') }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form>
@endsection
