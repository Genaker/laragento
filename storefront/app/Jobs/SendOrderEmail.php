<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laragento\Modules\Emails;

/** The e-mail of an order that the mail server has not taken at once, when the store has a queue. The first try here is a minute after that */
class SendOrderEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [300, 1800, 7200];

    public function __construct(public string $number, public string $url) {}

    public function handle(): void
    {
        Emails::sendOrder($this->number, $this->url);
    }
}
