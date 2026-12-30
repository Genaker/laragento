<?php

namespace Laragento\Modules;

/**
 * Pages, blocks and widgets from Content in the admin panel: Content::make()->page('about-us'), Content::make()->block('women-block')
 *
 * The text comes in parts, because a widget with products is data and not HTML:
 *   [['type' => 'html', 'html' => '<div>...'], ['type' => 'products', 'title' => '', 'items' => the same as in Products::cards()]]
 *
 * Known are {{media}}, {{store}}, {{block}}, {{trans}}, {{config}}, {{customVar}} and the widgets of a block, of a list of
 * products and of a link to a page, a category or a product. Everything else needs Magento and is left out.
 */
class Content extends Module
{
    private const BLOCK = 'Magento\Cms\Block\Widget\Block';
    /** Widget => the kind of address in Urls */
    private const LINKS = [
        'Magento\Cms\Block\Widget\Page\Link' => 'cms-page',
        'Magento\Catalog\Block\Category\Widget\Link' => 'category',
        'Magento\Catalog\Block\Product\Widget\Link' => 'product',
    ];

    /** The settings that Magento allows in {{config}}: others can be secret */
    private const PUBLIC = '~^(web/(un)?secure/base_url|trans_email/ident_(general|sales|support|custom1|custom2)/(name|email)'
        .'|general/store_information/(name|phone|hours|country_id|region_id|postcode|city|street_line1|street_line2|merchant_vat_number))$~';

    private const PRODUCTS = 'Magento\CatalogWidget\Block\Product\ProductsList';

    private ?\Closure $fills = null;

    /** @return array{id: int, identifier: string, title: string, heading: ?string, meta_title: string, meta_description: ?string, parts: array}|null */
    public function page(int|string $page, int|string|null $store = null, int $group = 0): ?array
    {
        $storeId = $this->storeId($store);
        $page = $this->text($page, $storeId);

        return $page === null ? null : ['parts' => $this->withProducts($page['parts'], $storeId, $group)] + $page;
    }

    /** The page as it is written, remembered: the products of its widgets are only IDs here, their prices and stock are read each time */
    protected function text(int|string $page, int $storeId): ?array
    {
        return Cache::make()->remember(Cache::DATA, 'cms.page.'.(is_int($page) ? '#' : '')."{$page}.{$storeId}", function () use ($page, $storeId) {
            $row = $this->row('page', $page, $storeId);

            return $row === null ? null : [
                'id' => (int) $row->page_id,
                'identifier' => $row->identifier,
                'title' => $row->title,
                'heading' => $row->content_heading,
                'meta_title' => $row->meta_title ?: $row->title,
                'meta_description' => $row->meta_description,
                'parts' => $this->read((string) $row->content, $storeId, 0),
            ];
        }, [], $this->version(...));
    }

    /**
     * It changes when a page, a block or a widget is saved, added or removed in the admin panel of Magento, so the new text is shown at once.
     * One short query for a request.
     */
    protected function version(): string
    {
        return Cache::make()->once('cms.version', fn () => implode('.', (array) $this->db()->selectOne(
            'select (select max(update_time) from cms_page) as a, (select count(*) from cms_page) as b, (select max(update_time) from cms_block) as c, '
            .'(select count(*) from cms_block) as d, (select max(layout_update_id) from layout_update) as e, (select count(*) from layout_link) as f'
        )));
    }

    /** The page that is chosen as the first one of the shop, with the widgets that are placed on it */
    public function home(int|string|null $store = null, int $group = 0): ?array
    {
        $storeId = $this->storeId($store);
        $page = $this->text(...$this->chosen('web/default/cms_home_page', $storeId));
        if ($page !== null) {
            // the products of the page and of the widgets are read together
            $page['parts'] = $this->withProducts([...$page['parts'], ...($this->placed(['default', 'cms_index_index'], $storeId)['content'] ?? [])], $storeId, $group);
        }

        return $page;
    }

    /** "404 Not Found": the page that is chosen for wrong addresses */
    public function notFound(int|string|null $store = null, int $group = 0): ?array
    {
        return $this->page($this->chosen('web/default/cms_no_route', $this->storeId($store))[0], $store, $group);
    }

    /** @return array{int|string, int} the page of a setting and the store view */
    protected function chosen(string $setting, int $storeId): array
    {
        // when several pages have the same address, the setting is "home|2", where 2 is the ID
        $chosen = explode('|', (string) Settings::make()->get($setting, '', $storeId), 2);

        return [isset($chosen[1]) ? (int) $chosen[1] : $chosen[0], $storeId];
    }

