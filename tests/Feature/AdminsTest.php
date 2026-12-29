<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\Admins;
use Laragento\Modules\Cache;
use Laragento\Modules\ModuleException;
use Laragento\Modules\MagentoPassword;
use Tests\TestCase;

class AdminsTest extends TestCase
{
    use DatabaseTransactions;

    private const NAME = 'laragento-admin';

    private const PASSWORD = 'Strong-pass-1';

    private int $id;

    protected function setUp(): void
    {
        parent::setUp();
        $this->skipUnlessDatabaseReachable();
        $this->id = (int) DB::table('admin_user')->insertGetId([
            'username' => self::NAME, 'email' => 'laragento-admin@example.com', 'firstname' => 'Anna', 'lastname' => 'Bond', 'is_active' => 1,
            'password' => MagentoPassword::make()->hash(self::PASSWORD),
        ], 'user_id');
        $role = $this->role(0, 'G', 0);
        $this->role($role, 'U', $this->id);
        foreach (['Magento_Sales::sales_order' => 'allow', 'Magento_Customer::manage' => 'deny'] as $resource => $permission) {
            DB::table('authorization_rule')->insert(['role_id' => $role, 'resource_id' => $resource, 'permission' => $permission]);
        }
        foreach (['lockout_failures' => 3, 'lockout_threshold' => 30, 'use_case_sensitive_login' => 0] as $name => $value) {
            $this->setting("admin/security/{$name}", $value);
        }
    }

    public function test_the_password_and_the_role(): void
    {
        $admin = Admins::make()->login(self::NAME, self::PASSWORD);
        $this->assertSame($this->id, (int) $admin->user_id);
        $this->assertTrue(Admins::make()->isAllowed($admin, 'Magento_Sales::sales_order'));
        $this->assertFalse(Admins::make()->isAllowed($admin, 'Magento_Customer::manage'));
        $this->assertFalse(Admins::make()->isAllowed($admin, 'Magento_Catalog::products'));
        DB::table('authorization_rule')->insert(['role_id' => DB::table('authorization_role')->where('user_id', $this->id)->value('parent_id'), 'resource_id' => 'Magento_Backend::all', 'permission' => 'allow']);
        $this->assertTrue(Admins::make()->isAllowed($admin, 'Magento_Catalog::products'));
        Admins::make()->entered($admin);
        $this->assertSame(1, (int) DB::table('admin_user')->where('user_id', $this->id)->value('lognum'));
        $this->assertNull(Admins::make()->login('nobody', self::PASSWORD));
        $this->assertNull(Admins::make()->login('', ''));

        $this->assertNotNull(Admins::make()->login(strtoupper(self::NAME), self::PASSWORD));
        $this->setting('admin/security/use_case_sensitive_login', 1);
        $this->assertNull(Admins::make()->login(strtoupper(self::NAME), self::PASSWORD));
    }

    public function test_who_is_not_let_in(): void
    {
        $user = fn () => DB::table('admin_user')->where('user_id', $this->id);
        $user()->update(['is_active' => 0]);
        $this->assertNull(Admins::make()->login(self::NAME, self::PASSWORD));
        $this->assertNull(Admins::make()->find($this->id));
        $user()->update(['is_active' => 1]);
        $this->assertNotNull(Admins::make()->find($this->id));
        DB::table('admin_user_expiration')->insert(['user_id' => $this->id, 'expires_at' => '2020-01-01 00:00:00']);
        $this->assertNull(Admins::make()->login(self::NAME, self::PASSWORD));
        $this->assertNull(Admins::make()->find($this->id));
        DB::table('admin_user_expiration')->where('user_id', $this->id)->delete();
        DB::table('authorization_role')->where('user_id', $this->id)->delete();
        $this->assertNull(Admins::make()->login(self::NAME, self::PASSWORD), 'No role');
    }

    public function test_an_old_password(): void
    {
        DB::table('admin_passwords')->insert(['user_id' => $this->id, 'password_hash' => 'x', 'expires' => 0, 'last_updated' => time() - 91 * 86400]);
        $this->setting('admin/security/password_is_forced', 0);
        $this->assertNotNull(Admins::make()->login(self::NAME, self::PASSWORD));
        $this->setting('admin/security/password_is_forced', 1);
        $this->setting('admin/security/password_lifetime', 90);
        $this->expectException(ModuleException::class);
        Admins::make()->login(self::NAME, self::PASSWORD);
    }

    public function test_a_block_after_mistakes(): void
    {
        foreach ([1, 2] as $mistake) {
            $this->assertNull(Admins::make()->login(self::NAME, 'wrong'));
        }
        $this->assertNotNull(Admins::make()->login(self::NAME, self::PASSWORD), 'The count starts again');
        foreach ([1, 2, 3] as $mistake) {
            $this->assertNull(Admins::make()->login(self::NAME, 'wrong'));
        }
        $this->assertNull(Admins::make()->login(self::NAME, self::PASSWORD), 'Blocked');
        DB::table('admin_user')->where('user_id', $this->id)->update(['lock_expires' => gmdate('Y-m-d H:i:s', time() - 5)]);
        $this->assertNotNull(Admins::make()->login(self::NAME, self::PASSWORD));
    }

    private function role(int $parent, string $type, int $user): int
    {
        return (int) DB::table('authorization_role')->insertGetId([
            'parent_id' => $parent, 'tree_level' => $parent ? 2 : 1, 'sort_order' => 0, 'role_type' => $type, 'user_id' => $user, 'user_type' => '2', 'role_name' => self::NAME,
        ], 'role_id');
    }

    private function setting(string $path, mixed $value): void
    {
        DB::table('core_config_data')->updateOrInsert(['scope' => 'default', 'scope_id' => 0, 'path' => $path], ['value' => $value]);
        Cache::make()->clear();
    }
}
