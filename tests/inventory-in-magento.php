<?php

/**
 * Multi-Source Inventory: Laragento sells the same products as Magento when a website has its own stock with a few sources.
 *
 * php vendor/genaker/laragento/tests/inventory-in-magento.php, in the folder of a shop for tests: IT CHANGES THE STOCK OF THE SHOP and leaves
 * it so, because an index of Magento cannot be made inside of a transaction. Therefore it needs LARAGENTO_TEST_SHOP=1.
 */

use Laragento\DB;
use Laragento\Modules\Carts;
use Laragento\Modules\Categories;
use Laragento\Modules\Checkout;
use Laragento\Modules\Inventory;
use Laragento\Modules\Orders;
use Laragento\Modules\Stock;
use Magento\Framework\App\Bootstrap;
use Magento\InventorySalesApi\Api\AreProductsSalableInterface;
use Magento\InventorySalesApi\Api\GetProductSalableQtyInterface;
use Magento\InventorySalesApi\Api\IsProductSalableForRequestedQtyInterface;

getenv('LARAGENTO_TEST_SHOP') || exit("This changes the stock of the shop. For a shop of tests set LARAGENTO_TEST_SHOP=1\n");
error_reporting(E_ALL);
ob_start();
require getcwd().'/app/bootstrap.php';
$check = function (string $what, bool $isRight): void {
    echo $isRight ? 'ok    ' : 'WRONG ', $what, "\n";
    $isRight || exit(1);
};
$magento = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$magento->get(Magento\Framework\App\State::class)->setAreaCode('adminhtml');
if (! $magento->get(Magento\Framework\Module\Manager::class)->isEnabled('Magento_InventorySales')) {
    exit("ok    this shop has no Multi-Source Inventory\n");
}
$adapter = $magento->get(Magento\Framework\App\ResourceConnection::class)->getConnection();
DB::connectMagento(BP);

// two warehouses that sell, and one that is closed
$stockId = (int) $adapter->fetchOne("select stock_id from inventory_stock where name = 'Laragento test'");
$stocks = $magento->get(Magento\InventoryApi\Api\StockRepositoryInterface::class);
$stock = $stockId ? $stocks->get($stockId) : $magento->create(Magento\InventoryApi\Api\Data\StockInterface::class);
$stock->setName('Laragento test');
$stockId = (int) $stocks->save($stock);
// a stock that is saved in the admin panel gets its index at once
$name = $magento->create(Magento\InventoryMultiDimensionalIndexerApi\Model\IndexNameBuilder::class)->setIndexId('inventory')
    ->addDimension('stock_', (string) $stockId)->setAlias(Magento\InventoryMultiDimensionalIndexerApi\Model\Alias::ALIAS_MAIN)->build();
$structure = $magento->get(Magento\InventoryMultiDimensionalIndexerApi\Model\IndexStructureInterface::class);
$structure->isExist($name, 'default') || $structure->create($name, 'default');
$sources = ['lg_east' => 1, 'lg_west' => 1, 'lg_closed' => 0];
$adapter->delete('inventory_source_item', ['source_code in (?)' => array_keys($sources)]);
$adapter->delete('inventory_source_stock_link', ['stock_id = ?' => $stockId]);
foreach ($sources as $code => $isEnabled) {
    $adapter->insertOnDuplicate('inventory_source', ['source_code' => $code, 'name' => $code, 'enabled' => $isEnabled, 'country_id' => 'US', 'postcode' => '10001'], ['enabled']);
    $adapter->insert('inventory_source_stock_link', ['stock_id' => $stockId, 'source_code' => $code, 'priority' => 1]);
}
$website = $adapter->fetchOne('select code from store_website where website_id = 1');
$adapter->delete('inventory_stock_sales_channel', ['type = ?' => 'website', 'code = ?' => $website]);
$adapter->insert('inventory_stock_sales_channel', ['type' => 'website', 'code' => $website, 'stock_id' => $stockId]);
$adapter->delete('inventory_reservation', ['stock_id = ?' => $stockId]);

// the quantities are different, and always the same ones: in one warehouse, in both, in none, "Out of Stock", nobody counts, in advance
$products = $adapter->fetchAll("select entity_id, sku, type_id from catalog_product_entity order by entity_id");
$items = $reservations = [];
foreach ($products as $number => ['entity_id' => $id, 'sku' => $sku, 'type_id' => $type]) {
    if (! in_array($type, ['simple', 'virtual', 'downloadable'], true)) {
        continue;
    }
    $chance = crc32($sku) % 10;
    foreach (['lg_east' => $chance < 6, 'lg_west' => $chance > 3 && $chance < 8, 'lg_closed' => $chance > 7] as $code => $isThere) {
        if ($isThere) {
            $items[] = ['source_code' => $code, 'sku' => $sku, 'quantity' => crc32($code.$sku) % 7, 'status' => crc32($sku.$code) % 5 ? 1 : 0];
        }
    }
    if ($chance % 3 === 0) {
        $reservations[] = ['stock_id' => $stockId, 'sku' => $sku, 'quantity' => -(crc32("r{$sku}") % 4), 'metadata' => null];
    }
    $adapter->update('cataloginventory_stock_item', match (crc32("s{$sku}") % 12) {
        0 => ['use_config_manage_stock' => 0, 'manage_stock' => 0],
        1 => ['use_config_backorders' => 0, 'backorders' => 1],
        2 => ['use_config_min_qty' => 0, 'min_qty' => 2],
        default => ['use_config_manage_stock' => 1, 'use_config_backorders' => 1, 'use_config_min_qty' => 1],
    }, ['product_id = ?' => $id]);
}
foreach (array_chunk($items, 500) as $rows) {
    $adapter->insertMultiple('inventory_source_item', $rows);
}
foreach (array_chunk($reservations, 500) as $rows) {
    $adapter->insertMultiple('inventory_reservation', $rows);
}
$magento->get(Magento\Framework\App\CacheInterface::class)->clean();
$index = $magento->get(Magento\InventoryIndexer\Indexer\InventoryIndexer::class);
$index->executeFull();
$storeId = (int) $adapter->fetchOne('select store_id from store where website_id = 1 order by store_id');
$check("the website sells from stock {$stockId}", Inventory::make()->stockOf($storeId) === $stockId);

