<?php

namespace App\Http\Controllers;

use App\Admin\Panel;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Laragento\Modules\Admins;
use Laragento\Modules\ModuleException;

/** The name and the password of the admin panel of Magento */
class AdminLoginController
{
    public function __construct(protected Panel $panel, protected Admins $admins) {}

    public function show(): View|RedirectResponse
    {
        return $this->panel->admin() ? redirect()->route('admin') : view('admin.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $admin = $this->admins->login($request->string('username')->trim()->toString(), $request->string('password')->toString())
            ?? throw new ModuleException('The account sign-in was incorrect or your account is disabled temporarily. Please wait and try again later.');
        $this->panel->enter($admin);

        return redirect()->intended(route('admin'));
    }

    public function logout(): RedirectResponse
    {
        $this->panel->leave();

        return redirect()->route('admin.login');
    }
}
