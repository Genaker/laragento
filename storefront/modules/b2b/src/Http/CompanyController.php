<?php

namespace Laragento\B2B\Http;

use App\Shop;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laragento\B2B\AccountRequests;
use Laragento\B2B\Companies;
use Laragento\B2B\CompanyAddresses;
use Laragento\B2B\OrderApprovals;
use Laragento\B2B\Role;
use Laragento\Models\CustomerEntity;
use Laragento\Modules\Orders;

/**
 * "My Company" in the account: the customers of the company and their orders, for every role but a buyer; what else one can do is in Role. Only
 * the own company, and everything is checked against its list. Other supervisors, and people who have an account already, are the work of an admin: otherwise a supervisor could take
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
        $order = $this->orders->get(CustomerEntity::findOrFail($this->orderer($customer, $number)->entity_id), $number, array_keys(Orders::DOCUMENTS)) ?? abort(404);

        return view('b2b.company-order', ['order' => $order, 'customer' => $this->orderer($customer, $number), 'canApprove' => $this->company()->role->canApprove()]);
    }

    /** A new customer, who gets a letter with a link to set the password; in the same group, so with the same taxes and prices */
    public function add(Request $request, AccountRequests $accounts): RedirectResponse
    {
        $company = $this->manage();
        $fields = $request->validate(array_diff_key(AccountRequestController::RULES, ['company' => 1]));
        $accounts->create($fields + ['company' => $company->name, 'group' => (int) $this->shop->customer()->group_id], $this->shop->store());

        return back()->with('message', __('The customer gets a letter with a link to set the password'));
    }

    /** Out of the company, with its prices; the account and the orders stay */
    public function remove(int $customer): RedirectResponse
    {
        $this->manage();
        abort_if($this->member($customer)->role->canManage(), 403);
        $this->companies->assign($customer, null);

        return redirect()->route('company')->with('message', __('Removed'));
    }

    /** Another supervisor is chosen by an admin */
    public function role(Request $request, int $customer): RedirectResponse
    {
        $this->manage();
        abort_if($this->member($customer)->role->canManage(), 403);
        $this->companies->setRole($customer, Role::from($request->validate(['role' => ['required', Rule::enum(Role::class)->except(Role::Supervisor)]])['role']));

        return back()->with('message', __('Saved'));
    }

    public function approve(int $customer, string $number): RedirectResponse
    {
        abort_unless($this->company()->role->canApprove(), 403);
        $this->approvals->approve($this->orderOf($customer, $number), $this->company()->id, (int) $this->shop->customer()->entity_id);

        return redirect()->route('company')->with('message', __('Approved'));
    }

    /** The order is canceled, and the customer gets a letter with the comment */
    public function reject(Request $request, int $customer, string $number): RedirectResponse
    {
        abort_unless($this->company()->role->canApprove(), 403);
        $comment = $request->validate(['comment' => 'nullable|string|max:2000'])['comment'] ?? null;
        $this->approvals->reject($this->orderOf($customer, $number), $this->company()->id, (int) $this->shop->customer()->entity_id, $comment);

        return redirect()->route('company')->with('message', __('Rejected'));
    }

    public function addAddress(Request $request): RedirectResponse
    {
        $this->addresses->add($this->manage()->id, (array) $request->input('address'));

        return back()->with('message', __('Saved'));
    }

    public function removeAddress(int $address): RedirectResponse
    {
        $this->addresses->remove($this->manage()->id, $address);

        return back()->with('message', __('Removed'));
    }

    protected function orderOf(int $customer, string $number): string
    {
        return $this->orders->get(CustomerEntity::findOrFail($this->orderer($customer, $number)->entity_id), $number)['number'] ?? abort(404);
    }

    protected function company(): object
    {
        $company = once(fn () => $this->companies->ofCustomer((int) $this->shop->customer()->entity_id));

        return $company?->role->canSee() ? $company : abort(404);
    }

    protected function manage(): object
    {
        return $this->company()->role->canManage() ? $this->company() : abort(403);
    }

    /** Who has made this order for the company; it stays its order when the customer has left the company */
    protected function orderer(int $customer, string $number): object
    {
        $member = $this->companies->customers($this->company()->id)->firstWhere('entity_id', $customer);
        if ($member || ! $this->companies->hasOrder($this->company()->id, $customer, $number)) {
            return $member ?? abort(404);
        }

        return DB::table('customer_entity')->where('entity_id', $customer)->first(['entity_id', 'email', 'firstname', 'lastname']) ?? abort(404);
    }

    protected function member(int $customer): object
    {
        return $this->companies->customers($this->company()->id)->firstWhere('entity_id', $customer) ?? abort(404);
    }
}
