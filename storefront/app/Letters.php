<?php

namespace App;

use App\Jobs\SendDocumentEmail;
use App\Jobs\SendLetter;
use App\Jobs\SendOrderEmail;

/** All letters of the store. They are sent at once, or by the queue with STORE_EMAIL_QUEUE=true */
class Letters
{
    public function send(SendDocumentEmail|SendLetter|SendOrderEmail $letter): void
    {
        if (config('store.email_queue')) {
            try {
                // sync is not a queue: then it is the table in the file of SQLite
                app('queue')->connection($this->connection())->push($letter);

                return;
            } catch (\Throwable $e) {
                // the queue does not work, but the customer waits for the letter
                report($e);
            }
        }
        $letter->handle();
    }

    public function connection(): string
    {
        return config('queue.default') === 'sync' ? 'database' : config('queue.default');
    }
}
