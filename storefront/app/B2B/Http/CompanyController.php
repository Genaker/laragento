<?php

namespace App\B2B\Http;

use App\B2B\AccountRequests;
use App\B2B\Companies;
use App\B2B\CompanyAddresses;
use App\B2B\OrderApprovals;
use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Orders;

/**
 * "My Company" in the account of a supervisor: the customers of the company and their orders. Only the own company, and everything is checked
 * against its list. Other supervisors, and people who have an account already, are the work of an admin: otherwise a supervisor could take
 * somebody else's customer and read the orders.
 */
class CompanyController
{
    public function __construct(protected Shop $shop, protected Companies $companies, protected Orders $orders, protected OrderApprovals $approvals, protected CompanyAddresses $addresses) {}

    public function show(Request $request): View
    {
        $customers = $this->companies->customers($this->company()->id)->keyBy('entity_id');
        $one = $request->integer('customer');
        abort_if($one && ! $customers->has($one), 404);

        return view('b2b.company', ['company' => $this->company(), 'customers' => $customers, 'one' => $one, 'waiting' => $this->approvals->waiting($this->company()->id),
            'orders' => $this->orders->ofCustomers($one ? [$one] : $customers->keys()->all(), max(1, $request->integer('p', 1)))]);
    }

    public function order(int $customer, string $number): View
    {
        $order = $this->orders->get(CustomerEntity::findOrFail($this->member($customer)->entity_id), $number, array_keys(Orders::DOCUMENTS)) ?? abort(404);

        return view('b2b.company-order', ['order' => $order, 'customer' => $this->member($customer)]);
    }

    /** A new customer, who gets a letter with a link to set the password; in the same group, so with the same taxes and prices */
    public function add(Request $request, AccountRequests $accounts): RedirectResponse
    {
        $company = $this->company();
        $fields = $request->validate(array_diff_key(AccountRequestController::RULES, ['company' => 1]));
        $accounts->create($fields + ['company' => $company->name, 'group' => (int) $this->shop->customer()->group_id], $this->shop->store());

        return back()->with('message', __('The customer gets a letter with a link to set the password'));
    }

    /** Out of the company, with its prices; the account and the orders stay */
    public function remove(int $customer): RedirectResponse
    {
        abort_if($this->member($customer)->is_supervisor, 403);
        $this->companies->assign($customer, null);

        return redirect()->route('company')->with('message', __('Removed'));
    }

    public function approve(int $customer, string $number): RedirectResponse
    {
        $this->approvals->approve($this->orderOf($customer, $number), $this->company()->id, (int) $this->shop->customer()->entity_id);

        return redirect()->route('company')->with('message', __('Approved'));
    }

    /** The order is canceled, and the customer gets a letter with the comment */
    public function reject(Request $request, int $customer, string $number): RedirectResponse
    {
        $comment = $request->validate(['comment' => 'nullable|string|max:2000'])['comment'] ?? null;
        $this->approvals->reject($this->orderOf($customer, $number), $this->company()->id, (int) $this->shop->customer()->entity_id, $comment);

        return redirect()->route('company')->with('message', __('Rejected'));
    }

    public function addAddress(Request $request): RedirectResponse
    {
        $this->addresses->add($this->company()->id, (array) $request->input('address'));

        return back()->with('message', __('Saved'));
    }

    public function removeAddress(int $address): RedirectResponse
    {
        $this->addresses->remove($this->company()->id, $address);

        return back()->with('message', __('Removed'));
    }

    protected function orderOf(int $customer, string $number): string
    {
        return $this->orders->get(CustomerEntity::findOrFail($this->member($customer)->entity_id), $number)['number'] ?? abort(404);
    }

    protected function company(): object
    {
        return once(fn () => $this->companies->supervisedBy((int) $this->shop->customer()->entity_id)) ?? abort(404);
    }

    protected function member(int $customer): object
    {
        return $this->companies->customers($this->company()->id)->firstWhere('entity_id', $customer) ?? abort(404);
    }
}
