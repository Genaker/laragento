<?php

namespace Laragento\Blog;

/** What makes a post good for readers and search engines: an admin sees the list next to the post, nothing is forbidden */
class Checklist
{
    public function __construct(protected Content $content) {}

    /**
     * @param  object  $post  a row of laragento_blog_post
     * @return array<int, array{text: string, ok: bool}>
     */
    public function of(object $post, int $categories, int $products): array
    {
        $html = (string) $post->content;
        $length = fn (?string $text) => mb_strlen(trim((string) $text));
        $between = fn (int $number, int $from, int $to) => $number >= $from && $number <= $to;
        preg_match_all('~<img\b[^>]*>~i', $html, $pictures);

        return [
            ['text' => __('The title for search engines has 30 to 60 letters'), 'ok' => $between($length($post->meta_title ?: $post->title), 30, 60)],
            ['text' => __('The meta description has 70 to 160 letters'), 'ok' => $between($length($post->meta_description), 70, 160)],
            ['text' => __('There is a short text for the lists'), 'ok' => $length($post->short_content) > 0],
            ['text' => __('There is a main picture'), 'ok' => $length($post->image) > 0],
            ['text' => __('The text has 300 words or more'), 'ok' => preg_match_all('/[\p{L}\p{N}]+/u', strip_tags($html)) >= 300],
            ['text' => __('The text has headings'), 'ok' => (bool) preg_match('~<h[23]\b~i', $html)],
            ['text' => __('Every picture of the text has a description'), 'ok' => ! array_filter($pictures[0], fn ($picture) => ! preg_match('~\balt="[^"]+"~i', $picture))],
            ['text' => __('The post is in a category'), 'ok' => $categories > 0],
            ['text' => __('The post has products to buy'), 'ok' => $products > 0 || (bool) $this->content->skus($html)],
        ];
    }
}
