<?php

namespace Laragento\B2B\Admin;

use App\Admin\Grid;
use Illuminate\Database\Query\Builder;
use Laragento\B2B\QuoteRequests;
use Laragento\Models\CustomerEntity;

/** Who asks for a price. An answer sets prices, so the right is the one for products */
class QuoteRequestGrid extends Grid
{
    protected string $key = 'id';

    public function title(): string
    {
        return __('Price requests');
    }

    public function resource(): string
    {
        return 'Magento_Catalog::products';
    }

    protected function describe(): array
    {
        return [
            'id' => ['label' => 'ID', 'type' => 'number'],
            'state' => ['label' => __('Status'), 'element' => 'select', 'options' => $this->states(), 'tones' => self::TONES],
            'email' => __('Email'),
            'company' => __('Company'),
            'valid_until' => ['label' => __('Works until')],
            'author' => __('Admin'),
            'created_at' => ['label' => __('Date'), 'type' => 'datetime'],
        ];
    }

    public const TONES = [QuoteRequests::WAITING => 'wait', QuoteRequests::ANSWERED => 'good', QuoteRequests::REJECTED => 'bad'];

    /** @return array<string, string> */
    public function states(): array
    {
        return [QuoteRequests::WAITING => __('Waiting'), QuoteRequests::ANSWERED => __('Answered'), QuoteRequests::REJECTED => __('Rejected')];
    }

    protected function query(): Builder
    {
        $requests = $this->db()->table('laragento_quote_request as r')->join('customer_entity as c', 'c.entity_id', '=', 'r.customer_id')
            ->leftJoin('laragento_company_customer as m', 'm.customer_id', '=', 'r.customer_id')->leftJoin('laragento_company as o', 'o.id', '=', 'm.company_id')
            ->select(['r.id', 'r.state', 'c.email', 'o.name as company', 'r.valid_until', 'r.author', 'r.created_at']);

        return $this->db()->query()->fromSub($requests, 'requests');
    }

    public function find(int $id): ?array
    {
        $quotes = app(QuoteRequests::class);
        $quote = $quotes->find($id);

        return $quote ? ['title' => __('Price request')." {$id}", 'quote' => $quote, 'items' => $quotes->items($id), 'customer' => CustomerEntity::find($quote->customer_id)] : null;
    }
}
