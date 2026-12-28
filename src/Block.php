<?php

namespace Laragento;

class_alias(Models\CmsBlock::class, 'Laragento\Block');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of CmsBlock */
    class Block extends Models\CmsBlock
    {
    }
}
