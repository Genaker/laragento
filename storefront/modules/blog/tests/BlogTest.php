<?php

namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laragento\Blog\Editor;
use Tests\Enterprise;
use Tests\TestCase;

/** The blog: what visitors see, what an admin edits, and that the pages are made anew after a change */
class BlogTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return 'blog';
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['post_product', 'post_tag', 'post_category', 'tag', 'category', 'post'] as $table) {
            DB::table("laragento_blog_{$table}")->delete();
        }
        config(['blog.per_page' => 2]);
    }

    public function test_visitors_read_posts_by_lists_categories_tags_and_search(): void
    {
        $editor = app(Editor::class);
        $news = $editor->saveCategory(null, ['name' => 'News']);
        $editor->saveCategory(null, ['name' => 'Hidden', 'is_active' => false]);
        $post = fn (string $title, array $more = []) => $editor->savePost(null, $more + ['title' => $title, 'is_active' => true, 'published_at' => '2026-12-01 10:00:00']);
        $post('How to choose a bag', ['short_content' => 'Five things to look at.', 'content' => '<h2>Size</h2><p>Take a <b>duffle</b> bag.</p><p>[products 24-MB04, no-such-sku]</p><h2>Zippers &amp; pockets</h2><p>Look.</p><h3 id="own">Inside</h3><p>End.</p>', 'author' => 'Anna Bond', 'categories' => [$news],
            'tags' => ['Bags', 'Travel'], 'skus' => ['24-MB01', '24-MB04'], 'image' => 'wysiwyg/bag.jpg', 'meta_description' => 'About bags']);
        $post('Winter sale', ['published_at' => '2026-12-05 10:00:00', 'categories' => [$news], 'tags' => ['bags']]);
        $post('Yoga at home', ['published_at' => '2026-12-03 10:00:00']);
        $post('A draft', ['is_active' => false]);
        $post('From the future', ['published_at' => '2999-01-01 00:00:00']);
        $post('Of another store view', ['store_id' => 999]);

        // the newest first, two on a page; hidden posts are nowhere
        $this->get('/blog')->assertOk()->assertSeeInOrder(['Winter sale', 'Yoga at home'])->assertDontSee('How to choose a bag</a></h2>', false)->assertSee('rel="next"', false)
            ->assertSee('/blog/feed', false)->assertSee('News')->assertDontSee('Hidden')->assertDontSee('A draft');
        $this->get('/blog?p=2')->assertOk()->assertSee('How to choose a bag')->assertSee('Five things to look at.')->assertSee('/media/wysiwyg/bag.jpg', false)
            ->assertDontSee('From the future')->assertDontSee('Of another store view')->assertSee('rel="prev"', false);
        $this->get('/blog?p=3')->assertNotFound();

        $this->get('/blog/how-to-choose-a-bag')->assertOk()->assertSee('<b>duffle</b>', false)
            // the headings are the list of the post, the line with SKUs is a card with its button, and the time to read is counted
            ->assertSeeInOrder(['In this post', 'href="#size-1"', 'href="#zippers-pockets-2"', 'href="#own"', '<h2 id="size-1">Size</h2>', 'data-product="'.$this->id('24-MB04').'"', '<h3 id="own">'], false)
            ->assertDontSee('[products')->assertSeeInOrder(['Products of this post', 'Joust Duffle Bag'])->assertSee('1 min read')->assertSee('Anna Bond')->assertSee('About bags')->assertSee('/blog/tag/travel', false)
            ->assertSee('/blog/category/news', false)->assertSee('Joust Duffle Bag')->assertSee('BlogPosting')->assertSee('Winter sale');
        foreach (['a-draft', 'from-the-future', 'of-another-store-view', 'nothing'] as $key) {
            $this->get("/blog/{$key}")->assertNotFound();
        }

        $this->get('/blog/category/news')->assertOk()->assertSee('Winter sale')->assertSee('How to choose a bag')->assertDontSee('Yoga at home</a></h2>', false);
        $this->get('/blog/category/hidden')->assertNotFound();
        // one tag for "Bags" and "bags"
        $this->assertSame(2, DB::table('laragento_blog_tag')->count());
        $this->get('/blog/tag/bags')->assertOk()->assertSee('Winter sale')->assertSee('How to choose a bag');
        $this->get('/blog/tag/nothing')->assertNotFound();
        // the archive of a month, the posts before and after, the links to share, the newest posts on the home page
        $this->get('/blog/archive/2026-12')->assertOk()->assertSee('December 2026')->assertSee('Winter sale');
        $this->get('/blog/archive/2020-01')->assertOk()->assertSee('There are no posts yet');
        $this->get('/blog/archive/2026-13')->assertNotFound();
        $this->get('/blog/yoga-at-home')->assertOk()->assertSeeInOrder(['rel="prev"', 'How to choose a bag', 'rel="next"', 'Winter sale'], false)->assertSee('https://t.me/share/url?url=', false);
        config(['blog.share' => []]);
        $this->get('/blog/winter-sale')->assertOk()->assertDontSee('t.me/share', false)->assertDontSee('rel="next"', false);
        $this->get('/blog?q=YOGA')->assertOk()->assertSee('Yoga at home</a></h2>', false)->assertDontSee('Winter sale</a></h2>', false)->assertSee('noindex');
        $this->get('/blog?q=100%25')->assertOk()->assertSee('There are no posts yet');

        $this->get('/blog/feed')->assertOk()->assertHeader('Content-Type', 'application/rss+xml; charset=utf-8')->assertSee('<title>Winter sale</title>', false);
        $this->get('/sitemap.xml')->assertOk()->assertSee('sitemap-blog.xml');
        $this->get('/sitemap-blog.xml')->assertOk()->assertSee('/blog/how-to-choose-a-bag</loc>', false)->assertSee('/blog/category/news</loc>', false)->assertDontSee('a-draft');
        $this->get('/sitemap-nothing.xml')->assertNotFound();

        // the post about a product is on its page, and the footer has the link
        $this->get('/joust-duffle-bag.html')->assertOk()->assertSee('In the blog')->assertSee('How to choose a bag');
        $this->get('/')->assertOk()->assertSee('/blog"', false)->assertSeeInOrder(['All posts', 'Winter sale', 'Yoga at home']);
        config(['blog.on_home' => 0]);
        $this->get('/joust-duffle-bag.html')->assertOk();
    }

    public function test_an_admin_writes_a_post_and_the_pages_are_made_anew(): void
    {
        $this->get('/manage/blog-posts')->assertRedirect();
        $this->post('/manage/blog-posts', ['title' => 'x'])->assertRedirect('/manage/login');
        $this->admin();
        $this->get('/manage/blog-posts')->assertOk()->assertSee('New post');
        $this->post('/manage/blog-categories', ['name' => 'Guides'])->assertRedirect();
        $category = (int) DB::table('laragento_blog_category')->value('id');
        $this->get("/manage/blog-categories/{$category}")->assertOk()->assertSee('Guides');
        $this->put("/manage/blog-categories/{$category}", ['name' => 'Our guides', 'url_key' => 'Guides!', 'position' => 3, 'is_active' => 1])->assertSessionHasNoErrors();

        $this->post('/manage/blog-posts', ['title' => 'Як обрати сумку'])->assertRedirect();
        $post = DB::table('laragento_blog_post')->first();
        $this->assertSame(['iak-obrati-sumku', false], [$post->url_key, (bool) $post->is_active]);
        $this->get('/blog/iak-obrati-sumku')->assertNotFound();
        $this->get('/blog')->assertOk()->assertSee('There are no posts yet');
        $this->get("/manage/blog-posts/{$post->id}")->assertOk()->assertSee('Our guides')->assertSee('Before you publish')->assertSeeInOrder(['○', 'The post is in a category'])->assertSee('Products to buy')->assertDontSee('my-note');
        // a module adds its own block: its name, its classes for the editor
        config(['blog.blocks.note' => ['name' => 'My note', 'html' => '<blockquote class="my-note"><p>Note</p></blockquote>', 'class' => 'my-note']]);
        $this->get("/manage/blog-posts/{$post->id}")->assertOk()->assertSee('My note')->assertSee('&quot;classes&quot;:&quot;my-note&quot;', false);

        $fields = ['title' => 'Як обрати сумку', 'url_key' => '', 'store_id' => 0, 'content' => '<p>Текст</p>', 'is_active' => 1, 'published_at' => '2026-12-01T10:00',
            'categories' => [$category, 99999], 'tags' => "Сумки, Поради\nСумки", 'skus' => '24-MB01, no-such-sku'];
        $this->put("/manage/blog-posts/{$post->id}", ['title' => ''] + $fields)->assertSessionHasErrors('title');
        $this->put("/manage/blog-posts/{$post->id}", $fields)->assertSessionHasNoErrors();
        $this->assertSame([1, 2, 1], array_map(fn ($what) => DB::table("laragento_blog_post_{$what}")->where('post_id', $post->id)->count(), ['category', 'tag', 'product']));
        // settings that were changed a moment ago are not kept, so here the change was long ago
        DB::table('core_config_data')->update(['updated_at' => '2020-01-01 00:00:00']);
        // the list was in the cache of whole pages as empty
        $this->get('/blog')->assertOk()->assertSee('Як обрати сумку')->assertHeader('X-Laragento-Cache', 'MISS');
        $this->get('/blog')->assertOk()->assertSee('Як обрати сумку')->assertHeader('X-Laragento-Cache', 'HIT');
        $this->get('/blog/iak-obrati-sumku')->assertOk()->assertSee('Текст')->assertSee('/blog/category/guides', false);
        $this->get("/manage/blog-posts/{$post->id}")->assertOk()->assertSeeInOrder(['✓', 'The post is in a category', '✓', 'The post has products to buy']);
        $this->get('/manage/blog-posts/data')->assertOk()->assertJsonPath('data.0.title', 'Як обрати сумку');

        // a picture from the editor and the main picture of the post
        Storage::fake('public');
        $this->post('/manage/blog-posts/images', ['file-0' => UploadedFile::fake()->create('evil.svg', 1, 'image/svg+xml')])->assertStatus(422)->assertJsonStructure(['errorMessage']);
        $address = $this->post('/manage/blog-posts/images', ['file-0' => UploadedFile::fake()->image('My Bag.jpg', 40, 30)])->assertOk()->assertJsonPath('result.0.name', 'My Bag.jpg')->json('result.0.url');
        $this->assertMatchesRegularExpression('~^/storage/blog/\d{4}/\d\d/my-bag-\w{6}\.jpg$~', $address);
        Storage::disk('public')->assertExists(substr($address, strlen('/storage/')));
        $this->put("/manage/blog-posts/{$post->id}", $fields + ['image_file' => UploadedFile::fake()->image('main.png', 40, 30)])->assertSessionHasNoErrors();
        $this->get('/blog/iak-obrati-sumku')->assertOk()->assertSee('/storage/blog/', false)->assertSee('main-', false);
        $this->get("/manage/blog-posts/{$post->id}")->assertOk()->assertSee('data-editor', false)->assertSee('/manage/blog-files/suneditor.min.js', false);
        $this->get('/manage/blog-files/editor.js')->assertOk();
        $this->get('/manage/blog-files/suneditor.min.css')->assertOk()->assertHeader('Content-Type', 'text/css; charset=utf-8');
        $this->get('/manage/blog-files/routes.php')->assertNotFound();

        // another post with the same title has another address
        $this->post('/manage/blog-posts', ['title' => 'Як обрати сумку'])->assertRedirect();
        $this->assertTrue(DB::table('laragento_blog_post')->where('url_key', 'iak-obrati-sumku-2')->exists());

        $this->delete("/manage/blog-categories/{$category}")->assertRedirect();
        $this->get('/blog/category/guides')->assertNotFound();
        $this->get('/blog/iak-obrati-sumku')->assertOk();
        $this->delete("/manage/blog-posts/{$post->id}")->assertRedirect();
        $this->get('/blog/iak-obrati-sumku')->assertNotFound();
        $this->assertSame(0, DB::table('laragento_blog_post_tag')->where('post_id', $post->id)->count());
    }

    public function test_a_post_appears_at_its_time(): void
    {
        app(Editor::class)->savePost(null, ['title' => 'Tomorrow', 'is_active' => true, 'published_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
        $this->get('/blog')->assertOk()->assertDontSee('Tomorrow');
        $this->assertSame(0, app(Editor::class)->appear(6));
        $this->travel(1441)->minutes();
        DB::table('laragento_blog_post')->update(['published_at' => gmdate('Y-m-d H:i:s', time() - 60)]);
        $this->assertSame(1, app(Editor::class)->appear(6));
        $this->app->forgetScopedInstances();
        $this->get('/blog')->assertOk()->assertSee('Tomorrow');
    }
}
