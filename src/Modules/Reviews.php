<?php

namespace Laragento\Modules;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Laragento\Events\ReviewAdded;
use Laragento\Models\CatalogProductEntity;
use Laragento\Models\CustomerEntity;

/**
 * Reviews::make()->list('24-MB01') is what the page of a product shows, Reviews::add() is its form.
 * As in Magento, a new review is seen in the shop after it is approved in Marketing > User Content > Reviews.
 */
class Reviews extends Module
{
    private const APPROVED = 1;
    private const PENDING = 2;

    /** The tag of Magento for a changed rating */
    private const RATINGS = 'review_block';

    /**
     * The total is the number that Magento keeps ready in the summary, so many reviews are never counted, and a product without them
     * costs no query for a list.
     *
     * @param array{count: int, percent: int}|null $summary when the page knows it already, from "reviews" and "rating" of the product
     * @return array{items: array, total: int, page: int, pages: int, summary: array}
     */
    public function list(
        int|string|CatalogProductEntity $product, int $page = 1, int $perPage = 10, int|string|null $store = null, ?array $summary = null
    ): array {
        if ($perPage < 1 || $perPage > 100) {
            throw new ModuleException('A page has from 1 to 100 reviews');
        }
        $id = $this->productId($product);
        $storeId = $this->storeId($store);
        $summary ??= $this->summary($id, $storeId);
        $total = $summary['count'];
        $pages = max(1, (int) ceil($total / $perPage));
        $page = max(1, min($page, $pages));
        $rows = $total === 0 ? collect() : $this->newest([$id], $storeId)->forPage($page, $perPage)
            ->join('review_detail as d', 'd.review_id', '=', 'r.review_id')->get(self::TEXT);

        return ['items' => $this->withStars($rows, $storeId), 'total' => $total, 'page' => $page, 'pages' => $pages, 'summary' => $summary];
    }

    /**
     * The same page of the reviews of several products, with as many queries as for one
     *
     * @param int[] $ids
     * @return array<int, array> ID of the product => the same as list() gives
     */
    public function lists(array $ids, int $page = 1, int $perPage = 10, int|string|null $store = null): array
    {
        if ($perPage < 1 || $perPage > 100) {
            throw new ModuleException('A page has from 1 to 100 reviews');
        }
        $storeId = $this->storeId($store);
        $summaries = $this->summaries($ids, $storeId);
        $with = array_keys(array_filter($summaries, fn ($one) => $one['count'] > 0));
        $found = $wanted = [];
        $all = $with ? $this->newest($with, $storeId)->get(['r.entity_pk_value', 'r.review_id'])->groupBy('entity_pk_value') : collect();
        foreach ($summaries as $id => $summary) {
            $pages = max(1, (int) ceil($summary['count'] / $perPage));
            $current = max(1, min($page, $pages));
            $wanted[$id] = $all->get($id, collect())->forPage($current, $perPage)->pluck('review_id')->all();
            $found[$id] = ['items' => [], 'total' => $summary['count'], 'page' => $current, 'pages' => $pages, 'summary' => $summary];
        }
        if ($reviews = array_merge([], ...$wanted)) {
            $rows = $this->table('review as r')->join('review_detail as d', 'd.review_id', '=', 'r.review_id')->whereIntegerInRaw('r.review_id', $reviews)->get(self::TEXT);
            $items = array_column($this->withStars($rows, $storeId), null, 'id');
            foreach ($wanted as $id => $of) {
                $found[$id]['items'] = array_values(array_intersect_key(array_replace(array_flip($of), $items), array_flip($of), $items));
            }
        }

        return $found;
    }

    private const TEXT = ['r.review_id', 'r.created_at', 'd.title', 'd.detail', 'd.nickname'];

    /** @param int[] $products */
    private function newest(array $products, int $storeId): Builder
    {
        return $this->table('review as r')->join('review_store as s', 's.review_id', '=', 'r.review_id')
            ->join('review_entity as t', 't.entity_id', '=', 'r.entity_id')
            ->where('t.entity_code', 'product')->whereIntegerInRaw('r.entity_pk_value', $products)
            ->where('r.status_id', self::APPROVED)->where('s.store_id', $storeId)
            ->orderByDesc('r.created_at')->orderByDesc('r.review_id');
    }

    private function withStars(Collection $rows, int $storeId): array
    {
        $names = $rows->isEmpty() ? [] : array_column($this->ratings($storeId), 'label', 'id');
        $votes = $rows->isEmpty() ? collect() : $this->table('rating_option_vote')->whereIntegerInRaw('review_id', $rows->pluck('review_id')->all())
            ->orderBy('rating_id')->get(['review_id', 'rating_id', 'value'])->groupBy('review_id');

        return $rows->map(fn ($row) => [
                'id' => (int) $row->review_id,
                'title' => $row->title,
                'text' => $row->detail,
                'nickname' => $row->nickname,
                'date' => substr($row->created_at, 0, 10),
                'created_at' => (string) $row->created_at,
                'ratings' => ($votes[$row->review_id] ?? collect())->filter(fn ($vote) => isset($names[$vote->rating_id]))
                    ->map(fn ($vote) => ['label' => $names[$vote->rating_id], 'stars' => (int) $vote->value])->values()->all(),
        ])->all();
    }

    /** @return array{count: int, percent: int} percent is 100 for five stars */
    public function summary(int|string|CatalogProductEntity $product, int|string|null $store = null): array
    {
        $id = $this->productId($product);

        return $this->summaries([$id], $store)[$id];
    }

