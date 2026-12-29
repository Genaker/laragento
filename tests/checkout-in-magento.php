<?php

/**
 * Laragento\Modules\Checkout counts carts as Magento and makes the same orders. Included by magento.php, in the folder of a shop.
 *
 * @var Closure $check
 * @var Magento\Framework\ObjectManagerInterface $magento
 */

use Laragento\Models\Quote;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Laragento\Modules\ModuleException;
use Magento\Framework\App\ResourceConnection;

$adapter = $magento->get(ResourceConnection::class)->getConnection();
$rules = [
    // the rules of the demo store are used too
    ['by_fixed', 3, ['discount_step' => 2, 'sort_order' => 1], ['total_qty', '>=', 4], null, null],
    ['cart_fixed', 10, ['sort_order' => 2], ['region_id', '==', 33], null, null],
    ['cart_fixed', 25, ['sort_order' => 3], null, ['category_ids', '()', '14, 5'], 'JACKET25'],
    ['by_percent', 15, ['apply_to_shipping' => 1, 'sort_order' => 4], null, null, 'ALL15'],
    ['by_percent', 33, ['discount_qty' => 2, 'stop_rules_processing' => 1, 'sort_order' => 5], null, ['quote_item_price', '<', 40], 'TWO33'],
    ['by_percent', 0, ['simple_free_shipping' => 1, 'sort_order' => 6], ['weight', '<', 2], ['sku', '{}', '24-'], null],
    ['by_percent', 7, ['sort_order' => 7], ['postcode', '==', '10001'], ['color', '==', 49], null],
];
$condition = 'Magento\\SalesRule\\Model\\Rule\\Condition\\';
$makeRules = function () use ($magento, $rules, $condition) {
    foreach ($rules as $number => [$action, $amount, $data, $address, $product, $coupon]) {
        $rule = $magento->create(Magento\SalesRule\Model\Rule::class);
        $all = fn (string $type, ?array $inner) => ['1' => ['type' => $type, 'aggregator' => 'all', 'value' => '1', 'new_child' => '']]
            + ($inner ? ['1--1' => $inner] : []);
        $one = fn (string $type, ?array $of) => $of ? ['type' => $type, 'attribute' => $of[0], 'operator' => $of[1], 'value' => $of[2]] : null;
        $rule->loadPost($data + [
            'name' => "Laragento test {$number}", 'is_active' => 1, 'website_ids' => [1], 'customer_group_ids' => [0, 1, 2, 3],
            'simple_action' => $action, 'discount_amount' => $amount, 'coupon_type' => $coupon ? 2 : 1, 'coupon_code' => $coupon,
            'conditions' => $all("{$condition}Combine", $one("{$condition}Address", $address)),
            'actions' => $all("{$condition}Product\\Combine", $one("{$condition}Product", $product)),
        ])->save();
    }
};
$addresses = [
    ['country_id' => 'US', 'region_id' => 12, 'region' => 'California', 'postcode' => '90001', 'city' => 'Los Angeles'],
    ['country_id' => 'US', 'region_id' => 33, 'region' => 'Michigan', 'postcode' => '49628-7978', 'city' => 'Calder'],
    ['country_id' => 'US', 'region_id' => 43, 'region' => 'New York', 'postcode' => '10001', 'city' => 'New York'],
    ['country_id' => 'US', 'region_id' => 2, 'region' => 'Alaska', 'postcode' => '99501', 'city' => 'Anchorage'],
    ['country_id' => 'DE', 'region_id' => 82, 'region' => 'Berlin', 'postcode' => '10115', 'city' => 'Berlin'],
];
$person = ['firstname' => 'Anna', 'lastname' => 'Bond', 'street' => "1 Main St\nApt 2", 'telephone' => '555-1234'];

