<?php

namespace Laragento\Modules;

use Carbon\CarbonImmutable;
use Laragento\Models\AdminUser;

/**
 * The users of the admin panel of Magento: the same names, passwords, blocks after mistakes, and roles.
 * The key of Magento is not needed: a hash of a password has its salt inside. Codes of two-factor authentication are not asked for.
 *
 *   $admin = Admins::make()->login($name, $password);        // null when it is wrong, blocked or switched off
 *   Admins::make()->isAllowed($admin, 'Magento_Sales::sales_order');            // in System > User Roles
 */
class Admins extends Module
{
    private const ALL = 'Magento_Backend::all';

    /** A hash that no password has: a name that does not exist is checked as long as a real one */
    private const NOBODY = '0:00000000000000000000000000000000:3_32_2_67108864';

    public function find(int $id): ?AdminUser
    {
        $admin = AdminUser::find($id);

        return $admin && $admin->is_active && ! $this->isExpired($admin) ? $admin : null;
    }

    /** Checks the password; call entered() after it */
    public function login(string $name, #[\SensitiveParameter] string $password): ?AdminUser
    {
        $admin = $name === '' ? null : $this->firstInAnyCase(fn () => AdminUser::query(), 'username', $name);
        if ($admin && Settings::make()->isOn('admin/security/use_case_sensitive_login') && $admin->username !== $name) {
            $admin = null;
        }
        $isRight = MagentoPassword::make()->check($password, $admin->password ?? self::NOBODY);
        if (! $admin || $this->isLocked($admin)) {
            return null;
        }
        if (! $isRight) {
            $this->countMistake($admin);

            return null;
        }
        if (! $admin->is_active || $this->isExpired($admin) || $this->role($admin) === null) {
            return null;
        }
        if ($this->isPasswordOld($admin)) {
            throw new ModuleException('The password is too old. Change it in the admin panel of Magento first');
        }
        $this->update($admin, ['failures_num' => 0, 'first_failure' => null, 'lock_expires' => null]);

        return $admin;
    }

    /** Magento shows the last login in the list of users */
    public function entered(AdminUser $admin): void
    {
        $this->update($admin, ['logdate' => gmdate('Y-m-d H:i:s'), 'lognum' => (int) $admin->lognum + 1]);
    }

    /** @param string $resource as in acl.xml of Magento: Magento_Sales::sales_order */
    public function isAllowed(AdminUser $admin, string $resource): bool
    {
        $role = $this->role($admin);

        return $role !== null && $this->table('authorization_rule')->where('role_id', $role)->whereIn('resource_id', [self::ALL, $resource])
            ->where('permission', 'allow')->exists();
    }

    public function isLocked(AdminUser $admin): bool
    {
        $until = $admin->getRawOriginal('lock_expires');

        return $until !== null && CarbonImmutable::parse($until, 'UTC')->isFuture();
    }

    // inside

    /** ID of the role; a user without one is not let in */
    protected function role(AdminUser $admin): ?int
    {
        // 2 is a user of the admin panel, the others are integrations and customers
        $id = $this->table('authorization_role')->where('user_id', $admin->user_id)->where('user_type', '2')->where('role_type', 'U')->value('parent_id');

        return $id ? (int) $id : null;
    }

    /** The user was made for some time only */
    protected function isExpired(AdminUser $admin): bool
    {
        return $this->table('admin_user_expiration')->where('user_id', $admin->user_id)->where('expires_at', '<=', gmdate('Y-m-d H:i:s'))->exists();
    }

    protected function isPasswordOld(AdminUser $admin): bool
    {
        $days = (int) Settings::make()->get('admin/security/password_lifetime');
        if ($days <= 0 || ! Settings::make()->isOn('admin/security/password_is_forced')) {
            return false;
        }
        $changed = $this->table('admin_passwords')->where('user_id', $admin->user_id)->max('last_updated');

        return $changed && $changed + $days * 86400 < time();
    }

    protected function countMistake(AdminUser $admin): void
    {
        $limit = (int) Settings::make()->get('admin/security/lockout_failures');
        $minutes = (int) Settings::make()->get('admin/security/lockout_threshold');
        if (! $limit || ! $minutes) {
            return;
        }
        // the row is locked, so mistakes made at the same time are all counted
        $this->db()->transaction(function () use ($admin, $limit, $minutes) {
            $row = $this->table('admin_user')->where('user_id', $admin->user_id)->lockForUpdate()->first(['failures_num', 'first_failure']);
            $mistakes = (int) $row->failures_num + 1;
            $changes = ['failures_num' => $mistakes];
            if ($mistakes === 1 || ! $row->first_failure || CarbonImmutable::parse($row->first_failure, 'UTC')->addMinutes($minutes)->isPast()) {
                $changes = ['failures_num' => 1, 'first_failure' => gmdate('Y-m-d H:i:s'), 'lock_expires' => null];
            } elseif ($mistakes >= $limit) {
                $changes['lock_expires'] = gmdate('Y-m-d H:i:s', time() + $minutes * 60);
            }
            $this->update($admin, $changes);
        });
    }

    protected function update(AdminUser $admin, array $changes): void
    {
        $this->table('admin_user')->where('user_id', $admin->user_id)->update($changes);
    }
}
