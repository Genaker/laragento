<?php

namespace Laragento\NovaPoshta;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Events\DeliveryFound;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;

/**
 * The delivery by Nova Poshta: the customer chooses a city and a branch or a parcel locker in the checkout. The order of Magento has the usual
 * address of the customer; the branch is in the description of the delivery and in a comment, so the admin sees where to send the parcel.
 */
class NovaPoshta
{
    public const CODE = 'novaposhta_warehouse';

    /** The field of the checkout, also in the API: the ID of the branch */
    public const FIELD = 'nova_poshta_branch';

    /** @var array<string, array> the branch of the order that is being placed now, by the ID of the cart */
    protected array $chosen = [];

    public function __construct(protected Request $request, protected Api $api, protected Orders $orders) {}

    public function found(DeliveryFound $found): void
    {
        if (! in_array($found->address['country_id'] ?? null, config('nova_poshta.countries'), true)) {
            return;
        }
        $price = (float) config('nova_poshta.price');
        $from = (float) config('nova_poshta.free_from');
        $isFree = $price > 0 && $from > 0 && ($found->cart['with_discount'] ?? 0) >= $from;
        $found->methods[self::CODE] = ['code' => self::CODE, 'title' => __(config('nova_poshta.title')), 'price' => $isFree ? 0.0 : $price]
            // the shop takes nothing, but it is not free: the customer pays the carrier
            + ($price > 0 ? [] : ['price_text' => __('By the tariffs of the carrier')]);
    }

    public function placing(OrderPlacing $placing): void
    {
        if ($placing->delivery !== self::CODE) {
            return;
        }
        $ref = $this->request->input(self::FIELD);
        $branch = is_string($ref) && $ref !== '' ? $this->api->branch($ref) : null;
        $this->chosen[$placing->cart->entity_id] = $branch ?? throw new ModuleException(__('Choose a city and a branch of Nova Poshta'));
    }

    public function placed(OrderPlaced $placed): void
    {
        $order = DB::table('sales_order')->where('increment_id', $placed->number)->first(['entity_id', 'quote_id', 'shipping_method']);
        $branch = $order ? $this->chosen[$order->quote_id] ?? null : null;
        if (! $branch || $order->shipping_method !== self::CODE) {
            return;
        }
        unset($this->chosen[$order->quote_id]);
        $where = trim("{$branch['city']}, {$branch['name']}", ', ');
        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['shipping_description' => mb_substr(__('Nova Poshta').": {$where}", 0, 255)]);
        $this->orders->comment((int) $order->entity_id, __('Nova Poshta').": {$where}".($branch['postcode'] ? " ({$branch['postcode']})" : ''), isVisible: true);
    }
}
