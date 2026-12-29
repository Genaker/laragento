<?php

/**
 * An order that is paid online, or canceled without the money, is the same as Magento writes it. Included by magento.php, in the folder of a shop.
 *
 * @var Closure $check
 * @var Magento\Framework\ObjectManagerInterface $magento
 */

use Illuminate\Http\Request;
use Laragento\Modules\Carts;
use Laragento\Modules\Checkout;
use Laragento\Modules\Customers;
use Laragento\Modules\Orders;
use Laragento\Modules\Payments;
use Laragento\Payments\Gateway;
use Laragento\Payments\Payment;
use Laragento\Payments\Result;
use Magento\Framework\App\ResourceConnection;

$adapter = $magento->get(ResourceConnection::class)->getConnection();

/** A provider that answers what the test wants */
class TestGateway extends Gateway
{
    public static ?Result $says = null;

    public function code(): string
    {
        return 'testpay';
    }

    protected function needs(): array
    {
        return [];
    }

    public function start(Payment $payment): array
    {
        return ['id' => "{$payment->number}-{$payment->key}", 'url' => 'https://pay.example.com/'.$payment->key];
    }

    public function check(string $id, bool $isWanted = true): Result
    {
        return self::$says ?? Result::open();
    }

    public function notice(Request $request): ?string
    {
        return null;
    }

    public function refund(string $transaction, float $amount, string $currency, string $id): string
    {
        return "refund-{$transaction}";
    }
}
Payments::make()->using(new TestGateway(['title' => 'Card online']));

$tables = ['sales_order' => 'entity_id', 'sales_order_item' => 'order_id', 'sales_order_payment' => 'parent_id', 'sales_order_grid' => 'entity_id',
    'sales_payment_transaction' => 'order_id', 'sales_invoice' => 'order_id', 'sales_invoice_grid' => 'order_id', 'sales_order_status_history' => 'parent_id'];
$rowsOf = function (int $order) use ($adapter, $tables): array {
    $rows = [];
    $read = function (string $table, string $key, int $id) use ($adapter, &$rows) {
        foreach ($adapter->fetchAll($adapter->select()->from($table)->where("{$key} = ?", $id)->order(array_key_first($adapter->describeTable($table)))) as $number => $row) {
            foreach ($row as $column => $value) {
                // Magento before 2.4.9 does not write the country into the lists
                $value = in_array($column, ['billing_address', 'shipping_address'], true) ? preg_replace('/,[A-Z]{2}$/', '', (string) $value) : $value;
                $isOwn = preg_match('/(^|_)(entity|order|item|quote|parent|address|payment|transaction)_id$|_at$|increment_id|protect_code|txn_id|last_trans_id/', $column);
                $rows["{$table}.{$number}.{$column}"] = in_array($value, [null, '', '[]'], true) ? null : ($isOwn ? 'some' : (is_numeric($value) ? round((float) $value, 4) : preg_replace('/ID: ".*"/', 'ID', (string) $value)));
            }
        }
    };
    foreach ($tables as $table => $key) {
        $read($table, $key, $order);
    }
    $read('sales_invoice_item', 'parent_id', (int) $adapter->fetchOne($adapter->select()->from('sales_invoice', 'entity_id')->where('order_id = ?', $order)));

    return $rows;
};
$load = fn (int $id) => $magento->create(Magento\Sales\Model\Order::class)->load($id);
$address = ['firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main street', 'city' => 'Calder', 'region_id' => 33, 'region' => 'Michigan',
    'postcode' => '49628-7978', 'country_id' => 'US', 'telephone' => '555'];
$hasReservations = $adapter->isTableExists('inventory_reservation');

$count = fn () => $adapter->fetchPairs('SELECT product_id, qty FROM cataloginventory_stock_item WHERE qty <> 0 ORDER BY product_id')
    + array_combine(array_map(fn ($id) => "rule {$id}", array_keys($used = $adapter->fetchPairs('SELECT rule_id, times_used FROM salesrule ORDER BY rule_id'))), $used);

