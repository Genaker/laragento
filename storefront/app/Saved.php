<?php

namespace App;

use Illuminate\Contracts\Session\Session;
use Laragento\Modules\Comparisons;
use Laragento\Modules\Wishlists;

/** What the visitor keeps for later: the wish list and the comparison. A guest has only the comparison, in the session. */
class Saved
{
    private const KEY = 'compare';

    public function __construct(private Shop $shop, private Session $session) {}

    /** @return array{wishes: object|null, compared: int[]} for the hearts and the counters; wishes is ID of the product => ID of the item, null for a guest */
    public function state(): array
    {
        $customer = $this->shop->customer();

        return ['wishes' => $customer ? (object) Wishlists::ids($customer) : null, 'compared' => $this->compared()];
    }

    /** @return int[] IDs of the products */
    public function compared(): array
    {
        return $this->shop->customer() ? Comparisons::ids($this->shop->customer()) : $this->session->get(self::KEY, []);
    }

    public function compare(int $product): void
    {
        if ($this->shop->customer()) {
            Comparisons::add($this->shop->customer(), $product, $this->shop->store());
        } else {
            $this->session->put(self::KEY, Comparisons::with($this->compared(), $product, $this->shop->store()));
        }
    }

    public function forget(int $product): void
    {
        if ($this->shop->customer()) {
            Comparisons::remove($this->shop->customer(), $product);
        } else {
            $this->session->put(self::KEY, array_values(array_diff($this->compared(), [$product])));
        }
    }

    public function clear(): void
    {
        $this->shop->customer() ? Comparisons::clear($this->shop->customer()) : $this->session->forget(self::KEY);
    }
}
