<?php

namespace App\Enterprise;

use App\Jobs\SendLetter;
use App\Letters;
use Illuminate\Support\Facades\DB;
use Laragento\Events\OrderCanceled;
use Laragento\Events\OrderPaid;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Events\TotalsCounted;
use Laragento\Models\Quote;
use Laragento\Modules\Currencies;
use Laragento\Modules\ModuleException;

/**
 * Balances in a cart and in an order. The money is taken in the transaction that writes the order: there are both, or none of them.
 * What happens in Magento later (canceled, refunded, complete) is found by "laragento:balances:settle" of the scheduler.
 */
class Credits
{
    /** Days: older orders are not looked at, so points are not given for the past when they are switched on */
    private const DAYS = 7;

    public function __construct(protected Balances $balances, protected Letters $letters) {}

    // the cart

    public function addCard(Quote $cart, string $code): void
    {
        $card = $this->balances->isOn(Balances::CARD) ? $this->balances->card($code) : null;
        $this->use($cart, $card ?? throw new ModuleException('This gift card is wrong, empty or expired'));
    }

    /** The store credit or the points of the customer of the cart */
    public function useOwn(Quote $cart, string $kind, bool $isUsed): void
    {
        if (! $cart->customer_id || ! $this->balances->isOn($kind) || ! in_array($kind, [Balances::CREDIT, Balances::POINTS], true)) {
            throw new ModuleException('Log in to use it');
        }
        $balance = $this->balances->ofCustomer($kind, (int) $cart->customer_id);
        $isUsed ? $this->use($cart, $balance) : $this->remove($cart, (int) $balance->id);
    }

    public function remove(Quote $cart, int $balance): void
    {
        DB::table('laragento_balance_cart')->where(['cart_id' => $cart->entity_id, 'balance_id' => $balance])->delete();
    }

    protected function use(Quote $cart, object $balance): void
    {
        DB::table('laragento_balance_cart')->insertOrIgnore(['cart_id' => $cart->entity_id, 'balance_id' => $balance->id]);
    }

    /** @return array of the balances in the cart that can be used now, the ones that end first are first: gift cards, store credit, points */
    public function inCart(Quote $cart): array
    {
        return DB::table('laragento_balance_cart as c')->join('laragento_balance as b', 'b.id', '=', 'c.balance_id')->where('c.cart_id', $cart->entity_id)->get(['b.*'])
            ->filter(fn ($one) => $this->balances->isOn($one->kind) && $this->balances->isUsable($one)
                // the cart of a guest can become the cart of a customer, but the credit never goes to another one
                && ($one->customer_id === null || (int) $one->customer_id === (int) $cart->customer_id))
            ->sortBy(fn ($one) => [array_search($one->kind, [Balances::CARD, Balances::CREDIT, Balances::POINTS], true), $one->expires_at ?? '9999', $one->id])->values()->all();
    }

    public static function label(object $balance): string
    {
        return match ($balance->kind) {
            Balances::CARD => __('Gift card :code', ['code' => '…'.substr($balance->code, -4)]),
            Balances::CREDIT => __('Store credit'),
            default => __('Points'),
        };
    }

    public static function money(int $cents): string
    {
        return Currencies::make()->format($cents / 100, Currencies::make()->base(), str_replace('-', '_', app()->getLocale()));
    }

    /** Points have no currency */
    public static function amount(string $kind, int $amount): string
    {
        return $kind === Balances::POINTS ? (string) $amount : self::money($amount);
    }

    // the order

    public function counted(TotalsCounted $counted): void
    {
        foreach ($this->inCart($counted->cart) as $balance) {
            $counted->credits[$balance->id] = ['label' => self::label($balance), 'amount' => $this->balances->worth($balance) / 100];
        }
    }

    public function placing(OrderPlacing $order): void
    {
        // always in the same order, so two orders do not wait for each other
        $credits = $order->credits;
        ksort($credits);
        foreach ($credits as $id => $credit) {
            $balance = is_int($id) ? $this->balances->find($id) : null;
            if ($balance) {
                $cents = (int) round($credit['amount'] * 100);
                $this->balances->change($id, -$this->balances->price($balance->kind, $cents), 'spent', cart: (int) $order->cart->entity_id);
            }
        }
    }

    public function placed(OrderPlaced $placed): void
    {
        $order = DB::table('sales_order')->where('increment_id', $placed->number)->where('store_id', $placed->store)->first(['entity_id', 'quote_id']);
        $order && $this->nameOrder((int) $order->quote_id, (int) $order->entity_id);
    }

    public function canceled(OrderCanceled $canceled): void
    {
        $order = DB::table('sales_order')->where('increment_id', $canceled->number)->where('store_id', $canceled->store)->value('entity_id');
        $order && $this->giveBack((int) $order);
    }

    public function paid(OrderPaid $paid): void
    {
        $this->sell(DB::table('sales_order')->where('increment_id', $paid->number)->value('entity_id'));
    }

    /** The balance was changed before the order had an ID */
    protected function nameOrder(int $cart, int $order): void
    {
        DB::table('laragento_balance_change')->where(['cart_id' => $cart, 'reason' => 'spent'])->whereNull('order_id')->update(['order_id' => $order]);
    }

    protected function giveBack(int $order): int
    {
        $spent = DB::table('laragento_balance_change')->where(['order_id' => $order, 'reason' => 'spent'])->orderBy('balance_id')->get();

        return $spent->filter(fn ($one) => $this->balances->change((int) $one->balance_id, -$one->amount, 'returned', $order))->count();
    }

