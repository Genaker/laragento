<?php

/**
 * Checks Laragento inside a Magento shop where it is installed with Composer:
 * php vendor/genaker/laragento/tests/magento.php, in the folder of the shop
 */

use Laragento\DB;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CatalogProductWebsite;
use Laragento\Models\EavAttribute;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Bootstrap;

error_reporting(E_ALL);
// Magento sets cookies when a customer logs in, so nothing may be sent before the end
ob_start();
require getcwd().'/app/bootstrap.php';

$check = function (string $what, bool $isRight): void {
    echo $isRight ? 'ok    ' : 'WRONG ', $what, "\n";
    $isRight || exit(1);
};
$check('the demo application stays out of the shop', ! class_exists(App\Http\Controllers\HomeController::class));

// Magento reads first, so its own connection is open
$magento = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$magento->get(Magento\Framework\App\State::class)->setAreaCode('frontend');
$products = $magento->get(CollectionFactory::class)->create()->addAttributeToSelect('name')->setPageSize(20);
$expected = [];
foreach ($products as $product) {
    $expected[$product->getSku()] = $product->getName();
}
$check(count($expected).' products from Magento', count($expected) === 20);

// a connection of its own, to look from outside
$other = DB::connect(DB::paramsOfMagento(BP))->getConnection();
$isPostgres = $other->getDriverName() === 'pgsql';
$idOfConnection = $isPostgres ? 'select pg_backend_pid() as id' : 'select connection_id() as id';

DB::connectMagento(BP);
$adapter = $magento->get(Magento\Framework\App\ResourceConnection::class)->getConnection();
$connection = CatalogProductEntity::query()->getConnection();
$check('the connection of Magento is used', $connection->getPdo() === $adapter->getConnection()
    && $connection->selectOne($idOfConnection)->id == $adapter->fetchOne($idOfConnection)
    && $connection->selectOne($idOfConnection)->id != $other->selectOne($idOfConnection)->id);
$nameId = EavAttribute::where('entity_type_id', 4)->where('attribute_code', 'name')->value('attribute_id');
$names = CatalogProductEntity::with('catalog_product_entity_varchars')
    ->whereIn('sku', array_map('strval', array_keys($expected)))->get()
    ->mapWithKeys(fn ($product) => [
        $product->sku => $product->catalog_product_entity_varchars
            ->where('attribute_id', $nameId)->firstWhere('store_id', 0)->value,
    ])->all();
ksort($names);
ksort($expected);
$check('the same products from Laragento', $names === $expected);

// every product, with the values of a store and the texts of the options
$adapter->beginTransaction();
$some = CatalogProductEntity::whereAttribute('color', '>', 0)->firstOrFail();
$adapter->insertOnDuplicate('catalog_product_entity_varchar', [
    'attribute_id' => $nameId, 'store_id' => 1, 'entity_id' => $some->entity_id, 'value' => 'Name of the store',
], ['value']);
$collection = $magento->get(CollectionFactory::class)->create()->setStoreId(1)->addAttributeToSelect(['name', 'price', 'color', 'status']);
$expected = [];
foreach ($collection as $product) {
    $expected[$product->getId()] = [
        $product->getSku(), $product->getName(), $product->getData('price') === null ? null : (float) $product->getData('price'),
        (int) $product->getStatus(), $product->getColor() ? (string) $product->getAttributeText('color') : null,
    ];
}
$start = microtime(true);
$found = CatalogProductEntity::forStore(1)->selectAttributes(['name', 'price', 'status'])->selectLabels(['color'])->get()
    ->mapWithKeys(fn ($product) => [
        $product->entity_id => [$product->sku, $product->name, $product->price, $product->status, $product->color_label],
    ])->all();
$time = round((microtime(true) - $start) * 1000);
ksort($expected);
ksort($found);
$check('attributes of '.count($found)." products as in Magento, {$time} ms", count($found) > 100 && $found === $expected
    && $found[$some->entity_id][1] === 'Name of the store');
$adapter->rollBack();

require __DIR__.'/modules-in-magento.php';
require __DIR__.'/checkout-in-magento.php';
require __DIR__.'/payments-in-magento.php';

$count = fn ($connection) => $connection->table('catalog_product_entity')->where('sku', 'laragento-magento')->count();
$adapter->beginTransaction();
$product = CatalogProductEntity::create(['sku' => 'laragento-magento', 'type_id' => 'simple', 'attribute_set_id' => 4]);
CatalogProductWebsite::create(['product_id' => $product->entity_id, 'website_id' => 1])->delete();
$check('a product is written', $count($connection) === 1);
$check('Magento sees it before it is saved', $magento->get(CollectionFactory::class)->create()
    ->addFieldToFilter('sku', 'laragento-magento')->getSize() === 1 && $count($other) === 0);
$connection->transaction(fn () => $product->update(['type_id' => 'virtual']));
$check('a transaction inside the one of Magento does not save it', $adapter->getTransactionLevel() === 1 && $count($other) === 0);
$adapter->rollBack();
$check('Magento takes it back', $count($connection) === 0 && $connection->transactionLevel() === 0);

$kill = function () use ($other, $adapter, $idOfConnection, $isPostgres): void {
    $id = (int) $adapter->fetchOne($idOfConnection);
    $other->unprepared($isPostgres ? "select pg_terminate_backend($id)" : "kill $id");
    usleep(200000);
};
$kill();
$check('a lost connection is opened again', $count($connection) === 0 && $connection->getPdo() === $adapter->getConnection());
$adapter->beginTransaction();
$kill();
$isStopped = false;
try {
    $count($connection);
} catch (Illuminate\Database\QueryException $e) {
    $isStopped = true;
}
$check('but not in the middle of a transaction', $isStopped);
$adapter->closeConnection();
// Magento still counts the lost transaction, so it gets one to roll back
$adapter->getConnection()->beginTransaction();
$adapter->rollBack();
$check('Magento opens another connection, and Laragento follows', $count($connection) === 0
    && $connection->selectOne($idOfConnection)->id == $adapter->fetchOne($idOfConnection));

$check('and Magento still works', $magento->get(CollectionFactory::class)->create()->getSize() > 20);
