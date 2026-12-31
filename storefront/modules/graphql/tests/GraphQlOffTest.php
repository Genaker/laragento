<?php

namespace Tests\Feature;

use Tests\Enterprise;
use Tests\TestCase;

/** The module is installed, the feature is off: the address is not there */
class GraphQlOffTest extends TestCase
{
    use Enterprise;

    protected function features(): string
    {
        return '';
    }

    public function test_nothing_of_it_is_in_the_store(): void
    {
        $this->get('/graphql?query='.urlencode('{storeConfig{store_code}}'))->assertNotFound();
    }
}