    /** @return array|null the parts of the block, null when there is no such block or it is off */
    public function block(int|string $block, int|string|null $store = null, int $group = 0): ?array
    {
        $storeId = $this->storeId($store);
        $parts = Cache::make()->remember(Cache::DATA, 'cms.block.'.(is_int($block) ? '#' : '')."{$block}.{$storeId}", function () use ($block, $storeId) {
            $row = $this->row('block', $block, $storeId);

            return $row === null ? null : $this->read((string) $row->content, $storeId, 0);
        }, [], $this->version(...));

        return $parts === null ? null : $this->withProducts($parts, $storeId, $group);
    }

    /**
     * What Content > Widgets puts on a page: places(['catalog_category_view_id_20'])
     *
     * @param string[] $handles names of the page in the layout of Magento
     * @return array<string, array> name of the container, for example content.top or sidebar.main => parts
     */
    public function places(array $handles, int|string|null $store = null, int $group = 0): array
    {
        $storeId = $this->storeId($store);

        return array_filter(array_map(fn ($parts) => $this->withProducts($parts, $storeId, $group), $this->placed($handles, $storeId)));
    }

    /** The same as it is written, remembered */
    protected function placed(array $handles, int $storeId): array
    {
        return Cache::make()->remember(Cache::DATA, 'cms.places.'.implode(',', $handles).".{$storeId}", fn () => $this->readPlaces($handles, $storeId), [], $this->version(...));
    }

    protected function readPlaces(array $handles, int $storeId): array
    {
        $theme = Settings::make()->get('design/theme/theme_id', null, $storeId);
        $rows = $this->table('layout_update as u')->join('layout_link as l', 'l.layout_update_id', '=', 'u.layout_update_id')
            ->whereIn('u.handle', $handles)->whereIn('l.store_id', [0, $storeId])
            ->when($theme, fn ($one) => $one->where('l.theme_id', (int) $theme))
            ->orderBy('u.sort_order')->orderBy('u.layout_update_id')->distinct()
            ->get(['u.layout_update_id', 'u.sort_order', 'u.xml']);
        $places = [];
        foreach ($rows as $row) {
            // "xsi:type" has no declaration in the database
            $xml = @simplexml_load_string('<layout xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'.$row->xml.'</layout>', options: LIBXML_NONET);
            foreach ($xml ? $xml->xpath('//referenceContainer') : [] as $container) {
                foreach ($container->block as $block) {
                    $values = [];
                    foreach ($block->action as $action) {
                        if ((string) $action['method'] === 'setData' && count($action->argument) === 2) {
                            $values[(string) $action->argument[0]] = (string) $action->argument[1];
                        }
                    }
                    $place = (string) $container['name'];
                    $places[$place] = [...$places[$place] ?? [], ...$this->widget((string) $block['class'], $values, $storeId, 1)];
                }
            }
        }

        return $places;
    }

    /** The parts of any text with {{...}} */
    public function parts(?string $text, int|string|null $store = null, int $group = 0): array
    {
        $storeId = $this->storeId($store);

        return $this->withProducts($this->read((string) $text, $storeId, 0), $storeId, $group);
    }

    /**
     * The products of widgets, with their prices and stock, are kept too, as the texts are: Content::make()->keepProducts(fn () => true)
     *
     * @param  (\Closure(): ?bool)|null  $fills  true: this visitor sees what everybody of the customer group sees, and it is kept for them;
     *                                           false: a visitor with own prices, who gets the kept products and never puts own ones there; null: read now
     */
    public function keepProducts(?\Closure $fills): void
    {
        $this->fills = $fills;
    }

    /** The widgets of products get what is in the shop, with the prices of the customer group */
    protected function withProducts(array $parts, int $storeId, int $group): array
    {
        $ids = array_values(array_unique(array_merge([], ...array_column($parts, 'ids'))));
        $read = fn () => array_column(Products::make()->cards($ids, $group, $storeId), null, 'id');
        $fills = $ids && $this->fills ? ($this->fills)() : null;
        $key = 'cms.products.'.md5(implode(',', $ids)).".{$storeId}.{$group}";
        if ($fills === false) {
            // own prices are seen on the page of a product; here are the ones of everybody, when somebody has put them there
            $kept = Cache::make()->get(Cache::DATA, $key);
            $kept && Cache::make()->tag(...$kept['tags']);
            $cards = $kept ? $kept['value'][1] : $read();
        } else {
            // a kept card has the tag of its product: it is new when Magento says that the product has changed
            $cards = $ids ? ($fills ? Cache::make()->remember(Cache::DATA, $key, $read) : $read()) : [];
        }
        $shown = [];
        foreach ($parts as $part) {
            if ($part['type'] === 'products') {
                $items = array_values(array_intersect_key($cards, array_flip($part['ids'])));
                // from the newest, as in the widget
                usort($items, fn ($one, $two) => $two['id'] <=> $one['id']);
                $part = ['type' => 'products', 'title' => $part['title'], 'items' => array_slice($items, 0, $part['count'])];
            }
            if ($part['type'] !== 'products' || $part['items']) {
                $shown[] = $part;
            }
        }

        return $shown;
    }

