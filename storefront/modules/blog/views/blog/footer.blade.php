{{-- in the slot "footer" --}}
@inject('blog', 'Laragento\Blog\Blog')
<p class="mx-auto max-w-screen-2xl px-4 pb-6 lg:px-8"><a class="font-medium hover:underline" href="{{ $blog->address() }}">{{ __(config('blog.title')) }}</a></p>
