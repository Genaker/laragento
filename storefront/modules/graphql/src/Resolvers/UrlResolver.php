<?php

namespace Laragento\GraphQl\Resolvers;

use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\Context;
use Laragento\GraphQl\Data\Rewrites;
use Laragento\GraphQl\GraphQlException;
use Laragento\GraphQl\Resolver;
use Laragento\GraphQl\Uid;
use Laragento\Modules\Settings;

class UrlResolver implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        $found = $this->find($args['url'], $context->store());

        return $found === null ? null : [
            'id' => $found['id'], 'entity_uid' => Uid::of($found['id']), 'canonical_url' => $found['path'], 'relative_url' => $found['path'],
            'redirectCode' => $found['code'], 'type' => $found['type'],
        ];
    }

    /** @return array{type: string, id: int, path: string, code: int}|null */
    public function find(string $url, int $store): ?array
    {
        if ($url === '') {
            throw new GraphQlException('"url" argument should be specified and not empty');
        }
        // also a whole address, with the domain and what is after "?"
        $path = ltrim((string) (parse_url($url, PHP_URL_PATH) ?? parse_url('/'.ltrim($url, '/'), PHP_URL_PATH)), '/');
        if ($path === '') {
            // the setting is "home|2" when several pages have this address
            $path = explode('|', (string) Settings::make()->get('web/default/cms_home_page', 'home', $store))[0];
        }
        $found = Rewrites::make()->address($path, $store);

        return $found === null ? null : ['type' => strtoupper(str_replace('-', '_', $found['type']))] + $found;
    }
}
