<?php

namespace Laragento\B2B;

use App\Jobs\SendLetter;
use App\Letters;
use App\Shop;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Emails;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Prices;

/**
 * A customer asks for a price for what is in the cart. An admin answers with a price for each product and the last day. What is offered is a
 * usual price of this customer, in CustomerPrices: from the quantity that was asked for and until that day, so it is on all pages, in the cart and in the order.
 */
class QuoteRequests
{
    public const WAITING = 'waiting';

    public const ANSWERED = 'answered';

    public const REJECTED = 'rejected';

    public function __construct(
        protected Shop $shop, protected Carts $carts, protected CustomerPrices $prices, protected SoldProducts $sold, protected Letters $letters, protected Emails $emails
    ) {}

    /** @return Collection<int, object> the newest first */
    public function ofCustomer(int $customer): Collection
    {
        return DB::table('laragento_quote_request')->where('customer_id', $customer)->orderByDesc('id')->limit(100)->get();
    }

    public function find(int $id, ?int $customer = null): ?object
    {
        return DB::table('laragento_quote_request')->where('id', $id)->when($customer, fn ($query) => $query->where('customer_id', $customer))->first();
    }

    public function items(int $request): Collection
    {
        return DB::table('laragento_quote_request_item')->where('request_id', $request)->orderBy('id')->get();
    }

    /** The cart stays as it is */
    public function ask(int $customer, Quote $cart, ?string $message): int
    {
        $rows = DB::table('quote_item as i')->leftJoin('quote_item as v', 'v.parent_item_id', '=', 'i.item_id')->where('i.quote_id', $cart->entity_id)->whereNull('i.parent_item_id')
            ->orderBy('i.item_id')->get(['i.item_id', 'i.name', 'i.sku', 'i.qty', 'i.base_price', DB::raw('coalesce(v.product_id, i.product_id) as product_id')]);
        $rows->isEmpty() && throw new ModuleException(__('You have no items in your shopping cart.'));
        $options = DB::table('quote_item_option')->whereIn('item_id', $rows->pluck('item_id'))->where('code', 'like', 'option%')->get(['item_id', 'code', 'value'])->groupBy('item_id');
        // without what the customizable options cost: the offer is a price of the product, and they are added to it in the cart
        $usual = Prices::make()->many($rows->pluck('product_id')->all(), (int) $cart->customer_group_id, $rows->pluck('qty', 'product_id')->map(fn ($qty) => (float) $qty)->all(), (int) $cart->store_id);
        $id = DB::transaction(function () use ($customer, $cart, $message, $rows, $options, $usual) {
            $id = (int) DB::table('laragento_quote_request')->insertGetId(['customer_id' => $customer, 'store_id' => $cart->store_id, 'message' => $message, 'created_at' => gmdate('Y-m-d H:i:s')]);
            foreach ($rows as $row) {
                $all = ($options[$row->item_id] ?? collect())->pluck('value', 'code');
                $custom = [];
                foreach (array_filter(explode(',', (string) ($all['option_ids'] ?? ''))) as $option) {
                    $custom[(int) $option] = $all["option_{$option}"] ?? '';
                }
                DB::table('laragento_quote_request_item')->insert(['request_id' => $id, 'product_id' => $row->product_id, 'name' => $row->name, 'sku' => $row->sku, 'qty' => $row->qty,
                    'custom' => json_encode($custom, JSON_THROW_ON_ERROR), 'usual' => $custom ? $usual[$row->product_id] ?? $row->base_price : $row->base_price]);
            }

            return $id;
        });
        $who = $this->shop->customer();
        // after the answer; the request is saved also when the letter cannot be sent
        app()->terminating(fn () => rescue(fn () => $this->emails->sendContact("{$who->firstname} {$who->lastname}", $who->email, trim(__('A request for a price')." {$id}\n\n{$message}"), '', (int) $cart->store_id, url('/'))));

        return $id;
    }

    /**
     * @param  array<int, float|null>  $offers  ID of the line => price in the base currency; nothing leaves the usual one
     * @param  string  $until  the last day, 2027-01-31
     */
    public function answer(int $id, array $offers, string $until, ?string $answer, string $author): void
    {
        DB::transaction(function () use ($id, $offers, $until, $answer, $author) {
            $request = $this->decide($id, self::ANSWERED, $answer, $author, $until);
            $website = (int) DB::table('store')->where('store_id', $request->store_id)->value('website_id');
            $offered = 0;
            foreach ($this->items($id) as $item) {
                if (($price = $offers[$item->id] ?? null) === null) {
                    continue;
                }
                DB::table('laragento_quote_request_item')->where('id', $item->id)->update(['price' => $price]);
                $this->prices->save(CustomerPrices::CUSTOMER, (int) $request->customer_id, CustomerPrices::PRODUCT, (int) $item->product_id, $price, null, (float) $item->qty, $author, $website, $this->prices->today(), $until);
                $offered++;
            }
            $offered || throw new ModuleException(__('Write a price for one of the products at least'));
        });
        $this->tell($id, __('We have prices for you'), __('They work until :date. Look at them and buy: :link', ['date' => $until, 'link' => route('quotes.show', $id)]), $answer);
    }

    public function reject(int $id, ?string $answer, string $author): void
    {
        $this->decide($id, self::REJECTED, $answer, $author);
        $this->tell($id, __('Your request for a price'), __('We cannot offer another price this time.'), $answer);
    }

    /** @return string[] names of the products that cannot be bought now */
    public function toCart(int $id, Quote $cart): array
    {
        $items = $this->items($id);
        $this->sold->load($items->pluck('product_id')->map(fn ($id) => (int) $id)->all());
        $missed = [];
        foreach ($items as $item) {
            try {
                $this->sold->toCart($cart, (int) $item->product_id, (float) $item->qty, json_decode($item->custom, true));
            } catch (ModuleException|ModelNotFoundException) {
                $missed[] = $item->name;
            }
        }

        return $missed;
    }

    public function isOpen(object $request): bool
    {
        return $request->state === self::ANSWERED && $request->valid_until >= $this->prices->today();
    }

    protected function decide(int $id, string $state, ?string $answer, string $author, ?string $until = null): object
    {
        // two admins at the same time: only one of them decides
        $isMine = DB::table('laragento_quote_request')->where(['id' => $id, 'state' => self::WAITING])
            ->update(['state' => $state, 'answer' => $answer, 'author' => $author, 'valid_until' => $until, 'decided_at' => gmdate('Y-m-d H:i:s')]);

        return $isMine ? $this->find($id) : throw new ModuleException('This request is decided already');
    }

    protected function tell(int $id, string $subject, string $text, ?string $answer): void
    {
        $email = DB::table('laragento_quote_request as r')->join('customer_entity as c', 'c.entity_id', '=', 'r.customer_id')->where('r.id', $id)->value('c.email');
        $email && app()->terminating(fn () => rescue(fn () => $this->letters->send(new SendLetter($email, $subject, trim("{$text}\n\n{$answer}")))));
    }
}
