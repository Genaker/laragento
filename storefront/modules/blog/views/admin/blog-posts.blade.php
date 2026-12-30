@extends('admin.layout')
@section('title', $title)
@push('head')
    @include('blog.styles')
    <link rel="stylesheet" href="{{ route('admin.blog-files', 'suneditor.min.css') }}">
    <script defer src="{{ route('admin.blog-files', 'suneditor.min.js') }}"></script><script defer src="{{ route('admin.blog-files', 'editor.js') }}"></script>
@endpush
@section('content')
@inject('blog', 'Laragento\Blog\Blog')
<p class="mb-3"><a class="link" href="{{ route('admin.grid', $name) }}">← {{ __('Blog posts') }}</a></p>
<h1 class="mb-5 text-2xl font-bold">{{ $title }}</h1>
@if ($errors->any())<ul class="mb-4 text-accent" role="alert">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
<form method="post" action="{{ route('admin.blog-posts.save', $post->id) }}" class="grid items-start gap-5 lg:grid-cols-3" enctype="multipart/form-data">@csrf @method('put')
    <section class="space-y-4 rounded-2xl bg-white p-6 lg:col-span-2">
        <label class="block">{{ __('Title') }}<input class="field" name="title" maxlength="255" value="{{ old('title', $post->title) }}" required></label>
        <p class="text-sm text-muted">{{ __('Products inside the text: a line [products SKU1, SKU2], or "Template" in the editor. Ready blocks are there too.') }}</p>
        <label class="block">{{ __('Short text, for the lists') }}<textarea class="field" name="short_content" rows="3" maxlength="5000">{{ old('short_content', $post->short_content) }}</textarea></label>
        <label class="block">{{ __('Text') }}<textarea class="field font-mono text-sm" name="content" rows="22" data-editor="{{ json_encode(['upload' => route('admin.blog-posts.upload'), 'token' => csrf_token(), 'blocks' => [
            ['name' => __('Products to buy'), 'html' => '<p>[products 24-MB01, 24-MB04]</p>'],
            ['name' => __('Two columns'), 'html' => '<table class="blog-columns"><tbody><tr><td><p>'.__('Left').'</p></td><td><p>'.__('Right').'</p></td></tr></tbody></table><p><br></p>'],
            ['name' => __('Note'), 'html' => '<blockquote class="blog-note"><p>'.__('Note').'</p></blockquote><p><br></p>'],
            ['name' => __('Button'), 'html' => '<p class="blog-button"><a href="/">'.__('Shop now').'</a></p>'],
        ]]) }}">{{ old('content', $post->content) }}</textarea></label>
        <div class="grid items-end gap-4 md:grid-cols-2"><label class="block">{{ __('Main picture: upload a file') }}<input class="field" type="file" name="image_file" accept="image/jpeg,image/png,image/webp,image/gif,image/avif"></label>
            <label class="block">{{ __('or its address, or a path in the media folder') }}<input class="field" name="image" maxlength="500" value="{{ old('image', $post->image) }}" placeholder="wysiwyg/blog/post.jpg"></label></div>
        @if ($picture = $blog->image($post->image))<img class="max-h-40 rounded-xl" src="{{ $picture }}" alt="">@endif
        <label class="block">{{ __('Meta Title') }}<input class="field" name="meta_title" maxlength="255" value="{{ old('meta_title', $post->meta_title) }}"></label>
        <label class="block">{{ __('Meta Description') }}<textarea class="field" name="meta_description" rows="2" maxlength="500">{{ old('meta_description', $post->meta_description) }}</textarea></label>
    </section>
    <section class="space-y-4 rounded-2xl bg-white p-6">
        <label class="block">{{ __('Status') }}<select class="field" name="is_active"><option value="1" @selected(old('is_active', (int) $post->is_active) == 1)>{{ __('Enabled') }}</option><option value="0" @selected(old('is_active', (int) $post->is_active) == 0)>{{ __('Disabled') }}</option></select></label>
        <label class="block">{{ __('Published') }}, UTC<input class="field" type="datetime-local" name="published_at" value="{{ old('published_at', str_replace(' ', 'T', substr($post->published_at, 0, 16))) }}" required></label>
        <p class="text-sm text-muted">{{ __('A post with a later time is shown from that time.') }}</p>
        <label class="block">{{ __('Store View') }}<select class="field" name="store_id">@foreach ($stores as $id => $store)<option value="{{ $id }}" @selected((int) old('store_id', $post->store_id) === $id)>{{ $store }}</option>@endforeach</select></label>
        <label class="block">{{ __('URL key') }}<input class="field" name="url_key" maxlength="200" value="{{ old('url_key', $post->url_key) }}"></label>
        <label class="block">{{ __('Author') }}<input class="field" name="author" maxlength="255" value="{{ old('author', $post->author) }}"></label>
        <fieldset><legend class="mb-1">{{ __('Categories') }}</legend>@forelse ($categories as $id => $category)<label class="flex gap-2"><input type="checkbox" name="categories[]" value="{{ $id }}" @checked(in_array($id, old('categories', $chosen)))> {{ $category }}</label>@empty<p class="text-sm text-muted"><a class="link" href="{{ route('admin.grid', 'blog-categories') }}">{{ __('New category') }}</a></p>@endforelse</fieldset>
        <label class="block">{{ __('Tags, with commas') }}<input class="field" name="tags" maxlength="1000" value="{{ old('tags', $tags) }}"></label>
        <label class="block">{{ __('SKU of the products of the post, with commas') }}<textarea class="field" name="skus" rows="2" maxlength="5000">{{ old('skus', $skus) }}</textarea></label>
        <div><h2 class="mb-2 font-semibold">{{ __('Before you publish') }}</h2><ul class="space-y-1 text-sm">@foreach ($checks as $check)<li @class(['flex gap-2', 'text-muted' => ! $check['ok']])><span aria-hidden="true">{{ $check['ok'] ? '✓' : '○' }}</span><span>{{ $check['text'] }}@unless ($check['ok'])<span class="sr-only"> ({{ __('not yet') }})</span>@endunless</span></li>@endforeach</ul></div>
        <div class="flex items-center gap-4"><button class="button">{{ __('Save') }}</button><a class="link" href="{{ $blog->address($post->url_key) }}" target="_blank" rel="noopener">{{ __('Open the post') }}</a></div>
    </section>
</form>
<form class="mt-5" method="post" action="{{ route('admin.blog-posts.remove', $post->id) }}" onsubmit="return confirm(this.dataset.question)" data-question="{{ __('Remove the post?') }}">@csrf @method('delete')<button class="link">{{ __('Remove') }}</button></form>
@endsection