    /** @return array<string, int> what was done; it can be called any number of times */
    public function settle(): array
    {
        $since = gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400);
        // the process has ended between the order and its event
        foreach (DB::table('laragento_balance_change as c')->join('sales_order as o', 'o.quote_id', '=', 'c.cart_id')->where('c.reason', 'spent')->whereNull('c.order_id')
            ->groupBy('c.cart_id')->selectRaw('c.cart_id, max(o.entity_id) as order_id')->get() as $row) {
            $this->nameOrder((int) $row->cart_id, (int) $row->order_id);
        }
        $without = fn (string $reason) => fn ($query) => $query->from('laragento_balance_change as d')->whereColumn('d.order_id', 'o.entity_id')->where('d.reason', $reason);
        // the whole order is canceled or refunded in Magento
        $ended = DB::table('laragento_balance_change as c')->join('sales_order as o', 'o.entity_id', '=', 'c.order_id')->where('c.reason', 'spent')
            ->whereIn('o.state', ['canceled', 'closed'])->whereNotExists($without('returned'))->distinct()->pluck('o.entity_id');
        $done = ['returned' => $ended->sum(fn ($order) => $this->giveBack((int) $order)), 'earned' => 0, 'taken' => 0];

        if ($this->balances->isOn(Balances::POINTS)) {
            $complete = DB::table('sales_order as o')->where('o.state', 'complete')->where('o.updated_at', '>=', $since)->whereNotNull('o.customer_id')
                ->where('o.base_total_paid', '>', 0)->whereNotExists($without('earned'))->orderBy('o.entity_id')->get(['o.entity_id', 'o.customer_id', 'o.base_total_paid', 'o.base_total_refunded']);
            foreach ($complete as $order) {
                $points = (int) floor(round(($order->base_total_paid - $order->base_total_refunded) * config('enterprise.points.earn'), 4));
                $points > 0 && $done['earned'] += (int) $this->balances->change((int) $this->balances->ofCustomer(Balances::POINTS, (int) $order->customer_id)->id, $points, 'earned', (int) $order->entity_id);
            }
            $refunded = DB::table('laragento_balance_change as c')->join('sales_order as o', 'o.entity_id', '=', 'c.order_id')->where('c.reason', 'earned')
                ->where('o.state', 'closed')->whereNotExists($without('taken'))->get(['c.balance_id', 'c.amount', 'c.order_id']);
            foreach ($refunded as $row) {
                // the customer may have spent them already
                $points = min((int) $row->amount, (int) $this->balances->find((int) $row->balance_id)->amount);
                $done['taken'] += (int) $this->balances->change((int) $row->balance_id, -$points, 'taken', (int) $row->order_id);
            }
        }

        return $done + ['sold' => $this->sell()];
    }

    /** Makes the gift cards that are bought and paid for, and sends them */
    protected function sell(?int $order = null): int
    {
        $skus = config('enterprise.gift_cards.skus');
        if (! $skus || ! $this->balances->isOn(Balances::CARD)) {
            return 0;
        }
        // a card of a refunded order does not work any more
        $refunded = DB::table('sales_order_item as i')->join('sales_order as o', 'o.entity_id', '=', 'i.order_id')->whereIn('i.sku', $skus)->where('o.state', 'closed')
            ->where('o.updated_at', '>=', gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400))->get(['i.item_id', 'i.qty_ordered']);
        foreach ($refunded as $item) {
            DB::table('laragento_balance')->whereIn('source', $this->sources($item))->update(['is_active' => false]);
        }
        $items = DB::table('sales_order_item as i')->join('sales_order as o', 'o.entity_id', '=', 'i.order_id')->whereIn('i.sku', $skus)
            ->whereIn('o.state', ['processing', 'complete'])->where('o.total_due', '<=', 0)->whereNotNull('o.total_paid')
            ->when($order, fn ($query) => $query->where('o.entity_id', $order), fn ($query) => $query->where('o.updated_at', '>=', gmdate('Y-m-d H:i:s', time() - self::DAYS * 86400)))
            ->get(['i.item_id', 'i.qty_ordered', 'i.base_price', 'i.base_original_price', 'o.customer_email', 'o.increment_id']);
        $days = config('enterprise.gift_cards.days');
        $sold = 0;
        foreach ($items as $item) {
            $made = DB::table('laragento_balance')->whereIn('source', $this->sources($item))->pluck('source')->all();
            foreach (array_diff($this->sources($item), $made) as $source) {
                // the price of the catalog: a card for 50 that is sold for 45 is still a card for 50
                $cents = (int) round((float) ($item->base_original_price ?? $item->base_price) * 100);
                $id = $cents > 0 ? $this->balances->giftCard($cents, $item->customer_email, $days ? gmdate('Y-m-d H:i:s', time() + $days * 86400) : null, "#{$item->increment_id}", source: $source) : null;
                if ($id) {
                    $sold++;
                    $this->sendCard($id);
                }
            }
        }

        return $sold;
    }

    /** @return string[] one for every card */
    protected function sources(object $item): array
    {
        return array_map(fn ($number) => "item-{$item->item_id}-{$number}", range(1, max(1, (int) $item->qty_ordered)));
    }

    public function sendCard(int $id): void
    {
        $card = $this->balances->find($id);
        if (! $card?->email) {
            return;
        }
        $text = __('Your gift card for :sum', ['sum' => self::money((int) $card->amount)])."\n\n{$card->code}\n\n"
            .($card->expires_at ? __('It can be used until :date.', ['date' => substr($card->expires_at, 0, 10)]).' ' : '')
            .__('Write the code at the checkout:').' '.url('/');
        app()->terminating(fn () => rescue(fn () => $this->letters->send(new SendLetter($card->email, __('Your gift card'), $text))));
    }
}
