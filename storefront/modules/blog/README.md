# Blog for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md): a blog as the blog modules of Magento have it, but in Laravel only. Posts,
categories and tags are in tables of its own, an admin writes them in the admin panel of the store with a visual editor.

```
composer require genaker/laragento-blog:@dev
php artisan migrate
php artisan storage:link      # once, for the uploaded pictures
```

Then in `.env` of the store: `STORE_ENTERPRISE=blog`. Without it nothing of the module is there.

## For visitors

| Address | |
|---|---|
| `/blog` | The posts, the newest first, by pages (`?p=2`), and the search (`?q=bag`) |
| `/blog/my-post` | A post: text, picture, author, date, categories, tags, its products as cards, other posts of the same categories |
| `/blog/category/news`, `/blog/tag/sale` | The posts of a category or a tag |
| `/blog/feed` | RSS with the newest posts |
| `/sitemap-blog.xml` | The posts and categories, linked from `sitemap.xml` |

- Next to the list and to a post: the search, the categories, the newest posts, the tags.
- The page of a product shows the posts about it, "In the blog". The footer has the link to the blog.
- A post is shown when it is enabled and its time has come, so a post can be written for a later day. A post is for all store views
  or for one, so each language has its own posts.
- A post has its own title and description for search engines, `BlogPosting` data and Open Graph tags.

## Posts that sell

As the blog builders of other platforms do it, a post is a page to buy from:

- **Products inside the text.** A line `[products 24-MB01, 24-MB04]` in the text becomes the cards of these products, with the price of
  the customer, the colors and the buttons of the store. The list "Products of this post" under the text has the other products of the post.
- **"In this post".** From three headings on, the post starts with the list of them, with links (`STORE_BLOG_CONTENTS`).
- **Time to read**, "5 min read", next to the date (`STORE_BLOG_WORDS_IN_MINUTE`).
- **A ready block** in the editor, the button "Template": products to buy. Other blocks come from modules, see "Change it".
- **Archive by month, the previous and the next post, "Share"** (`STORE_BLOG_SHARE=facebook,x,telegram,viber`; also `whatsapp`, `email`;
  empty hides it; plain links, no scripts of the networks) and **the newest posts on the home page** (`STORE_BLOG_ON_HOME=3`, 0 hides them).
- **"Before you publish"** next to the post: nine checks for readers and search engines (the length of the title and of the description,
  a main picture, 300 words, headings, descriptions of the pictures, a category, products). They advise, they forbid nothing.

## For the admin

The admin panel of the store (`STORE_ADMIN`) has "Blog posts" and "Blog categories", for the admins who may edit the pages in Magento
(`Magento_Cms::page`). Magento itself knows nothing about the blog.

- The text is written in a visual editor, [SunEditor](https://github.com/JiHong88/SunEditor) (MIT): headings, lists, quotes, colors,
  links, tables, video, pictures, full screen, and "Code view" with the HTML itself. Without JavaScript the field is a usual field with HTML.
- A picture is uploaded from the editor ("Image") or as the main picture of the post. JPEG, PNG, WebP, GIF and AVIF up to 8 MB are
  taken, SVG is not. The files are on a disk of Laravel: `public` (`storage/app/public/blog/2026/12/...`) or the one of `STORE_BLOG_DISK`,
  for example S3. The main picture can also be an address or a path in the media folder of Magento.
- Categories are checkboxes, tags are words with commas (a new word is a new tag), the products of a post are their SKU with commas.
- A post with a day in the future appears at that time, up to five minutes later. This needs the scheduler of Laravel in cron
  (`* * * * * php artisan schedule:run`); without it the post waits until the cache of the pages is over.
- The address of a post is made from its title ("Як обрати сумку" is `iak-obrati-sumku`) and can be changed.
- The text is HTML of an admin and is shown as it is, like a CMS page of Magento.

## Speed

- The pages of the blog are in the cache of whole pages of the store (FPC), as the pages of products are: after the first visitor a page
  is given without a query to the database.
- What a page reads (a list, a post, the categories, the tags) is in the data cache too, so a page that is not kept, such as the
  search, makes one or two queries.
- Everything has the tag `blog`: when an admin saves or removes something, the pages and lists of the blog are made anew at once.
  `php artisan laragento:cache:clean --tag=blog` does the same by hand.
- The lists read only the columns they show, the table of posts has an index for "visible, the newest first".

## Tables

Made by a migration of Laravel, all new: `laragento_blog_post`, `laragento_blog_category`, `laragento_blog_tag`,
`laragento_blog_post_category`, `laragento_blog_post_tag`, `laragento_blog_post_product`. The tables of Magento are only read
(the names of store views, the products by SKU).

## Settings

| `.env` | | Default |
|---|---|---|
| `STORE_BLOG_PATH` | The address of the blog | `blog` |
| `STORE_BLOG_TITLE` | The name of the blog | `Blog` |
| `STORE_BLOG_DESCRIPTION` | The description of the list for search engines and of the RSS feed | empty |
| `STORE_BLOG_PER_PAGE` | Posts on a page | `10` |
| `STORE_BLOG_RECENT` | Posts in "Recent posts" | `5` |
| `STORE_BLOG_ON_PRODUCT` | Posts on the page of a product; `0` hides them | `3` |
| `STORE_BLOG_CONTENTS` | From how many headings the list "In this post" is shown; `0` is never | `3` |
| `STORE_BLOG_WORDS_IN_MINUTE` | For the time to read; `0` hides it | `200` |
| `STORE_BLOG_FEED` | The RSS feed | `true` |
| `STORE_BLOG_DISK`, `STORE_BLOG_FOLDER` | Where the uploaded pictures are | `public`, `blog` |

The same keys are in `config/blog.php` of the module (`config('blog.per_page')`).

## Change it

The templates are `blog/index`, `blog/post`, `blog/teaser`, `blog/card`, `blog/share`, `blog/sidebar`, `blog/feed`, `blog/home`, `blog/product`, `blog/footer`: a theme
replaces one with a file of the same name. `Laragento\Blog\Content` makes the page of a text (headings, products, minutes), `Laragento\Blog\Checklist` the checks. `Laragento\Blog\Blog` reads (`posts()`, `post()`, `recent()`, `ofProduct()`...),
`Laragento\Blog\Editor` writes (`savePost()`, `saveCategory()`...), so posts can be made from your own code or an import.

**Your own block of the editor.** The editor has one ready block. A module (or `AppServiceProvider`) adds another in `boot()`:

```php
config(['blog.blocks.note' => [
    'name' => 'Note',                                                    // in the list "Template", translated
    'html' => '<blockquote class="my-note"><p>Note</p></blockquote>',    // what is put into the text
    'class' => 'my-note',                                                // classes the editor must keep, "a|b"
    'styles' => 'my.note-styles',                                        // a view with a <style>: for the post and for the editor
]]);
```

The editor keeps a table, a quote and a paragraph with a class and drops a `<div>`, so build a block from those.

Not here: comments of visitors, and counting how many times a post was read (it would make a write on every visit of a cached page).

## Tests

`modules/blog/tests`, the suite `Blog` of the store: `vendor/bin/phpunit --testsuite Blog`.
