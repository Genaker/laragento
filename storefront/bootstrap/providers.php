<?php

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
    ShoppingListsProvider::class,
    AppServiceProvider::class,
];
