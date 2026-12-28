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

DB::connectMagento(BP);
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

$connection = CatalogProductEntity::query()->getConnection();
$connection->beginTransaction();
$product = CatalogProductEntity::create(['sku' => 'laragento-magento', 'type_id' => 'simple', 'attribute_set_id' => 4]);
CatalogProductWebsite::create(['product_id' => $product->entity_id, 'website_id' => 1])->delete();
$check('a product is written', CatalogProductEntity::where('sku', 'laragento-magento')->count() === 1);
$connection->rollBack();
$check('and Magento still works', $magento->get(CollectionFactory::class)->create()->getSize() > 20);
