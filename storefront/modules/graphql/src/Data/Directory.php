<?php

namespace Laragento\GraphQl\Data;

use Laragento\Modules\Module;

/** Countries and their regions */
class Directory extends Module
{
    /** @return array<string, array{name: ?string, code: string, iso3: ?string}> */
    public function countries(): array
    {
        return $this->table('directory_country')->orderBy('country_id')->pluck('iso3_code', 'country_id')->all();
    }

    /** @return array<int, string> ID of a region => its code */
    public function regionCodes(): array
    {
        return $this->table('directory_country_region')->pluck('code', 'region_id')->all();
    }
}