foreach ([['is paid', 'flatrate_flatrate', false], ['is paid', null, true], ['is canceled', 'flatrate_flatrate', false]] as [$what, $method, $isVirtual]) {
    $adapter->beginTransaction();
    try {
        $isVirtual && $adapter->update('catalog_product_entity', ['type_id' => 'virtual'], ['sku = ?' => '24-MB06']);
        Laragento\Modules\Cache::make()->clear();
        $rows = $left = $ids = [];
        foreach (['ours', 'theirs'] as $who) {
            TestGateway::$says = null;
            $before = $count();
            $customer = Customers::make()->register("laragento-{$who}@example.com", 'Strong-pass-1', 'Anna', 'Bond');
            $cart = Carts::make()->create($customer, 1);
            foreach ($isVirtual ? [['24-MB06', 2, []]] : [['24-UG06', 3, []], ['MH01', 2, ['color' => 'Black', 'size' => 'M']]] as [$sku, $qty, $choice]) {
                Carts::make()->add($cart, $sku, $qty, $choice);
            }
            // this coupon of the demo shop is for bottles of water
            $isVirtual || Checkout::make()->coupon($cart, 'H20');
            $number = Checkout::make()->place($cart, $customer->email, $address, $method, 'testpay');
            $id = $ids[$who] = (int) $adapter->fetchOne($adapter->select()->from('sales_order', 'entity_id')->where('increment_id = ?', $number));
            $url = Payments::make()->start($number, 'https://shop.example.com/back');
            if ($who === 'ours') {
                $check("an online order waits for the money: {$url}", $load($id)->getState() === 'pending_payment' && Payments::make()->start($number, 'https://shop.example.com/back') === $url);
            }
            $total = (float) $load($id)->getGrandTotal();
            if ($who === 'ours') {
                TestGateway::$says = $what === 'is paid' ? Result::paid('pay-1', $total, 'USD', ['Card' => 'Visa •••• 4242']) : Result::failed('Declined');
                $states = [Payments::make()->sync($number), Payments::make()->sync($number)];
                $check('the answer is the same for the second time '.json_encode($states), $states === array_fill(0, 2, $what === 'is paid' ? 'paid' : 'canceled'));
            } elseif ($what === 'is paid') {
                $order = $load($id);
                $order->getPayment()->setTransactionId('pay-2')->setTransactionAdditionalInfo('raw_details_info', ['Card' => 'Visa •••• 4242']);
                $order->getPayment()->registerCaptureNotification($total, true);
                $order->save();
            } else {
                // it remembers the stock from the steps before
                $magento->get(Magento\CatalogInventory\Model\StockRegistryStorage::class)->clean();
                $magento->get(Magento\Sales\Api\OrderManagementInterface::class)->cancel($id);
            }
            $rows[$who] = $rowsOf($id);
            // what this order has changed in the stock and in the rules
            $left[$who] = [];
            foreach ($count() as $key => $now) {
                $left[$who][$key] = (float) $now - (float) ($before[$key] ?? 0);
            }
            // Magento gives the coupon of a canceled order back later, with a queue
            $left[$who] = array_filter($left[$who], fn ($change, $key) => $change && ($what === 'is paid' || is_int($key)), ARRAY_FILTER_USE_BOTH);
            $left["{$who} reservations"] = $hasReservations
                ? $adapter->fetchPairs("SELECT sku, SUM(quantity) FROM inventory_reservation WHERE metadata LIKE '%\"{$number}\"%' GROUP BY sku ORDER BY sku") : [];
        }
        $different = [];
        foreach ($rows['theirs'] + $rows['ours'] as $key => $value) {
            [$ours, $theirs] = [$rows['ours'][$key] ?? null, $rows['theirs'][$key] ?? null];
            // the e-mail, what we remember about the payment, and the customers are two
            $isOwn = preg_match('/send_email|customer_email|customer_id|additional_information|sales_order_status_history.*comment$/', $key);
            // Magento does not write why it was canceled
            $isOwn = $isOwn || $what === 'is canceled' && str_starts_with($key, 'sales_order_status_history');
            // the same JSON can be written in two ways
            [$ours, $theirs] = array_map(fn ($value) => is_string($value) && str_starts_with($value, '{') ? json_decode($value, true) : $value, [$ours, $theirs]);
            if ($ours != $theirs && ! (! $ours && ! $theirs) && ! $isOwn) {
                $different[] = "{$key}: ".json_encode($ours).' and '.json_encode($theirs);
            }
        }
        foreach ($different as $line) {
            echo "      {$line}\n";
        }
        $check("an order that {$what} online".($isVirtual ? ' without a delivery' : '').' has the same '.count($rows['theirs']).' values as in Magento', count($rows['theirs']) > 200 && ! $different);
        $check('and the same stock and coupons '.json_encode($left), $left['ours'] == $left['theirs'] && $left['ours reservations'] == $left['theirs reservations']);

        // Magento goes on with it, and its admin panel opens an order whose method it does not know
        $order = $load($ids['ours']);
        $method = $order->getPayment()->getMethodInstance();
        $check('Magento shows the method "'.$method->getTitle().'"', $method->getTitle() === 'Card online');
        if ($what === 'is paid') {
            $list = $magento->create(Magento\Sales\Model\ResourceModel\Order\Payment\Transaction\Collection::class)->addOrderIdFilter($ids['ours']);
            $transaction = $list->getFirstItem();
            $check('and the transaction '.json_encode([$transaction->getTxnId(), $transaction->getAdditionalInformation('raw_details_info')]),
                count($list) === 1 && $transaction->getTxnType() === 'capture' && $transaction->getAdditionalInformation('raw_details_info') === ['Card' => 'Visa •••• 4242']);
            $check('and can give the money back', $order->canCreditmemo() && ! $order->canInvoice() && $order->canShip() === ! $isVirtual);
        } else {
            TestGateway::$says = Result::paid('late-1', $total, 'USD');
            $number = $order->getIncrementId();
            $check('money for a canceled order goes back', Payments::make()->sync($number) === 'canceled'
                && $adapter->fetchCol($adapter->select()->from('sales_payment_transaction', 'txn_type')->where('order_id = ?', $ids['ours'])->order('transaction_id')) === ['capture', 'refund']);
        }
    } finally {
        $adapter->rollBack();
        Laragento\Modules\Cache::make()->clear();
    }
}

