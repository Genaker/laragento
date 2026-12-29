<?php

namespace App\B2B;

use App\Shop;
use Illuminate\Http\Request;
use Laragento\Modules\Tokens;

/** Who looks at the store now: the customer who is logged in here, or in the API with a token */
class Buyer
{
    /** @var array<string, int|null> token of the API => ID of the customer */
    protected array $tokens = [];

    public function __construct(protected Shop $shop, protected Tokens $magentoTokens) {}

    public function customer(): ?int
    {
        $token = app(Request::class)->bearerToken();
        if ($token !== null) {
            return $this->tokens[$token] ??= $this->magentoTokens->customer($token)?->entity_id;
        }

        return $this->shop->customer()?->entity_id;
    }
}
