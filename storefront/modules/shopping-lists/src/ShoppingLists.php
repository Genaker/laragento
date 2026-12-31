<?php

namespace Laragento\ShoppingLists;

use App\Shop;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Catalog;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Options;
use Laragento\Modules\Products;

/**
 * Lists of products with a name: "Office, every month". A customer has several, puts products in them with the quantity, color and size, and later
 * puts a whole list into the cart, with the prices of that day. They are in the tables laragento_shopping_list*.
 */
class ShoppingLists
{
    public const MOST_LISTS = 50;

    public const MOST_ITEMS = 500;

    /** More pieces do not fit into the table */
    public const MOST_QTY = 99999999;

    public function __construct(protected Shop $shop, protected Carts $carts, protected Catalog $catalog, protected Products $products, protected Options $options) {}

    /** @return Collection<int, object> id, name, items; the one that was changed last is first */
    public function ofCustomer(int $customer): Collection
    {
        return DB::table('laragento_shopping_list as l')->where('l.customer_id', $customer)->orderByDesc('l.updated_at')->orderByDesc('l.id')->select(['l.id', 'l.name', 'l.is_shared'])
            ->selectSub(DB::table('laragento_shopping_list_item as i')->whereColumn('i.list_id', 'l.id')->selectRaw('count(*)'), 'items')->get();
    }

    /** Only an own one */
    public function find(int $customer, int $list): ?object
    {
        return DB::table('laragento_shopping_list')->where(['id' => $list, 'customer_id' => $customer])->first(['id', 'name', 'is_shared']);
    }

    /** @return Collection<int, object> id, name, items and owner: the shared lists of others that this customer may see */
    public function shared(int $customer): Collection
    {
        $others = $this->others($customer);

        return ! $others ? collect() : DB::table('laragento_shopping_list as l')->join('customer_entity as c', 'c.entity_id', '=', 'l.customer_id')->whereIn('l.customer_id', $others)
            ->where('l.is_shared', true)->orderBy('l.name')->select(['l.id', 'l.name', 'c.firstname', 'c.lastname'])
            ->selectSub(DB::table('laragento_shopping_list_item as i')->whereColumn('i.list_id', 'l.id')->selectRaw('count(*)'), 'items')->get()
            ->each(fn ($list) => $list->owner = "{$list->firstname} {$list->lastname}");
    }

    /** To look at it and to buy: an own one, or a shared one with its owner in "owner" */
    public function findSeen(int $customer, int $list): ?object
    {
        return $this->find($customer, $list) ?? $this->shared($customer)->firstWhere('id', $list);
    }

    public function share(int $list, bool $isShared): void
    {
        DB::table('laragento_shopping_list')->where('id', $list)->update(['is_shared' => $isShared]);
    }

    public function canShare(): bool
    {
        return Event::hasListeners(SharingAsked::class);
    }

    public function create(int $customer, string $name): int
    {
        if (DB::table('laragento_shopping_list')->where('customer_id', $customer)->count() >= self::MOST_LISTS) {
            throw new ModuleException(__('You have :count lists already, remove one of them.', ['count' => self::MOST_LISTS]));
        }

        return (int) DB::table('laragento_shopping_list')->insertGetId(['customer_id' => $customer, 'name' => trim($name), 'updated_at' => gmdate('Y-m-d H:i:s')]);
    }

    public function rename(int $list, string $name): void
    {
        DB::table('laragento_shopping_list')->where('id', $list)->update(['name' => trim($name)]);
    }

    public function remove(int $list): void
    {
        DB::transaction(function () use ($list) {
            DB::table('laragento_shopping_list_item')->where('list_id', $list)->delete();
            DB::table('laragento_shopping_list')->where('id', $list)->delete();
        });
    }

