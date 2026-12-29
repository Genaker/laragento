<?php

namespace App\Http\Controllers;

use App\Admin\Grid;
use App\Admin\Panel;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The pages of the panel. They only show: everything is changed in Magento */
class AdminController
{
    public function __construct(protected Panel $panel) {}

    public function home(): RedirectResponse|View
    {
        $first = array_key_first($this->panel->grids());

        return $first ? redirect()->route('admin.grid', $first) : view('admin.nothing');
    }

    public function grid(string $name): View
    {
        return view('admin.grid', ['name' => $name, 'grid' => $this->find($name)]);
    }

    public function data(Request $request, string $name): JsonResponse
    {
        return response()->json($this->find($name)->data($request->query->all()));
    }

    public function show(string $name, int $id): View
    {
        $grid = $this->find($name);
        abort_unless($this->panel->isAllowed($grid->resourceOfRow()), 403);

        return view("admin.{$name}", ['name' => $name] + ($grid->find($id) ?? abort(404)));
    }

    protected function find(string $name): Grid
    {
        abort_unless(isset(config('admin.grids')[$name]), 404);

        return $this->panel->grids()[$name] ?? abort(403);
    }
}
