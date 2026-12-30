<?php

namespace Tests\Feature;

use Tests\Enterprise;
use Tests\TestCase;

/** The module is installed, the feature is off: the store is as without it */
class BlogOffTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return '';
    }

    public function test_nothing_of_it_is_in_the_store(): void
    {
        $this->get('/blog')->assertNotFound();
        $this->get('/sitemap.xml')->assertOk()->assertDontSee('sitemap-blog.xml');
        $this->get('/sitemap-blog.xml')->assertNotFound();
        $this->get('/')->assertOk()->assertDontSee('/blog"', false);
        $this->admin();
        $this->get('/manage/blog-posts')->assertNotFound();
    }
}
