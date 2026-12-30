<?php

namespace App\B2B;

use App\Features;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Events\CatalogFound;
use Laragento\Modules\Cache;
use Laragento\Modules\ModuleException;

/**
 * Which products and categories a customer or a company sees, in the table laragento_catalog. A row hides or shows one product, or a category
 * with everything that is under it and in it in Magento at the moment. Without a row everything is shown.
 *
 * A row of one website replaces the same one of all websites. The nearest row is used: of the customer, then of the company, then for everyone. Of each of them the row of the product is before the ones
 * of its categories, and the deeper category is before the one above it. Of two categories that are equally deep the hidden one wins.
 *
 * $catalog->save(CustomerCatalog::COMPANY, 3, CustomerCatalog::CATEGORY, 20, false);    // hidden from the company
 *
 * $catalog->save(CustomerCatalog::EVERYONE, 0, CustomerCatalog::CATEGORY, 4, false);    // only this company sees the category
 * $catalog->save(CustomerCatalog::COMPANY, 3, CustomerCatalog::CATEGORY, 4, true);
 */
class CustomerCatalog
{
    public const EVERYONE = 'everyone';

    public const COMPANY = 'company';

    public const CUSTOMER = 'customer';

    public const PRODUCT = 'product';

    public const CATEGORY = 'category';

    /** @var array<string, array> "17-1", ID of the customer or 0 and of the website => what is known in this request */
    protected array $known = [];

    public function __construct(protected Buyer $buyer, protected Request $request) {}

    public function isOn(): bool
    {
        return app(Features::class)->isOn('customer-catalog');
    }

    /** The page of this visitor is not for everybody of the group */
    public function isPersonal(): bool
    {
        return $this->isOn() && ($customer = $this->buyer->customer()) && $this->of($customer)->where('owner', '!=', self::EVERYONE)->exists();
    }

    public function found(CatalogFound $found): void
    {
        // the admin sees everything
        if (app(LoginOnly::class)->isPanel()) {
            return;
        }
        $customer = (int) $this->buyer->customer();
        if ($this->owners($customer, $found->website)) {
            $found->hideProducts($this->hidden($customer, self::PRODUCT, $found->products, $found->website));
            $found->hideCategories($this->hidden($customer, self::CATEGORY, $found->categories, $found->website));
        }
    }

