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
 * its own. What belongs to one visitor (the name, the cart, the token of the forms) is not kept and is written into the page each time.
 *
 * It is the type "FPC" of the cache: without this word in STORE_CACHE it is off. The header X-Laragento-Cache tells what happened: HIT, MISS or SKIP.
 */
class PageCache
{
    /** The views in themes/laragento/views/live */
    private const LIVE = ['account', 'links', 'minicart'];

    private const TOKEN = '%%token%%';

    public function __construct(protected Shop $shop) {}

    public function handle(Request $request, Closure $next): Response
    {
        $key = $this->key($request);
        if ($key === null) {
            return $this->mark($next($request), 'SKIP');
        }
        if ($page = Cache::make()->get(Cache::FPC, $key)) {
            return $this->mark(response($this->open($page['value'])), 'HIT');
        }
        $started = microtime(true);
        $response = $next($request);
        $isPage = $response->getStatusCode() === 200 && is_string($html = $response->getContent());
        // the links of the page have the whole address, so the one of an advertisement is shown but not kept
        if (! $isPage || $this->query($request) != $request->query->all() || ($closed = $this->close($html)) === null) {
            return $this->mark($response, 'SKIP');
        }
        Cache::make()->put(Cache::FPC, $key, $closed, Cache::make()->tags(), $started);

        return $this->mark($response, 'MISS');
    }

    /** For the templates: @live('minicart') */
    public function live(string $name): string
    {
        return "<!--live:{$name}-->".view("live.{$name}")->render()."<!--/live:{$name}-->";
    }

    /** @return string|null null when this page is not for everybody */
    protected function key(Request $request): ?string
    {
        $session = $request->session();
        if (! Cache::make()->isOn(Cache::FPC) || ! $request->isMethod('GET') || ! $request->routeIs('home', 'page', ...config('store.cached_routes', []))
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

        return $html === null ? null : str_replace(csrf_token(), self::TOKEN, $html);
    }

    protected function open(string $html): string
    {
        $parts = [self::TOKEN => csrf_token()];
        foreach (self::LIVE as $name) {
            $parts["<!--live:{$name}-->"] = $this->live($name);
        }

        return strtr($html, $parts);
    }

    protected function mark(Response $response, string $state): Response
    {
        $response->headers->set('X-Laragento-Cache', $state);

        return $response;
    }
}