/** Magento counts the cart that is in the database */
$ofMagento = function (Quote $cart, array $address, ?string $method, string $payment) use ($magento, $adapter, $person) {
    // otherwise it counts the cart while it reads it, without the address, and keeps the answers of the rules
    $adapter->update('quote', ['trigger_recollect' => 0], ['entity_id = ?' => $cart->entity_id]);
    // the objects of the cart before remember its rules and roundings: this one gets new objects, as in another request
    $shared = new ReflectionProperty(Magento\Framework\ObjectManager\ObjectManager::class, '_sharedInstances');
    $shared->setValue($magento, array_filter(
        $shared->getValue($magento), fn ($class) => ! preg_match('/^\\\\?Magento\\\\(SalesRule|OfflineShipping|Quote|Tax|Shipping)\\\\/', $class), ARRAY_FILTER_USE_KEY
    ));
    $magento->get(Magento\Store\Model\StoreManagerInterface::class)->getStore(1)->setCurrentCurrency(
        $magento->create(Magento\Directory\Model\Currency::class)->load($cart->quote_currency_code)
    );
    $quote = $magento->create(Magento\Quote\Model\Quote::class)->setStoreId(1)->load($cart->entity_id);
    // Magento reads the products of a cart without an order: PostgreSQL may give a changed row last, and then another product gets the last cent
    $quote->getItemsCollection()->setOrder('item_id', 'ASC');
    $quote->getBillingAddress()->addData($address + $person);
    $quote->getShippingAddress()->addData($address + $person)->setCollectShippingRates(true)->setShippingMethod($method);
    $quote->getPayment()->setMethod($payment);
    $quote->setTotalsCollectedFlag(false)->collectTotals();

    return $quote;
};

