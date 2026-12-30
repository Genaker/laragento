<?php

namespace App;

use Illuminate\Contracts\Session\Session;
use Laragento\Modules\Comparisons;
use Laragento\Modules\Wishlists;

/** What the visitor keeps for later: the wish list and the comparison. A guest has only the comparison, in the session. */
class Saved
{
    private const KEY = 'compare';

    /** @var int[]|null the page of the comparison and its counter in the header ask for the same list */
    protected ?array $compared = null;

    public function __construct(
        protected Shop $shop,
        protected Session $session,
        protected Comparisons $comparisons,
        protected Wishlists $wishlists,
    ) {}

    /** @return array{wishes: object|null, compared: int[]} for the hearts and the counters; wishes is ID of the product => ID of the item, null for a guest */
    public function state(): array
    {
        if ($this->shop->isNobody()) {
            return ['wishes' => null, 'compared' => []];
        }
        $customer = $this->shop->customer();

        return ['wishes' => $customer ? (object) $this->wishlists->ids($customer) : null, 'compared' => $this->compared()];
    }

    /** @return int[] IDs of the products */
    public function compared(): array
    {
        return $this->compared ??= $this->shop->customer() ? $this->comparisons->ids($this->shop->customer()) : $this->session->get(self::KEY, []);
    }

    public function compare(int $product): void
    {
        if ($this->shop->customer()) {
            $this->comparisons->add($this->shop->customer(), $product, $this->shop->store());
        } else {
            $this->session->put(self::KEY, $this->comparisons->with($this->compared(), $product, $this->shop->store()));
        }
        $this->compared = null;
    }

    public function forget(int $product): void
    {
        if ($this->shop->customer()) {
            $this->comparisons->remove($this->shop->customer(), $product);
        } else {
            $this->session->put(self::KEY, array_values(array_diff($this->compared(), [$product])));
        }
        $this->compared = null;
    }

    public function clear(): void
    {
        $this->shop->customer() ? $this->comparisons->clear($this->shop->customer()) : $this->session->forget(self::KEY);
        $this->compared = null;
    }
}
