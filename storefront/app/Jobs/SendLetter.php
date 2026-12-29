<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;

/** A letter of plain text, see App\Letters. In the queue it is encrypted: it can have a link for a new password, which works for two hours */
class SendLetter implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [60, 300, 1800];

    public function __construct(public string $to, public string $subject, public string $text) {}

    public function handle(): void
    {
        Mail::raw($this->text, fn ($message) => $message->to($this->to)->subject($this->subject));
    }
}
