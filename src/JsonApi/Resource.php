<?php

namespace Laragento\JsonApi;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiRequest;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;
use Illuminate\Support\Collection;

/**
 * One object of a JSON:API document, made with the resources of Laravel. Laravel takes the relationships from models only, and
 * the answers of the modules are arrays: ['type', 'id', 'attributes', 'relationships' => [name => one or a list of the same, or null]]
 */
class Resource extends JsonApiResource
{
    /** @var bool the options of a product are kept by their IDs */
    public $preserveKeys = true;

    public function toType(Request $request)
    {
        return $this->resource['type'];
    }

    public function toId(Request $request)
    {
        return (string) $this->resource['id'];
    }

    public function toAttributes(Request $request)
    {
        return $this->resource['attributes'] ?? [];
    }

    protected function resolveResourceRelationshipIdentifiers(JsonApiRequest $request): array
    {
        $name = fn (array $one) => ['type' => $one['type'], 'id' => (string) $one['id']];

        return array_map(fn ($related) => ['data' => match (true) {
            $related === null => null,
            array_is_list($related) => array_map($name, $related),
            default => $name($related),
        }], $this->resource['relationships'] ?? []);
    }

    public function resolveIncludedResourceObjects(JsonApiRequest $request): Collection
    {
        $found = [];
        foreach ($this->resource['relationships'] ?? [] as $related) {
            foreach ($related === null || array_is_list($related) ? $related ?? [] : [$related] as $one) {
                $resource = new static($one);
                $found[] = $resource->resolveResourceObject($request) + ['_uniqueKey' => "{$one['type']}:{$one['id']}"];
                array_push($found, ...$resource->resolveIncludedResourceObjects($request)->all());
            }
        }

        return new Collection($found);
    }
}
