<?php

namespace Laragento\B2B;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Laragento\Models\Quote;
use Laragento\Modules\ModuleException;

/**
 * Many products by their SKU at once, a line for each: "24-MB01, 5". A comma, a semicolon, a tab or a space is between them, so a part of an
 * Excel table is fine too, and a line without a quantity is one piece. The SKU of a color and size puts its product with this choice into the cart.
 */
class QuickOrder
{
    public const MOST_LINES = 200;

    public function __construct(protected SoldProducts $sold) {}

    /**
     * What is right goes to the cart, also when other lines are wrong
     *
     * @return array{added: int, mistakes: array<int, array{line: string, text: string}>} the key is the number of the line
     */
    public function add(string $text, Quote $cart): array
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', preg_replace('/^\xEF\xBB\xBF/', '', $text))), 'strlen');
        if (count($lines) > self::MOST_LINES) {
            throw new ModuleException(__('Not more than :count lines at once.', ['count' => self::MOST_LINES]));
        }
        $rows = array_map($this->read(...), $lines);
        $products = $this->products(array_merge([], ...array_map(fn ($row) => array_column($row, 0), $rows)));
        $this->sold->load(array_map(fn ($product) => (int) $product->entity_id, array_values($products)));
        $done = ['added' => 0, 'mistakes' => []];
        foreach ($rows as $i => $row) {
            // the whole line can be a SKU too, with a space and a number in it
            $known = array_values(array_filter($row, fn ($one) => isset($products[mb_strtolower($one[0])])));
            if (! $known && $i === array_key_first($rows) && in_array(mb_strtolower($row[0][0]), ['sku', 'sku,qty', 'sku;qty'], true)) {
                continue;
            }
            try {
                $known || throw new ModuleException(__('There is no such SKU'));
                $this->sold->toCart($cart, (int) $products[mb_strtolower($known[0][0])]->entity_id, $known[0][1]);
                $done['added']++;
            } catch (ModelNotFoundException) {
                $done['mistakes'][$i + 1] = ['line' => $lines[$i], 'text' => __('This product is not sold')];
            } catch (ModuleException $e) {
                $done['mistakes'][$i + 1] = ['line' => $lines[$i], 'text' => __($e->getMessage())];
            }
        }

        return $done;
    }

    /** @return array<int, array{string, float}> what the line can mean: the SKU and the quantity */
    protected function read(string $line): array
    {
        $clean = str_replace('"', '', $line);
        $found = [[trim($clean, " ,;\t"), 1.0]];
        if (preg_match('/^(.+?)(?:\s*[,;\t]\s*|\s+)(\d+(?:[.,]\d+)?)$/u', $clean, $parts)) {
            $found[] = [trim($parts[1]), (float) str_replace(',', '.', $parts[2])];
        } elseif (preg_match('/^([^,;\t]+)[,;\t]/u', $clean, $parts)) {
            // "sku,qty", or a quantity that is not a number
            $found[0][0] = strcasecmp($parts[1], 'sku') === 0 ? 'sku' : $found[0][0];
        }

        return $found;
    }

    /** @return array<string, object> SKU in small letters => entity_id */
    protected function products(array $skus): array
    {
        $query = fn () => DB::table('catalog_product_entity')->select(['entity_id', 'sku']);
        // as written or in capitals first: that uses the index. "Abc-1" for "abc-1" is found by MySQL itself and by PostgreSQL in the second question
        $found = $query()->whereIn('sku', array_values(array_unique(array_merge($skus, array_map(mb_strtoupper(...), $skus)))))->get()->keyBy(fn ($row) => mb_strtolower($row->sku))->all();
        $missing = array_values(array_diff(array_map(mb_strtolower(...), $skus), array_keys($found)));
        if ($missing && DB::getDriverName() === 'pgsql') {
            $found += $query()->whereIn(DB::raw('lower(sku)'), $missing)->get()->keyBy(fn ($row) => mb_strtolower($row->sku))->all();
        }

        return $found;
    }
}
