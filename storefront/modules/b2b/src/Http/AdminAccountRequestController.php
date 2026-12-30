<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\B2B\AccountRequests;
use Laragento\B2B\Admin\AccountRequestGrid;

/** Approves and rejects requests for accounts, and makes customers without a request */
class AdminAccountRequestController
{
    public function __construct(protected Panel $panel, protected AccountRequests $requests) {}

    public function create(Request $request): RedirectResponse
    {
        $this->allow();
        $store = $request->validate(['store' => 'required|integer|min:1|exists:store,store_id'])['store'];

        return $this->show($this->requests->create($this->fields($request), (int) $store)->entity_id);
    }

    public function approve(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);

        return $this->show($this->requests->approve($id, $this->fields($request), $this->panel->admin()->username)->entity_id);
    }

    public function reject(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $this->requests->reject($id, $request->validate(['answer' => 'nullable|string|max:5000'])['answer'] ?? null, $this->panel->admin()->username);

        return back()->with('message', __('Rejected'));
    }

    protected function show(int $customer): RedirectResponse
    {
        return redirect()->route('admin.show', ['customers', $customer])->with('message', __('The customer gets a letter with a link to set the password'));
    }

    protected function fields(Request $request): array
    {
        return $request->validate(AccountRequestController::RULES + ['group' => 'required|integer|min:1|exists:customer_group,customer_group_id']);
    }

    protected function allow(?int $request = null): void
    {
        abort_unless($this->panel->isAllowed(app(AccountRequestGrid::class)->resource()), 403);
        abort_if($request && ! $this->requests->find($request), 404);
    }
}
