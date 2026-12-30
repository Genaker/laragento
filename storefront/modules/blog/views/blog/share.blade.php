{{-- links to share a post: plain links, no scripts of the networks --}}
@php($address = urlencode($blog->address($post['url_key'])))
@php($title = urlencode($post['title']))
@php($links = ['facebook' => ['Facebook', "https://www.facebook.com/sharer/sharer.php?u={$address}"], 'x' => ['X', "https://x.com/intent/post?url={$address}&text={$title}"],
    'telegram' => ['Telegram', "https://t.me/share/url?url={$address}&text={$title}"], 'viber' => ['Viber', "viber://forward?text={$title}%20{$address}"],
    'whatsapp' => ['WhatsApp', "https://wa.me/?text={$title}%20{$address}"], 'email' => [__('Email'), "mailto:?subject={$title}&body={$address}"]])
@if ($share = array_intersect_key($links, array_flip(config('blog.share'))))<p class="mt-8 flex flex-wrap items-center gap-2 text-sm"><span class="mr-1 font-semibold">{{ __('Share') }}:</span>
    @foreach ($share as [$name, $link])<a class="rounded-full border border-line px-3 py-1 hover:border-ink" href="{{ $link }}" target="_blank" rel="noopener nofollow">{{ $name }}</a>@endforeach</p>@endif