    /** @return array ID of the product => the same as summary(), for a list of products */
    public function summaries(array $ids, int|string|null $store = null): array
    {
        $rows = $this->rows($ids, $this->storeId($store));
        $summaries = [];
        foreach ($ids as $id) {
            $summaries[$id] = [
                'count' => (int) ($rows[$id]->reviews_count ?? 0), 'percent' => (int) ($rows[$id]->rating_summary ?? 0),
            ];
        }

        return $summaries;
    }

    /** For the other modules: only the products that have reviews. @return array ID => reviews_count, rating_summary */
    public function rows(array $ids, int $storeId): array
    {
        return Cache::make()->each("ratings.{$storeId}", $ids, fn ($missing) => $this->table('review_entity_summary as s')
            ->join('review_entity as t', 't.entity_id', '=', 's.entity_type')->where('t.entity_code', 'product')
            ->whereIntegerInRaw('s.entity_pk_value', $missing)->where('s.store_id', $storeId)
            ->get(['s.entity_pk_value', 's.reviews_count', 's.rating_summary'])->keyBy('entity_pk_value')->all(), isLive: true);
    }

    /**
     * What a visitor gives stars to. These are settings, so they are kept in the cache, until Magento clears its tag "review_block":
     * it does when a rating is saved in Stores > Rating
     *
     * @return array of ['id', 'code', 'label']
     */
    public function ratings(int|string|null $store = null): array
    {
        $storeId = $this->storeId($store);

        return Cache::make()->remember(Cache::DATA, "stars.{$storeId}", fn () => $this->table('rating as r')->join('rating_store as s', 's.rating_id', '=', 'r.rating_id')
            ->join('rating_entity as e', 'e.entity_id', '=', 'r.entity_id')
            ->leftJoin('rating_title as t', fn ($join) => $join->on('t.rating_id', '=', 'r.rating_id')->where('t.store_id', $storeId))
            ->where('e.entity_code', 'product')->where('r.is_active', 1)->where('s.store_id', $storeId)
            ->orderBy('r.position')->orderBy('r.rating_id')->get(['r.rating_id', 'r.rating_code', 't.value'])
            ->map(fn ($row) => [
                'id' => (int) $row->rating_id, 'code' => $row->rating_code, 'label' => $row->value ?: $row->rating_code,
            ])->all(), [self::RATINGS]);
    }

    /**
     * Reviews::make()->add('24-MB01', 'Great bag', 'It is light.', 'Anna', ['Rating' => 5], $customer)
     *
     * @param array $stars code of the rating => from 1 to 5
     * @return int ID of the review, which waits for an approval
     */
    public function add(
        int|string|CatalogProductEntity $product, string $title, string $text, string $nickname,
        array $stars = [], ?CustomerEntity $customer = null, int|string|null $store = null
    ): int {
        $storeId = $this->storeId($store);
        if (! Settings::make()->isOn('catalog/review/active', $storeId)) {
            throw new ModuleException('Reviews are switched off in this shop');
        }
        if (! $customer && ! Settings::make()->isOn('catalog/review/allow_guest', $storeId)) {
            throw new ModuleException('Log in to write a review');
        }
        foreach (['title' => [$title, 255], 'text' => [$text, 65535], 'nickname' => [$nickname, 128]] as $field => [$value, $length]) {
            if (trim($value) === '' || strlen($value) > $length) {
                throw new ModuleException("The {$field} of the review is empty or too long");
            }
        }
        $id = Products::make()->get($product, 0, $storeId)['id'] ?? throw new ModuleException('There is no such product in the shop');
        $votes = $this->options($stars, $storeId);

        // the average of the product does not change here: Magento counts it when the review is approved
        $review = $this->db()->transaction(function () use ($id, $title, $text, $nickname, $votes, $customer, $storeId) {
            $reviewId = $this->table('review')->insertGetId([
                'created_at' => gmdate('Y-m-d H:i:s'), 'entity_id' => $this->typeId(), 'entity_pk_value' => $id,
                'status_id' => self::PENDING,
            ], 'review_id');
            $this->table('review_detail')->insert([
                'review_id' => $reviewId, 'store_id' => $storeId, 'title' => trim($title), 'detail' => trim($text),
                'nickname' => trim($nickname), 'customer_id' => $customer?->entity_id,
            ]);
            $this->table('review_store')->insert([
                ['review_id' => $reviewId, 'store_id' => 0], ['review_id' => $reviewId, 'store_id' => $storeId],
            ]);
            foreach ($votes as $vote) {
                $this->table('rating_option_vote')->insert([
                    'option_id' => $vote->option_id, 'rating_id' => $vote->rating_id, 'review_id' => $reviewId,
                    'entity_pk_value' => $id, 'customer_id' => $customer?->entity_id,
                    'value' => $vote->value, 'percent' => $vote->value * 20, 'remote_ip' => '', 'remote_ip_long' => 0,
                ]);
            }

            return $reviewId;
        });
        $this->tell(new ReviewAdded($review, $id, $storeId));

        return $review;
    }

    protected function options(array $stars, int $storeId): array
    {
        $ratings = array_column($this->ratings($storeId), 'id', 'code');
        $votes = [];
        foreach ($stars as $code => $value) {
            $number = is_scalar($value) && $value >= 1 && $value <= 5 ? (int) $value : 0;
            $votes[] = $this->table('rating_option')->where('rating_id', $ratings[$code] ?? 0)->where('value', $number)
                ->first(['option_id', 'rating_id', 'value'])
                ?? throw new ModuleException("The rating \"{$code}\" is from 1 to 5 stars, the shop has: ".implode(', ', array_keys($ratings)));
        }

        return $votes;
    }

    protected function typeId(): int
    {
        return (int) $this->table('review_entity')->where('entity_code', 'product')->value('entity_id');
    }
}
