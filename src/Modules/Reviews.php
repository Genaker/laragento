<?php

namespace Laragento\Modules;

use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CustomerEntity;

/**
 * Reviews::list('24-MB01') is what the page of a product shows, Reviews::add() is its form.
 * As in Magento, a new review is seen in the shop after it is approved in Marketing > User Content > Reviews.
 */
class Reviews extends Module
{
    private const APPROVED = 1;
    private const PENDING = 2;

    /**
     * @return array{items: array, total: int, page: int, pages: int, summary: array}
     */
    public static function list(
        int|string|CatalogProductEntity $product, int $page = 1, int $perPage = 10, int|string|null $store = null
    ): array {
        if ($perPage < 1 || $perPage > 100) {
            throw new ModuleException('A page has from 1 to 100 reviews');
        }
        $id = static::productId($product);
        $storeId = static::storeId($store);
        $query = static::table('review as r')->join('review_detail as d', 'd.review_id', '=', 'r.review_id')
            ->join('review_store as s', 's.review_id', '=', 'r.review_id')
            ->where('r.entity_id', static::typeId())->where('r.entity_pk_value', $id)
            ->where('r.status_id', self::APPROVED)->where('s.store_id', $storeId);
        $total = $query->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $rows = $query->orderByDesc('r.created_at')->orderByDesc('r.review_id')->forPage($page, $perPage)
            ->get(['r.review_id', 'r.created_at', 'd.title', 'd.detail', 'd.nickname']);
        $names = array_column(static::ratings($storeId), 'label', 'id');
        $votes = static::table('rating_option_vote')->whereIntegerInRaw('review_id', $rows->pluck('review_id')->all())
            ->orderBy('rating_id')->get(['review_id', 'rating_id', 'value'])->groupBy('review_id');

        return [
            'items' => $rows->map(fn ($row) => [
                'id' => (int) $row->review_id,
                'title' => $row->title,
                'text' => $row->detail,
                'nickname' => $row->nickname,
                'date' => substr($row->created_at, 0, 10),
                'ratings' => ($votes[$row->review_id] ?? collect())->filter(fn ($vote) => isset($names[$vote->rating_id]))
                    ->map(fn ($vote) => ['label' => $names[$vote->rating_id], 'stars' => (int) $vote->value])->values()->all(),
            ])->all(),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'summary' => static::summary($id, $storeId),
        ];
    }

    /** @return array{count: int, percent: int} percent is 100 for five stars */
    public static function summary(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = static::productId($product);

        return static::summaries([$id], $store)[$id];
    }

    /** @return array ID of the product => the same as summary(), for a list of products */
    public static function summaries(array $ids, int|string|null $store = null): array
    {
        $rows = static::table('review_entity_summary')->whereIntegerInRaw('entity_pk_value', $ids)
            ->where('entity_type', static::typeId())->where('store_id', static::storeId($store))
            ->get(['entity_pk_value', 'reviews_count', 'rating_summary'])->keyBy('entity_pk_value');
        $summaries = [];
        foreach ($ids as $id) {
            $summaries[$id] = [
                'count' => (int) ($rows[$id]->reviews_count ?? 0), 'percent' => (int) ($rows[$id]->rating_summary ?? 0),
            ];
        }

        return $summaries;
    }

    /**
     * What a visitor gives stars to
     *
     * @return array of ['id', 'code', 'label']
     */
    public static function ratings(int|string|null $store = null): array
    {
        $storeId = static::storeId($store);

        return static::table('rating as r')->join('rating_store as s', 's.rating_id', '=', 'r.rating_id')
            ->leftJoin('rating_title as t', fn ($join) => $join->on('t.rating_id', '=', 'r.rating_id')->where('t.store_id', $storeId))
            ->where('r.entity_id', static::typeId('rating_entity'))->where('r.is_active', 1)->where('s.store_id', $storeId)
            ->orderBy('r.position')->orderBy('r.rating_id')->get(['r.rating_id', 'r.rating_code', 't.value'])
            ->map(fn ($row) => [
                'id' => (int) $row->rating_id, 'code' => $row->rating_code, 'label' => $row->value ?: $row->rating_code,
            ])->all();
    }

    /**
     * Reviews::add('24-MB01', 'Great bag', 'It is light.', 'Anna', ['Rating' => 5], $customer)
     *
     * @param array $stars code of the rating => from 1 to 5
     * @return int ID of the review, which waits for an approval
     */
    public static function add(
        int|string|CatalogProductEntity $product, string $title, string $text, string $nickname,
        array $stars = [], ?CustomerEntity $customer = null, int|string|null $store = null
    ): int {
        $storeId = static::storeId($store);
        if (! Settings::isOn('catalog/review/active', $storeId)) {
            throw new ModuleException('Reviews are switched off in this shop');
        }
        if (! $customer && ! Settings::isOn('catalog/review/allow_guest', $storeId)) {
            throw new ModuleException('Log in to write a review');
        }
        foreach (['title' => [$title, 255], 'text' => [$text, 65535], 'nickname' => [$nickname, 128]] as $field => [$value, $length]) {
            if (trim($value) === '' || strlen($value) > $length) {
                throw new ModuleException("The {$field} of the review is empty or too long");
            }
        }
        $id = Products::get($product, 0, $storeId)['id'] ?? throw new ModuleException('There is no such product in the shop');
        $votes = static::options($stars, $storeId);

        // the average of the product does not change here: Magento counts it when the review is approved
        return static::db()->transaction(function () use ($id, $title, $text, $nickname, $votes, $customer, $storeId) {
            $reviewId = static::table('review')->insertGetId([
                'created_at' => gmdate('Y-m-d H:i:s'), 'entity_id' => static::typeId(), 'entity_pk_value' => $id,
                'status_id' => self::PENDING,
            ], 'review_id');
            static::table('review_detail')->insert([
                'review_id' => $reviewId, 'store_id' => $storeId, 'title' => trim($title), 'detail' => trim($text),
                'nickname' => trim($nickname), 'customer_id' => $customer?->entity_id,
            ]);
            static::table('review_store')->insert([
                ['review_id' => $reviewId, 'store_id' => 0], ['review_id' => $reviewId, 'store_id' => $storeId],
            ]);
            foreach ($votes as $vote) {
                static::table('rating_option_vote')->insert([
                    'option_id' => $vote->option_id, 'rating_id' => $vote->rating_id, 'review_id' => $reviewId,
                    'entity_pk_value' => $id, 'customer_id' => $customer?->entity_id,
                    'value' => $vote->value, 'percent' => $vote->value * 20, 'remote_ip' => '', 'remote_ip_long' => 0,
                ]);
            }

            return $reviewId;
        });
    }

    private static function options(array $stars, int $storeId): array
    {
        $ratings = array_column(static::ratings($storeId), 'id', 'code');
        $votes = [];
        foreach ($stars as $code => $value) {
            $votes[] = static::table('rating_option')->where('rating_id', $ratings[$code] ?? 0)->where('value', (int) $value)
                ->first(['option_id', 'rating_id', 'value'])
                ?? throw new ModuleException("The rating \"{$code}\" is from 1 to 5 stars, the shop has: ".implode(', ', array_keys($ratings)));
        }

        return $votes;
    }

    private static function typeId(string $table = 'review_entity'): int
    {
        return (int) static::table($table)->where('entity_code', 'product')->value('entity_id');
    }
}
