<?php

namespace App\Events;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A page of the store is asked for, before the cache of whole pages. A listener that gives an answer stands in the way: the page is not made.
 * To keep the page out of the cache for others: $asked->request->attributes->set('personal', true).
 */
class PageAsked
{
    public ?Response $answer = null;

    public function __construct(public readonly Request $request) {}
}
