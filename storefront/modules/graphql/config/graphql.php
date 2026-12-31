<?php

return [
    // the address, the one of Magento
    'path' => env('GRAPHQL_PATH', 'graphql'),
    // requests in a minute from one address, 0 is without a limit; a frontend with its own server asks for all its visitors from one address
    'limit' => (int) env('GRAPHQL_LIMIT', env('STORE_API_LIMIT', 300)),
    // can a program ask what types there are? The tools of developers and some frontends need it
    'introspection' => (bool) env('GRAPHQL_INTROSPECTION', true),
    // a question that is deeper or bigger is refused; Magento has the same two limits
    'depth' => (int) env('GRAPHQL_DEPTH', 20),
    'complexity' => (int) env('GRAPHQL_COMPLEXITY', 1000),
    // files .graphqls of your own: they add types, and fields to the types that are here already
    'schemas' => [],
    // other classes for fields: 'ProductInterface.name' => App\GraphQl\Name::class. They win over @resolver of a file
    'resolvers' => [],
];
