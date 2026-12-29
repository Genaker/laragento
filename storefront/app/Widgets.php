<?php

namespace App;

use Illuminate\Http\Request;
use Laragento\Modules\Content;

/** What Content > Widgets of the admin panel puts on this page */
class Widgets
{
    /** Names of simple pages in the layout of Magento */
    private const HANDLES = [
        'home' => 'cms_index_index', 'search' => 'catalogsearch_result_index', 'cart' => 'checkout_cart_index', 'wishlist' => 'wishlist_index_index',
        'login' => 'customer_account_login', 'create' => 'customer_account_create', 'account' => 'customer_account_index',
    ];

    /** @var string[]|null */
    protected ?array $handles = null;

    protected ?array $places = null;

    public function __construct(protected Shop $shop, protected Content $content) {}

    /** This page is one of these in the layout, for example catalog_product_view_id_5 */
    public function on(string ...$handles): void
    {
        [$this->handles, $this->places] = [$handles, null];
    }

    /**
     * What is placed there on this page or on all pages: take('content.top'). It is given only once, so a template can take
     * it and show it in its own way, and the layout does not repeat it.
     */
    public function take(string $place): array
    {
        $this->places ??= $this->content->places(['default', ...$this->handles ?? $this->ofRoute()], $this->shop->store(), $this->shop->group());
        $parts = $this->places[$place] ?? [];
        unset($this->places[$place]);

        return $parts;
    }

    /** @return string[] */
    protected function ofRoute(): array
    {
        return array_filter([self::HANDLES[app(Request::class)->route()?->getName()] ?? null]);
    }
}
