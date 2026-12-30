<?php

namespace Laragento\B2B\Http;

use App\Admin\Panel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laragento\B2B\CsvFile;
use Laragento\Modules\ModuleException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV files of the lists in config/enterprise.php. The right is the one of the list */
class AdminFileController
{
    use FindsOwners;

    public function __construct(protected Panel $panel) {}

    /** On the page of a customer or a company the file is only for them */
    public function import(Request $request, string $name): RedirectResponse
    {
        $file = $this->file($name);
        $fields = $request->validate(['file' => 'required|file', 'owner' => 'nullable|in:customer,company', 'owner_id' => 'required_with:owner|integer']);
        try {
            $done = $file->import($request->file('file')->getRealPath(), isset($fields['owner']) ? $this->owner($fields) : null, $this->panel->admin()->username);
        } catch (ModuleException $e) {
            throw ValidationException::withMessages(['file' => explode("\n", $e->getMessage())]);
        }

        return back()->with('message', __('Rows saved: :saved, removed: :removed', $done));
    }

    public function export(string $name): StreamedResponse
    {
        $file = $this->file($name);

        return response()->streamDownload(function () use ($file) {
            $out = fopen('php://output', 'w');
            foreach ($file->export() as $row) {
                // Excel would count a text that begins so as a formula; the import takes the mark away again
                fputcsv($out, array_map(fn ($cell) => is_string($cell) && ! is_numeric($cell) && preg_match('/^[=+\-@\t\r]/', $cell) ? "'{$cell}" : $cell, $row), ',', '"', '');
            }
        }, "{$name}.csv", ['Content-Type' => 'text/csv']);
    }

    protected function file(string $name): CsvFile
    {
        $grid = config('admin.grids')[$name] ?? abort(404);
        abort_unless($this->panel->isAllowed(app($grid)->resource()), 403);

        return app(config('b2b.files')[$name]);
    }
}
