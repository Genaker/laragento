<?php

namespace Laragento;

class_alias(Models\NewsletterSubscriber::class, 'Laragento\Subscriber');

// never runs, it shows the name to Composer and to editors
if (false) {
    /** Short name of NewsletterSubscriber */
    class Subscriber extends Models\NewsletterSubscriber
    {
    }
}
