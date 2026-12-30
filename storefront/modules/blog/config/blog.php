<?php

// "blog" in STORE_ENTERPRISE. To change something without .env, make config/blog.php in the store with only that key
return [
    // the address of the blog: /blog, /blog/my-post, /blog/category/news, /blog/tag/sale
    'path' => trim((string) env('STORE_BLOG_PATH', 'blog'), '/'),
    // the name of the blog, in the heading, the menu of the footer and the RSS feed
    'title' => env('STORE_BLOG_TITLE', 'Blog'),
    'description' => env('STORE_BLOG_DESCRIPTION', ''),
    // posts on a page of the list, and in the list "Recent posts"
    'per_page' => (int) env('STORE_BLOG_PER_PAGE', 10),
    'recent' => (int) env('STORE_BLOG_RECENT', 5),
    // the ready blocks of the editor, the button "Template". One is here; a module adds its own in the boot of its provider:
    //   config(['blog.blocks.note' => ['name' => 'Note', 'html' => '<blockquote class="my-note"><p>Note</p></blockquote>', 'class' => 'my-note', 'styles' => 'my.note-styles']]);
    // "class": the classes that the editor must keep, "a|b"; "styles": a view with a <style>, added to the post and to the editor.
    // The editor keeps a table, a quote and a paragraph with a class, and drops a <div>.
    'blocks' => [
        'products' => ['name' => 'Products to buy', 'html' => '<p>[products 24-MB01, 24-MB04]</p>'],
    ],
    // the newest posts at the bottom of the home page; 0 hides the block
    'on_home' => (int) env('STORE_BLOG_ON_HOME', 3),
    // "Share" under a post: any of facebook, x, telegram, viber, whatsapp, email
    'share' => array_values(array_filter(array_map('trim', explode(',', (string) env('STORE_BLOG_SHARE', 'facebook,x,telegram,viber'))))),
    // posts about a product on its page; 0 hides the block
    'on_product' => (int) env('STORE_BLOG_ON_PRODUCT', 3),
    // the list "In this post" from the headings of the text, when there are this many of them; 0 is never
    'contents' => (int) env('STORE_BLOG_CONTENTS', 3),
    // "5 min read" next to the date, counted with this many words in a minute; 0 hides it
    'words_in_minute' => (int) env('STORE_BLOG_WORDS_IN_MINUTE', 200),
    // where the uploaded pictures of posts are kept: a disk of config/filesystems.php and a folder on it
    'disk' => env('STORE_BLOG_DISK', 'public'),
    'folder' => env('STORE_BLOG_FOLDER', 'blog'),
    // /blog/feed, the newest posts as RSS
    'feed' => (bool) env('STORE_BLOG_FEED', true),
];