// Magento before 2.4.9 counts carts with price rules in another way, see the README, and Laragento counts as the newest one.
// So the newest must agree about every cart. An older one must agree about the carts without rules; with rules the number is only shown.
$isNewest = method_exists(Magento\OfflineShipping\Model\SalesRule\Calculator::class, 'applyFreeShippingRule');
// the settings of the taxes too: with a tax inside the prices of a shop in California, with a tax for the delivery, with a discount from the sum with a tax
$inside = ['tax/calculation/price_includes_tax' => 1, 'tax/classes/shipping_tax_class' => 2];
$taxes = [
    'without a tax inside' => [],
    'with a tax inside' => $inside,
    'with a tax inside, also in the delivery and in the discounts' => $inside + ['tax/calculation/shipping_includes_tax' => 1, 'tax/calculation/discount_tax' => 1],
    'with a tax inside, counted by rows, the same price everywhere' => $inside
        + ['tax/calculation/algorithm' => 'ROW_BASE_CALCULATION', 'tax/calculation/cross_border_trade_enabled' => 1],
    'without a tax inside, with discounts from the sum with a tax' => ['tax/classes/shipping_tax_class' => 2, 'tax/calculation/discount_tax' => 1],
];
$setTaxes = function (array $settings) use ($magento, $adapter) {
    foreach ($settings as $path => $value) {
        $adapter->insertOnDuplicate('core_config_data', ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => $value], ['value']);
    }
    if ($settings) {
        // Berlin and New York have two rates one after another
        $class = $adapter->fetchRow('SELECT * FROM tax_calculation LIMIT 1');
        foreach ([['DE', 82, 19], ['DE', 0, 7.5]] as $number => [$country, $region, $percent]) {
            $adapter->insert('tax_calculation_rate', ['tax_country_id' => $country, 'tax_region_id' => $region, 'tax_postcode' => '*', 'code' => "Laragento {$number}", 'rate' => $percent]);
            $rate = $adapter->lastInsertId('tax_calculation_rate');
            $adapter->insert('tax_calculation_rule', ['code' => "Laragento {$number}", 'priority' => $number + 1, 'position' => 0, 'calculate_subtotal' => 0]);
            $adapter->insert('tax_calculation', ['tax_calculation_rate_id' => $rate, 'tax_calculation_rule_id' => $adapter->lastInsertId('tax_calculation_rule'),
                'customer_tax_class_id' => $class['customer_tax_class_id'], 'product_tax_class_id' => $class['product_tax_class_id']]);
        }
    }
};
// nothing of these settings may stay in the cache of the shop
$magento->get(Magento\Framework\App\Cache\StateInterface::class)->setEnabled('config', false);
$readSettings = fn () => $magento->get(Magento\Framework\App\Config\ReinitableConfigInterface::class)->reinit();
foreach ($taxes as $taxName => $taxSettings) {
foreach ($isNewest ? [true] : [true, false] as $withRules) {
$adapter->beginTransaction();
try {
    $setTaxes($taxSettings);
    $readSettings();
    $withRules ? $makeRules() : $adapter->update('salesrule', ['is_active' => 0]);
    mt_srand(5);
    $simple = $adapter->fetchCol("SELECT sku FROM catalog_product_entity e JOIN catalog_product_index_price p ON p.entity_id = e.entity_id
        WHERE e.type_id = 'simple' AND e.sku LIKE '24-%' AND p.customer_group_id = 0 AND e.required_options = 0 ORDER BY e.entity_id");
    $configurable = $adapter->fetchPairs("SELECT c.sku, p.sku FROM catalog_product_super_link l JOIN catalog_product_entity c ON c.entity_id = l.product_id
        JOIN catalog_product_entity p ON p.entity_id = l.parent_id ORDER BY l.link_id");
    $customer = Customers::make()->register('laragento-checkout@example.com', 'Strong-pass-1', 'Anna', 'Bond');
    $different = $carts = [];
    $seen = ['discount' => 0, 'tax' => 0, 'coupon' => 0, 'free' => 0];
    $count = (int) (getenv('CARTS') ?: 60);
    for ($i = 0; $i < $count; $i++) {
        $cart = $i % 3 ? Carts::make()->create() : Carts::make()->create($customer, 1);
        // every second one is paid in another currency
        $cart = Carts::make()->moveTo($cart, 1, $i % 2 ? 'EUR' : 'USD');
        foreach (range(1, mt_rand(1, 4)) as $n) {
            $qty = mt_rand(1, 5);
            if (mt_rand(0, 1)) {
                $sku = array_rand($configurable);
                $id = $adapter->fetchOne('SELECT entity_id FROM catalog_product_entity WHERE sku = ?', [$configurable[$sku]]);
                $choice = null;
                foreach (Laragento\Modules\Catalog::make()->variants((int) $id) as $variant) {
                    if ((string) $adapter->fetchOne('SELECT sku FROM catalog_product_entity WHERE entity_id = ?', [$variant['id']]) === (string) $sku) {
                        $choice = array_map(fn ($option) => $option['value'], $variant['choice']);
                    }
                }
                $choice && Carts::make()->add($cart, $configurable[$sku], $qty, $choice);
            } else {
                Carts::make()->add($cart, $simple[array_rand($simple)], $qty);
            }
        }
        if (! $cart->items_count) {
            continue;
        }
        $coupon = [null, 'JACKET25', 'ALL15', 'TWO33', 'H20'][mt_rand(0, 4)];
        try {
            $coupon && Checkout::make()->coupon($cart, $coupon);
            $seen['coupon'] += $coupon ? 1 : 0;
        } catch (ModuleException) {
        }
        $address = $addresses[$i % count($addresses)];
        $method = ['flatrate_flatrate', 'tablerate_bestway'][mt_rand(0, 1)];
        $method = $address['country_id'] === 'US' ? $method : 'flatrate_flatrate';
        $ours = Checkout::make()->totals($cart, $address, $method, 'checkmo');
        $quote = $ofMagento($cart, $address, $method, 'checkmo');
        $to = $quote->getShippingAddress();
        $theirs = [
            'subtotal' => $to->getSubtotal(), 'discount' => -$to->getDiscountAmount(), 'shipping' => $to->getShippingAmount(), 'tax' => $to->getTaxAmount(),
            'total' => $to->getGrandTotal(),
        ];
        $base = [
            'subtotal' => $to->getBaseSubtotal(), 'discount' => -$to->getBaseDiscountAmount(), 'shipping' => $to->getBaseShippingAmount(),
            'tax' => $to->getBaseTaxAmount(), 'total' => $to->getBaseGrandTotal(),
        ];
        foreach ($base as $field => $value) {
            $theirs["base {$field}"] = $value;
            $ours["base {$field}"] = $ours[$field];
            $ours[$field] = $ours['currency'][$field];
        }
        $seen[$cart->quote_currency_code] = ($seen[$cart->quote_currency_code] ?? 0) + 1;
        foreach ($theirs as $field => $value) {
            if (abs($value - $ours[$field]) > 0.001) {
                $lines = implode(' ', array_map(fn ($item) => "{$item['sku']}x{$item['qty']}", Carts::make()->items($cart)));
                $carts[$i] = true;
                $different[] = "{$field}: {$ours[$field]} and {$value} ({$lines}, {$address['region']}, {$method}, {$cart->coupon_code}, {$cart->quote_currency_code}, rules {$quote->getAppliedRuleIds()})";
            }
        }
        $rates = [];
        foreach ($to->getAllShippingRates() as $rate) {
            $rate->getErrorMessage() || $rates[$rate->getCode()] = round((float) $rate->getPrice(), 2);
        }
        $methods = array_column($ours['methods'], 'price', 'code');
        ksort($rates);
        ksort($methods);
        // Magento shows free products as free only in the chosen method, so ask it again as if the other one were chosen
        foreach (array_diff_assoc($rates, $methods) as $code => $price) {
            $code === $method || $rates[$code] = round((float) $ofMagento($cart, $address, $code, 'checkmo')->getShippingAddress()->getBaseShippingAmount(), 2);
        }
        if ($rates != $methods) {
            $lines = implode(' ', array_map(fn ($item) => "{$item['sku']}x{$item['qty']}", Carts::make()->items($cart)));
            $carts[$i] = true;
            $different[] = 'delivery: '.json_encode([$methods, $rates])." ({$lines}, {$address['region']}, {$method}, {$cart->coupon_code})";
        }
        $seen['discount'] += $ours['discount'] > 0 ? 1 : 0;
        $seen['tax'] += $ours['tax'] > 0 ? 1 : 0;
        $seen['free'] += in_array(0.0, $methods, true) ? 1 : 0;
        $adapter->update('quote', ['is_active' => 0], ['entity_id = ?' => $cart->entity_id]);
    }
    $isShown = $isNewest || ! $withRules;
    foreach (array_slice($different, 0, $isShown ? 30 : 0) as $line) {
        echo "      {$line}\n";
    }
    if ($isShown) {
        $needed = $withRules ? $seen : array_diff_key($seen, ['discount' => 1, 'coupon' => 1, 'free' => 1]);
        $check("{$count} carts {$taxName} ".($withRules ? '' : 'without price rules ').'are counted as in Magento '.json_encode($seen), ! $different && min($needed) > 0);
    } else {
        echo 'note  with eleven price rules this older Magento counts ', count($carts), " of {$count} carts in another way\n";
    }
} finally {
    $adapter->rollBack();
    $readSettings();
}
}
}

/** Customizable options of a product: [title, type, price, is it in percents, SKU, values of a list] */
$makeOptions = function (string $sku, array $options) use ($adapter) {
    $product = $adapter->fetchOne('SELECT entity_id FROM catalog_product_entity WHERE sku = ?', [$sku]);
    $adapter->update('catalog_product_entity', ['has_options' => 1], ['entity_id = ?' => $product]);
    $ids = [];
    foreach ($options as $place => [$title, $type, $price, $isPercent, $code, $values]) {
        $adapter->insert('catalog_product_option', ['product_id' => $product, 'type' => $type, 'is_require' => 0, 'sku' => $code, 'sort_order' => $place]);
        $ids[$title] = $id = (int) $adapter->lastInsertId('catalog_product_option');
        $adapter->insert('catalog_product_option_title', ['option_id' => $id, 'store_id' => 0, 'title' => $title]);
        $kind = $isPercent ? 'percent' : 'fixed';
        $values || $adapter->insert('catalog_product_option_price', ['option_id' => $id, 'store_id' => 0, 'price' => $price, 'price_type' => $kind]);
        foreach ($values as $number => $value) {
            $adapter->insert('catalog_product_option_type_value', ['option_id' => $id, 'sku' => strtoupper($value), 'sort_order' => $number]);
            $ids[$value] = $valueId = (int) $adapter->lastInsertId('catalog_product_option_type_value');
            $adapter->insert('catalog_product_option_type_title', ['option_type_id' => $valueId, 'store_id' => 0, 'title' => $value]);
            $adapter->insert('catalog_product_option_type_price', ['option_type_id' => $valueId, 'store_id' => 0, 'price' => $price + $number, 'price_type' => $kind]);
        }
    }
    Laragento\Modules\Cache::make()->clear();

    return $ids;
};
// a line of a cart: SKU, quantity, choice, options for us and the same options as the form of Magento sends them
$usual = fn () => [['24-MB01', 3, [], [], []], ['MH01', 4, ['color' => 'Black', 'size' => 'M'], [], []]];
$withOptions = function () use ($makeOptions) {
    $bag = $makeOptions('24-MB05', [
        ['Engraving', 'field', 5, false, 'ENG', []], ['Note', 'area', 10, true, null, []], ['Wrapping', 'drop_down', 7, true, null, ['Paper', 'Silk']],
        ['Ribbon', 'radio', 1, false, null, ['Red', 'Blue']], ['Gifts', 'checkbox', 2, false, null, ['Card', 'Bow', 'Candy']], ['More', 'multiple', 3, false, null, ['Tag', 'Pin']],
        ['Day', 'date', 0, false, 'DAY', []], ['Meeting', 'date_time', 4, false, null, []], ['Hour', 'time', 0, false, null, []],
    ]);
    $hoodie = $makeOptions('MH02', [['Name', 'field', 12.5, true, 'NAME', []]]);

    return [
        ['24-MB05', 2, [], [
            'Engraving' => 'Anna & "Bob" <3', 'Note' => "two\nlines", 'Wrapping' => 'Silk', 'Ribbon' => 'Blue', 'Gifts' => ['Card', 'Candy'], 'More' => ['Tag', 'Pin'],
            'Day' => '2027-01-15', 'Meeting' => '2027-02-03 18:30', 'Hour' => '09:05',
        ], [
            $bag['Engraving'] => 'Anna & "Bob" <3', $bag['Note'] => "two\nlines", $bag['Wrapping'] => (string) $bag['Silk'], $bag['Ribbon'] => (string) $bag['Blue'],
            $bag['Gifts'] => [(string) $bag['Card'], (string) $bag['Candy']], $bag['More'] => [(string) $bag['Tag'], (string) $bag['Pin']],
            $bag['Day'] => ['month' => '1', 'day' => '15', 'year' => '2027'],
            $bag['Meeting'] => ['month' => '2', 'day' => '3', 'year' => '2027', 'hour' => '6', 'minute' => '30', 'day_part' => 'pm'],
            $bag['Hour'] => ['hour' => '9', 'minute' => '05', 'day_part' => 'am'],
        ]],
        ['24-MB05', 1, [], ['Engraving' => 'Carl'], [$bag['Engraving'] => 'Carl']],
        ['MH02', 1, ['color' => 'Black', 'size' => 'M'], ['Name' => 'Anna'], [$hoodie['Name'] => 'Anna']],
    ];
};
$virtual = function (string ...$more) use ($adapter) {
    $adapter->update('catalog_product_entity', ['type_id' => 'virtual'], ['sku = ?' => '24-MB06']);
    Laragento\Modules\Cache::make()->clear();

    return [['24-MB06', 2, [], [], []], ...array_map(fn ($sku) => [$sku, 1, [], [], []], $more)];
};
$inEverything = 'with a tax inside, also in the delivery and in the discounts';
// one cart, two orders: every row of both
foreach ([
    ['USD', 'without a tax inside', '', $usual, ['24-MB01', 'MH01-M-Black']], ['EUR', 'without a tax inside', '', $usual, ['24-MB01', 'MH01-M-Black']],
    ['EUR', $inEverything, '', $usual, ['24-MB01', 'MH01-M-Black']],
    ['EUR', $inEverything, ' with customizable options', $withOptions, ['24-MB05', 'MH02-M-Black']],
    ['USD', 'without a tax inside', ' without a delivery', $virtual, ['24-MB06']],
    ['USD', $inEverything, ' with a virtual product and a bag', fn () => $virtual('24-MB01'), ['24-MB01', '24-MB06']],
] as [$currency, $taxName, $what, $lines, $sold]) {
$adapter->beginTransaction();
try {
    $setTaxes($taxes[$taxName]);
    $readSettings();
    $tables = ['sales_order' => 'entity_id', 'sales_order_item' => 'order_id', 'sales_order_address' => 'parent_id', 'sales_order_payment' => 'parent_id',
        'sales_order_grid' => 'entity_id', 'sales_order_tax' => 'order_id'];
    // the demo database is newer than some of the versions: 2.4.7 has this table there and does not write to it
    class_exists(Magento\Sales\Observer\StoreStatusChangeObserver::class) && $tables['sales_order_status_change_history'] = 'order_id';
    $rowsOf = function (int $orderId) use ($adapter, $tables, $isNewest) {
        $rows = [];
        foreach ($tables as $table => $key) {
            foreach ($adapter->fetchAll($adapter->select()->from($table)->where("{$key} = ?", $orderId)->order(array_key_first($adapter->describeTable($table)))) as $number => $row) {
                foreach ($row as $column => $value) {
                    $isOwn = preg_match('/(^|_)(entity|order|item|quote|tax|parent|address)_id$|_at$|increment_id|protect_code/', $column);
                    // older versions do not write the country into the list of orders
                    $value = $isNewest || ! in_array($column, ['billing_address', 'shipping_address'], true) ? $value : preg_replace('/,[A-Z]{2}$/', '', (string) $value);
                    $rows["{$table}.{$number}.{$column}"] = $isOwn || $value === '' ? null : (is_numeric($value) ? round((float) $value, 4) : $value);
                }
            }
        }
        $taxId = $adapter->fetchOne($adapter->select()->from('sales_order_tax', 'tax_id')->where('order_id = ?', $orderId));
        foreach ($adapter->fetchAll($adapter->select()->from('sales_order_tax_item')->where('tax_id = ?', (int) $taxId)->order('tax_item_id')) as $number => $row) {
            $rows["sales_order_tax_item.{$number}"] = json_encode(array_map('floatval', [$row['tax_percent'], $row['amount'], $row['real_amount']])).$row['taxable_item_type'];
        }

        return $rows;
    };
    $stock = fn () => $adapter->fetchPairs("SELECT p.sku, s.qty FROM cataloginventory_stock_item s JOIN catalog_product_entity p ON p.entity_id = s.product_id
        WHERE p.sku IN ('".implode("', '", $sold)."')");
    $customer = Customers::make()->register('laragento-checkout@example.com', 'Strong-pass-1', 'Anna', 'Bond');
    $orders = $left = [];
    $address = $addresses[$taxes[$taxName] ? 4 : 1] + $person;
    $lines = $lines();
    $method = $what === ' without a delivery' ? null : 'flatrate_flatrate';
    foreach (['ours', 'theirs'] as $who) {
        $cart = Carts::make()->moveTo(Carts::make()->create($customer, 1), 1, $currency);
        foreach ($lines as [$sku, $qty, $choice, $options, $request]) {
            if ($who === 'ours' || ! $request) {
                Carts::make()->add($cart, $sku, $qty, $choice, $options);
                continue;
            }
            // Magento puts it into the cart itself
            $product = $magento->get(Magento\Catalog\Api\ProductRepositoryInterface::class)->get($sku, false, 1, true);
            $choice = $choice ? ['super_attribute' => array_column(Laragento\Modules\Catalog::make()->findVariant((int) $product->getId(), $choice, 1)['choice'], 'value', 'attribute')] : [];
            $quote = $magento->create(Magento\Quote\Model\Quote::class)->setStoreId(1)->load($cart->entity_id);
            $added = $quote->addProduct($product, new Magento\Framework\DataObject(['qty' => $qty, 'options' => $request] + $choice));
            is_string($added) && throw new RuntimeException($added);
            $quote->collectTotals()->save();
            $cart = Quote::find($cart->entity_id);
        }
        $before = $stock();
        if ($who === 'ours') {
            $number = Checkout::make()->place($cart, $customer->email, $address, $method, 'checkmo', null, Checkout::make()->totals($cart, $address, $method)['total']);
        } else {
            $quote = $ofMagento($cart, $address, $method, 'checkmo');
            $quote->getPayment()->importData(['method' => 'checkmo']);
            $quote->save();
            $number = $magento->get(Magento\Quote\Model\QuoteManagement::class)->submit($quote)->getIncrementId();
        }
        $orders[$who] = $rowsOf((int) $adapter->fetchOne($adapter->select()->from('sales_order', 'entity_id')->where('increment_id = ?', $number)));
        $left[$who] = array_map(fn ($was, $is) => $was - $is, $before, $stock());
    }
    $different = [];
    foreach ($orders['theirs'] + $orders['ours'] as $key => $value) {
        [$ours, $theirs] = [$orders['ours'][$key] ?? null, $orders['theirs'][$key] ?? null];
        // 2.4.6 writes the time "6:30 PM" with a narrow space
        $json = fn ($text) => is_string($text) && str_starts_with($text, '{') ? json_decode($isNewest ? $text : str_replace('\u202f', ' ', $text), true) : $text;
        // older versions give the rest of the rounding to the next line; the sum of the order is compared in every version
        if (! $isNewest && preg_match('/^sales_order_item\.\d+\.(base_)?discount_amount$/', $key) && abs((float) $ours - (float) $theirs) < 0.011) {
            continue;
        }
        // an empty number is the same as zero for Magento, and only it knows if the e-mail is sent
        if ($json($ours) != $json($theirs) && ! (! $ours && ! $theirs) && ! str_ends_with($key, '.send_email')) {
            $different[] = "{$key}: ".json_encode($ours).' and '.json_encode($theirs);
        }
    }
    foreach ($different as $line) {
        echo "      {$line}\n";
    }
    $check("an order in {$currency} {$taxName}{$what} from here has the same ".count($orders['theirs']).' values as an order of Magento', count($orders['theirs']) > 200 && ! $different);
    $check('and takes the same from the stock '.json_encode($left), $left['ours'] == $left['theirs'] && array_filter($left['ours']));

    // Magento goes on with an order from here; without a delivery nothing is left to do after the invoice
    $order = $magento->create(Magento\Sales\Model\Order::class)->load($adapter->fetchOne('SELECT MIN(entity_id) FROM sales_order WHERE customer_email = ?', [$customer->email]));
    $invoice = $magento->get(Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($order);
    $invoice->register();
    $order->setIsInProcess(true);
    $magento->create(Magento\Framework\DB\Transaction::class)->addObject($invoice)->addObject($order)->save();
    $check('Magento takes the money for it '.json_encode([$invoice->getGrandTotal(), $order->getGrandTotal(), $order->getState(), $order->getTotalPaid()]), abs($invoice->getGrandTotal() - $order->getGrandTotal()) < 0.001 && $order->getState() === ($method ? 'processing' : 'complete'));

    // a part is paid with a gift card: Magento takes only the rest, and gives back only the rest
    Illuminate\Container\Container::getInstance()->instance('events', new class
    {
        public function dispatch(object $event): void
        {
            if ($event instanceof Laragento\Events\TotalsCounted) {
                $event->credits = [['label' => 'Card', 'amount' => 12.35], ['label' => 'Points', 'amount' => 7.77]];
            }
        }
    });
    $cart = Carts::make()->moveTo(Carts::make()->create($customer, 1), 1, $currency);
    foreach ($lines as [$sku, $qty, $choice, $options]) {
        Carts::make()->add($cart, $sku, $qty, $choice, $options);
    }
    $totals = Checkout::make()->totals($cart, $address, $method);
    $number = Checkout::make()->place($cart, $customer->email, $address, $method, 'checkmo');
    $order = $magento->create(Magento\Sales\Model\Order::class)->loadByIncrementId($number);
    $sum = array_sum(array_column($totals['credits'], 'amount'));
    $invoice = $magento->get(Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($order);
    $invoice->register();
    $magento->create(Magento\Framework\DB\Transaction::class)->addObject($invoice)->addObject($order->setIsInProcess(true))->save();
    $order = $magento->create(Magento\Sales\Model\Order::class)->loadByIncrementId($number);
    $memo = $magento->get(Magento\Sales\Model\Order\CreditmemoFactory::class)->createByOrder($order);
    $magento->get(Magento\Sales\Api\CreditmemoManagementInterface::class)->refund($memo, true);
    $sums = [$order->getGrandTotal(), $invoice->getGrandTotal(), $memo->getGrandTotal(), $order->getBaseGrandTotal(), $invoice->getBaseGrandTotal(), $memo->getBaseGrandTotal()];
    $check("after {$sum} of a gift card and points Magento takes and gives back the rest ".json_encode([...$sums, $order->getState()]),
        abs($sum - 20.12) < 0.001 && abs($sums[0] - $sums[1]) < 0.001 && abs($sums[0] - $sums[2]) < 0.001 && abs($sums[3] - $sums[4]) < 0.001 && abs($sums[3] - $sums[5]) < 0.001
        && abs($sums[3] - $totals['total']) < 0.001 && $order->getState() === 'closed');
} finally {
    Illuminate\Container\Container::getInstance()->forgetInstance('events');
    $adapter->rollBack();
    $readSettings();
}
}
