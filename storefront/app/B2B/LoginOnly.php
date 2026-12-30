<?php

namespace App\B2B;

use App\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laragento\Events\CatalogFound;

/** The store is only for customers who are logged in. A visitor sees no products and no categories, also in the API, and cannot buy */
class LoginOnly
{
    /** What a visitor needs to come in; more is in STORE_OPEN_PAGES */
    private const OPEN = ['customer/login', 'customer/create', 'customer/forgot', 'customer/reset/*', 'customer/logout', 'contact', 'change', 'robots.txt', 'media/*', 'img/*'];

    public function __construct(protected Buyer $buyer, protected Request $request) {}

    public function isOn(): bool
    {
        return app(Features::class)->isOn('login-only');
    }

    public function isOpen(): bool
    {
        // the admin panel and the tools have a login of their own
        $controller = (string) $this->request->route()?->getControllerClass();

        return ! Str::startsWith($controller, ['App\\Http\\Controllers\\', 'App\\B2B\\']) || $this->isPanel()
            || $this->request->is(...self::OPEN, ...config('b2b.open_pages')) || $this->buyer->customer();
    }

    public function found(CatalogFound $found): void
    {
        if (! $this->isPanel() && ! $this->buyer->customer()) {
            $found->hideProducts($found->products);
            $found->hideCategories($found->categories);
        }
    }

    /** By the address: the form of the login has no name of a route */
    public function isPanel(): bool
    {
        $path = trim(config('admin.path'), '/');

        // no address: the panel is off, and "/*" would be the home page
        return $path !== '' && $this->request->is($path, "{$path}/*");
    }
}
