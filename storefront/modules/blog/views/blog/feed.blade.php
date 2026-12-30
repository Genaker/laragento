@inject('blog', 'Laragento\Blog\Blog')
<rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom"><channel>
<title>{{ __(config('blog.title')) }}</title><link>{{ $blog->address() }}</link><description>{{ config('blog.description') ?: __(config('blog.title')) }}</description>
<atom:link href="{{ $blog->address('feed') }}" rel="self" type="application/rss+xml"/>
@foreach ($posts as $post)
<item><title>{{ $post['title'] }}</title><link>{{ $blog->address($post['url_key']) }}</link><guid isPermaLink="true">{{ $blog->address($post['url_key']) }}</guid><pubDate>{{ gmdate(DATE_RSS, strtotime($post['published_at'].' UTC')) }}</pubDate><description>{{ $post['short_content'] }}</description></item>
@endforeach
</channel></rss>
