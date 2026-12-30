{{-- in the slot "home.bottom": the newest posts --}}
@inject('blog', 'Laragento\Blog\Blog')
@if ($posts = $blog->recent((int) config('blog.on_home')))<section class="mt-16"><div class="mb-6 flex items-end justify-between gap-4"><h2 class="text-2xl font-bold md:text-3xl">{{ __(config('blog.title')) }}</h2><a class="link" href="{{ $blog->address() }}">{{ __('All posts') }}</a></div>
    <div class="grid gap-6 md:grid-cols-3">@foreach ($posts as $post)@include('blog.card')@endforeach</div></section>@endif
