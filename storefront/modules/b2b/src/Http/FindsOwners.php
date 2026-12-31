<?php

namespace Laragento\B2B\Http;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\CustomerPrices;

/** The customer or the company of a form: "owner" with "owner_id", or "for" with the email or the name */
trait FindsOwners
{
    /** @return array{string, int} */
    protected function owner(array $fields): array
    {
        $owner = $fields['owner'] ?? (str_contains((string) $fields['for'], '@') ? CustomerPrices::CUSTOMER : CustomerPrices::COMPANY);
        $id = isset($fields['owner']) ? (int) $fields['owner_id'] : (string) $fields['for'];

        return [$owner, $owner === CustomerPrices::CUSTOMER
            ? $this->find('customer_entity', 'entity_id', is_int($id) ? 'entity_id' : 'email', $id, 'for')
            : $this->find('laragento_company', 'id', is_int($id) ? 'id' : 'name', $id, 'for')];
    }

    /** The same email can be in two websites; then only the page of the customer helps */
    protected function find(string $table, string $key, string $column, mixed $value, string $field): int
    {
        $value = is_string($value) ? trim($value) : $value;
        $found = DB::table($table)->where($column, $value)->limit(2)->pluck($key);
        if ($column === 'email' && ! count($found)) {
            // for PostgreSQL capitals are other letters
            $found = DB::table($table)->whereRaw('lower(email) = ?', [mb_strtolower($value)])->limit(2)->pluck($key);
        }

        return count($found) === 1 ? (int) $found[0] : throw ValidationException::withMessages([$field => $field === 'what' ? __('There is no such product or basket') : __('There is no such customer or company')]);
    }
}
