{{-- in the slot "product.bottom": the posts about this product --}}
@inject('blog', 'Laragento\Blog\Blog')
@if ($posts = $blog->ofProduct((int) $product['id']))<section class="mt-16"><h2 class="mb-6 text-2xl font-bold md:text-3xl">{{ __('In the blog') }}</h2>
    <div class="grid gap-8 lg:grid-cols-2">@foreach ($posts as $post)@include('blog.teaser', ['loop' => null])@endforeach</div></section>@endif