// every simple product
$simple = array_column(array_filter($products, fn ($one) => in_array($one['type_id'], ['simple', 'virtual', 'downloadable'], true)), 'sku', 'entity_id');
$salable = fn (array $skus) => array_column(array_map(
    fn ($one) => [$one->getSku(), $one->isSalable()], $magento->get(AreProductsSalableInterface::class)->execute(array_map('strval', array_values($skus)), $stockId)
), 1, 0);
$theirs = array_filter($salable($simple));
$ours = array_flip(array_intersect_key($simple, array_flip(Stock::make()->sellable(array_keys($simple), $storeId))));
$different = [...array_diff_key($theirs, $ours), ...array_diff_key($ours, $theirs)];
$check(count($ours).' of '.count($simple).' products can be bought, as in Magento '.json_encode(array_slice(array_keys($different), 0, 5)), $different === [] && count($ours) > 100);

$quantity = $magento->get(GetProductSalableQtyInterface::class);
$enough = $magento->get(IsProductSalableForRequestedQtyInterface::class);
$wrong = [];
foreach (array_slice($simple, 0, 400, true) as $id => $sku) {
    $available = Stock::make()->available($id, $storeId);
    if ($available !== null && isset($theirs[$sku]) && $available !== (float) $quantity->execute((string) $sku, $stockId)) {
        $wrong[] = "{$sku}: {$available}";
    }
    foreach ([1.0, 4.0, 9.0] as $qty) {
        if ((Stock::make()->check($id, $qty, 0, $storeId) === null) !== $enough->execute((string) $sku, $stockId, $qty)->isSalable()) {
            $wrong[] = "{$sku} x {$qty}: ".Stock::make()->check($id, $qty, 0, $storeId);
        }
    }
}
$check('the same quantities can be bought '.json_encode(array_slice($wrong, 0, 5)), $wrong === []);

// configurable products, and the lists of products
$parents = array_column(array_filter($products, fn ($one) => $one['type_id'] === 'configurable'), 'sku', 'entity_id');
$rows = $adapter->fetchPairs("select sku, is_salable from inventory_stock_{$stockId}");
$ours = array_flip(Stock::make()->sellable(array_keys($parents), $storeId));
$index = array_filter($parents, fn ($sku, $id) => (bool) ($rows[$sku] ?? 0) !== isset($ours[$id]), ARRAY_FILTER_USE_BOTH);
// a reservation can take the last one, and then the index of Magento is late
$check(count($ours).' of '.count($parents).' configurable products '.json_encode(array_slice($index, 0, 5)), count($index) <= 2);
$list = Categories::make()->products(14, store: $storeId, perPage: 200)['items'];
$check(count($list).' products in a category, all of them in the index', $list && array_filter($list, fn ($one) => ! ($rows[$one['sku']] ?? 0)) === []);

// every warehouse by itself
$wrong = [];
$bySource = Stock::make()->sources(array_slice(array_keys($simple), 0, 400), $storeId);
$total = Inventory::make()->quantities(array_keys($bySource), $stockId);
foreach ($bySource as $id => $sources) {
    if (abs(array_sum(array_column($sources, 'qty')) - ($total[$id] ?? 0)) > 0.0001) {
        $wrong[] = $simple[$id];
    }
}
$codes = array_unique(array_merge(...array_map(fn ($one) => array_column($one, 'code'), array_values($bySource))));
sort($codes);
$check('quantities of the warehouses '.implode(', ', $codes).' make the total '.json_encode(array_slice($wrong, 0, 5)), $wrong === [] && $codes === ['lg_east', 'lg_west']);

// the last ones are sold, then the order is canceled
$sku = (string) current(array_filter(array_keys($theirs), fn ($sku) => str_starts_with($sku, '24-') && Stock::make()->available((string) $sku, $storeId) > 0));
$left = Stock::make()->available($sku, $storeId);
$cart = Carts::make()->create(null, $storeId);
Carts::make()->add($cart, $sku, $left);
$address = ['firstname' => 'Anna', 'lastname' => 'Bond', 'street' => '1 Main St', 'telephone' => '555-1234', 'country_id' => 'US', 'region_id' => 12, 'postcode' => '90001', 'city' => 'Los Angeles'];
$number = Checkout::make()->place($cart->refresh(), 'msi@example.com', $address, 'flatrate_flatrate', 'checkmo');
$inIndex = fn () => (int) $adapter->fetchOne("select is_salable from inventory_stock_{$stockId} where sku = ?", [$sku]);
$check("{$left} of {$sku} are sold in order {$number}, nothing is left", Stock::make()->available($sku, $storeId) === 0.0 && $salable([$sku]) === [$sku => false] && $inIndex() === 0);
Orders::make()->cancel($number);
$check('and after it is canceled they are back', Stock::make()->available($sku, $storeId) === $left && $salable([$sku]) === [$sku => true] && $inIndex() === 1);
echo "Multi-Source Inventory works as in Magento\n";
