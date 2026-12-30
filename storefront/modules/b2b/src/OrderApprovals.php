<?php

namespace Laragento\B2B;

use App\Jobs\SendLetter;
use App\Letters;
use App\Shop;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laragento\Events\OrderPlaced;
use Laragento\Events\OrderPlacing;
use Laragento\Modules\ModuleException;
use Laragento\Modules\Orders;
use Laragento\Modules\Payments;

/**
 * Orders of a company wait until a supervisor or an approver of it approves them: every one, or only from some sum. The order is made at once, so its products and
 * prices are kept, and it is "On Hold" in Magento: nobody ships it. Approved, it goes on; rejected, it is canceled. An admin can always press "Unhold"
 * in Magento. The orders of supervisors do not wait, and those of a company without a supervisor neither, as nobody could approve them.
 */
class OrderApprovals
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public function __construct(protected Companies $companies, protected Orders $orders, protected Payments $payments, protected Letters $letters, protected Shop $shop) {}

    /** The company whose supervisor must approve an order of this customer for this sum in the base currency */
    public function needed(int $customer, float $total): ?object
    {
        $company = $this->companies->ofCustomer($customer);

        return $company && ! $company->role->canApprove() && $total >= (float) ($company->approval_from ?? config('b2b.approval_from')) && $this->supervisors($company->id)->isNotEmpty() ? $company : null;
    }

    /** Money that is taken at once would have to be given back when the order is rejected */
    public function placing(OrderPlacing $placing): void
    {
        if ($placing->cart->customer_id && $this->payments->isOnline($placing->payment) && $this->needed((int) $placing->cart->customer_id, $placing->total)) {
            throw new ModuleException(__('Your supervisor must approve this order first, so it cannot be paid online. Choose another way to pay.'));
        }
    }

    public function placed(OrderPlaced $placed): void
    {
        $order = DB::table('sales_order')->where('increment_id', $placed->number)->first(['customer_id', 'base_grand_total', 'customer_firstname', 'customer_lastname']);
        $company = $order?->customer_id ? $this->needed((int) $order->customer_id, (float) $order->base_grand_total) : null;
        if (! $company) {
            return;
        }
        // an order that could not be held does not wait
        $isHeld = DB::transaction(fn () => $this->orders->hold($placed->number, "Waits for the approval of a supervisor of {$company->name}")
            && DB::table('laragento_order_approval')->insertOrIgnore(['number' => $placed->number, 'company_id' => $company->id, 'state' => self::WAITING, 'created_at' => gmdate('Y-m-d H:i:s')]));
        if (! $isHeld) {
            return;
        }
        $text = __(':name has ordered for :sum. Approve or reject the order: :link', ['name' => "{$order->customer_firstname} {$order->customer_lastname}", 'sum' => $this->shop->money($order->base_grand_total),
            'link' => route('company.order', [$order->customer_id, $placed->number])]);
        foreach ($this->supervisors($company->id) as $supervisor) {
            $this->tell($supervisor->email, __('Order # :number waits for your approval', ['number' => $placed->number]), $text);
        }
    }

    /** With is_held: false when it is still "waiting" and an admin has let the order go or canceled it */
    public function find(string $number): ?object
    {
        $approval = DB::table('laragento_order_approval')->where('number', $number)->first();
        if ($approval) {
            $approval->is_held = DB::table('sales_order')->where('increment_id', $number)->value('state') === 'holded';
        }

        return $approval;
    }

    public function isWaiting(string $number): bool
    {
        $approval = $this->find($number);

        return $approval?->state === self::WAITING && $approval->is_held;
    }

    /** @return Collection<int, object> number, customer, sum and date of the orders that wait; not those that an admin has let go in Magento */
    public function waiting(int $company): Collection
    {
        // two queries: in MySQL the numbers of Magento and ours can have different collations
        $numbers = DB::table('laragento_order_approval')->where(['company_id' => $company, 'state' => self::WAITING])->pluck('number');

        return $numbers->isEmpty() ? $numbers : DB::table('sales_order')->whereIn('increment_id', $numbers)->where('state', 'holded')
            ->orderBy('entity_id')->get(['increment_id as number', 'customer_id', 'customer_firstname', 'customer_lastname', 'grand_total', 'order_currency_code']);
    }

    /** The company is removed: nobody could approve its orders any more, so they go on */
    public function letGo(int $company): void
    {
        foreach (DB::table('laragento_order_approval')->where(['company_id' => $company, 'state' => self::WAITING])->pluck('number') as $number) {
            $this->orders->release($number, 'The company is removed, so the order does not wait for an approval');
        }
        DB::table('laragento_order_approval')->where('company_id', $company)->delete();
    }

    public function approve(string $number, int $company, int $supervisor): void
    {
        $this->decide($number, $company, $supervisor, self::APPROVED, null, fn () => $this->orders->release($number, 'Approved by '.$this->nameOf($supervisor)));
    }

    public function reject(string $number, int $company, int $supervisor, ?string $comment): void
    {
        $this->decide($number, $company, $supervisor, self::REJECTED, $comment,
            fn () => $this->orders->release($number) && $this->orders->cancel($number, trim("Rejected by {$this->nameOf($supervisor)}. {$comment}")));
    }

    protected function decide(string $number, int $company, int $supervisor, string $state, ?string $comment, \Closure $do): void
    {
        DB::transaction(function () use ($number, $company, $supervisor, $state, $comment, $do) {
            // two supervisors at the same time: only one of them decides
            $isMine = DB::table('laragento_order_approval')->where(['number' => $number, 'company_id' => $company, 'state' => self::WAITING])
                ->update(['state' => $state, 'decided_by' => $supervisor, 'comment' => $comment, 'decided_at' => gmdate('Y-m-d H:i:s')]);
            if (! $isMine || ! $do()) {
                throw new ModuleException(__('This order does not wait for an approval any more'));
            }
        });
        $text = $state === self::APPROVED ? __('Your order # :number is approved.', ['number' => $number]) : __('Your order # :number is rejected.', ['number' => $number]);
        $this->tell(DB::table('sales_order')->where('increment_id', $number)->value('customer_email'), $text, trim("{$text}\n\n{$comment}"));
    }

    /** For the history of the order, which Magento shows too */
    protected function nameOf(int $customer): string
    {
        $who = DB::table('customer_entity')->where('entity_id', $customer)->first(['firstname', 'lastname', 'email']);

        return $who ? "{$who->firstname} {$who->lastname} ({$who->email})" : 'the supervisor';
    }

    protected function supervisors(int $company): Collection
    {
        return $this->companies->customers($company)->filter(fn ($customer) => $customer->role->canApprove());
    }

    /** After the answer; a letter that cannot be sent does not stop the order */
    protected function tell(string $email, string $subject, string $text): void
    {
        app()->terminating(fn () => rescue(fn () => $this->letters->send(new SendLetter($email, $subject, $text))));
    }
}