// a bank account: the order is pending, the bank answers later
Payments::make()->using(new Laragento\Payments\BankAccount());
$adapter->beginTransaction();
try {
    $cart = Carts::make()->create(null, 1);
    Carts::make()->add($cart, '24-MB01', 1);
    $number = Checkout::make()->place($cart, 'laragento-bank@example.com', $address, 'flatrate_flatrate', 'bankaccount',
        details: ['holder' => 'Anna Bond', 'type' => 'savings', 'routing' => '021000021', 'account' => '000123456789']);
    $order = $load((int) $adapter->fetchOne($adapter->select()->from('sales_order', 'entity_id')->where('increment_id = ?', $number)));
    $payment = $order->getPayment();
    $check('an order from a bank account is "'.$order->getStatusLabel().'", method "'.$payment->getMethodInstance()->getTitle().'"', $order->getStatus() === 'pending' && $order->canInvoice() && $order->canCancel());
    $check('Magento reads the number of the account with its own key', $magento->get(Magento\Framework\Encryption\EncryptorInterface::class)->decrypt($payment->getData('cc_number_enc')) === '000123456789');
    $check('and nothing else in the order has it', ! str_contains(json_encode([$order->getData(), array_diff_key($payment->getData(), ['cc_number_enc' => 1])], JSON_PARTIAL_OUTPUT_ON_ERROR), '123456789'));
    $check('the bank has paid', Payments::make()->confirm($number, 'ACH-1') === 'paid' && Payments::make()->confirm($number, 'ACH-1') === 'paid');
    $order = $load((int) $order->getId());
    $check('and Magento can ship it: '.$order->getStatusLabel(), $order->getState() === 'processing' && $order->canShip() && $order->canCreditmemo() && (float) $order->getTotalDue() === 0.0);
} finally {
    $adapter->rollBack();
    Laragento\Modules\Cache::make()->clear();
}
Payments::make()->using();
