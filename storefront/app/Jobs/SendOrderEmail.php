<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laragento\Modules\Emails;

/** The e-mail of an order, see App\Letters. In the queue it is tried again: in a minute, then after five more, half an hour and two hours */
class SendOrderEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public string $number, public string $url) {}

    public function handle(): void
    {
        Emails::make()->sendOrder($this->number, $this->url);
    }
}
