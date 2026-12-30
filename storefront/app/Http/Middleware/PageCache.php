<?php

namespace App\Http\Middleware;

use App\Listing;
use App\Shop;
use App\Theme;
use Closure;
use Illuminate\Http\Request;
use Laragento\Modules\Cache;
use Laragento\Modules\Settings;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps ready pages: the home page, products, categories and texts. As in Magento, every customer group, store view and currency has
 * its own. What belongs to one visitor (the name, the cart, the token of the forms) is not kept.
 *
 * A usual visitor (a guest, the main store view and currency) gets the page as a new visitor sees it, the same bytes for everybody, and
 * the browser asks /parts for the rest, see PartsController. Such a page can also be kept in front of the store, see VisitorSession.
 * For a customer and for another store view or currency the parts are written into the page here, each time; with STORE_PARTS=all they
 * get the page of their group in the same way as a guest.
 * A page that is the same for many is answered the next time before Laravel starts, see KeepPage and App\EarlyPage.
 *
 * It is the type "FPC" of the cache: without this word in STORE_CACHE it is off. The header X-Laragento-Cache tells what happened: HIT, MISS or SKIP.
 */
class PageCache
{
    /** The views in themes/laragento/views/live */
    public const LIVE = ['account', 'links', 'minicart'];

    private const TOKEN = '%%token%%';

    public function __construct(protected Shop $shop) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->key($request);
        if ($key === null) {
            return $this->mark($next($request), 'SKIP');
        }
        // the next page can be the one of his group, see VisitorSession
        $request->attributes->set('of_group', true);
        if ($page = Cache::make()->get(Cache::FPC, $key)) {
            return $this->mark(response($this->open($request, $page['value'], $page['tags'], $page['at'])), 'HIT');
        }
        $started = microtime(true);
        $response = $next($request);
        $isPage = $response->getStatusCode() === 200 && is_string($html = $response->getContent());
        // the links of the page have the whole address, so the one of an advertisement is shown but not kept
        if (! $isPage || $this->query($request) != $request->query->all() || ($closed = $this->close($html)) === null) {
            return $this->mark($response, 'SKIP');
        }
        Cache::make()->put(Cache::FPC, $key, $closed, $tags = Cache::make()->tags(), $started);
        // the first visitor gets the same page as the next ones
        if ($this->isShared($request)) {
            $original = $response->original ?? null;
            $response->setContent($this->open($request, $closed, $tags, $started));
            $response->original = $original;
        }

        return $this->mark($response, 'MISS');
    }

    /** For the templates: @live('minicart') */
    public function live(string $name): string
    {
        return "<!--live:{$name}--><div data-part=\"{$name}\" style=\"display:contents\">".view("live.{$name}")->render()."</div><!--/live:{$name}-->";
    }

    /** The pages that can be kept */
    public function isPage(Request $request): bool
    {
        return $request->isMethod('GET') && $request->routeIs('home', 'page', ...config('store.cached_routes', []));
    }

    /** @return string|null null when this page is not for everybody */
    protected function key(Request $request): ?string
    {
        $session = $request->session();
        if (! Cache::make()->isOn(Cache::FPC) || ! $this->isPage($request)
            // a message or a form with mistakes
            || $session->get('_flash.old') || $session->has('errors')
            // somebody before has said that this page is only for one customer
            || $request->attributes->get('personal')) {
            return null;
        }
        $query = $this->query($request);
        // filters can be combined in millions of ways, they are counted each time
        if (array_diff_key($query, ['p' => 1, 'sort' => 1])
            || ! is_string($query['p'] ?? '1') || ! preg_match('/^[1-9]\d{0,2}$/', $query['p'] ?? '1')
            || ! is_string($query['sort'] ?? 'position') || ! isset(Listing::SORTS[$query['sort'] ?? 'position'])) {
            return null;
        }
        ksort($query);

        return json_encode([
            $request->root(), $request->path(), $query, $this->shop->store(), $this->shop->currency(), $this->shop->group(), Settings::make()->version(), app(Theme::class)->name(),
        ]);
    }

    /** Without the parameters of an advertisement: it gets the page that is kept */
    protected function query(Request $request): array
    {
        return array_filter($request->query->all(), fn ($name) => ! app(Listing::class)->isCampaign((string) $name), ARRAY_FILTER_USE_KEY);
    }

    /** Takes out what belongs to this visitor */
    protected function close(string $html): ?string
    {
        $html = preg_replace('~<!--live:(\w+)-->.*?<!--/live:\1-->~s', '<!--live:$1-->', $html);

        return $html === null || csrf_token() === null ? $html : str_replace(csrf_token(), self::TOKEN, $html);
    }

    /**
     * Is the page the same for all visitors like this one? With STORE_PARTS=all also for the customers of a group, when the browser says with
     * the signed cookie which one it is: a cache in front of the store looks only at this cookie, so it has to be the right one.
     */
    protected function isShared(Request $request): bool
    {
        $vary = $this->shop->vary();

        return $request->cookies->get(VisitorSession::VARY) === $vary && ($vary === null || config('store.parts') === 'all');
    }

    /**
     * @param  string[]  $tags  of the page
     * @param  float  $at  when it was made
     */
    protected function open(Request $request, string $html, array $tags, float $at): string
    {
        $isShared = $this->isShared($request);
        if ($isShared) {
            $request->attributes->set('shared', [$tags, $at]);
        }
        $parts = [self::TOKEN => $isShared ? '' : (string) csrf_token()];
        foreach (self::LIVE as $name) {
            $parts["<!--live:{$name}-->"] = $isShared ? $this->shop->asNobody(fn () => $this->live($name)) : $this->live($name);
        }

        return strtr($html, $parts);
    }

    protected function mark(Response $response, string $state): Response
    {
        $response->headers->set('X-Laragento-Cache', $state);

        return $response;
    }
}
