<?php

namespace App\Admin;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Laragento\Models\AdminUser;
use Laragento\Modules\Admins;
use Laragento\Modules\Settings;

/** The admin of this request and what this admin may see. In the session there are only the ID, a mark of the password and the time */
class Panel
{
    protected AdminUser|false|null $admin = false;

    /** @var array<string, bool> what was asked already in this request */
    protected array $allowed = [];

    /** @var array<string, Grid>|null */
    protected ?array $grids = null;

    public function __construct(protected Session $session, protected Admins $admins, protected Settings $settings) {}

    public function admin(): ?AdminUser
    {
        if ($this->admin === false) {
            $this->admin = $this->read();
            $this->admin ? $this->session->put('admin.seen', time()) : $this->session->forget('admin');
        }

        return $this->admin;
    }

    protected function read(): ?AdminUser
    {
        $known = $this->session->get('admin');
        // as long as in Stores > Configuration > Admin > Security
        if (! $known || time() > $known['seen'] + max(60, (int) $this->settings->get('admin/security/session_lifetime'))) {
            return null;
        }
        $admin = $this->admins->find($known['id']);

        // a new password ends the old visits
        return $admin && hash_equals($known['mark'], $this->mark($admin)) ? $admin : null;
    }

    public function enter(AdminUser $admin): void
    {
        $this->session->regenerate();
        $this->session->put('admin', ['id' => (int) $admin->user_id, 'mark' => $this->mark($admin), 'seen' => time()]);
        $this->admins->entered($admin);
        $this->admin = $admin;
        $this->forget();
    }

    public function leave(): void
    {
        $this->session->forget('admin');
        $this->session->regenerate();
        $this->admin = null;
        $this->forget();
    }

    public function isAllowed(string $resource): bool
    {
        return $this->allowed[$resource] ??= $this->admin() && $this->admins->isAllowed($this->admin(), $resource);
    }

    /** @return array<string, Grid> the ones that this admin may see */
    public function grids(): array
    {
        return $this->grids ??= array_filter(array_map(app(...), config('admin.grids')), fn (Grid $grid) => $this->isAllowed($grid->resource()));
    }

    /** By the address: the form of the login has no name of a route */
    public function isAt(?Request $request = null): bool
    {
        $request ??= app('request');
        $path = trim(config('admin.path'), '/');

        // no address: the panel is off, and "/*" would be the home page
        return $path !== '' && $request->is($path, "{$path}/*");
    }

    protected function forget(): void
    {
        $this->allowed = [];
        $this->grids = null;
    }

    protected function mark(AdminUser $admin): string
    {
        return hash_hmac('sha256', $admin->password, config('app.key'));
    }
}
