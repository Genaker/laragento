<?php

namespace Laragento;

class_alias(Models\UrlRewrite::class, 'Laragento\UrlRewrite');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of UrlRewrite */
    class UrlRewrite extends Models\UrlRewrite
    {
    }
}
