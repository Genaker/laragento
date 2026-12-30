{{-- the look of a post, for its page and for the editor; then the styles of the blocks that modules added to config('blog.blocks') --}}
<style>
.blog-post .prose { max-width: none; font-size: 1.0625rem; line-height: 1.75; }
.blog-post .prose h2 { margin: 2.5rem 0 1rem; font-size: 1.6rem; font-weight: 700; line-height: 1.25; scroll-margin-top: 6rem; }
.blog-post .prose h3 { margin: 2rem 0 .75rem; font-size: 1.25rem; font-weight: 700; scroll-margin-top: 6rem; }
.blog-post .prose img { border-radius: 1rem; }
.blog-post .prose figure { margin: 0 0 1.5rem; }
/* products inside a post: a soft panel with a small heading */
.blog-products { margin: 2.25rem 0; border-radius: 1.25rem; background: rgb(var(--soft)); padding: 1.5rem; }
.blog-products > h2 { margin: 0 0 1.25rem; font-size: .8125rem; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: rgb(var(--muted)); }
.blog-products .card .photo { background: #fff; border-radius: 1rem; }
@media (min-width: 768px) { .blog-products { padding: 2rem; } }
</style>
@foreach (array_filter(array_column(config('blog.blocks'), 'styles')) as $view)@include($view)@endforeach
