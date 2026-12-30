<?php

namespace Laragento\B2B;

use Illuminate\Support\Facades\DB;

/**
 * Companies and their customers, as a CSV file:
 *
 *   company,email,role
 *   ACME,anna@example.com,supervisor
 *   ACME,,
 *   ,john@example.com,
 *
 * A company that is not there yet is made, also without customers. Without a company the customer is taken out of theirs.
 * The role is supervisor, approver, buyer or viewer; empty, or without this column, nothing changes.
 */
class CompanyFile extends CsvFile
{
    public function __construct(protected Companies $companies) {}

    public function columns(): array
    {
        return ['company', 'email', 'role'];
    }

    protected function required(): array
    {
        return ['company', 'email'];
    }

    protected function rows(): \Generator
    {
        foreach (DB::table('laragento_company as c')->leftJoin('laragento_company_customer as m', 'm.company_id', '=', 'c.id')->leftJoin('customer_entity as u', 'u.entity_id', '=', 'm.customer_id')
            ->orderBy('c.name')->orderBy('u.email')->select(['c.name', 'u.email', 'm.role'])->cursor() as $row) {
            yield [$row->name, $row->email, $row->role];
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
            $role = Role::tryFrom(strtolower($row['role']));
            if ($row['role'] !== '' && ! $role) {
                $this->mistake($line, 'the role is one of '.implode(', ', array_column(Role::cases(), 'value')));

                continue;
            }
            // with a mistake all of this is rolled back
            $company = $row['company'] === '' ? null : $companies[mb_strtolower($row['company'])] ??= $this->companies->create($row['company']);
            $customer && $this->companies->assign($customer, $company);
            $customer && $role && $this->companies->setRole($customer, $role);
            $done[$company ? 'saved' : 'removed']++;
        }

        return $done;
    }
}
