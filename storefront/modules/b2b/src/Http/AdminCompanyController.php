<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use App\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\Admin\CompanyGrid;
use Laragento\B2B\Companies;
use Laragento\B2B\CompanyAddresses;
use Laragento\B2B\CompanyMethods;
use Laragento\B2B\OrderApprovals;
use Laragento\B2B\Role;

/** Companies and who is in them */
class AdminCompanyController
{
    public function __construct(protected Panel $panel, protected Companies $companies, protected CompanyAddresses $addresses) {}

    public function create(Request $request): RedirectResponse
    {
        $this->allow();

        return redirect()->route('admin.show', ['companies', $this->companies->create($request->validate(['name' => 'required|string|max:255'])['name'])]);
    }

    public function rename(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $this->companies->rename($id, $request->validate(['name' => 'required|string|max:255'])['name']);

        return back()->with('message', __('Saved'));
    }

    public function remove(int $id): RedirectResponse
    {
        $this->allow($id);
        // the prices of the company go too, so the right for them is needed
        abort_unless($this->panel->isAllowed('Magento_Catalog::products'), 403);
        app(OrderApprovals::class)->letGo($id);
        $this->companies->remove($id);

        return redirect()->route('admin.grid', 'companies')->with('message', __('Removed'));
    }

    /** On the page of a company: the email of a customer who joins it */
    public function join(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $found = DB::table('customer_entity')->where('email', trim($request->validate(['email' => 'required|string'])['email']))->limit(2)->pluck('entity_id');
        count($found) === 1 || throw ValidationException::withMessages(['email' => __('There is no such customer or company')]);
        $this->companies->assign((int) $found[0], $id);

        return back()->with('message', __('Saved'));
    }

    /** On the page of a customer: the name of the company; empty is none */
    public function assign(Request $request, int $customer): RedirectResponse
    {
        $this->allow();
        abort_unless(DB::table('customer_entity')->where('entity_id', $customer)->exists(), 404);
        $name = $request->string('company')->trim()->toString();
        $this->companies->assign($customer, $name === '' ? null : $this->companies->idOf($name) ?? throw ValidationException::withMessages(['company' => __('There is no such customer or company')]));

        return back()->with('message', __('Saved'));
    }

    public function role(Request $request, int $id, int $customer): RedirectResponse
    {
        $this->allow($id);
        abort_unless($this->companies->ofCustomer($customer)?->id === $id, 404);
        $this->companies->setRole($customer, Role::from($request->validate(['role' => ['required', Rule::enum(Role::class)]])['role']));

        return back()->with('message', __('Saved'));
    }

    /** The smallest order, payment terms, and from which sum orders wait for a supervisor; an empty field is the general value or nothing */
    public function rules(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $rules = $request->validate(['min_order' => 'nullable|numeric|min:0|max:999999999999', 'payment_days' => 'nullable|integer|min:0|max:3650',
            'credit_limit' => 'nullable|numeric|min:0|max:999999999999', 'approval_from' => 'nullable|numeric|min:0|max:999999999999']);
        $this->companies->setRules($id, array_filter($rules, fn ($name) => app(Features::class)->isOn(Companies::RULES[$name]), ARRAY_FILTER_USE_KEY));

        return back()->with('message', __('Saved'));
    }

    /** The ways to pay and of delivery; everything ticked is no rule, so what is added to the store later is there too */
    public function methods(Request $request, CompanyMethods $methods, int $id): RedirectResponse
    {
        $this->allow($id);
        $fields = $request->validate(['payments' => 'array', 'payments.*' => 'string', 'deliveries' => 'array', 'deliveries.*' => 'string']);
        foreach (['payments' => $methods->payments(), 'deliveries' => $methods->deliveries()] as $kind => $all) {
            $chosen = array_values(array_intersect(array_keys($all), $fields[$kind] ?? []));
            $all && ! $chosen && throw ValidationException::withMessages([$kind => __('Choose one way at least')]);
            $rules[$kind] = count($chosen) === count($all) ? null : json_encode($chosen);
        }
        $this->companies->setRules($id, $rules);

        return back()->with('message', __('Saved'));
    }

    /** The name of the company whose prices are used where this one has none; empty is nobody's */
    public function pricesFrom(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        abort_unless($this->panel->isAllowed('Magento_Catalog::products'), 403);
        $name = $request->string('prices_from')->trim()->toString();
        $from = $name === '' ? null : $this->companies->idOf($name);
        if ($name !== '' && (! $from || (int) $from === $id)) {
            throw ValidationException::withMessages(['prices_from' => __('There is no such company')]);
        }
        $this->companies->setRules($id, ['prices_from' => $from]);

        return back()->with('message', __('Saved'));
    }

    public function addAddress(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $this->addresses->add($id, (array) $request->input('address'));

        return back()->with('message', __('Saved'));
    }

    public function removeAddress(int $id, int $address): RedirectResponse
    {
        $this->allow($id);
        $this->addresses->remove($id, $address);

        return back()->with('message', __('Removed'));
    }

    protected function allow(?int $company = null): void
    {
        abort_unless($this->panel->isAllowed(app(CompanyGrid::class)->resource()), 403);
        abort_if($company && ! $this->companies->find($company), 404);
    }
}
