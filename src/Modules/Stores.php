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
    public function views(int|string|null $like = null): array
    {
        $websiteId = $like === null ? null : $this->websiteId($this->storeId($like));

        $views = Cache::make()->remember(Cache::CONFIG, 'views', fn () => Cache::make()->batch(fn () => $this->list()), ['stores'], fn () => Settings::make()->version());

        return $websiteId === null ? $views : array_filter($views, fn ($view) => $this->websiteId($view['id']) === $websiteId);
    }

    protected function list(): array
    {
        $rows = $this->table('store as s')->join('store_group as g', 'g.group_id', '=', 's.group_id')
            ->join('store_website as w', 'w.website_id', '=', 's.website_id')
            ->where('s.store_id', '>', 0)->where('s.is_active', 1)
            ->orderBy('w.sort_order')->orderBy('s.group_id')->orderBy('s.sort_order')->orderBy('s.store_id')
            ->get(['s.store_id', 's.code', 's.name', 's.group_id', 'g.name as store', 'g.default_store_id', 'w.code as website']);
        $views = [];
        foreach ($rows as $row) {
            $settings = Settings::make()->many(['general/locale/code', 'currency/options/default'], (int) $row->store_id);
            $views[$row->code] = [
                'id' => (int) $row->store_id, 'code' => $row->code, 'name' => $row->name, 'group' => (int) $row->group_id, 'store' => $row->store,
                'website' => $row->website, 'locale' => $settings['general/locale/code'], 'currency' => $settings['currency/options/default'],
                'is_default' => (int) $row->store_id === (int) $row->default_store_id,
            ];
        }

        return $views;
    }

    /** The view that a visitor sees first, of a website by its code or of the main one. @return array as in views() */
    public function first(?string $website = null): array
    {
        $id = $website ? $this->stores()['first'][$website] ?? null : $this->stores()['default'];
        foreach ($this->views() as $view) {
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
    public function translate(string $path, int|string $from, int|string $to): ?string
    {
        $found = Urls::make()->find($path, $from);

        return $found === null || $found['redirect'] !== null ? null : Urls::make()->many($found['type'], [$found['id']], $to)[$found['id']] ?? null;
    }
}
