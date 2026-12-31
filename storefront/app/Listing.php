<?php

namespace App;

use Closure;
use Illuminate\Http\Request;
use Laragento\Modules\ModuleException;

/** A list of products as the address asks for it: ?color=49,50&price=10-50&sort=price&p=2 */
class Listing
{
    public const SORTS = ['position' => 'Position', 'new' => 'New', 'price' => 'Price: from low to high', '-price' => 'Price: from high to low', 'name' => 'Name: A to Z'];

    private const SIZE = 12;

    /** These do not change the page; the language is known already */
    public const CAMPAIGN = '/^(___store|___from_store|utm_\w+|gclid|gbraid|wbraid|fbclid|msclkid|mc_cid|mc_eid|_ga|srsltid)$/';

    public function __construct(protected Request $request, protected Shop $shop) {}

    /** Is it a parameter of an advertisement? */
    public function isCampaign(string $name): bool
    {
        return (bool) preg_match(self::CAMPAIGN, $name);
    }

    public function page(): int
    {
        return max(1, $this->request->integer('p', 1));
    }

    public function sort(): string
    {
        $sort = $this->request->string('sort')->toString();

        return isset(self::SORTS[$sort]) ? $sort : 'position';
    }

    public function isFiltered(): bool
    {
        return (bool) array_filter(array_keys($this->request->query()), fn ($name) => ! in_array($name, ['p', 'sort'], true) && ! $this->isCampaign((string) $name));
    }

    /**
     * @param  Closure  $products  gets the filters, the sorting, the number of the page and its size
     * @return array what themes/laragento/views/listing.blade.php needs for the products
     */
    public function find(Closure $products): array
    {
        [$filters, $sort, $page] = [$this->filters(), $this->sort(), $this->page()];
        try {
            $found = $products($filters, $sort, $page, self::SIZE);
        } catch (ModuleException) {
            // ?utm_source=... is not a filter
            $filters = [];
            $found = $products($filters, $sort, $page, self::SIZE);
        }

        return ['found' => $found, 'filters' => $filters, 'sort' => $sort, 'sorts' => self::SORTS, 'rate' => $this->shop->rate()];
    }

    /** @return array<string, array> code of the attribute => IDs of the options; for the price it is from and to */
    protected function filters(): array
    {
        $filters = [];
        foreach ($this->request->except(['q', 'sort', 'p', 'price']) as $code => $value) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
                $filters[$code] = is_array($value) ? array_filter($value, is_scalar(...)) : explode(',', (string) $value);
            }
        }
        $price = $this->price($this->request->input('price'));

        return $price ? $filters + ['price' => $price] : $filters;
    }

    /** The visitor thinks in the chosen currency, the catalog is in the base one */
    protected function price(array|string|null $price): ?array
    {
        $limits = is_array($price) ? [$price['from'] ?? null, $price['to'] ?? null] : array_pad(explode('-', (string) $price, 2), 2, null);

        return array_filter($limits, is_numeric(...)) ? array_map(fn ($limit) => is_numeric($limit) ? $limit / $this->shop->rate() : null, $limits) : null;
    }
}
