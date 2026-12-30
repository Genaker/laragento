<?php

namespace Laragento\B2B;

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
        $request = app(Request::class);
        // made once for everybody, so with what everybody sees
        if ($request->routeIs('sitemap', 'sitemap.part')) {
            return null;
        }
        // a token counts only in the API: in the store a header must not hide who is logged in
        if ($request->is('api', 'api/*')) {
            $token = $request->bearerToken();

            return $token === null ? null : $this->tokens[$token] ??= $this->magentoTokens->customer($token)?->entity_id;
        }

        return $this->shop->customer()?->entity_id;
    }
}
