<?php

namespace Laragento\Modules;

/** Websites, stores and store views. A store view is usually a language: every module takes its ID or code as $store. */
class Stores extends Module
{
    /**
     * Store views that are on, for a switcher of languages or stores
     *
     * @param int|string|null $like only the views of the website where this one is; null is all of them
     * @return array code => ['id', 'code', 'name', 'group' => ID, 'store' => name, 'website' => code, 'locale' => 'en_US',
     *   'currency' => 'USD', 'is_default' => is it the first one of its store]
     */
    public static function views(int|string|null $like = null): array
    {
        $websiteId = $like === null ? null : static::websiteId(static::storeId($like));

        return Cache::remember(Cache::CONFIG, "views.{$websiteId}", fn () => Cache::batch(fn () => static::list($websiteId)), ['stores'], fn () => Settings::version());
    }

    private static function list(?int $websiteId): array
    {
        $rows = static::table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->join('store_website as w', 'w.website_id', '=', 's.website_id')
            ->where('s.store_id', '>', 0)->where('s.is_active', 1)
            ->when($websiteId !== null, fn ($one) => $one->where('s.website_id', $websiteId))
            ->orderBy('w.sort_order')->orderBy('s.group_id')->orderBy('s.sort_order')->orderBy('s.store_id')
            ->get(['s.store_id', 's.code', 's.name', 's.group_id', 'g.name as store', 'g.default_store_id', 'w.code as website']);
        $views = [];
        foreach ($rows as $row) {
            $settings = Settings::many(['general/locale/code', 'currency/options/default'], (int) $row->store_id);
            $views[$row->code] = [
                'id' => (int) $row->store_id, 'code' => $row->code, 'name' => $row->name, 'group' => (int) $row->group_id, 'store' => $row->store,
                'website' => $row->website, 'locale' => $settings['general/locale/code'], 'currency' => $settings['currency/options/default'],
                'is_default' => (int) $row->store_id === (int) $row->default_store_id,
            ];
        }

        return $views;
    }

    /** The view that a visitor sees first, of a website by its code or of the main one. @return array as in views() */
    public static function first(?string $website = null): array
    {
        $id = Cache::remember(Cache::CONFIG, 'first.'.$website, fn () => static::table('store_website as w')
            ->join('store_group as g', 'g.group_id', '=', 'w.default_group_id')
            ->when($website, fn ($one) => $one->where('w.code', $website), fn ($main) => $main->where('w.is_default', 1))
            ->value('g.default_store_id'), ['stores']);
        foreach (static::views() as $view) {
            if ($view['id'] === (int) $id) {
                return $view;
            }
        }
        throw new ModuleException($website ? "There is no website \"{$website}\"" : 'The shop has no store view that is on');
    }

    /**
     * The address of the same page in another view: a product, a category or a page can have its own there
     *
     * @return string|null null when the other view does not have this page
     */
    public static function translate(string $path, int|string $from, int|string $to): ?string
    {
        $found = Urls::find($path, $from);

        return $found === null || $found['redirect'] !== null ? null : Urls::many($found['type'], [$found['id']], $to)[$found['id']] ?? null;
    }
}
