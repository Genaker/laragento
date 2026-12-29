<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Laragento\Modules\Emails;

/** The e-mail about an invoice, a shipment or a creditmemo, see App\Letters */
class SendDocumentEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public array $backoff = [60, 300, 1800, 7200];

    public function __construct(public string $type, public string $number, public string $url) {}

    public function handle(): bool
    {
        return match ($this->type) {
            'invoice' => Emails::make()->sendInvoice($this->number, $this->url),
            'shipment' => Emails::make()->sendShipment($this->number, $this->url),
            'creditmemo' => Emails::make()->sendCreditmemo($this->number, $this->url),
        };
    }
}
