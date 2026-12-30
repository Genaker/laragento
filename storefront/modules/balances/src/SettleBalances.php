<?php

namespace Laragento\Balances;

use Illuminate\Console\Command;

class SettleBalances extends Command
{
    protected $signature = 'laragento:balances:settle';

    protected $description = 'Gift cards, credit and points after what was done in Magento: canceled, refunded, complete';

    public function handle(Credits $credits): void
    {
        foreach ($credits->settle() as $what => $count) {
            $this->line("{$what}: {$count}");
        }
    }
}
