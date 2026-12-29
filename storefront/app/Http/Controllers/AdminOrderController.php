<?php

namespace App\Http\Controllers;

use App\Admin\OrderGrid;
use App\Admin\Panel;
use App\Jobs\SendLetter;
use App\Letters;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Laragento\Modules\Payments;

/** What an admin does with an order here. The rights are the ones of Magento, and Magento sees everything as its own work */
class AdminOrderController
{
    public function __construct(protected Panel $panel, protected Orders $orders, protected Payments $payments, protected Letters $letters, protected OrderGrid $grid) {}

    /** A comment, another status of the same state, or both */
    public function comment(Request $request, int $id): RedirectResponse
    {
        $order = $this->order($id, 'comment');
        $fields = $request->validate(['comment' => 'nullable|string|max:10000', 'status' => 'nullable|string', 'tell' => 'boolean', 'show' => 'boolean']);
        $text = trim($fields['comment'] ?? '');
        $status = $fields['status'] ?? $order->status;
        if (! isset($this->grid->statusesOf($order->state)[$status])) {
            throw new ModuleException(__('An order in this state cannot have this status'));
        }
        if ($text === '' && $status === $order->status) {
            throw new ModuleException(__('Write a comment or choose another status'));
        }
        $isTold = $request->boolean('tell');
        DB::transaction(function () use ($id, $order, $status, $text, $isTold, $request) {
            $status === $order->status || $this->orders->setState($id, $order->state, $status);
            $this->orders->comment($id, $text, status: $status, isTold: $isTold, isVisible: $isTold || $request->boolean('show'));
        });
        if ($isTold) {
            $label = __($this->grid->statusesOf($order->state)[$status]);
            $this->letters->send(new SendLetter($order->customer_email, __('Your order # :number', ['number' => $order->increment_id]), trim(__('Status').": {$label}\n\n{$text}")));
        }

        return back()->with('message', __('Saved'));
    }

    public function hold(int $id): RedirectResponse
    {
        return $this->done($this->orders->hold($this->order($id, 'hold')->increment_id, $this->by('On hold')));
    }

    public function release(int $id): RedirectResponse
    {
        return $this->done($this->orders->release($this->order($id, 'unhold')->increment_id, $this->by('Not on hold any more')));
    }

    public function cancel(int $id): RedirectResponse
    {
        return $this->done($this->orders->cancel($this->order($id, 'cancel')->increment_id, $this->by('Canceled')));
    }

    /** The money for a new order has come without a provider: a check, a transfer, a purchase order. The order gets an invoice and goes on */
    public function paid(Request $request, int $id): RedirectResponse
    {
        $order = $this->order($id, 'invoice');
        if ($order->state !== 'new') {
            return $this->done(false);
        }
        $number = trim($request->validate(['transaction' => 'nullable|string|max:100'])['transaction'] ?? '');

        return $this->done($this->payments->confirm($order->increment_id, $number === '' ? "{$order->increment_id}-paid" : $number) === 'paid');
    }

    protected function done(bool $isDone): RedirectResponse
    {
        return $isDone ? back()->with('message', __('Saved')) : throw new ModuleException(__('The state of the order does not allow it'));
    }

    protected function by(string $text): string
    {
        return "{$text}: {$this->panel->admin()->username}";
    }

    protected function order(int $id, string $right): object
    {
        abort_unless($this->panel->isAllowed("Magento_Sales::{$right}"), 403);

        return DB::table('sales_order')->where('entity_id', $id)->first(['increment_id', 'state', 'status', 'customer_email']) ?? abort(404);
    }
}
