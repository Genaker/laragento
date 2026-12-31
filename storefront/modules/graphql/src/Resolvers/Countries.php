<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Directory;
use Laragento\GraphQl\Resolver;
use Laragento\Modules\Addresses;

class Countries implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        return array_values($this->all($context));
    }

    /** @return array<string, array> code => the country with its regions */
    public function all(Context $context): array
    {
        $iso3 = Directory::make()->countries();
        $codes = Directory::make()->regionCodes();
        $found = [];
        $countries = Addresses::make()->countries($context->store());
        ksort($countries);
        foreach ($countries as $id => $country) {
            // a country that is not there any more has no name
            if ($country['name'] === '' || $country['name'] === $id) {
                continue;
            }
            $found[$id] = [
                'id' => $id, 'two_letter_abbreviation' => $id, 'three_letter_abbreviation' => $iso3[$id] ?? null, 'full_name_locale' => $country['name'],
                'full_name_english' => class_exists(\Locale::class) ? \Locale::getDisplayRegion("-{$id}", 'en_US') : $country['name'],
                'available_regions' => array_map(fn ($region, $name) => ['id' => $region, 'code' => $codes[$region] ?? null, 'name' => $name], array_keys($country['regions']), $country['regions']) ?: null,
            ];
        }

        return $found;
    }
}
