<?php

/**
 * The logic of Laragento\Modules gives the same as Magento itself. Included by magento.php, in the folder of a shop.
 *
 * @var Closure $check
 * @var Magento\Framework\ObjectManagerInterface $magento
 */

use Laragento\Models\CustomerEntity;
use Laragento\Modules\Carts;
use Laragento\Modules\Catalog;
use Laragento\Modules\Categories;
use Laragento\Modules\Customers;
use Laragento\Modules\MagentoPassword;
use Laragento\Modules\Prices;
use Laragento\Modules\Products;
use Laragento\Modules\Reports;
use Laragento\Modules\Reviews;
use Laragento\Modules\Settings;
use Laragento\Modules\Stock;
use Laragento\Modules\Tokens;
use Laragento\Modules\Urls;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\ResourceConnection;

$adapter = $magento->get(ResourceConnection::class)->getConnection();
$select = fn (string $table, array $columns = ['*']) => $adapter->select()
    ->from($magento->get(ResourceConnection::class)->getTableName($table), $columns);
$repository = $magento->get(ProductRepositoryInterface::class);
$adapter->beginTransaction();
try {
    // settings
    $config = $magento->get(Magento\Framework\App\Config\ScopeConfigInterface::class);
    $paths = array_keys((new ReflectionClass(Settings::class))->getConstant('DEFAULTS'));
    $different = array_filter($paths, fn ($path) => (string) Settings::make()->get($path, null, 1)
        !== (string) $config->getValue($path, 'store', 1));
    $check('settings: '.count($paths).' values as in Magento '.implode(', ', $different), $different === []);

    // prices of all products for every group, against the index of Magento
    $differences = [];
    $count = 0;
    $types = $adapter->fetchPairs($select('catalog_product_entity', ['entity_id', 'type_id']));
    foreach ([0, 1, 2] as $group) {
        $rows = $adapter->fetchAll($select('catalog_product_index_price')->where('customer_group_id = ?', $group)->where('website_id = ?', 1));
        $prices = Prices::make()->many(array_column($rows, 'entity_id'), $group);
        foreach ($rows as $row) {
            $type = $types[$row['entity_id']];
            // the index of a configurable product can be old after a change of a price rule, so its page is compared below
            if ($type === 'configurable') {
                continue;
            }
            $count++;
            $theirs = (float) $row[in_array($type, ['grouped', 'bundle'], true) ? 'min_price' : 'final_price'];
            $ours = $prices[$row['entity_id']] ?? null;
            if ($ours === null || abs($ours - $theirs) > 0.005) {
                $differences[] = "{$row['entity_id']}/{$group}: {$ours} and {$theirs}";
            }
        }
    }
    $check("prices: {$count} as in the index of Magento ".implode(', ', array_slice($differences, 0, 5)), $count > 1000 && ! $differences);
    $configurable = $magento->create(CollectionFactory::class)->create()->addAttributeToSelect('*')
        ->addFieldToFilter('type_id', 'configurable')->addAttributeToFilter('status', 1)->setStoreId(1);
    $prices = Prices::make()->many($configurable->getAllIds());
    $differences = [];
    foreach ($configurable as $item) {
        $theirs = (float) $item->getPriceInfo()->getPrice('final_price')->getValue();
        abs(($prices[$item->getId()] ?? 0) - $theirs) > 0.005 && $differences[] = "{$item->getSku()}: {$prices[$item->getId()]} and {$theirs}";
    }
    $check('prices: '.count($configurable).' configurable products as on their pages '.implode(', ', array_slice($differences, 0, 5)),
        count($configurable) > 100 && ! $differences);

    // categories: the same products as in Magento
    $categories = $adapter->fetchCol($select('catalog_category_entity', ['entity_id'])->where('level > ?', 1));
    $different = [];
    foreach ($categories as $id) {
        $category = $magento->create(Magento\Catalog\Model\Category::class)->setStoreId(1)->load($id);
        if (! $category->getIsActive()) {
            continue;
        }
        $theirs = $magento->create(CollectionFactory::class)->create()->setStoreId(1)->addCategoryFilter($category)
            ->setVisibility([2, 4])->addPriceData(0, 1);
        $magento->get(Magento\CatalogInventory\Helper\Stock::class)->addInStockFilterToCollection($theirs);
        $theirs = array_map('intval', $theirs->getAllIds());
        $ours = [];
        for ($page = 1; $page <= Categories::make()->products((int) $id, perPage: 200)['pages']; $page++) {
            array_push($ours, ...array_column(Categories::make()->products((int) $id, page: $page, perPage: 200)['items'], 'id'));
        }
        sort($theirs);
        sort($ours);
        $ours === $theirs || $different[] = "{$id}: ".count($ours).' and '.count($theirs);
    }
    $check(count($categories).' categories with the same products '.implode(', ', $different), count($categories) > 20 && ! $different);

    // the page of a product
    $of = $repository->get('MH01', false, 1, true);
    $theirs = array_values(array_map(fn ($image) => $image->getUrl(), $of->getMediaGalleryImages()->getItems()));
    $check('the same gallery', $theirs && array_map('basename', $theirs) === array_map('basename', array_column(Products::make()->gallery('MH01'), 'image')));
    $theirs = array_map('intval', $of->getRelatedProductCollection()->setPositionOrder()->getColumnValues('entity_id'));
    $ours = array_column(Products::make()->related('MH01'), 'id');
    sort($theirs);
    sort($ours);
    $check('the same related products', $theirs && $ours === $theirs);

    // orders and their documents, as the back office shows them
    $wrong = [];
    $orders = $magento->create(Magento\Sales\Model\ResourceModel\Order\CollectionFactory::class)->create()->setOrder('entity_id', 'DESC');
    $withDocuments = array_merge($adapter->fetchCol($select('sales_shipment', ['order_id'])), $adapter->fetchCol($select('sales_creditmemo', ['order_id'])));
    $items = function ($document): array {
        $list = [];
        foreach ($document->getItems() as $item) {
            $item->getOrderItem()->getParentItem() || $list[] = [$item->getSku(), (float) $item->getQty()];
        }

        return $list;
    };
    $short = fn (array $documents) => array_map(fn ($one) => [$one['number'], array_map(fn ($item) => [$item['sku'], $item['qty']], $one['items'])], $documents);
    $count = 0;
    foreach ($orders as $order) {
        if ($count >= 20 && ! in_array($order->getId(), $withDocuments)) {
            continue;
        }
        $count++;
        $ours = Laragento\Modules\Orders::make()->full((int) $order->getId());
        $documents = fn ($collection) => array_values(array_map(fn ($one) => [$one->getIncrementId(), $items($one)], $collection->getItems()));
        $theirs = [
            $order->getIncrementId(), (string) $order->getStatusLabel(), (float) $order->getGrandTotal(), (float) $order->getSubtotal(), $order->getPayment()->getMethod(),
            $order->getBillingAddress()?->getCity(), $order->getShippingAddress()?->getCity(),
            array_values(array_map(fn ($item) => [$item->getSku(), $item->getName(), (float) $item->getQtyOrdered(), (float) $item->getRowTotal()], $order->getAllVisibleItems())),
            $documents($order->getInvoiceCollection()), $documents($order->getShipmentsCollection()), $documents($order->getCreditmemosCollection()),
            count($order->getAllStatusHistory()),
        ];
        $mine = [
            $ours['number'], $ours['status'], $ours['grand_total'], $ours['subtotal'], $ours['payment']['method'],
            $ours['addresses']['billing']['city'] ?? null, $ours['addresses']['shipping']['city'] ?? null,
            array_map(fn ($item) => [$item['sku'], $item['name'], $item['qty'], $item['total']], $ours['items']),
            $short($ours['invoices']), $short($ours['shipments']), $short($ours['creditmemos']), count($ours['history']),
        ];
        if ($mine !== $theirs) {
            $wrong[] = json_encode([$mine, $theirs]);
        }
    }
    $check("{$count} orders with the same items, sums, invoices, shipments and credit memos ".implode("\n", $wrong), $count > 5 && ! $wrong);

    // texts of the admin panel: the words and the links of every block and page
    $words = fn (string $html) => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html))));
    $links = function (string $html): array {
        preg_match_all('/<a [^>]*href="([^"]*)"/', $html, $found);

        return array_map(fn ($url) => trim(str_replace('magento.php', '', (string) parse_url(html_entity_decode($url), PHP_URL_PATH)), '/'), $found[1]);
    };
    $texts = array_merge($adapter->fetchCol($select('cms_block', ['content'])), $adapter->fetchCol($select('cms_page', ['content'])), [
        '{{config path="trans_email/ident_general/email"}} {{config path="general/store_information/name"}} {{config path="payment/checkmo/title"}}',
        '{{widget type="Magento\\Cms\\Block\\Widget\\Page\\Link" template="widget/link/link_inline.phtml" page_id="5"}}',
        '{{widget type="Magento\\Catalog\\Block\\Category\\Widget\\Link" template="category/widget/link/link_inline.phtml" id_path="category/11"}}',
        '{{widget type="Magento\\Catalog\\Block\\Product\\Widget\\Link" template="product/widget/link/link_block.phtml" id_path="product/1" anchor_text="A bag"}}',
        '{{block class="Magento\\Cms\\Block\\Block" block_id="footer_links_block"}}',
    ]);
    $texts = array_filter($texts, fn ($text) => ! str_contains((string) $text, 'ProductsList'));
    $different = [];
    foreach ($texts as $text) {
        $theirs = $magento->get(Magento\Cms\Model\Template\FilterProvider::class)->getBlockFilter()->setStoreId(1)->filter((string) $text);
        $ours = Laragento\Modules\Content::make()->html($text, 1);
        if ($words($ours) !== $words($theirs) || $links($ours) !== $links($theirs)) {
            $different[] = substr((string) $text, 0, 90).' => '.substr($words($ours), 0, 60).' / '.substr($words($theirs), 0, 60).' '.json_encode([$links($ours), $links($theirs)]);
        }
    }
    $check(count($texts).' texts of blocks and pages with the same words and links '.implode("\n", $different), count($texts) > 10 && ! $different);

    // special and tier prices, that the demo store does not have
    $product = $repository->get('24-MB04', true, 0, true);
    $product->setSpecialPrice(20)->setSpecialFromDate('2020-01-01')->setSpecialToDate(Settings::make()->now()->format('Y-m-d'));
    $product->setTierPrice([
        ['website_id' => 0, 'cust_group' => 32000, 'price_qty' => 5, 'price' => 15],
        ['website_id' => 0, 'cust_group' => 2, 'price_qty' => 10, 'price' => 14],
        ['website_id' => 0, 'cust_group' => 32000, 'price_qty' => 20, 'price' => null, 'percentage_value' => 70],
    ]);
    $repository->save($product);
    foreach ([[0, 1], [0, 5], [0, 10], [2, 5], [2, 10], [2, 25]] as [$group, $qty]) {
        $of = $magento->create(ProductRepositoryInterface::class)->get('24-MB04', false, 1, true);
        $theirs = (float) $of->setCustomerGroupId($group)->getFinalPrice($qty);
        $ours = Prices::make()->final('24-MB04', $group, $qty);
        $check("price of {$qty} for the group {$group}: {$ours} and {$theirs}", abs($ours - $theirs) < 0.005);
    }
    $check('the list of prices for quantities', array_keys(Prices::make()->tiers('24-MB04', 2)) === [5, 10, 20]);

    // stock
    $state = $magento->get(Magento\CatalogInventory\Model\StockStateProvider::class);
    $registry = $magento->get(Magento\CatalogInventory\Api\StockRegistryInterface::class);
    $ids = $adapter->fetchCol($select('catalog_product_entity', ['entity_id'])->where('type_id = ?', 'simple')->order('entity_id')->limit(40));
    $rows = $magento->get(ResourceConnection::class)->getTableName('cataloginventory_stock_item');
    foreach ([
        ['qty' => 0, 'is_in_stock' => 0], ['qty' => 3], ['qty' => 0, 'backorders' => 1, 'use_config_backorders' => 0],
        ['min_sale_qty' => 2, 'use_config_min_sale_qty' => 0], ['max_sale_qty' => 4, 'use_config_max_sale_qty' => 0],
        ['qty_increments' => 5, 'use_config_qty_increments' => 0, 'enable_qty_increments' => 1, 'use_config_enable_qty_inc' => 0],
        ['manage_stock' => 0, 'use_config_manage_stock' => 0, 'is_in_stock' => 0], ['qty' => 5, 'min_qty' => 3, 'use_config_min_qty' => 0],
        ['is_qty_decimal' => 1],
    ] as $number => $values) {
        $adapter->update($rows, $values, ['product_id = ?' => $ids[$number]]);
    }
    $magento->get(Magento\CatalogInventory\Model\StockRegistryStorage::class)->clean();
    $different = [];
    foreach ($ids as $id) {
        foreach ([1, 2.5, 3, 5, 20000] as $qty) {
            $answer = $state->checkQuoteItemQty($registry->getStockItem($id), $qty, $qty);
            $theirs = $answer->getHasError() ? $answer->getErrorCode() : null;
            $ours = Stock::make()->check((int) $id, $qty);
            $ours === $theirs || $different[] = "{$id} x {$qty}: {$ours} and {$theirs}";
        }
    }
    $check('stock: 200 answers as in Magento '.implode(', ', array_slice($different, 0, 5)), ! $different);

    // addresses
    $finder = $magento->get(Magento\UrlRewrite\Model\UrlFinderInterface::class);
    $rewrites = $adapter->fetchAll($select('url_rewrite')->where('store_id = ?', 1)->where('redirect_type = ?', 0)->order('url_rewrite_id')->limit(300));
    $wrong = array_filter($rewrites, function ($row) {
        $found = Urls::make()->find('/'.$row['request_path'].'?a=1', 1);

        return ! $found || [$found['type'], $found['id'], $found['redirect']] !== [$row['entity_type'], (int) $row['entity_id'], null];
    });
    $check('addresses: '.count($rewrites).' are found', $rewrites && ! $wrong);
    $url = $repository->get('24-MB01', false, 1, true)->getProductUrl();
    $check('address of a product', str_ends_with($url, '/'.Urls::make()->product('24-MB01', 1)));

    // customers
    $encryptor = $magento->get(Magento\Framework\Encryption\EncryptorInterface::class);
    $check('Magento accepts a password from here', $encryptor->validateHash('Strong-pass-1', MagentoPassword::make()->hash('Strong-pass-1')));
    foreach ([0, 1, 2, 3] as $version) {
        $hash = $encryptor->getHash('Strong-pass-1', true, $version);
        $check("a password of the version {$version}", MagentoPassword::make()->check('Strong-pass-1', $hash) && ! MagentoPassword::make()->check('Strong-pass-2', $hash));
    }
    $customer = Customers::make()->register('laragento-module@example.com', 'Strong-pass-1', 'Anna', 'Bond');
    $accounts = $magento->get(Magento\Customer\Api\AccountManagementInterface::class);
    $check('a customer from here logs in to Magento', (int) $accounts->authenticate('laragento-module@example.com', 'Strong-pass-1')->getId() === $customer->entity_id);

    // tokens in both directions
    $reader = $magento->get(Magento\Integration\Api\UserTokenReaderInterface::class);
    $token = $reader->read(Tokens::make()->issue($customer));
    $magento->get(Magento\Integration\Api\UserTokenValidatorInterface::class)->validate($token);
    $check('Magento reads a token from here', $token->getUserContext()->getUserId() === (int) $customer->entity_id
        && $token->getUserContext()->getUserType() === 3);
    $theirs = $magento->get(Magento\Integration\Api\CustomerTokenServiceInterface::class);
    $token = $theirs->createCustomerAccessToken('laragento-module@example.com', 'Strong-pass-1');
    $check('a token of Magento is good here', Tokens::make()->customer($token)?->entity_id === $customer->entity_id);
    $theirs->revokeCustomerAccessToken($customer->entity_id);
    $check('until Magento revokes it', Tokens::make()->customer($token) === null);

    // reviews
    $sold = (int) $repository->get('24-MB01')->getId();
    $collection = fn () => $magento->create(Magento\Review\Model\ResourceModel\Review\Collection::class)->addStoreFilter(1)
        ->addStatusFilter(1)->addEntityFilter('product', $sold)->setDateOrder();
    $sorted = fn (array $ids) => collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();
    $check('the same reviews', $sorted($collection()->getColumnValues('review_id')) === $sorted(array_column(Reviews::make()->list($sold, 1, 100)['items'], 'id')));
    $id = Reviews::make()->add($sold, 'Great bag', 'It is light', 'Anna', ['Rating' => 1], $customer);
    $before = Reviews::make()->summary($sold);
    $review = $magento->create(Magento\Review\Model\Review::class)->load($id);
    $check('Magento opens a review from here', $review->getTitle() === 'Great bag' && (int) $review->getStatusId() === 2);
    $review->setStatusId(1)->save();
    $review->aggregate();
    $after = Reviews::make()->summary($sold);
    $check('and counts its stars when it is approved '.json_encode([$before, $after]), $after['count'] === $before['count'] + 1
        && $after['percent'] < $before['percent']);

    // a cart from here becomes an order in Magento
    $cart = Carts::make()->create($customer);
    Carts::make()->add($cart, '24-WG085', 2);
    $choice = array_map(fn ($values) => $values[0], Catalog::make()->options('MH01'));
    Carts::make()->add($cart, 'MH01', 1, $choice);
    $check('two products in the cart', $cart->items_count === 2 && $cart->items_qty === 3.0);
    $quoteId = $magento->get(Magento\Quote\Model\MaskedQuoteIdToQuoteIdInterface::class)->execute(Carts::make()->maskedId($cart));
    $quote = $magento->get(Magento\Quote\Api\CartRepositoryInterface::class)->getActive($quoteId);
    $theirs = array_map(fn ($item) => [$item->getSku(), (float) $item->getQty(), (float) $item->getPrice()], array_values($quote->getAllVisibleItems()));
    $ours = array_map(fn ($item) => [$item['sku'], $item['qty'], $item['price']], Carts::make()->items($cart));
    $check('Magento sees the same cart '.json_encode([$ours, $theirs, $quote->getSubtotal(), $cart->subtotal, $quote->getItemsQty()]), $ours === $theirs
        && abs((float) $quote->getSubtotal() - $cart->subtotal) < 0.005);
    $address = [
        'firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main street', 'city' => 'Austin', 'region_id' => 57,
        'region' => 'Texas', 'postcode' => '78701', 'country_id' => 'US', 'telephone' => '5125550100',
    ];
    $quote->getBillingAddress()->addData($address);
    $quote->getShippingAddress()->addData($address)->setCollectShippingRates(true)->collectShippingRates()
        ->setShippingMethod('flatrate_flatrate');
    $quote->getPayment()->importData(['method' => 'checkmo']);
    $quote->collectTotals()->save();
    $order = $magento->get(Magento\Quote\Model\QuoteManagement::class)->submit($quote);
    $check('and makes an order of it', $order && (float) $order->getSubtotal() === $cart->subtotal && count($order->getAllVisibleItems()) === 2
        && (int) $order->getCustomerId() === $customer->entity_id);

    // the wish list and the newsletter
    $adapter->delete('wishlist', ['customer_id = ?' => $customer->entity_id]);
    Laragento\Modules\Wishlists::make()->add($customer, 'MH01', 2);
    $theirs = $magento->create(Magento\Wishlist\Model\Wishlist::class)->loadByCustomerId($customer->entity_id);
    $check('Magento sees the wish list', array_values(array_map(fn ($item) => [$item->getProduct()->getSku(), (float) $item->getQty()], $theirs->getItemCollection()->getItems())) === [['MH01', 2.0]]);
    $theirs->addNewItem($repository->get('MH01'), new Magento\Framework\DataObject(['product' => $repository->get('MH01')->getId(), 'qty' => 1]));
    $theirs->addNewItem($repository->get('24-MB01'), new Magento\Framework\DataObject(['product' => $repository->get('24-MB01')->getId(), 'qty' => 1]));
    $list = array_column(Laragento\Modules\Wishlists::make()->items($customer), 'qty', 'sku');
    ksort($list);
    $check('and what it adds is seen here '.json_encode($list), $list === ['24-MB01' => 1.0, 'MH01' => 3.0]);
    $byCode = fn ($code) => $magento->create(Magento\Wishlist\Model\Wishlist::class)->loadByCode($code);
    $code = Laragento\Modules\Wishlists::make()->share($customer);
    $opens = (int) $byCode($code)->getCustomerId() === $customer->entity_id;
    Laragento\Modules\Wishlists::make()->unshare($customer);
    $check('Magento opens a wish list that is shared, and not after it is closed', $opens && ! $byCode($code)->getId());
    $byHand = $magento->create(Magento\Wishlist\Model\Wishlist::class)->loadByCustomerId($customer->entity_id);
    $byHand->setShared(1)->save();
    $check('a list that Magento has shared opens here', count(Laragento\Modules\Wishlists::make()->shared($byHand->getSharingCode(), 0, 1)['items'] ?? []) === 2);

    // the comparison
    $adapter->delete('catalog_compare_item', ['customer_id = ?' => $customer->entity_id]);
    Laragento\Modules\Comparisons::make()->add($customer, 'MH01');
    Laragento\Modules\Comparisons::make()->add($customer, '24-MB04');
    $theirs = $magento->create(Magento\Catalog\Model\ResourceModel\Product\Compare\Item\Collection::class);
    $theirs->useProductItem()->setStoreId(1)->setCustomerId($customer->entity_id)->loadComparableAttributes();
    $skus = array_values(array_map(fn ($one) => $one->getSku(), $theirs->getItems()));
    sort($skus);
    $ours = array_column(Laragento\Modules\Comparisons::make()->ofCustomer($customer, 1)['attributes'], 'code');
    $codes = array_keys(array_filter($theirs->getComparableAttributes(), fn ($one) => array_filter($theirs->getItems(), fn ($item) => ! in_array($item->getData($one->getAttributeCode()), [null, ''], true))));
    $codes = array_map(fn ($id) => $theirs->getComparableAttributes()[$id]->getAttributeCode(), $codes);
    sort($ours);
    sort($codes);
    $check('Magento compares the same products by the same attributes '.json_encode([$ours, $codes]), $skus === ['24-MB04', 'MH01'] && $ours === $codes);
    Laragento\Modules\Newsletter::make()->subscribe($customer);
    $subscriber = fn () => $magento->create(Magento\Newsletter\Model\Subscriber::class)->loadByCustomer($customer->entity_id, 1);
    $check('Magento sees the subscriber', $subscriber()->isSubscribed() && $subscriber()->getEmail() === $customer->email);
    $subscriber()->unsubscribe();
    $check('and unsubscribes', ! Laragento\Modules\Newsletter::make()->isSubscribed($customer));

    // sitemap.xml: the same addresses, dates and pictures
    $sitemap = function (string $class): array {
        $list = [];
        foreach ($GLOBALS['magento']->create('Magento\\Sitemap\\Model\\ResourceModel\\'.$class)->getCollection(1) as $one) {
            $list[$one->getUrl()] = [substr((string) $one->getUpdatedAt(), 0, 10), $one->getImages() ? count($one->getImages()->getCollection()) : 0];
        }
        ksort($list);

        return $list;
    };
    foreach (['pages' => 'Cms\\Page', 'categories' => 'Catalog\\Category', 'products-1' => 'Catalog\\Product'] as $part => $class) {
        $ours = [];
        foreach (Laragento\Modules\Sitemap::make()->urls($part, 1) as $one) {
            if ($one['url'] !== '') { // the home page is added by another class of Magento
                $ours[$one['url']] = [(string) $one['changed'], count($one['images'])];
            }
        }
        ksort($ours);
        $theirs = $sitemap($class);
        $different = array_filter(array_keys($ours + $theirs), fn ($url) => ($ours[$url] ?? null) !== ($theirs[$url] ?? null));
        $check('sitemap: '.count($theirs)." {$part} as in Magento ".json_encode(array_map(fn ($url) => [$url, $ours[$url] ?? null, $theirs[$url] ?? null],
            array_slice(array_values($different), 0, 5))), $theirs !== [] && $different === []);
    }

    // reports
    $today = Reports::make()->sales()->last();
    $check('the order is in the report of today', $today['period'] === Settings::make()->now()->format('Y-m-d') && $today['total'] >= (float) $order->getBaseGrandTotal());
} finally {
    while ($adapter->getTransactionLevel() > 0) {
        $adapter->rollBack();
    }
}
$check('nothing is left in the shop', CustomerEntity::where('email', 'laragento-module@example.com')->doesntExist());
