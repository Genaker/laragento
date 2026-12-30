<?php

namespace Tests;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laragento\Modules\MagentoPassword;

/** Everything of STORE_ENTERPRISE is on in the tests that use this. In all the others it is off, so they show that nothing of it is there by default */
trait Enterprise
{
    protected function features(): string
    {
        return 'gift-cards,store-credit,points,shopping-lists,b2b';
    }

    public function createApplication()
    {
        $settings = ['STORE_ENTERPRISE' => $this->features(), 'STORE_GIFT_CARDS' => '24-MB04', 'STORE_GIFT_CARD_DAYS' => '30',
            'STORE_POINTS_EARN' => '1', 'STORE_POINTS_WORTH' => '0.01'];
        // Laravel looks into $_SERVER first
        $before = [$_SERVER, $_ENV];
        $_SERVER = $settings + $_SERVER;
        $_ENV = $settings + $_ENV;
        try {
            $app = parent::createApplication();
        } finally {
            [$_SERVER, $_ENV] = $before;
        }
        // before the transaction of the test: MySQL ends it when a table is made
        $migrator = $app->make('migrator');
        $ran = $migrator->repositoryExists() ? count($migrator->getRepository()->getRan()) : 0;
        count($migrator->getMigrationFiles([database_path('migrations'), ...$migrator->paths()])) > $ran && Artisan::call('migrate', ['--force' => true]);

        return $app;
    }

    private function admin(string $resource = 'Magento_Backend::all'): void
    {
        $id = (int) DB::table('admin_user')->insertGetId(['username' => 'laragento-admin', 'email' => 'laragento-admin@example.com', 'firstname' => 'Anna', 'lastname' => 'Bond',
            'is_active' => 1, 'password' => MagentoPassword::make()->hash('Strong-pass-1')], 'user_id');
        $role = fn (int $parent, string $type, int $user) => (int) DB::table('authorization_role')->insertGetId(['parent_id' => $parent, 'tree_level' => $parent ? 2 : 1,
            'sort_order' => 0, 'role_type' => $type, 'user_id' => $user, 'user_type' => '2', 'role_name' => 'laragento-admin'], 'role_id');
        $group = $role(0, 'G', 0);
        $role($group, 'U', $id);
        DB::table('authorization_rule')->insert(['role_id' => $group, 'resource_id' => $resource, 'permission' => 'allow']);
        $this->post('/manage/login', ['username' => 'laragento-admin', 'password' => 'Strong-pass-1']);
    }
}
