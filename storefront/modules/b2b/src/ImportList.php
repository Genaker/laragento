<?php

namespace Laragento\B2B;

use Illuminate\Console\Command;
use Laragento\Modules\ModuleException;

/** php artisan laragento:import customer-prices prices.csv, see CsvFile */
class ImportList extends Command
{
    protected $signature = 'laragento:import {list : companies, baskets, customer-prices or customer-catalog} {file : CSV}';

    protected $description = 'Companies, baskets, prices and the catalog of customers from a file';

    public function handle(): int
    {
        $list = $this->argument('list');
        $class = config('b2b.files')[$list] ?? null;
        if (! $class || ! isset(config('admin.grids')[$list])) {
            $this->error('There is no such list, or it is off in STORE_ENTERPRISE');

            return self::FAILURE;
        }
        try {
            $done = app($class)->import($this->argument('file'), author: 'import');
        } catch (ModuleException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Rows saved: {$done['saved']}, removed: {$done['removed']}");

        return self::SUCCESS;
    }
}
