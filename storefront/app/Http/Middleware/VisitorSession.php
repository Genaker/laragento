<?php

namespace App\Http\Middleware;

use App\Shop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Laragento\Modules\Categories;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session of Laravel, but not for everybody. A new visitor who only opens kept pages (see PageCache) gets no session and no cookie:
 * nothing is read and nothing is saved for him, and his page is the same as the page of any other guest. So Cloudflare or Varnish
 * in front of the store can keep it. The session begins with the first thing that needs it: /parts, a cart, a login.
 *
 * Who has a session gets the cookie "store_visitor", which JavaScript can read: "guest" asks /parts for the cart and the token,
 * "own" (a customer, another store view or currency, a message that waits) says to the cache in front of the store that this visitor has
 * pages of his own. With STORE_PARTS=all the cookie "X-Magento-Vary" says beside it whose pages they are, see Shop::vary().
 */
class VisitorSession extends StartSession
{
    public const COOKIE = 'store_visitor';

    /** The cookie of Magento for the same thing: which group of visitors "own" belongs to, signed, see Shop::vary(). Only with STORE_PARTS=all */
    public const VARY = 'X-Magento-Vary';

    /** With more categories than this only "cat_c" is said, and a renamed category is in the menu when the page is made again */
    private const CATEGORIES = 300;

    /** What a page asks for after it is shown: also no reason to begin a session */
    private const AFTER = ['stock', 'swatches', 'suggest', 'media', 'picture'];

    /** Own tags of the store, see Laragento\Modules\Cache, and the tags that Magento clears when they change */
    private const OF_MAGENTO = ['menu' => ['cat_c'], 'stores' => ['website', 'store_group', 'store']];

    /** The names that the module of Fastly for Magento clears by, see its CacheTags */
    private const OF_FASTLY = ['cat_p_' => 'p', 'cat_c_' => 'c', 'cms_p' => 'cpg', 'cms_b' => 'cb'];

    public function handle($request, Closure $next)
    {
        if ($this->isWithout($request)) {
            // the session is there for the code that asks for it, but it is empty and stays so
            $request->setLaravelSession($this->manager->driver());

            return $this->share($request, $next($request));
        }
        $response = parent::handle($request, $next);

        return $request->attributes->has('shared') ? $this->share($request, $response) : $this->sign($request, $response);
    }

    protected function isWithout(Request $request): bool
    {
        return $this->sessionConfigured() && ! $request->cookies->has(self::VARY) && ! $request->cookies->has($this->manager->getSessionConfig()['cookie'])
            // a test has no cookies, its session is what it has put there
            && ! $this->manager->driver()->all() && ! $request->query->has('___store')
            && (app(PageCache::class)->isPage($request) || ($request->isMethod('GET') && $request->routeIs(...self::AFTER)));
    }

    /** The page of everybody: without cookies, and with the words for a cache in front of the store when STORE_EDGE_SECONDS says so */
    protected function share(Request $request, Response $response): Response
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $response->headers->removeCookie($cookie->getName(), $cookie->getPath(), $cookie->getDomain());
        }
        [$tags] = $request->attributes->get('shared') ?? [null];
        if (is_array($tags) && ($seconds = (int) config('store.edge.seconds')) > 0) {
            $response->headers->set('Cache-Control', "public, max-age=0, s-maxage={$seconds}, stale-while-revalidate=".(int) config('store.edge.stale'));
            // Cloudflare and Varnish clear by them, as Magento names them: cat_p_12
            $ofMagento = array_merge(...array_map(fn (string $tag) => self::OF_MAGENTO[$tag] ?? [$tag], array_values($tags)));
            $ofMagento = array_values(array_unique(in_array('menu', $tags, true) ? [...$ofMagento, ...$this->categories()] : $ofMagento));
            if (config('store.edge.for') === 'fastly') {
                // "text" is everything but the pictures and styles, for the button of its module in Magento
                $response->headers->set('Surrogate-Key', implode(' ', ['text', ...str_replace(array_keys(self::OF_FASTLY), self::OF_FASTLY, $ofMagento)]));
            } else {
                $response->headers->set('Cache-Tag', implode(',', $ofMagento));
            }
        }

        return $response;
    }

    /** @return string[] tags of the categories in the menu: Magento clears "cat_c_4" when a category gets another name */
    protected function categories(): array
    {
        $ids = [];
        $tree = Categories::make()->tree(app(Shop::class)->store());
        array_walk_recursive($tree, function ($value, $key) use (&$ids) {
            $key === 'id' && $ids[] = "cat_c_{$value}";
        });

        return count($ids) > self::CATEGORIES ? [] : $ids;
    }

    protected function sign(Request $request, Response $response): Response
    {
        if ($this->sessionConfigured()) {
            // a message or the mistakes of a form are waiting for the next page, so it is made for this visitor
            $isWaiting = (bool) $request->session()->get('_flash.old');
            $this->tell($response, self::COOKIE, app(Shop::class)->isUsual() && ! $isWaiting ? 'guest' : 'own');
            $vary = $isWaiting ? null : $this->vary($request);
            if ($vary !== null || $request->cookies->has(self::VARY)) {
                $this->tell($response, self::VARY, $vary);
            }
        }

        return $response;
    }

    /**
     * A customer with own prices has no group, and only a page tells who that is: so the cookie is given with a page, and
     * what is there already stays only while it is right.
     */
    protected function vary(Request $request): ?string
    {
        $vary = config('store.parts') === 'all' && ! $request->attributes->get('personal') ? app(Shop::class)->vary() : null;

        return $request->attributes->has('of_group') || $request->cookies->get(self::VARY) === $vary ? $vary : null;
    }

    /** @param string|null $value null takes the cookie away */
    protected function tell(Response $response, string $name, ?string $value): void
    {
        $config = $this->manager->getSessionConfig();
        $until = $config['expire_on_close'] ? 0 : now()->addMinutes((int) $config['lifetime']);
        $response->headers->setCookie(new Cookie(
            $name, $value, $value === null ? 1 : $until, $config['path'] ?? '/', $config['domain'] ?? null, $config['secure'] ?? null, $name === self::VARY, false, $config['same_site'] ?? null,
        ));
    }
}
