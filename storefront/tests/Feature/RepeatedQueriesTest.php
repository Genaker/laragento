<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\ExpectationFailedException;
use Tests\RepeatedQueries;
use Tests\TestCase;

class RepeatedQueriesTest extends TestCase
{
    use RepeatedQueries;

    #[TestWith(['/women/tops-women.html'])]
    #[TestWith(['/gear.html'])]
    #[TestWith(['/catalogsearch/result?q=yoga'])]
    #[TestWith(['/chaz-kangeroo-hoodie.html'])]
    #[TestWith(['/api/categories/21/products'])]
    #[TestWith(['/api/search?q=yoga'])]
    #[TestWith(['/api/products/sku/MH01?include=all'])]
    public function test_a_page_does_not_ask_for_each_product(string $address): void
    {
        $this->assertNoRepeatedQueries(fn () => $this->get($address)->assertOk());
    }

    public function test_a_repeated_query_is_found(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->assertNoRepeatedQueries(fn () => array_map(fn ($id) => DB::table('catalog_product_entity')->where('entity_id', $id)->value('sku'), range(1, 5)));
    }
}
