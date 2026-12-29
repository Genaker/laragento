<?php

use App\B2B\B2BProvider;
use App\Providers\AppServiceProvider;
use App\Providers\EnterpriseProvider;
use App\Providers\StoreProvider;
use App\Providers\ThemeProvider;
use App\Providers\ToolsProvider;
use App\ShoppingLists\ShoppingListsProvider;

return [
    ThemeProvider::class,
    StoreProvider::class,
    ToolsProvider::class,
    EnterpriseProvider::class,
    B2BProvider::class,
    ShoppingListsProvider::class,
    AppServiceProvider::class,
];
