<?php

namespace App;

use Laravel\Telescope\Watchers\QueryWatcher as Watcher;

/** Telescope writes the values into the queries. In a working store they are names, addresses and keys of customers, so there "?" stays */
class QueryWatcher extends Watcher
{
    public function replaceBindings($event)
    {
        return app()->environment('local') ? parent::replaceBindings($event) : $event->sql;
    }
}
