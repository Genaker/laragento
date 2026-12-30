<?php

namespace Laragento\Balances;

use App\Features;
use App\Format;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;

/**
 * Money and points that the shop owes: gift cards, store credit and points, all in the table laragento_balance. Every change has a row
 * in laragento_balance_change, and the balance is changed only here.
 *
 * $id = app(Balances::class)->giftCard(2500, 'anna@example.com');               // cents
 * app(Balances::class)->change($id, -500, 'changed', comment: 'By phone');
 */
class Balances
{
    public const CARD = 'gift-cards';

    public const CREDIT = 'store-credit';

    public const POINTS = 'points';

    public function isOn(string $kind): bool
    {
        return app(Features::class)->isOn($kind);
    }

    public function label(object $balance): string
    {
        return match ($balance->kind) {
            self::CARD => __('Gift card :code', ['code' => '…'.substr($balance->code, -4)]),
            self::CREDIT => __('Store credit'),
            default => __('Points'),
        };
    }

    /** Points have no currency */
    public function text(string $kind, int $amount): string
    {
        return $kind === self::POINTS ? (string) $amount : app(Format::class)->cents($amount);
    }

    public function find(int $id): ?object
    {
        return DB::table('laragento_balance')->find($id);
    }

    /** A card that can be used now */
    public function card(string $code): ?object
    {
        $card = DB::table('laragento_balance')->where('kind', self::CARD)->where('code', $this->clean($code))->first();

        return $card && $this->isUsable($card) ? $card : null;
    }

    public function isUsable(object $balance): bool
    {
        return $balance->is_active && $balance->amount > 0 && ($balance->expires_at === null || $balance->expires_at > gmdate('Y-m-d H:i:s'));
    }

    /**
     * Only to look: nothing is made for a customer who has no balance yet
     *
     * @return array<string, object> kind => balance, of those that are switched on
     */
    public function peek(int $customer): array
    {
        $kinds = array_filter([self::CREDIT, self::POINTS], $this->isOn(...));

        return $kinds ? DB::table('laragento_balance')->whereIn('code', array_map(fn ($kind) => "{$kind}-{$customer}", $kinds))->get()->keyBy('kind')->all() : [];
    }

    /** The store credit or the points of a customer; a new one is empty */
    public function ofCustomer(string $kind, int $customer): object
    {
        $code = "{$kind}-{$customer}";
        $find = fn () => DB::table('laragento_balance')->where('code', $code)->first();
        if (! $found = $find()) {
            DB::table('laragento_balance')->insertOrIgnore(['kind' => $kind, 'code' => $code, 'customer_id' => $customer, 'created_at' => gmdate('Y-m-d H:i:s')]);
            $found = $find();
        }

        return $found;
    }

    /**
     * @param  string|null  $source  any unique text: with the same one again there is no second card
     * @return int|null its ID, null when there is a card with this source already
     */
    public function giftCard(int $cents, ?string $email = null, ?string $expires = null, ?string $comment = null, ?string $author = null, ?string $source = null): ?int
    {
        if ($cents <= 0) {
            throw new ModuleException('The amount must be more than zero');
        }

        return DB::transaction(function () use ($cents, $email, $expires, $comment, $author, $source) {
            $code = $this->newCode();
            $isNew = DB::table('laragento_balance')->insertOrIgnore([
                'kind' => self::CARD, 'code' => $code, 'email' => $email, 'expires_at' => $expires, 'source' => $source, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
            if (! $isNew) {
                return null;
            }
            $id = (int) DB::table('laragento_balance')->where('code', $code)->value('id');
            $this->change($id, $cents, 'given', comment: $comment, author: $author);

            return $id;
        });
    }

    /** @return bool false when this was done for this order before */
    public function change(int $id, int $amount, string $reason, ?int $order = null, ?int $cart = null, ?string $comment = null, ?string $author = null): bool
    {
        return DB::transaction(function () use ($id, $amount, $reason, $order, $cart, $comment, $author) {
            // others wait here, so the same money is not spent twice
            $balance = DB::table('laragento_balance')->where('id', $id)->lockForUpdate()->first() ?? throw new ModuleException('There is no such balance');
            if ($order && DB::table('laragento_balance_change')->where(['balance_id' => $id, 'reason' => $reason, 'order_id' => $order])->lockForUpdate()->exists()) {
                return false;
            }
            $left = $balance->amount + $amount;
            if ($left < 0 || ($reason === 'spent' && ! $this->isUsable($balance))) {
                throw new ModuleException('There is not enough on the balance');
            }
            DB::table('laragento_balance')->where('id', $id)->update(['amount' => $left]);
            DB::table('laragento_balance_change')->insert([
                'balance_id' => $id, 'amount' => $amount, 'left' => $left, 'reason' => $reason, 'order_id' => $order, 'cart_id' => $cart,
                'comment' => $comment, 'author' => $author, 'created_at' => gmdate('Y-m-d H:i:s'),
            ]);

            return true;
        });
    }

    public function switch(int $id, bool $isActive): void
    {
        DB::table('laragento_balance')->where('id', $id)->update(['is_active' => $isActive]);
    }

    /** The newest are first, with the number of the order */
    public function changes(int $id, int $limit = 100): Collection
    {
        return DB::table('laragento_balance_change as c')->leftJoin('sales_order as o', 'o.entity_id', '=', 'c.order_id')
            ->where('c.balance_id', $id)->orderByDesc('c.id')->limit($limit)->get(['c.*', 'o.increment_id as number']);
    }

    /** Cents of the base currency */
    public function worth(object $balance): int
    {
        return $balance->kind === self::POINTS ? (int) floor(round($balance->amount * config('balances.points.worth') * 100, 4)) : (int) $balance->amount;
    }

    /** How much of the balance is taken for this sum: the same cents, or points */
    public function price(string $kind, int $cents): int
    {
        return $kind === self::POINTS ? (int) ceil(round($cents / (config('balances.points.worth') * 100), 4)) : $cents;
    }

    /** AAAA-BBBB-CCCC-DDDD, without letters that look like numbers: 80 bits, nobody guesses it */
    protected function newCode(): string
    {
        $letters = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

        return implode('-', str_split(implode('', array_map(fn () => $letters[random_int(0, 31)], range(1, 16))), 4));
    }

    /** People write a code with small letters and without the dashes */
    protected function clean(string $code): string
    {
        return implode('-', str_split(substr(preg_replace('/[^A-Z0-9]/', '', strtoupper($code)), 0, 32), 4));
    }
}
