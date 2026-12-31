<?php

namespace Laragento\GraphQl\Data;

use Laragento\Modules\Module;

/** Where an address of the shop leads */
class Rewrites extends Module
{
    /** @return array{type: string, id: int, path: string, code: int}|null where this address leads, after all its redirects */
    public function address(string $path, int $storeId): ?array
    {
        $code = 0;
        $row = $this->rewrite('request_path', $path, $storeId) ?? $this->rewrite('target_path', $path, $storeId);
        // a circle of redirects must have an end
        for ($step = 0; $row && $row->redirect_type && $step < 10; $step++) {
            $code = $code ?: (int) $row->redirect_type;
            $next = $this->rewrite('request_path', $row->target_path, $storeId) ?? $this->rewrite('target_path', $row->target_path, $storeId);
            if (! $next || $next->url_rewrite_id === $row->url_rewrite_id) {
                break;
            }
            $row = $next;
        }
        if (! $row || ! in_array($row->entity_type, ['product', 'category', 'cms-page'], true)) {
            return null;
        }

        return ['type' => $row->entity_type, 'id' => (int) $row->entity_id, 'path' => $row->request_path, 'code' => $code];
    }

    private function rewrite(string $column, string $path, int $storeId): ?object
    {
        return $this->table('url_rewrite')->where('store_id', $storeId)->where($column, $path)->orderBy('redirect_type')->orderBy('url_rewrite_id')->first();
    }

    /** @param int[] $products @return array<int, array> product => its addresses, with the category when it is in the address */
    public function rewrites(array $products, int $storeId): array
    {
        $found = [];
        foreach ($this->table('url_rewrite')->where('entity_type', 'product')->whereIntegerInRaw('entity_id', $products)->where('store_id', $storeId)
            ->where('redirect_type', 0)->orderBy('url_rewrite_id')->get(['entity_id', 'request_path', 'target_path']) as $row) {
            // catalog/product/view/id/5/category/12
            $parts = array_chunk(array_slice(explode('/', trim($row->target_path, '/')), 3), 2);
            $found[(int) $row->entity_id][] = [
                'url' => $row->request_path, 'parameters' => array_map(fn ($part) => ['name' => $part[0], 'value' => $part[1]], array_filter($parts, fn ($part) => count($part) === 2)),
            ];
        }

        return $found;
    }
}
