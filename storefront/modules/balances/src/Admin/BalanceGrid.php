<?php

namespace Laragento\Balances\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\Balances\Balances;

/** The store credit and the points of the customers */
class BalanceGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Balances');
    }

    public function resource(): string
    {
        return 'Magento_Customer::manage';
    }

    protected function describe(): array
    {
        return [
            'id' => ['label' => 'ID', 'type' => 'number', 'filter_index' => 'b.id'],
            'email' => ['label' => __('Customer'), 'filter_index' => 'c.email'],
            'kind' => ['label' => __('Type'), 'element' => 'select', 'filter_index' => 'b.kind', 'options' => [Balances::CREDIT => __('Store credit'), Balances::POINTS => __('Points')]],
            'amount' => ['label' => __('Left'), 'type' => 'number', 'filter' => false, 'filter_index' => 'b.amount'],
        ];
    }

    protected function query(): Builder
    {
        return $this->db()->table('laragento_balance as b')->leftJoin('customer_entity as c', 'c.entity_id', '=', 'b.customer_id')
            ->whereIn('b.kind', [Balances::CREDIT, Balances::POINTS])->select(['b.id', 'c.email', 'b.kind', 'b.amount']);
    }

    protected function column(string $name): string
    {
        return $name === 'id' ? 'b.id' : parent::column($name);
    }

    protected function cell(mixed $value, array $field, array $row): string
    {
        // cents and points are in the same column
        return $field['label'] === __('Left') && $row['kind'] === Balances::CREDIT ? $this->format()->money($value / 100) : parent::cell($value, $field, $row);
    }

    public function find(int $id): ?array
    {
        $balance = app(Balances::class)->find($id);
        if (! $balance || $balance->kind === Balances::CARD) {
            return null;
        }
        $email = $this->db()->table('customer_entity')->where('entity_id', $balance->customer_id)->value('email');

        return ['title' => ($balance->kind === Balances::POINTS ? __('Points') : __('Store credit')).": {$email}", 'balance' => $balance, 'changes' => app(Balances::class)->changes($id)];
    }
}
