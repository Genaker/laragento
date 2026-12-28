<?php

namespace Laragento;

class_alias(Models\CmsPage::class, 'Laragento\Page');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CmsPage */
    class Page extends Models\CmsPage
    {
    }
}
