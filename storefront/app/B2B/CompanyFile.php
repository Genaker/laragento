<?php

namespace App\B2B;

use Illuminate\Support\Facades\DB;

/**
 * Companies and their customers, as a CSV file:
 *
 *   company,email,supervisor
 *   ACME,anna@example.com,yes
 *   ACME,,
 *   ,john@example.com,
 *
 * A company that is not there yet is made, also without customers. Without a company the customer is taken out of theirs.
 * The supervisor is yes or no; empty, or without this column, nothing changes.
 */
class CompanyFile extends CsvFile
{
    public function __construct(protected Companies $companies) {}

    public function columns(): array
    {
        return ['company', 'email', 'supervisor'];
    }

    protected function required(): array
    {
        return ['company', 'email'];
    }

    protected function rows(): \Generator
    {
        foreach (DB::table('laragento_company as c')->leftJoin('laragento_company_customer as m', 'm.company_id', '=', 'c.id')->leftJoin('customer_entity as u', 'u.entity_id', '=', 'm.customer_id')
            ->orderBy('c.name')->orderBy('u.email')->select(['c.name', 'u.email', 'm.is_supervisor'])->cursor() as $row) {
            yield [$row->name, $row->email, $row->is_supervisor ? 'yes' : ''];
        }
    }

    protected function save(array $rows, ?array $owner, ?string $author): array
    {
        $customers = $this->ids('customer_entity', 'email', 'entity_id', array_column($rows, 'email'));
        $companies = $this->ids('laragento_company', 'name', 'id', array_column($rows, 'company'));
        $done = ['saved' => 0, 'removed' => 0];
        foreach ($rows as $line => $row) {
            $customer = $customers[mb_strtolower($row['email'])] ?? null;
            if (($row['email'] !== '' && ! $customer) || str_contains($row['company'], '@')) {
                $this->mistake($line, $row['email'] !== '' && ! $customer ? "there is no customer \"{$row['email']}\", or there are two" : 'the name of a company has no @');

                continue;
            }
            $supervisor = strtolower($row['supervisor']);
            if (! in_array($supervisor, ['', 'yes', 'no'], true)) {
                $this->mistake($line, 'the supervisor is yes or no');

                continue;
            }
            // with a mistake all of this is rolled back
            $company = $row['company'] === '' ? null : $companies[mb_strtolower($row['company'])] ??= $this->companies->create($row['company']);
            $customer && $this->companies->assign($customer, $company);
            $customer && $supervisor !== '' && $this->companies->supervise($customer, $supervisor === 'yes');
            $done[$company ? 'saved' : 'removed']++;
        }

        return $done;
    }
}
