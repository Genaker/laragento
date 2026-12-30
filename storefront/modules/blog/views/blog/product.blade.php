{{-- in the slot "product.bottom": the posts about this product --}}
@inject('blog', 'Laragento\Blog\Blog')
@if ($posts = $blog->ofProduct((int) $product['id']))<section class="mt-16"><h2 class="mb-6 text-2xl font-bold md:text-3xl">{{ __('In the blog') }}</h2>
    <div class="grid gap-6 md:grid-cols-3">@foreach ($posts as $post)@include('blog.card')@endforeach</div></section>@endif
