<?php

namespace Laragento\B2B\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\B2B\AccountRequests;

/** Who asks for an account */
class AccountRequestGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Account requests');
    }

    public function resource(): string
    {
        return 'Magento_Customer::manage';
    }

    protected function describe(): array
    {
        return [
            'state' => ['label' => __('Status'), 'element' => 'select', 'options' => $this->states()],
            'email' => __('Email'),
            'firstname' => __('First Name'),
            'lastname' => __('Last Name'),
            'company' => __('Company'),
            'telephone' => __('Phone Number'),
            'author' => __('Admin'),
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    /** @return array<string, string> */
    public function states(): array
    {
        return [AccountRequests::WAITING => __('Waiting'), AccountRequests::APPROVED => __('Approved'), AccountRequests::REJECTED => __('Rejected')];
    }

    protected function query(): Builder
    {
        return $this->db()->table('laragento_account_request')->select(['id', ...array_keys($this->fields())]);
    }

    public function find(int $id): ?array
    {
        $request = app(AccountRequests::class)->find($id);

        return $request ? ['title' => "{$request->firstname} {$request->lastname}", 'request' => $request] : null;
    }
}
