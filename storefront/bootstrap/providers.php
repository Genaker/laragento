<?php

use App\Providers\AppServiceProvider;
use App\Providers\EnterpriseProvider;
use App\Providers\StoreProvider;
use App\Providers\ThemeProvider;
use App\Providers\ToolsProvider;

return [
    ThemeProvider::class,
    StoreProvider::class,
    ToolsProvider::class,
    EnterpriseProvider::class,
    AppServiceProvider::class,
];
