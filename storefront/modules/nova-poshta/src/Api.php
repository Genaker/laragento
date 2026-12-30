<?php

namespace Laragento\NovaPoshta;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laragento\Modules\ModuleException;

/** The cities and the branches from the API of Nova Poshta, https://developers.novaposhta.ua. What is found is kept in the cache of Laravel for a day: the lists change rarely */
class Api
{
    /** @return array<int, array{ref: string, name: string}> the cities and villages by the first letters of the name; ref is the city of the delivery */
    public function cities(string $name): array
    {
        $name = mb_strtolower(trim($name));
        if (mb_strlen($name) < 2) {
            return [];
        }

        return Cache::remember('nova-poshta:cities:'.md5($name), now()->addDay(), function () use ($name) {
            $found = $this->ask('searchSettlements', ['CityName' => $name, 'Limit' => '15', 'Page' => '1'])[0]['Addresses'] ?? [];

            return array_values(array_map(fn (array $one) => ['ref' => (string) $one['DeliveryCity'], 'name' => (string) $one['Present']],
                array_filter($found, fn (array $one) => ($one['DeliveryCity'] ?? '') !== '' && (int) ($one['Warehouses'] ?? 0) > 0)));
        });
    }

    /**
     * The working branches and parcel lockers by a number or a part of the address: of a city, or of the whole country when no city is given
     *
     * @return array<int, array{ref: string, name: string, city: string}>
     */
    public function branches(string $city = '', string $text = ''): array
    {
        $text = mb_strtolower(mb_substr(trim($text), 0, 50));
        $city = $this->isRef($city) ? $city : '';
        // the whole country only with something to look for
        if ($city === '' && mb_strlen($text) < 2) {
            return [];
        }

        return Cache::remember('nova-poshta:branches:'.md5("{$city}|{$text}"), now()->addDay(), fn () => array_values(array_map(
            fn (array $one) => ['ref' => (string) $one['Ref'], 'name' => (string) $one['Description'], 'city' => (string) ($one['CityDescription'] ?? '')],
            array_filter($this->ask('getWarehouses', array_filter(['CityRef' => $city, 'FindByString' => $text]) + ['Limit' => '50', 'Page' => '1']), $this->isOffered(...))
        )));
    }

    /** @return array{ref: string, name: string, city: string, postcode: string}|null a branch that customers can choose, by its ID */
    public function branch(string $ref): ?array
    {
        if (! $this->isRef($ref)) {
            return null;
        }

        return Cache::remember("nova-poshta:branch:{$ref}", now()->addDay(), function () use ($ref) {
            $one = $this->ask('getWarehouses', ['Ref' => $ref, 'Limit' => '1'])[0] ?? null;

            return $one && $this->isOffered($one) ? ['ref' => (string) $one['Ref'], 'name' => (string) $one['Description'],
                'city' => (string) ($one['CityDescription'] ?? ''), 'postcode' => (string) ($one['PostalCodeUA'] ?? '')] : null;
        });
    }

    protected function isOffered(array $one): bool
    {
        $type = ($one['CategoryOfWarehouse'] ?? '') === 'Postomat' ? 'postomat' : 'branch';

        return ($one['WarehouseStatus'] ?? 'Working') === 'Working' && in_array($type, config('nova_poshta.types'), true);
    }

    /** The IDs of Nova Poshta look like "db5c88f5-391c-11dd-90d9-001a92567626" */
    protected function isRef(string $ref): bool
    {
        return (bool) preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i', $ref);
    }

    protected function ask(string $method, array $properties): array
    {
        try {
            $answer = Http::timeout(8)->connectTimeout(4)->asJson()->post(config('nova_poshta.url'), [
                'apiKey' => config('nova_poshta.key'), 'modelName' => 'AddressGeneral', 'calledMethod' => $method, 'methodProperties' => $properties,
            ]);
        } catch (\Throwable $e) {
            report($e);
            $answer = null;
        }
        if (! $answer?->successful() || ! $answer->json('success')) {
            // nothing is kept in the cache: the next request asks again
            throw new ModuleException(__('Nova Poshta does not answer now. Try again in a minute, or choose another delivery.'));
        }

        return (array) $answer->json('data');
    }
}
