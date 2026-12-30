<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\B2B\Admin\QuoteRequestGrid;
use Laragento\B2B\QuoteRequests;

/** Answers requests for prices */
class AdminQuoteRequestController
{
    public function __construct(protected Panel $panel, protected QuoteRequests $quotes) {}

    public function answer(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $fields = $request->validate(['prices' => 'required|array', 'prices.*' => 'nullable|numeric|min:0|max:999999999999', 'until' => 'required|date_format:Y-m-d|after_or_equal:today', 'answer' => 'nullable|string|max:5000']);
        $this->quotes->answer($id, array_map(fn ($price) => $price === null ? null : (float) $price, $fields['prices']), $fields['until'], $fields['answer'] ?? null, $this->panel->admin()->username);

        return back()->with('message', __('Saved'));
    }

    public function reject(Request $request, int $id): RedirectResponse
    {
        $this->allow($id);
        $this->quotes->reject($id, $request->validate(['answer' => 'nullable|string|max:5000'])['answer'] ?? null, $this->panel->admin()->username);

        return back()->with('message', __('Rejected'));
    }

    protected function allow(int $id): void
    {
        abort_unless($this->panel->isAllowed(app(QuoteRequestGrid::class)->resource()), 403);
        $this->quotes->find($id) ?? abort(404);
    }
}
