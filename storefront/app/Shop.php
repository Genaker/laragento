<?php

namespace App;

use Illuminate\Contracts\Session\Session;
use Laragento\Models\CustomerEntity;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Content;
use Laragento\Modules\Currencies;
use Laragento\Modules\Stores;
use Laragento\Modules\Urls;

/**
 * The visitor of this request: who it is, which store view and currency are chosen, what is in the cart.
 * The session has only a few IDs, the rest is in Magento.
 */
class Shop
{
    private ?array $views = null;

    private ?array $currencies = null;

    private CustomerEntity|false|null $customer = false;

    private Quote|false|null $cart = false;

    public function __construct(private Session $session) {}

    /** Names of simple pages in the layout of Magento, for the widgets that the admin panel puts on them */
    private const HANDLES = [
        'home' => 'cms_index_index', 'search' => 'catalogsearch_result_index', 'cart' => 'checkout_cart_index', 'wishlist' => 'wishlist_index_index',
        'login' => 'customer_account_login', 'create' => 'customer_account_create', 'account' => 'customer_account_index',
    ];

    /** @var string[]|null */
    private ?array $handles = null;

    private ?array $places = null;

    // what the admin panel puts on the pages

    /** This page is one of these for Content > Widgets, for example catalog_product_view_id_5 */
    public function on(string ...$handles): void
    {
        [$this->handles, $this->places] = [$handles, null];
    }

    /**
     * What is placed there on this page or on all pages: place('content.top'). It is given only once, so a template can take
     * it and show it in its own way, and the layout does not repeat it.
     */
    public function place(string $name): array
    {
        $this->places ??= Content::places(['default', ...$this->handles ?? array_filter([self::HANDLES[request()->route()?->getName()] ?? null])], $this->store(), $this->group());
        $parts = $this->places[$name] ?? [];
        unset($this->places[$name]);

        return $parts;
    }

    // the store view and the currency

    /** @return array of the views of this website, see Laragento\Modules\Stores */
    public function views(): array
    {
        return $this->views ??= Stores::views(Stores::first(config('store.website'))['id']);
    }

    public function view(): array
    {
        return $this->views()[$this->session->get('store')] ?? Stores::first(config('store.website'));
    }

    public function store(): int
    {
        return $this->view()['id'];
    }

    /**
     * The whole address of a page for search engines. The language is kept in the session, and they have none, so for every view but
     * the main one it is in the address, as Magento does: /bag.html?___store=uk
     */
    public function address(string $path, array $query = [], ?array $view = null): string
    {
        $view ??= $this->view();
        $query += $view['id'] === Stores::first(config('store.website'))['id'] ? [] : ['___store' => $view['code']];

        return url($path === '' ? '/' : $path).($query ? '?'.http_build_query($query) : '');
    }

    /**
     * The same page in the other languages, for <link rel="alternate" hreflang="...">
     *
     * @param string|null $type product, category or cms-page; null is the home page
     * @return array<string, string> uk-UA => the whole address; nothing when there is only one language
     */
    public function languages(?string $type = null, int $id = 0): array
    {
        $found = [];
        foreach (count($this->views()) > 1 ? $this->views() : [] as $view) {
            $path = $type === null ? '' : Urls::many($type, [$id], $view['id'])[$id] ?? null;
            if ($path !== null) {
                // two views can have the same language, the first one is enough
                $found[str_replace('_', '-', $view['locale'])] ??= $this->address($path, [], $view);
            }
        }

        return count($found) > 1 ? $found : [];
    }

    /** @return array<string, float> code => rate */
    public function currencies(): array
    {
        return $this->currencies ??= Currencies::allowed($this->store());
    }

    public function currency(): string
    {
        $chosen = $this->session->get('currency', $this->view()['currency']);

        return isset($this->currencies()[$chosen]) ? $chosen : Currencies::base($this->store());
    }

    public function rate(): float
    {
        return $this->currencies()[$this->currency()];
    }

    /** @return string the address of the same page in the new view, or the home page */
    public function changeStore(string $code, string $path): string
    {
        $view = $this->views()[$code] ?? null;
        if (! $view) {
            return $path;
        }
        $cart = $this->cart();
        $old = $this->store();
        $this->session->put('store', $code);
        // a view with its own currency shows it, until the visitor chooses another one
        $this->session->forget('currency');
        $this->currencies = null;
        if ($cart) {
            $this->cart = Carts::moveTo($cart, $view['id'], $this->currency());
        }
        $isOurs = $path === '' || preg_match('#^(checkout|customer|catalogsearch|wishlist)(/|$)#', $path);

        return $isOurs ? $path : (string) Stores::translate($path, $old, $view['id']);
    }

    public function changeCurrency(string $code): void
    {
        if (isset($this->currencies()[$code])) {
            $this->session->put('currency', $code);
            if ($this->cart()) {
                $this->cart = Carts::moveTo($this->cart(), $this->store(), $code);
            }
        }
    }

    /** A price of the catalog in the currency of the visitor */
    public function money(float|string|null $price): string
    {
        return $price === null ? '' : $this->sum(round((float) $price * $this->rate(), 2), $this->currency());
    }

    /** A sum that is in this currency already */
    public function sum(float|string|null $sum, string $currency): string
    {
        return $sum === null ? '' : Currencies::format((float) $sum, $currency, $this->view()['locale']);
    }

    /**
     * For the lists of regions in the browser, where the order of an object with numbers is not kept
     *
     * @param array $countries see Laragento\Modules\Addresses::countries()
     * @return array code of a country => [[ID, name], ...]
     */
    public static function regions(array $countries): array
    {
        return array_map(
            fn ($country) => array_map(null, array_map('strval', array_keys($country['regions'])), array_values($country['regions'])),
            array_filter($countries, fn ($country) => $country['regions'] !== [])
        );
    }

