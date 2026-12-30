<?php

namespace Laragento\Balances\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\Balances\Balances;

class GiftCardGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Gift cards');
    }

    /** Whoever may make coupons in Magento */
    public function resource(): string
    {
        return 'Magento_SalesRule::quote';
    }

    protected function describe(): array
    {
        return [
            'code' => __('Code'),
            'amount' => ['label' => __('Left'), 'type' => 'price'],
            'is_active' => ['label' => __('Status'), 'element' => 'select', 'options' => [1 => __('Enabled'), 0 => __('Disabled')], 'tones' => [1 => 'good', 0 => 'gray']],
            'email' => __('Email'),
            'expires_at' => ['label' => __('Until'), 'type' => 'datetime'],
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    protected function query(): Builder
    {
        $cards = $this->db()->table('laragento_balance')->where('kind', Balances::CARD)
            ->select(['id', 'code', 'email', 'expires_at', 'created_at'])->selectRaw('amount / 100.0 as amount, case when is_active = '.$this->true().' then 1 else 0 end as is_active');

        return $this->db()->query()->fromSub($cards, 'cards');
    }

    protected function true(): string
    {
        return $this->db()->getDriverName() === 'pgsql' ? 'true' : '1';
    }

    public function find(int $id): ?array
    {
        $balance = app(Balances::class)->find($id);

        return $balance && $balance->kind === Balances::CARD ? ['title' => $balance->code, 'balance' => $balance, 'changes' => app(Balances::class)->changes($id)] : null;
    }
}