    /** @param bool|null $isShown null removes the row */
    public function save(string $owner, int $id, string $scope, int $target, ?bool $isShown, ?string $author = null, int $website = 0): void
    {
        if (! in_array($owner, [self::EVERYONE, self::COMPANY, self::CUSTOMER], true) || ! in_array($scope, [self::PRODUCT, self::CATEGORY], true)) {
            throw new ModuleException('Only products and categories can be hidden, from everyone, a company or a customer');
        }
        $key = ['owner' => $owner, 'owner_id' => $owner === self::EVERYONE ? 0 : $id, 'website_id' => $website, 'scope' => $scope, 'target_id' => $target];
        $isShown === null ? DB::table('laragento_catalog')->where($key)->delete()
            : DB::table('laragento_catalog')->updateOrInsert($key, ['is_shown' => $isShown, 'author' => $author, 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->forget();
    }

    public function remove(int $id): void
    {
        DB::table('laragento_catalog')->where('id', $id)->delete();
        $this->forget();
    }

    /** After a change: the pages in the cache and the sitemap have what everyone sees */
    public function forget(): void
    {
        $this->known = [];
        Cache::make()->clearType(Cache::FPC);
        Cache::make()->clearTags(['sitemap']);
    }

    /** With the names of the customers, companies and products, for the admin panel. What is deleted in Magento is not here */
    public function list(): Builder
    {
        // the texts of Magento and ours can have different collations, and MySQL does not put them into one column
        $text = fn (string $name) => DB::getDriverName() === 'pgsql' ? $name : "convert({$name} using utf8mb4) collate utf8mb4_unicode_ci";

        return DB::query()->fromSub(DB::table('laragento_catalog as r')
            ->leftJoin('customer_entity as u', fn ($join) => $join->on('u.entity_id', '=', 'r.owner_id')->where('r.owner', self::CUSTOMER))
            ->leftJoin('laragento_company as c', fn ($join) => $join->on('c.id', '=', 'r.owner_id')->where('r.owner', self::COMPANY))
            ->leftJoin('catalog_product_entity as e', fn ($join) => $join->on('e.entity_id', '=', 'r.target_id')->where('r.scope', self::PRODUCT))
            ->leftJoin('catalog_category_entity as g', fn ($join) => $join->on('g.entity_id', '=', 'r.target_id')->where('r.scope', self::CATEGORY))
            ->leftJoin('store_website as w', fn ($join) => $join->on('w.website_id', '=', 'r.website_id')->where('r.website_id', '>', 0))
            ->where(fn ($query) => $query->where('r.owner', self::EVERYONE)->orWhereNotNull('u.entity_id')->orWhereNotNull('c.id'))
            ->where(fn ($query) => $query->whereNotNull('e.entity_id')->orWhereNotNull('g.entity_id'))
            ->select(['r.id', 'r.owner', 'r.owner_id', 'r.website_id', 'w.code as website', DB::raw("coalesce({$text('u.email')}, {$text('c.name')}) as name"), 'r.scope', 'r.target_id', 'e.sku', 'r.is_shown', 'r.author', 'r.updated_at']), 'rules');
    }

    /** @return int[] the ones of these that this customer does not see */
    protected function hidden(int $customer, string $scope, array $ids, int $website): array
    {
        $known = &$this->known["{$customer}-{$website}"][$scope];
        $known ??= [];
        if ($missing = array_values(array_diff($ids, array_keys($known)))) {
            $known += $scope === self::PRODUCT ? $this->products($customer, $missing, $website) : $this->categories($customer, $missing, $website);
        }

        return array_values(array_filter($ids, fn ($id) => ! $known[$id]));
    }

    /** @return array<int, bool> */
    protected function categories(int $customer, array $ids, int $website): array
    {
        $paths = DB::table('catalog_category_entity')->whereIntegerInRaw('entity_id', $ids)->pluck('path', 'entity_id');
        $shown = [];
        foreach ($ids as $id) {
            $shown[$id] = true;
            foreach ($this->owners($customer, $website) as $rules) {
                if (($found = $this->deepest([$paths[$id] ?? ''], $rules)) !== null) {
                    $shown[$id] = $found;
                    break;
                }
            }
        }

        return $shown;
    }

    /** @return array<int, bool> */
    protected function products(int $customer, array $ids, int $website): array
    {
        $owners = $this->owners($customer, $website);
        $parents = $paths = $rows = [];
        foreach (DB::table('catalog_product_super_link')->whereIntegerInRaw('product_id', $ids)->get(['product_id', 'parent_id']) as $row) {
            $parents[(int) $row->product_id][] = (int) $row->parent_id;
        }
        $all = array_values(array_unique([...$ids, ...array_merge([], ...array_values($parents))]));
        foreach ($this->of($customer, $website)->where('scope', self::PRODUCT)->whereIntegerInRaw('target_id', $all)->get(['owner', 'target_id', 'is_shown']) as $row) {
            $rows[$row->owner][(int) $row->target_id] = (bool) $row->is_shown;
        }
        if (array_filter($owners)) {
            foreach (DB::table('catalog_category_product as p')->join('catalog_category_entity as c', 'c.entity_id', '=', 'p.category_id')
                ->whereIntegerInRaw('p.product_id', $all)->get(['p.product_id', 'c.path']) as $row) {
                $paths[(int) $row->product_id][] = $row->path;
            }
        }
        $shown = [];
        foreach ($ids as $id) {
            $parent = $parents[$id] ?? [];
            $in = array_merge($paths[$id] ?? [], ...array_map(fn ($one) => $paths[$one] ?? [], $parent));
            $shown[$id] = true;
            foreach ($owners as $owner => $rules) {
                // the product, then the configurable products it is in, of which one that is shown is enough
                $ofParents = array_intersect_key($rows[$owner] ?? [], array_flip($parent));
                $found = $rows[$owner][$id] ?? ($ofParents ? in_array(true, $ofParents, true) : $this->deepest($in, $rules));
                if ($found !== null) {
                    $shown[$id] = $found;
                    break;
                }
            }
        }

        return $shown;
    }

    /** @param string[] $paths "1/2/4" @param array<int, bool> $rules ID of the category => is it shown */
    protected function deepest(array $paths, array $rules): ?bool
    {
        [$depth, $isShown] = [-1, null];
        foreach ($rules ? $paths : [] as $path) {
            $path = explode('/', $path);
            for ($level = count($path) - 1; $level >= max(0, $depth); $level--) {
                if (isset($rules[$path[$level]])) {
                    $isShown = $rules[$path[$level]] && ($level > $depth || $isShown);
                    $depth = $level;
                    break;
                }
            }
        }

        return $isShown;
    }

    /** @return array<string, array<int, bool>> those who have rows, the nearest first => ID of the category => is it shown */
    protected function owners(int $customer, int $website): array
    {
        if (! isset($this->known["{$customer}-{$website}"]['owners'])) {
            $found = [];
            foreach ($this->of($customer, $website)->distinct()->get(['website_id', 'owner', DB::raw("case when scope = 'category' then target_id else 0 end as category"), DB::raw("case when scope = 'category' then is_shown end as shown")]) as $row) {
                $found[$row->owner] ??= [];
                $row->category && $found[$row->owner][(int) $row->category] = (bool) $row->shown;
            }
            $this->known["{$customer}-{$website}"]['owners'] = array_intersect_key(array_replace([self::CUSTOMER => null, self::COMPANY => null, self::EVERYONE => null], $found), $found);
        }

        return $this->known["{$customer}-{$website}"]['owners'];
    }

    protected function of(int $customer, ?int $website = null): Builder
    {
        // the row of the website replaces the same one of all websites
        return DB::table('laragento_catalog')->when($website !== null, fn ($query) => $query->whereIn('website_id', [0, $website])->orderBy('website_id'))->where(fn ($query) => $query->where('owner', self::EVERYONE)
            ->when($customer, fn ($query) => $query->orWhere(fn ($one) => $one->where('owner', self::CUSTOMER)->where('owner_id', $customer))
                ->orWhere(fn ($one) => $one->where('owner', self::COMPANY)
                    ->whereIn('owner_id', DB::table('laragento_company_customer')->where('customer_id', $customer)->select('company_id')))));
    }
}