    /** The same as one HTML, without the widgets of products */
    public function html(?string $text, int|string|null $store = null): string
    {
        // most texts have nothing to replace
        return str_contains((string) $text, '{{') ? implode('', array_column($this->parts($text, $store), 'html')) : (string) $text;
    }

    protected function read(string $text, int $storeId, int $depth): array
    {
        $parts = [];
        $add = function (array $part) use (&$parts) {
            $last = array_key_last($parts);
            if ($part['type'] === 'html' && $last !== null && $parts[$last]['type'] === 'html') {
                $parts[$last]['html'] .= $part['html'];
            } elseif ($part['type'] !== 'html' || trim($part['html']) !== '') {
                $parts[] = $part;
            }
        };
        // the odd pieces are what is between {{ and }}
        foreach (preg_split('/\{\{(.*?)\}\}/s', $text, -1, PREG_SPLIT_DELIM_CAPTURE) as $number => $piece) {
            $found = $number % 2 ? $this->directive($piece, $storeId, $depth) : [['type' => 'html', 'html' => $piece]];
            array_walk($found, $add);
        }

        return $parts;
    }

    protected function directive(string $text, int $storeId, int $depth): array
    {
        [$name, $rest] = array_pad(preg_split('/\s+/', trim($text), 2), 2, '');
        $rest = str_replace('&quot;', '"', $rest);
        preg_match_all('/(\w+)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\']+))/', $rest, $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $values = [];
        foreach ($found as $one) {
            $values[$one[1]] = $one[2] ?? $one[3] ?? $one[4] ?? '';
        }
        $html = fn (string $value) => [['type' => 'html', 'html' => $value]];

        return match ($name) {
            'media' => $html(htmlspecialchars(Urls::make()->media($values['url'] ?? '', $storeId))),
            // from the beginning of this site, wherever it is
            'store' => $html(htmlspecialchars('/'.ltrim($values['direct_url'] ?? $values['url'] ?? '', '/'))),
            'trans' => $html(preg_match('/^"([^"]*)"|^\'([^\']*)\'/', $rest, $words) ? htmlspecialchars($words[2] ?? $words[1]) : ''),
            'config' => $html(htmlspecialchars($this->setting($values['path'] ?? '', $storeId))),
            // both ways of writing work in Magento
            'customVar', 'customvar' => $html($this->variable($values['code'] ?? '', $storeId)),
            'block' => $this->widget($values['class'] ?? self::BLOCK, ['block_id' => $values['id'] ?? $values['block_id'] ?? ''] + $values, $storeId, $depth + 1),
            'widget' => $this->widget(str_replace('\\\\', '\\', $values['type'] ?? ''), $values, $storeId, $depth + 1),
            default => [],
        };
    }

    protected function widget(string $type, array $values, int $storeId, int $depth): array
    {
        $type = ltrim($type, '\\');
        if (in_array($type, [self::BLOCK, 'Magento\Cms\Block\Block'], true) && ($values['block_id'] ?? '') !== '' && $depth < 6) {
            // a block can be inside of itself: not deeper than 5
            $id = $values['block_id'];
            $row = $this->row('block', ctype_digit($id) ? (int) $id : $id, $storeId);

            return $row === null ? [] : $this->read((string) $row->content, $storeId, $depth);
        }
        if ($type === self::PRODUCTS) {
            $ids = $this->found($values['conditions_encoded'] ?? $values['conditions'] ?? '', $storeId);
            // only what to show: withProducts() reads the products
            return $ids ? [['type' => 'products', 'title' => $values['title'] ?? '', 'ids' => $ids, 'count' => max(1, (int) ($values['products_count'] ?? 10))]] : [];
        }
        if (isset(self::LINKS[$type])) {
            $link = $this->link(self::LINKS[$type], $values, $storeId);

            return $link === '' ? [] : [['type' => 'html', 'html' => $link]];
        }

        return [];
    }

    /** A link to what the widget has chosen, with its own name when there is no other text */
    protected function link(string $type, array $values, int $storeId): string
    {
        // a page has only the ID, the others "category/12", and a product can have a category after it: "product/5/12"
        $id = (int) ($type === 'cms-page' ? $values['page_id'] ?? 0 : explode('/', $values['id_path'] ?? '')[1] ?? 0);
        $page = $type === 'cms-page' ? $this->row('page', $id, $storeId) : null;
        $url = $type === 'cms-page' ? $page?->identifier : Urls::make()->many($type, [$id], $storeId)[$id] ?? null;
        if ($url === null) {
            return '';
        }
        $text = $values['anchor_text'] ?? '';
        if ($text === '') {
            $model = $type === 'product' ? new \Laragento\Models\CatalogProductEntity : new \Laragento\Models\CatalogCategoryEntity;
            $text = $page->title ?? $model->newQuery()->forStore($storeId)->select(['entity_id'])->selectAttributes(['name'])->find($id)?->name;
        }
        $title = $values['title'] ?? $page->title ?? '';
        $link = '<a href="/'.htmlspecialchars($url).'"'.($title === '' ? '' : ' title="'.htmlspecialchars($title).'"').'>'.htmlspecialchars((string) $text).'</a>';

        return str_contains($values['template'] ?? '', 'link_block') ? "<div>{$link}</div>" : $link;
    }

    protected function setting(string $path, int $storeId): string
    {
        if (! preg_match(self::PUBLIC, $path)) {
            return '';
        }
        $value = (string) Settings::make()->get($path, '', $storeId);

        return match ($path) {
            // the visitor sees "Ukraine", not "UA"
            'general/store_information/country_id' => $value !== '' && class_exists(\Locale::class)
                ? \Locale::getDisplayRegion("-{$value}", Settings::make()->get('general/locale/code', 'en_US', $storeId)) : $value,
            'general/store_information/region_id' => ctype_digit($value)
                ? (string) $this->table('directory_country_region')->where('region_id', (int) $value)->value('default_name') : $value,
            default => $value,
        };
    }

    /** System > Custom Variables. The plain text is used when there is no HTML. */
    protected function variable(string $code, int $storeId): string
    {
        $rows = $this->table('variable as v')->join('variable_value as t', 't.variable_id', '=', 'v.variable_id')
            ->where('v.code', $code)->whereIn('t.store_id', [0, $storeId])->orderByDesc('t.store_id')->get(['t.html_value', 't.plain_value']);
        // an empty field of the store is taken from all stores
        $value = fn (string $field) => (string) $rows->pluck($field)->whereNotNull()->first();

        return $value('html_value') !== '' ? $value('html_value') : nl2br(htmlspecialchars($value('plain_value')));
    }

    /**
     * IDs of the products of a widget. Only the usual conditions are known, "SKU is" and "category is", and all of them must be
     * true; with any other nothing is shown, because wrong products are worse than none.
     */
    protected function found(string $conditions, int $storeId): array
    {
        // as in Magento\Widget\Helper\Conditions
        $all = json_decode(str_replace(['^[', '^]', '`', '|'], ['{', '}', '"', '\\\\'], $conditions), true);
        if (! is_array($all) || ($all['1']['aggregator'] ?? 'all') !== 'all' || (string) ($all['1']['value'] ?? '1') !== '1') {
            return [];
        }
        unset($all['1']);
        $ids = null;
        foreach ($all as $one) {
            $wanted = array_filter(array_map('trim', is_array($one['value'] ?? null) ? $one['value'] : explode(',', (string) ($one['value'] ?? ''))), 'strlen');
            if (! in_array($one['operator'] ?? '', ['==', '()', '{}'], true) || (($one['operator'] ?? '') === '{}' && ($one['attribute'] ?? '') !== 'category_ids')) {
                return [];
            }
            $these = match ($one['attribute'] ?? '') {
                'sku' => $this->table('catalog_product_entity')->whereIn('sku', $wanted)->pluck('entity_id')->all(),
                'category_ids' => $this->table('catalog_category_product')->whereIn('category_id', array_map('intval', $wanted))->distinct()->pluck('product_id')->all(),
                default => [],
            };
            $ids = $ids === null ? $these : array_intersect($ids, $these);
        }

        return $this->table('catalog_product_entity as e')->whereIntegerInRaw('e.entity_id', $ids ?? [])
            ->whereExists(fn ($index) => $index->from('catalog_product_index_price as p')->whereColumn('p.entity_id', 'e.entity_id')
                ->where('p.website_id', $this->websiteId($storeId)))
            ->pluck('entity_id')->map(fn ($id) => (int) $id)->all();
    }

    /** A page or a block of this store view, or the one of all store views */
    protected function row(string $type, int|string $id, int $storeId): ?object
    {
        $row = Cache::make()->once("cms.{$type}.".(is_int($id) ? '#' : '')."{$id}.{$storeId}", fn () => $this->table("cms_{$type} as c")->join("cms_{$type}_store as s", "s.{$type}_id", '=', "c.{$type}_id")
            ->whereIn('s.store_id', [0, $storeId])->where('c.is_active', 1)
            ->where(is_int($id) ? "c.{$type}_id" : 'c.identifier', $id)
            ->orderByDesc('s.store_id')->first(['c.*']));
        // a block that is off now can be switched on later
        Cache::make()->tag(($type === 'page' ? 'cms_p_' : 'cms_b_').($row->{"{$type}_id"} ?? $id));

        return $row;
    }
}
