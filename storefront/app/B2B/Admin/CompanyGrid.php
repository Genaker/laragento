<?php

namespace App\B2B\Admin;

use App\Admin\Grid;
use App\B2B\Companies;
use Illuminate\Database\Query\Builder;

class CompanyGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Companies');
    }

    public function resource(): string
    {
        return 'Magento_Customer::manage';
    }

    protected function describe(): array
    {
        return [
            'id' => ['label' => 'ID', 'type' => 'number'],
            'name' => __('Name'),
            'customers' => ['label' => __('Customers'), 'type' => 'number'],
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    protected function query(): Builder
    {
        $companies = $this->db()->table('laragento_company as c')->select(['c.id', 'c.name', 'c.created_at'])
            ->selectSub($this->db()->table('laragento_company_customer as m')->whereColumn('m.company_id', 'c.id')->selectRaw('count(*)'), 'customers');

        return $this->db()->query()->fromSub($companies, 'companies');
    }

    public function find(int $id): ?array
    {
        $company = app(Companies::class)->find($id);

        return $company ? ['title' => $company->name, 'company' => $company, 'customers' => app(Companies::class)->customers($id)] : null;
    }
}