    /**
     * A product that is there with the same choice gets a larger quantity
     *
     * @param  array<string, int|string>  $choice  color and size, as for a cart
     * @param  array<int, mixed>  $custom  ID of a customizable option => its value
     */
    public function add(int $list, int $product, float $qty, array $choice = [], array $custom = []): void
    {
        $card = $this->products->cards([$product], $this->shop->group(), $this->shop->store())[0] ?? throw new ModuleException('There is no such product in the shop');
        if ($qty <= 0) {
            throw new ModuleException('The quantity must be more than zero');
        }
        if ($qty > self::MOST_QTY) {
            throw new ModuleException('The quantity is too large');
        }
        if (! in_array($card['type'], ['simple', 'virtual', 'configurable'], true)) {
            throw new ModuleException(__('This product cannot be in a list.'));
        }
        if ($card['type'] === 'configurable') {
            // the same choice is the same row, by a label or by an ID
            $choice = array_map(fn ($option) => (int) $option['value'], $this->catalog->findVariant($product, $choice, $this->shop->store())['choice']);
        } else {
            $choice = [];
        }
        $custom = $this->options->check($product, $custom, $this->shop->store());
        ksort($choice);
        ksort($custom);
        $chosen = json_encode(['choice' => $choice, 'custom' => $custom], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $row = ['list_id' => $list, 'product_id' => $product, 'mark' => sha1($chosen)];
        DB::transaction(function () use ($row, $qty, $chosen, $list) {
            // one after another, so two clicks are not lost
            DB::table('laragento_shopping_list')->where('id', $list)->lockForUpdate()->update(['updated_at' => gmdate('Y-m-d H:i:s')]);
            $same = DB::table('laragento_shopping_list_item')->where($row)->first(['id', 'qty']);
            if ($same) {
                DB::table('laragento_shopping_list_item')->where('id', $same->id)->update(['qty' => min(self::MOST_QTY, $same->qty + $qty)]);

                return;
            }
            if (DB::table('laragento_shopping_list_item')->where('list_id', $list)->count() >= self::MOST_ITEMS) {
                throw new ModuleException(__('There are :count products in this list already.', ['count' => self::MOST_ITEMS]));
            }
            DB::table('laragento_shopping_list_item')->insert($row + ['qty' => $qty, 'choice' => $chosen]);
        });
    }

    /** 0 takes the product out */
    public function setQty(int $list, int $item, float $qty): void
    {
        $row = DB::table('laragento_shopping_list_item')->where(['id' => $item, 'list_id' => $list]);
        $qty > 0 ? $row->update(['qty' => $qty]) : $row->delete();
    }

    /** @return array[] item, qty, labels (what is chosen) and everything of a card. What is not sold any more is not shown */
    public function items(int $list): array
    {
        $rows = $this->rows($list);
        $cards = array_column($this->products->cards($rows->pluck('product_id')->map(fn ($id) => (int) $id)->unique()->values()->all(), $this->shop->group(), $this->shop->store()), null, 'id');

        return $rows->filter(fn ($row) => isset($cards[$row->product_id]))->map(fn ($row) => [
            'item' => (int) $row->id, 'qty' => (float) $row->qty, 'labels' => $this->labels($row),
        ] + $cards[$row->product_id])->values()->all();
    }

    /** @return string[] names of the products that cannot be bought now */
    public function toCart(int $list, Quote $cart): array
    {
        $missed = [];
        foreach ($this->rows($list) as $row) {
            try {
                $this->carts->add($cart, (int) $row->product_id, (float) $row->qty, $row->choice['choice'], $row->choice['custom']);
            } catch (ModuleException|ModelNotFoundException) {
                $missed[] = (int) $row->product_id;
            }
        }
        $names = $missed ? array_column($this->products->cards($missed, $this->shop->group(), $this->shop->store()), 'name', 'id') : [];

        return array_values(array_unique(array_map(fn ($id) => $names[$id] ?? __('A product that is not sold any more'), $missed)));
    }

    /** All products of a cart, the cart stays as it is */
    public function addCart(int $list, Quote $cart): void
    {
        $codes = DB::table('eav_attribute')->where('entity_type_id', 4)->pluck('attribute_code', 'attribute_id');
        $items = DB::table('quote_item')->where('quote_id', $cart->entity_id)->whereNull('parent_item_id')->orderBy('item_id')->get(['item_id', 'product_id', 'qty']);
        $options = DB::table('quote_item_option')->whereIn('item_id', $items->pluck('item_id'))->get(['item_id', 'code', 'value'])->groupBy('item_id');
        DB::transaction(function () use ($list, $codes, $items, $options) {
            foreach ($items as $item) {
                $all = ($options[$item->item_id] ?? collect())->pluck('value', 'code');
                $choice = [];
                foreach (json_decode((string) ($all['attributes'] ?? ''), true) ?: [] as $attribute => $value) {
                    $choice[$codes[$attribute]] = $value;
                }
                $custom = [];
                foreach (array_filter(explode(',', (string) ($all['option_ids'] ?? ''))) as $id) {
                    $custom[(int) $id] = $all["option_{$id}"] ?? '';
                }
                $this->add($list, (int) $item->product_id, (float) $item->qty, $choice, $custom);
            }
        });
    }

    /** @return int[] */
    protected function others(int $customer): array
    {
        if (! $this->canShare()) {
            return [];
        }
        event($asked = new SharingAsked($customer));

        return array_values(array_diff($asked->customers, [$customer]));
    }

    protected function rows(int $list): Collection
    {
        return DB::table('laragento_shopping_list_item')->where('list_id', $list)->orderBy('id')->get()->each(fn ($row) => $row->choice = json_decode($row->choice, true));
    }

    /** @return string[] */
    protected function labels(object $row): array
    {
        try {
            return $row->choice['choice'] ? array_column($this->catalog->findVariant((int) $row->product_id, $row->choice['choice'], $this->shop->store())['choice'], 'label') : [];
        } catch (ModuleException) {
            // this color or size is gone
            return [];
        }
    }
}
