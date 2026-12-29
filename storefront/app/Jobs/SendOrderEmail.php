<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laragento\Modules\Emails;

/** The e-mail of an order when the store has a queue. If the mail server does not answer, it is sent later: in a minute, in five and so on */
class SendOrderEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public string $number, public string $url) {}

    public function handle(): void
    {
        Emails::sendOrder($this->number, $this->url);
    }
}
