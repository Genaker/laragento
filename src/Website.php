<?php

namespace Laragento;

class_alias(Models\StoreWebsite::class, 'Laragento\Website');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of StoreWebsite */
    class Website extends Models\StoreWebsite
    {
    }
}
