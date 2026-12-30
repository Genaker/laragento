<?php

namespace App\Http\Middleware;

use App\Shop;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The session of Laravel, but not for everybody. A new visitor who only opens kept pages (see PageCache) gets no session and no cookie:
 * nothing is read and nothing is saved for him, and his page is the same as the page of any other guest. So Cloudflare or Varnish
 * in front of the store can keep it. The session begins with the first thing that needs it: /parts, a cart, a login.
 *
 * Who has a session gets the cookie "store_visitor", which JavaScript can read: "guest" asks /parts for the cart and the token,
 * "own" (a customer, another store view or currency) says to the cache in front of the store that this visitor has pages of his own.
 */
class VisitorSession extends StartSession
{
    public const COOKIE = 'store_visitor';

    /** What a page asks for after it is shown: also no reason to begin a session */
    private const AFTER = ['stock', 'swatches', 'suggest', 'media', 'picture'];

    /** Own tags of the store, see Laragento\Modules\Cache, and the tags that Magento clears when they change */
    private const OF_MAGENTO = ['menu' => ['cat_c'], 'stores' => ['website', 'store_group', 'store']];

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
        return $this->sessionConfigured() && ! $request->cookies->has($this->manager->getSessionConfig()['cookie'])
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
        $tags = $request->attributes->get('shared');
        if (is_array($tags) && ($seconds = (int) config('store.edge.seconds')) > 0) {
            $response->headers->set('Cache-Control', "public, max-age=0, s-maxage={$seconds}, stale-while-revalidate=".(int) config('store.edge.stale'));
            // Cloudflare clears by them, as Magento names them: cat_p_12
            $ofMagento = array_merge(...array_map(fn (string $tag) => self::OF_MAGENTO[$tag] ?? [$tag], array_values($tags)));
            $response->headers->set('Cache-Tag', implode(',', array_unique($ofMagento)));
        }

        return $response;
    }

    protected function sign(Request $request, Response $response): Response
    {
        if ($this->sessionConfigured()) {
            $config = $this->manager->getSessionConfig();
            $response->headers->setCookie(new Cookie(
                self::COOKIE, app(Shop::class)->isUsual() ? 'guest' : 'own', $config['expire_on_close'] ? 0 : now()->addMinutes((int) $config['lifetime']),
                $config['path'] ?? '/', $config['domain'] ?? null, $config['secure'] ?? null, false, false, $config['same_site'] ?? null,
            ));
        }

        return $response;
    }
}
