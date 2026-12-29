<?php

// Laragento reads the index of Postgres Search (Genaker_PgSearch) and must find what Magento finds with it.
// Run it in the folder of a shop that has this search engine and a filled index: php vendor/genaker/laragento/tests/search-in-magento.php

use Laragento\DB;
use Laragento\Modules\Search;
use Magento\Framework\App\Bootstrap;

require getcwd().'/app/bootstrap.php';
$magento = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$magento->get(Magento\Framework\App\State::class)->setAreaCode('frontend');
$magento->get(Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore(1);
DB::connectMagento(BP);

$bad = 0;
$check = function (string $name, bool $isOk) use (&$bad) {
    $bad += $isOk ? 0 : 1;
    echo $isOk ? 'ok    ' : 'WRONG ', $name, "\n";
};
/** @return int[] the products on the pages of the search in Magento */
$inMagento = function (string $text) use ($magento): array {
    $layer = $magento->create(Magento\CatalogSearch\Model\ResourceModel\Fulltext\SearchCollection::class);
    $layer->addSearchFilter($text)->setVisibility([3, 4])->setPageSize(500);

    return array_map('intval', $layer->getColumnValues('entity_id'));
};

$check('the index of Postgres Search is read', Search::make()->engine(1) instanceof Laragento\Search\PostgresEngine);
foreach (['jacket', 'jackets', 'hoodie', 'yoga', 'bag', 'MB01', 'waterproof', 'purple', 'xyzzy'] as $word) {
    $ours = array_column(Search::make()->products($word, perPage: 200)['items'], 'id');
    $total = Search::make()->products($word)['total'];
    $theirs = $inMagento($word);
    $check("\"{$word}\": {$total} products, in Magento ".count($theirs), $total === count($theirs) && ! array_diff($ours, $theirs));
}
foreach (['yoga jacket', 'black hoodie', '24-MB01', "women's shorts"] as $text) {
    $ours = array_column(Search::make()->products($text, perPage: 200)['items'], 'id');
    // Magento finds the products with any of the words too, and shows them after the others
    $theirs = $inMagento($text);
    $check("\"{$text}\": ".count($ours).' of the '.count($theirs).' in Magento', $ours && ! array_diff($ours, $theirs));
}
exit($bad ? 1 : 0);
