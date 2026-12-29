<?php

namespace Tests\Feature;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laragento\Modules\Customers;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Pulse\PulseServiceProvider;
use Laravel\Pulse\Recorders\SlowRequests;
use Laravel\Telescope\Contracts\EntriesRepository;
use Laravel\Telescope\Telescope;
use Laravel\Telescope\TelescopeServiceProvider;
use Tests\TestCase;

/** Pulse, Telescope and the queue: off without the settings, and with them their tables are not in the database of Magento */
class ToolsTest extends TestCase
{
    private const PAGE = '/chaz-kangeroo-hoodie.html';

    private ?string $file = null;

    protected function tearDown(): void
    {
        class_exists(Telescope::class, false) && Telescope::stopRecording();
        parent::tearDown();
        if ($this->file) {
            array_map(fn ($file) => is_file($file) && unlink($file), [$this->file, "{$this->file}-wal", "{$this->file}-shm"]);
        }
        $this->env(['STORE_TOOLS' => null, 'STORE_TOOLS_PASSWORD' => null, 'STORE_TOOLS_DATABASE' => null]);
    }

    public function test_they_are_not_even_loaded_without_the_setting(): void
    {
        $this->env(['STORE_TOOLS' => '', 'STORE_TOOLS_DATABASE' => $this->file()]);
        $this->refreshApplication();
        $this->assertFalse($this->app->providerIsLoaded(PulseServiceProvider::class));
        $this->assertFalse($this->app->providerIsLoaded(TelescopeServiceProvider::class));
        $this->get('/pulse')->assertNotFound();
        $this->get('/telescope')->assertNotFound();
    }

    public function test_the_store_works_before_the_tables_are_made(): void
    {
        $this->env(['STORE_TOOLS' => 'pulse,telescope', 'STORE_TOOLS_PASSWORD' => 'secret', 'STORE_TOOLS_DATABASE' => sys_get_temp_dir().'/laragento-no-such-file.sqlite']);
        $this->refreshApplication();
        $this->get(self::PAGE)->assertOk();
        $this->get('/telescope')->assertNotFound();
    }

    /** After "php artisan config:cache" there is no .env any more, only the files of config */
    public function test_the_limits_of_pulse_are_in_the_configuration(): void
    {
        $this->assertSame([500, 100, 1000], [config('tools.slow_request'), config('tools.slow_query'), config('tools.query_length')]);
        $code = '';
        foreach (['app', 'routes', 'bootstrap/app.php'] as $place) {
            $files = is_file(base_path($place)) ? [base_path($place)] : array_map(strval(...), File::allFiles(base_path($place)));
            $code .= implode('', array_map('file_get_contents', $files));
        }
        $this->assertDoesNotMatchRegularExpression('/(?<![\w>:$])env\(/', $code);
    }

    public function test_only_the_password_opens_them(): void
    {
        $this->turnOn('pulse,telescope');
        foreach (['/pulse', '/telescope', '/telescope/requests'] as $page) {
            $this->get($page)->assertUnauthorized()->assertHeader('WWW-Authenticate');
            $this->get($page, $this->login('admin', 'wrong'))->assertUnauthorized();
            $this->get($page, $this->login())->assertOk();
        }
        $this->postJson('/telescope/telescope-api/requests')->assertUnauthorized();
        config(['tools.password' => '']);
        $this->get('/pulse', $this->login('admin', ''))->assertUnauthorized();
    }

    public function test_it_is_closed_after_many_wrong_passwords(): void
    {
        $this->turnOn('telescope');
        for ($i = 0; $i < 10; $i++) {
            $this->get('/telescope', $this->login('admin', 'wrong'));
        }
        $this->get('/telescope', $this->login())->assertTooManyRequests();
    }

