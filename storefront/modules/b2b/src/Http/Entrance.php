<?php

namespace Laragento\B2B\Http;

use App\Events\PageAsked;
use Laragento\B2B\CustomerCatalog;
use Laragento\B2B\CustomerPrices;
use Laragento\B2B\LoginOnly;

/**
 * The only place where B2B stands in the way of a page, before the cache of whole pages. With "login-only" a visitor gets the login page, and
 * after the login the page that was asked for. The page of a customer with own prices or an own catalog is not kept for others.
 */
class Entrance
{
    public function __construct(protected LoginOnly $door, protected CustomerPrices $prices, protected CustomerCatalog $catalog) {}

    public function asked(PageAsked $asked): void
    {
        $request = $asked->request;
        if ($this->door->isOn() && ! $this->door->isOpen()) {
            $asked->answer = $request->expectsJson() ? response()->json(['message' => __('Please sign in.')], 401) : redirect()->guest(route('login'));
        } elseif ($request->isMethod('GET') && ($this->prices->isPersonal() || $this->catalog->isPersonal())) {
            $request->attributes->set('personal', true);
        }
    }
}
