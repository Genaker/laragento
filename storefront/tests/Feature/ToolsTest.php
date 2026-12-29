<?php

namespace Tests\Feature;

use App\Jobs\SendOrderEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laragento\Events\OrderPlaced;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Pulse\PulseServiceProvider;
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
        Telescope::store($this->app->make(\Laravel\Telescope\Contracts\EntriesRepository::class));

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
        Telescope::store($this->app->make(\Laravel\Telescope\Contracts\EntriesRepository::class));
        $content = DB::connection('tools')->table('telescope_entries')->where('type', 'exception')->value('content');
        $this->assertStringContainsString('no_such_table', $content);
        $this->assertStringNotContainsString('somebody@example.com', $content);
    }

    public function test_pulse_remembers_slow_pages(): void
    {
        $this->turnOn('pulse');
        config(['pulse.recorders.'.\Laravel\Pulse\Recorders\SlowRequests::class.'.threshold' => 0]);
        $this->get(self::PAGE)->assertOk();
        Pulse::ingest();
        $this->assertGreaterThan(0, DB::connection('tools')->table('pulse_entries')->where('type', 'slow_request')->count());
        $this->get('/pulse', $this->login())->assertOk()->assertSee('pulse.slow-requests');
    }

    public function test_the_email_of_an_order_goes_to_the_queue_only_when_there_is_one(): void
    {
        Queue::fake();
        event(new OrderPlaced('000000000', 1));
        $this->app->terminate();
        Queue::assertNothingPushed();

        config(['queue.default' => 'database']);
        event(new OrderPlaced('000000001', 1));
        $this->app->terminate();
        Queue::assertPushed(SendOrderEmail::class, fn ($job) => $job->number === '000000001');
    }

    public function test_the_queue_tries_again_when_the_mail_server_does_not_answer(): void
    {
        $this->turnOn('');
        config(['queue.default' => 'database']);
        $this->setting('sales_email/order/enabled', 1);
        $this->setting('sales_email/general/async_sending', 0);
        $order = DB::table('sales_order')->whereNotIn('state', ['pending_payment', 'canceled'])->orderByDesc('entity_id')->first();
        DB::table('sales_order')->where('entity_id', $order->entity_id)->update(['email_sent' => null]);
        $isSent = fn () => (int) DB::table('sales_order')->where('entity_id', $order->entity_id)->value('email_sent') === 1;
        $jobs = fn () => DB::connection('tools')->table('jobs');
        config(['mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1], 'mail.default' => 'broken']);

        SendOrderEmail::dispatch($order->increment_id, 'http://localhost');
        $this->assertSame(1, $jobs()->count());
        $this->artisan('queue:work', ['--stop-when-empty' => true]);
        $this->assertFalse($isSent());
        $this->assertSame(1, $jobs()->count(), 'it waits for the next time');

        config(['mail.default' => 'array']);
        Mail::forgetMailers();
        $jobs()->update(['available_at' => 0]);
        $this->artisan('queue:work', ['--stop-when-empty' => true]);
        $this->assertTrue($isSent());
        $this->assertSame(0, $jobs()->count());
        $this->assertSame(0, DB::connection('tools')->table('failed_jobs')->count());
    }

    private function turnOn(string $tools): void
    {
        $this->env(['STORE_TOOLS' => $tools, 'STORE_TOOLS_PASSWORD' => 'secret', 'STORE_TOOLS_DATABASE' => $this->file()]);
        $this->refreshApplication();
        $this->artisan('laragento:tools:install')->assertSuccessful();
        $this->beginDatabaseTransaction();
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
    }
}