    /** The lines under an order, in the way of this shop: field => name */
    public static function sumsOf(array $order): array
    {
        return \Laragento\Modules\Taxes::isInside($order['store'] ?? null)
            ? ['subtotal_with_tax' => __('Subtotal'), 'discount' => __('Discount'), 'shipping_with_tax' => __('Shipping'), 'grand_total' => __('Total'), 'tax' => __('Including tax')]
            : ['subtotal' => __('Subtotal'), 'discount' => __('Discount'), 'shipping' => __('Shipping'), 'tax' => __('Tax'), 'grand_total' => __('Total')];
    }

    // the customer

    public function customer(): ?CustomerEntity
    {
        if ($this->customer === false) {
            $customer = CustomerEntity::find($this->session->get('customer', 0));
            // a new password, here or in Magento, closes the sessions on other computers
            $this->customer = $customer && $customer->is_active && hash_equals($this->mark($customer), (string) $this->session->get('mark'))
                ? $customer : null;
        }

        return $this->customer;
    }

    /** The customer group, the prices depend on it */
    public function group(): int
    {
        return (int) ($this->customer()->group_id ?? 0);
    }

    public function login(CustomerEntity $customer): void
    {
        $cart = $this->customer() ? null : $this->cart();
        $this->session->regenerate();
        $this->remember($customer);
        if ($cart && $cart->items_count) {
            Carts::giveTo($cart, $customer);
        }
        $this->session->forget('cart');
        $this->cart = false;
    }

    /** Again after a change of the password */
    public function remember(CustomerEntity $customer): void
    {
        $this->session->put(['customer' => (int) $customer->entity_id, 'mark' => $this->mark($customer)]);
        $this->customer = $customer;
    }

    public function logout(): void
    {
        $chosen = $this->session->only(['store', 'currency']);
        $this->session->invalidate();
        $this->session->regenerateToken();
        $this->session->put($chosen);
        $this->customer = $this->cart = null;
    }

    // the cart

    /** The cart of the visitor, null when there is nothing in it yet */
    public function cart(): ?Quote
    {
        if ($this->cart === false) {
            $this->cart = $this->customer()
                ? Carts::ofCustomer($this->customer(), $this->store()) : Carts::find((string) $this->session->get('cart'));
        }

        return $this->cart;
    }

    /** The cart to put something in */
    public function openCart(): Quote
    {
        if (! $this->cart()) {
            $cart = Carts::create($this->customer(), $this->store());
            $this->cart = $cart->quote_currency_code === $this->currency() ? $cart : Carts::moveTo($cart, $this->store(), $this->currency());
            $this->customer() || $this->session->put('cart', Carts::maskedId($this->cart));
        }

        return $this->cart;
    }

    /** The cart became an order */
    public function closeCart(): void
    {
        $this->session->forget('cart');
        $this->cart = null;
    }

    /** The order was not paid, and its cart is open again */
    public function reopenCart(string $number): void
    {
        $cart = $this->customer() || $this->cart() ? null : Carts::ofOrder($number);
        if ($cart) {
            $this->session->put('cart', Carts::maskedId($cart));
        }
        $this->cart = false;
    }

    /**
     * HTML of the admin panel with the addresses of its pictures. The pictures wait until they are near the screen;
     * with $first the first one is loaded at once, as the biggest thing at the top of the page.
     */
    public static function html(string $html, bool $first = false): string
    {
        $html = preg_replace_callback('~(?<=["\'(])/media/[^"\')]+~', fn ($found) => static::picture($found[0]), $html);
        $sized = config('store.pictures') && ! str_contains($html, '<picture');

        return preg_replace_callback('~<img\b[^>]*>~i', function ($found) use (&$first, $sized) {
            $tag = $found[0];
            if (! preg_match('~\s(loading|fetchpriority)=~i', $tag)) {
                $tag = substr_replace($tag, $first ? ' fetchpriority="high"' : ' loading="lazy" decoding="async"', 4, 0);
            }
            $first = false;
            // a picture of a text can be as wide as the page
            $path = $sized && preg_match('~\ssrc=(["\'])(.*?)\1~i', $tag, $source) && ! preg_match('~\ssrcset=~i', $tag) ? Pictures::path($source[2]) : null;
            $sources = $path === null ? '' : implode('', array_map(fn ($format) => '<source type="image/'.$format.'" srcset="'
                .e(Pictures::set($path, [480, 800, 1200, 1600], $format)).'" sizes="100vw">', array_keys(Pictures::FORMATS)));

            return $path === null ? $tag : "<picture>{$sources}{$tag}</picture>";
        }, $html);
    }

    /**
     * /media/... of Magento, or the address from the settings. With a width it is the address of a smaller picture, see App\Pictures:
     * Shop::picture($item['image'], width: 480), Shop::picture($item['image'], width: 480, format: 'avif')
     */
    public static function picture(?string $url, ?int $width = null, string $format = 'webp'): ?string
    {
        $path = $width !== null && config('store.pictures') ? Pictures::path($url) : null;
        if ($path !== null) {
            return Pictures::address($path, $width, $format);
        }
        $media = config('store.media');

        return $url !== null && $media && str_starts_with($url, '/media/') ? rtrim($media, '/').substr($url, 6) : $url;
    }

    /** It changes with the password */
    public function mark(CustomerEntity $customer): string
    {
        return hash_hmac('sha256', (string) $customer->password_hash, (string) config('app.key'));
    }
}