    public function test_their_tables_are_not_in_the_database_of_magento(): void
    {
        $this->turnOn('pulse,telescope');
        foreach (['telescope_entries', 'pulse_entries', 'jobs', 'failed_jobs'] as $table) {
            $this->assertTrue(DB::connection('tools')->getSchemaBuilder()->hasTable($table), $table);
            $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable($table), "{$table} in Magento");
        }
        $this->assertFalse(DB::connection()->getSchemaBuilder()->hasTable('migrations'));
    }

    public function test_telescope_keeps_the_queries_without_the_data_of_customers(): void
    {
        $this->turnOn('telescope');
        $this->post('/customer/login?back=private-word', ['email' => 'somebody@example.com', 'password' => 'a-secret-word']);
        $this->get(self::PAGE)->assertOk();
        $this->get('/customer/reset/15/a-mark?signature=abc');
        Telescope::store($this->app->make(EntriesRepository::class));

        $entries = DB::connection('tools')->table('telescope_entries')->get();
        $requests = $entries->where('type', 'request')->map(fn ($entry) => json_decode($entry->content, true)['uri'])->values()->all();
        $this->assertContains(self::PAGE, $requests);
        $this->assertContains('/customer/login', $requests);
        $this->assertGreaterThan(5, $entries->where('type', 'query')->count());
        $all = $entries->pluck('content')->implode("\n");
        foreach (['somebody@example.com', 'a-secret-word', 'private-word', 'a-mark', 'signature', '127.0.0.1'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_an_error_of_the_database_is_kept_without_the_values(): void
    {
        $this->turnOn('telescope');
        try {
            DB::transaction(fn () => DB::table('no_such_table')->where('email', 'somebody@example.com')->get());
        } catch (\Throwable $e) {
            report($e);
        }
        Telescope::store($this->app->make(EntriesRepository::class));
        $content = DB::connection('tools')->table('telescope_entries')->where('type', 'exception')->value('content');
        $this->assertStringContainsString('no_such_table', $content);
        $this->assertStringNotContainsString('somebody@example.com', $content);
    }

    public function test_pulse_remembers_slow_pages(): void
    {
        $this->turnOn('pulse');
        config(['pulse.recorders.'.SlowRequests::class.'.threshold' => 0]);
        $this->get(self::PAGE)->assertOk();
        Pulse::ingest();
        $this->assertGreaterThan(0, DB::connection('tools')->table('pulse_entries')->where('type', 'slow_request')->count());
        $this->get('/pulse', $this->login())->assertOk()->assertSee('pulse.slow-requests');
    }

    public function test_letters_are_sent_at_once_without_the_setting(): void
    {
        Queue::fake();
        // also when the application has a queue for something else
        config(['queue.default' => 'database']);
        $isSent = $this->order();
        $this->assertTrue($isSent());
        Queue::assertNothingPushed();
    }

    public function test_a_broken_mail_server_stops_no_order(): void
    {
        Queue::fake();
        $this->breakMail();
        $isSent = $this->order();
        $this->assertFalse($isSent());
        Queue::assertNothingPushed();
    }

    public function test_the_queue_sends_the_email_of_an_order_and_tries_again(): void
    {
        $this->turnOn('');
        config(['store.email_queue' => true]);
        $isSent = $this->order();
        $this->assertFalse($isSent());
        $this->assertSame(1, $this->jobs()->count());

        $this->breakMail();
        $this->work();
        $this->assertFalse($isSent());
        $this->assertSame(1, $this->jobs()->count(), 'it waits for the next time');
        $this->assertEqualsWithDelta(time() + 60, $this->jobs()->value('available_at'), 5);

        config(['mail.default' => 'array']);
        Mail::forgetMailers();
        $this->work();
        $this->assertTrue($isSent());
        $this->assertSame(0, $this->jobs()->count());
        $this->assertSame(0, DB::connection('tools')->table('failed_jobs')->count());
    }

    public function test_the_queue_sends_the_link_for_a_new_password_and_keeps_it_encrypted(): void
    {
        $this->turnOn('');
        config(['store.email_queue' => true]);
        Customers::make()->register('tools@example.com', 'Password-123', 'Anna', 'Bond', 1);
        $sent = fn () => Mail::mailer('array')->getSymfonyTransport()->messages();
        $before = $sent()->count();
        $this->post('/customer/forgot', ['email' => 'tools@example.com'])->assertRedirect('/customer/login');
        $this->assertCount($before, $sent());
        $payload = $this->jobs()->sole()->payload;
        $this->assertStringNotContainsString('tools@example.com', $payload);
        $this->assertStringNotContainsString('customer/reset', stripslashes($payload));
        $this->work();
        $this->assertCount($before + 1, $sent());
        $this->assertStringContainsString('/customer/reset/', $sent()->last()->getOriginalMessage()->getTextBody());
    }

    public function test_a_letter_is_sent_at_once_when_the_queue_has_no_tables(): void
    {
        config(['store.email_queue' => true, 'database.connections.tools.database' => sys_get_temp_dir().'/laragento-no-such-file.sqlite']);
        $isSent = $this->order();
        $this->assertTrue($isSent());
    }

    private function jobs(): Builder
    {
        return DB::connection('tools')->table('jobs');
    }

    /** What the scheduler does every minute */
    private function work(): void
    {
        $this->jobs()->update(['available_at' => 0]);
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true])->run();
    }

    /** @return \Closure whether the e-mail about the order is sent */
    private function order(): \Closure
    {
        $this->setting('sales_email/order/enabled', 1);
        $this->setting('sales_email/general/async_sending', 0);
        $this->add('24-MB01')->assertOk();
        $this->postJson('/checkout', ['email' => 'tools@example.com', 'address' => self::ADDRESS, 'method' => 'flatrate_flatrate', 'payment' => 'checkmo'])->assertOk();

        return fn () => (int) DB::table('sales_order')->where('customer_email', 'tools@example.com')->sole()->email_sent === 1;
    }

    private function breakMail(): void
    {
        config(['mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1], 'mail.default' => 'broken']);
    }

    private function turnOn(string $tools): void
    {
        $this->env(['STORE_TOOLS' => $tools, 'STORE_TOOLS_PASSWORD' => 'secret', 'STORE_TOOLS_DATABASE' => $this->file()]);
        // the application before this one must not hold the rows
        DB::rollBack();
        DB::disconnect();
        $this->refreshApplication();
        $this->artisan('laragento:tools:install')->assertSuccessful();
        $this->beginDatabaseTransaction();
        $this->prepareShop();
    }

    private function file(): string
    {
        return $this->file ??= tempnam(sys_get_temp_dir(), 'laragento-tools');
    }

    private function login(string $user = 'admin', string $password = 'secret'): array
    {
        return ['Authorization' => 'Basic '.base64_encode("{$user}:{$password}"), 'PHP_AUTH_USER' => $user, 'PHP_AUTH_PW' => $password];
    }

    private function env(array $values): void
    {
        foreach ($values as $name => $value) {
            if ($value === null) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            } else {
                putenv("{$name}={$value}");
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
        }
        // a new reader: the old one puts the empty values of .env over these
        Env::enablePutenv();
    }
}
