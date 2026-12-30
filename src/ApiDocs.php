<?php

namespace Laragento;

use Laragento\JsonApi\JsonApi;
use Laragento\Modules\Comparisons;
use Laragento\Modules\Products;

/**
 * The description of the API in the format OpenAPI 3, for Swagger UI and for programs that write clients. See Api::docs()
 *
 * The answers are written in short: "name" is a text, "price:number", "name?" can be null, "items:Card[]" is a list of another schema.
 */
class ApiDocs
{
    private const CARD = 'id:integer,sku,type,name,url?,image?,second_image?,price:number?,is_from:boolean,old_price:number?,in_stock:boolean,must_choose:boolean,rating:integer?,reviews:integer';

    private const ADDRESS = 'firstname,lastname,company?,street,city,region_id:integer?,region?,postcode?,country_id,telephone';

    private const SCHEMAS = [
        'Card' => self::CARD,
        'Product' => self::CARD.',description?,short_description?,meta_title?,meta_description?,tiers:Tier[]',
        'ProductWithParts' => 'gallery:Photo[],configurations:Configurations,swatches:object,attributes:Attribute[],options:CustomOption[],related:Card[],upsell:Card[],crosssell:Card[],grouped:object[]',
        'Tier' => 'qty:number,price:number',
        'Photo' => 'image,label?,is_main:boolean,video:any',
        'Configurations' => 'attributes:Choice[],variants:Variant[]',
        'Choice' => 'code,label,options:Option[]',
        'Option' => 'id:integer,label',
        'Variant' => 'id:integer,sku,options:object,price:number?,old_price:number?,in_stock:boolean,image?',
        'Attribute' => 'code,label,value',
        'Comparison' => 'products:Card[],attributes:ComparedAttribute[]',
        'ComparedAttribute' => 'code,label,is_html:boolean,values:object',
        'CustomOption' => 'id:integer,title,type,is_required:boolean,max:integer?,price:number?,percent:number?,sku?,values:object[]',
        'Link' => 'id:integer,name,url?',
        'MenuItem' => 'id:integer,name,url?,children:object[]',
        'Category' => 'id:integer,name,url?,description?,image?,meta_title?,meta_description?,mode,block:integer?,parents:Link[],children:Link[]',
        'CategoryWithProducts' => 'products:ProductList',
        'ProductList' => 'items:Card[],total:integer,page:integer,pages:integer,filters:Filter[],price:PriceRange',
        'FilterList' => 'total:integer,filters:Filter[],price:PriceRange',
        'Filter' => 'code,label,options:FilterOption[]',
        'FilterOption' => 'id:integer,label,count:integer,is_chosen:boolean,swatch:any',
        'PriceRange' => 'min:number?,max:number?',
        'Page' => 'type,id:integer,category:integer?,redirect?,code:integer',
        'StoreView' => 'id:integer,code,name,group:integer,store,website,locale,currency,is_default:boolean',
        'Reviews' => 'items:object[],total:integer,page:integer,pages:integer,summary:object',
        'Rating' => 'id:integer,code,label',
        'Cart' => 'id,items:CartItem[],qty:number?,subtotal:number?,currency?',
        'CartItem' => 'id:integer,sku,name,qty:number,price:number,total:number,own_price:number,own_total:number,product:integer,url?,image?,choice:any',
        'Totals' => 'subtotal:number,subtotal_with_tax:number,discount:number,discount_labels:any,shipping:number?,shipping_with_tax:number?,tax:number,total:number,credits:any,is_tax_inside:boolean,method?,methods:any,coupon?,currency:object',
        'Payment' => 'code,title,text?,fields?:object',
        'Customer' => 'id:integer,email,group:integer,first_name,last_name',
        'Login' => 'token,customer:Customer',
        'Address' => 'id:integer,'.self::ADDRESS.',is_billing:boolean,is_shipping:boolean',
        'OrderList' => 'items:object[],total:integer,page:integer,pages:integer',
        'Reorder' => 'missed:any,cart:Cart',
        'Created' => 'id:integer',
        'OrderNumber' => 'number,payment_url?',
        'PaymentState' => 'number,state',
        'SharingCode' => 'code',
        'SharedWishlist' => 'name,items:object[]',
        'Agreement' => 'id:integer,name,label,html,is_required:boolean',
        'Message' => 'message',
    ];

    /**
     * "method address" => [group, what it does, answer, body as in SCHEMAS (the name with * is required), flags]
     *
     * Flags: include (the parts), list (filters, sort, pages), page, q, customer (a token is required), "200" and so on is the good status
     */
    private const ROUTES = [
        'GET page/{path}' => ['Catalog', 'What is at this address of the shop: a product, a category or a redirect, with its content', 'Page', '', 'include'],
        'GET categories' => ['Catalog', 'The menu', 'MenuItem[]'],
        'GET categories/{id}' => ['Catalog', 'A category. With include=products also its products and filters: the whole page with one request', 'Category', '', 'include list'],
        'GET categories/{id}/products' => ['Catalog', 'The products of a category with the filters', 'ProductList', '', 'list'],
        'GET categories/{id}/filters' => ['Catalog', 'Only the filters, with the number of products for each option', 'FilterList', '', 'filter'],
        'GET search' => ['Catalog', 'Search, with the same filters', 'ProductList', '', 'q list'],
        'GET compare' => ['Products', 'Products side by side, with the attributes that are "Comparable on Storefront". "values" has the ID of a product and its text', 'Comparison', '', 'skus'],
        'GET products/{id}' => ['Products', 'A product by its ID', 'Product', '', 'include'],
        'GET products/sku/{sku}' => ['Products', 'A product by its SKU', 'Product', '', 'include'],
        'GET products/{id}/configurations' => ['Products', 'Sizes and colors with their prices and stock', 'Configurations'],
        'GET products/{id}/swatches' => ['Products', 'Colors and pictures of the options: code of the attribute, ID of the option, swatch', 'any'],
        'GET products/{id}/gallery' => ['Products', 'Photos and videos', 'Photo[]'],
        'GET products/{id}/attributes' => ['Products', 'The table "More Information"', 'Attribute[]'],
        'GET products/{id}/related' => ['Products', 'Related products', 'Card[]'],
        'GET products/{id}/upsell' => ['Products', 'Products that are better', 'Card[]'],
        'GET products/{id}/crosssell' => ['Products', 'Products for the page of the cart', 'Card[]'],
        'GET products/{id}/options' => ['Products', 'Customizable options: an engraving, the date of a ticket', 'CustomOption[]'],
        'GET products/{id}/grouped' => ['Products', 'What is inside a grouped product', 'object[]'],
        'GET products/{id}/reviews' => ['Products', 'Reviews', 'Reviews', '', 'page'],
        'POST products/{id}/reviews' => ['Products', 'A new review. It is seen after an approval in the admin panel', 'Created', 'title*,text*,nickname*,stars:object', '201'],
        'GET ratings' => ['Products', 'What the stars of a review are for: {"stars": {"Rating": 5}}', 'Rating[]'],
        'GET stores' => ['Shop', 'Store views: the languages', 'StoreView[]'],
        'GET currencies' => ['Shop', 'Currencies with their rates', 'object'],
        'GET countries' => ['Shop', 'Countries with their regions', 'object'],
        'GET payments' => ['Shop', 'Ways to pay. "fields" are what the customer fills in: send them as "details" of the order', 'Payment[]', '', 'currency'],
        'GET agreements' => ['Shop', 'Terms and conditions. Send the IDs of the ones that the customer has agreed to as "agreements" of the order', 'Agreement[]'],
        'POST contact' => ['Shop', 'A message of a visitor to the shop, by e-mail', '', 'name*,email*,text*,phone', '204'],
        'POST newsletter' => ['Shop', 'Subscribes the e-mail, or the customer of the token', '', 'email', '204'],
        'DELETE newsletter' => ['Shop', 'Unsubscribes the customer', '', '', 'customer 204'],
        'POST carts' => ['Cart', 'A new cart. Keep its ID', 'Cart', '', '201'],
        'GET carts/{cart}' => ['Cart', 'The cart', 'Cart'],
        'POST carts/{cart}/items' => ['Cart', 'Adds a product: {"sku": "MH01", "options": {"size": "M", "color": "Black"}}; "custom" is for customizable options: {"Engraving": "Anna"}', 'Cart', 'sku*,qty:number,options:object,custom:object'],
        'PUT carts/{cart}/items/{sku}' => ['Cart', 'Changes the quantity', 'Cart', 'qty*:number'],
        'DELETE carts/{cart}/items/{sku}' => ['Cart', 'Removes a product', 'Cart'],
        'PUT carts/{cart}/lines/{line}' => ['Cart', 'Changes the quantity of a line by its "id": two lines can have the same SKU and different options', 'Cart', 'qty*:number'],
        'DELETE carts/{cart}/lines/{line}' => ['Cart', 'Removes a line by its "id"', 'Cart'],
        'PUT carts/{cart}/store' => ['Cart', 'The cart in another language or currency', 'Cart', 'store,currency'],
        'PUT carts/{cart}/coupon' => ['Cart', 'A coupon; an empty code takes it off', 'Cart', 'code*'],
        'GET carts/{cart}/totals' => ['Checkout', 'Discounts, taxes, ways of delivery with their prices, and the total', 'Totals', '', 'delivery'],
        'POST carts/{cart}/order' => ['Checkout', 'Places the order. A visitor needs "email"; with "total" the order is refused when the price has changed. Send any unique text as Idempotency-Key: a repeated request gives the same order. For a payment online give return_url and cancel_url, and send the customer to payment_url of the answer', 'OrderNumber',
            'email,address*:NewAddress,billing:NewAddress,method,payment*,total:number,agreements:integer[],details:object,return_url,cancel_url', '201'],
        'GET carts/{cart}/payment' => ['Checkout', 'What is with the payment of the last order of this cart: paid, processing (the bank thinks, or the money comes later), open (it can still be paid) or canceled', 'PaymentState'],
        'DELETE carts/{cart}/payment' => ['Checkout', 'The customer does not want to pay: the order is canceled, the cart is open again', 'PaymentState'],
        'POST payments/{code}/webhook' => ['Checkout', 'For the messages of the provider (stripe, paypal, flitt), not for a frontend', 'any'],
        'GET payments/{code}/page/{payment}' => ['Checkout', 'The page for the card, for a provider without its own one (braintree). payment_url leads here', 'any'],
        'POST payments/{code}/page/{payment}' => ['Checkout', 'What the page for the card sends, not for a frontend', 'any'],
        'POST customer/token' => ['Customer', 'Login. The products of "cart" go to the cart of the customer', 'Login', 'email*,password*,cart'],
        'DELETE customer/token' => ['Customer', 'Logout on all devices', '', '', 'customer 204'],
        'POST customer' => ['Customer', 'Registration. With "Require Emails Confirmation" in Magento the answer is 202 with a message and without a token, until the link of the letter is opened', 'Login', 'email*,password*,first_name*,last_name*,cart', '201'],
        'GET customer' => ['Customer', 'Who is logged in', 'Customer', '', 'customer'],
        'PUT customer' => ['Customer', 'Changes the name or the e-mail; a new e-mail needs the password', 'Customer', 'first_name,last_name,email,password', 'customer'],
        'GET customer/addresses' => ['Customer', 'The address book', 'Address[]', '', 'customer'],
        'POST customer/addresses' => ['Customer', 'A new address', 'Address[]', 'NewAddress', 'customer 201'],
        'PUT customer/addresses/{id}' => ['Customer', 'Changes an address', 'Address[]', 'NewAddress', 'customer'],
        'DELETE customer/addresses/{id}' => ['Customer', 'Deletes an address', '', '', 'customer 204'],
        'GET customer/orders' => ['Customer', 'The orders', 'OrderList', '', 'customer page'],
        'POST orders/find' => ['Customer', 'An order of somebody without an account. "proof" is the e-mail or the postcode of the payer', 'object', 'number*,last_name*,proof*'],
        'GET customer/orders/{number}' => ['Customer', 'An order with its invoices, shipments with the tracking numbers, and refunds', 'object', '', 'customer'],
        'POST customer/orders/{number}/reorder' => ['Customer', 'Puts the products of an order into the cart. "missed" cannot be bought now', 'Reorder', '', 'customer'],
        'GET customer/compare' => ['Customer', 'The products to compare, side by side', 'Comparison', '', 'customer'],
        'POST customer/compare' => ['Customer', 'Adds a product to the comparison', 'Comparison', 'sku*', 'customer 201'],
        'DELETE customer/compare' => ['Customer', 'Empties the comparison', '', '', 'customer 204'],
        'DELETE customer/compare/{sku}' => ['Customer', 'Removes a product from the comparison', '', '', 'customer 204'],
        'GET customer/alerts' => ['Customer', 'What the customer waits for: "alert" is stock or price', 'object[]', '', 'customer'],
        'POST customer/alerts' => ['Customer', 'Tell me when it is back in stock (type stock) or when the price is lower (type price). Magento sends the e-mails', 'object[]', 'sku*,type*', 'customer 201'],
        'DELETE customer/alerts/{type}/{product}' => ['Customer', 'Do not tell any more; "product" is the ID', '', '', 'customer 204'],
        'GET customer/wishlist' => ['Customer', 'The wish list', 'object[]', '', 'customer'],
        'POST customer/wishlist' => ['Customer', 'Adds a product', 'object[]', 'sku*,qty:number', 'customer 201'],
        'POST customer/wishlist/share' => ['Customer', 'Opens the wish list for everybody who has the code', 'SharingCode', '', 'customer'],
        'DELETE customer/wishlist/share' => ['Customer', 'Closes the wish list again; the old code never works any more', '', '', 'customer 204'],
        'GET wishlists/{code}' => ['Customer', 'The wish list that somebody has shared, with the first name of the owner', 'SharedWishlist'],
        'DELETE customer/wishlist/{item}' => ['Customer', 'Removes a product', '', '', 'customer 204'],
    ];

    /** @param string $prefix what is before every address: /api */
    public static function document(string $prefix = '/api'): array
    {
        $paths = [];
        foreach (self::ROUTES as $route => $about) {
            [$method, $path] = explode(' ', $route);
            $paths["{$prefix}/{$path}"][strtolower($method)] = self::operation($method, $path, ...$about);
        }
        $schemas = array_map(self::schema(...), self::SCHEMAS);
        // the parts are there only when they were asked for
        $schemas['Product']['properties'] += self::optional('ProductWithParts');
        $schemas['Category']['properties'] += self::optional('CategoryWithProducts');
        $schemas['Page']['properties']['content'] = ['type' => 'object', 'description' => 'Product or Category; nothing for a redirect'];
        $schemas['Document'] = ['type' => 'object', 'externalDocs' => ['url' => 'https://jsonapi.org/format/'], 'description' => 'A document of JSON:API',
            'properties' => ['data' => ['description' => 'One object or a list: type, id, attributes, relationships']]
                + array_fill_keys(['meta', 'links', 'jsonapi'], ['type' => 'object']) + array_fill_keys(['included', 'errors'], ['type' => 'array', 'items' => ['type' => 'object']])];
        unset($schemas['ProductWithParts'], $schemas['CategoryWithProducts']);
        $schemas['NewAddress'] = self::schema(strtr(self::ADDRESS, ['firstname' => 'firstname*', 'lastname' => 'lastname*', 'street' => 'street*', 'city' => 'city*',
            'country_id' => 'country_id*', 'telephone' => 'telephone*']).',is_default:boolean', true);

        return [
            'openapi' => '3.0.3',
            'info' => [
                'title' => 'Laragento API', 'version' => '1',
                'description' => 'The shop as JSON. Every address for reading takes `fields`: `fields=name,price,gallery.image` leaves only these fields, '
                    .'and the rest of a product is not even read from the database. The header `Store` chooses the store view. '
                    ."\n\nWith the header `Accept: ".JsonApi::TYPE.'` the same addresses answer in the standard [JSON:API](https://jsonapi.org), with its words: '
                    ."`fields[products]=name,price`, `page[number]=2`, `page[size]=24`. The type of a product is `product_type` there.\n\n"
                    .'A customer is `Authorization: Bearer <token>`, with a token from `POST '.$prefix.'/customer/token` or from the REST of Magento; the prices are of the group of the customer.',
            ],
            'servers' => [['url' => '/']],
            'tags' => array_map(fn ($name) => ['name' => $name], array_values(array_unique(array_column(self::ROUTES, 0)))),
            'paths' => $paths,
            'components' => ['schemas' => $schemas, 'securitySchemes' => ['customer' => ['type' => 'http', 'scheme' => 'bearer']]],
        ];
    }

    /** @return array{string, string} the address as it is here, whatever prefix the route has, and the schema of its answer */
    public static function answer(string $method, string $uri): array
    {
        $method = $method === 'HEAD' ? 'GET' : $method;
        $uri = str_replace('/{id?}', $method === 'POST' ? '' : '/{id}', $uri);
        $best = ['', ''];
        foreach (self::ROUTES as $route => $about) {
            [$verb, $path] = explode(' ', $route);
            if ($verb === $method && str_ends_with("/{$uri}", "/{$path}") && strlen($path) > strlen($best[0])) {
                $best = [$path, $about[2]];
            }
        }

        return $best;
    }

    /** The page of Swagger UI. Its script and styles come from a CDN, and the browser checks that nobody has changed them */
    public static function page(string $document): string
    {
        $url = json_encode($document, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES);
        $cdn = 'https://cdn.jsdelivr.net/npm/swagger-ui-dist@5.36.0';

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="robots" content="noindex">
            <title>Laragento API</title>
            <link rel="stylesheet" href="{$cdn}/swagger-ui.css" integrity="sha384-z/AtSaOHGn5MJ5auAHXUypohywlIWLBZo1jeGmhdpVIbCnFhxAH92cwdV41oyINc" crossorigin="anonymous">
            </head>
            <body>
            <div id="docs"></div>
            <script src="{$cdn}/swagger-ui-bundle.js" integrity="sha384-fUpRgC19yPykTqzdrUbdAg8NTiu16NEKf9U12J+IJWCg8/1mEI8f2+PEIz60Wyd+" crossorigin="anonymous"></script>
            <script>SwaggerUIBundle({url: {$url}, dom_id: '#docs', deepLinking: true, tryItOutEnabled: true})</script>
            </body>
            </html>
            HTML;
    }

    // inside

    private static function operation(string $method, string $path, string $tag, string $summary, string $answer, string $body = '', string $flags = ''): array
    {
        $flags = array_flip(explode(' ', $flags));
        preg_match_all('/\{(\w+)}/', $path, $names);
        $parameters = array_map(fn ($name) => self::parameter($name, in_array($name, ['id', 'item', 'line'], true) ? 'integer' : 'string',
            ['cart' => 'ID of the cart, or "mine" with a token', 'path' => 'men/tops-men/jackets-men.html'][$name] ?? null, 'path'), $names[1]);
        if (isset($flags['q'])) {
            $parameters[] = self::parameter('q', 'string', 'What to find', isRequired: true);
        }
        if (isset($flags['skus'])) {
            $parameters[] = self::parameter('skus', 'string', 'Up to '.Comparisons::LIMIT.' SKUs: 24-MB01,24-MB04', isRequired: true);
        }
        if (isset($flags['include'])) {
            $parameters[] = self::parameter('include', 'string', match (true) {
                str_starts_with($path, 'products') => 'Parts to add: '.implode(', ', Products::PARTS).', or all',
                str_starts_with($path, 'categories') => 'products',
                default => 'all: a product with all of its parts, a category with its products',
            });
        }
        if ($method === 'GET') {
            $parameters[] = self::parameter('fields', 'string', 'Only these fields: name,price');
        }
        if (isset($flags['list']) || isset($flags['filter'])) {
            $parameters[] = ['name' => 'filter', 'in' => 'query', 'style' => 'deepObject', 'explode' => true,
                'description' => 'The code of an attribute and the IDs of its options, from "filters" of the answer; the price is from-to: filter[color]=49,50&filter[price]=20-50',
                'schema' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']]];
        }
        if (isset($flags['list'])) {
            $parameters[] = self::parameter('sort', 'string', 'position, name, price, new or the code of an attribute; -price is from the largest');
            $parameters[] = self::parameter('per_page', 'integer', 'From 1 to 200, 12 at first');
        }
        if (isset($flags['list']) || isset($flags['page'])) {
            $parameters[] = self::parameter('page', 'integer', 'The number of the page, from 1');
        }
        if (isset($flags['currency'])) {
            $parameters[] = self::parameter('currency', 'string', 'Only those that take this currency: USD');
        }
        foreach (isset($flags['delivery']) ? ['country_id' => 'US', 'region_id' => 'ID of the region', 'region' => 'or its name', 'postcode' => null,
            'method' => 'The way of delivery: flatrate_flatrate', 'payment' => 'The way to pay: checkmo'] : [] as $name => $about) {
            $parameters[] = self::parameter($name, 'string', $about);
        }
        $parameters[] = self::parameter('Store', 'string', 'The code of the store view', 'header');
        if (str_ends_with($path, '/order')) {
            $parameters[] = self::parameter('Idempotency-Key', 'string', 'Any unique text of this order, up to 255 letters', 'header');
        }
        $status = current(array_filter(array_keys($flags), 'is_numeric')) ?: 200;
        $wrong = fn ($text) => ['description' => $text, 'content' => ['application/json' => ['schema' => self::type('Message')], JsonApi::TYPE => ['schema' => self::type('Document')]]];

        return [
            'tags' => [$tag],
            'summary' => $summary,
            'operationId' => strtolower($method).str_replace(' ', '', ucwords(preg_replace('/\W+/', ' ', $path))),
            'parameters' => $parameters,
            'responses' => [
                (string) $status => ['description' => 'Done'] + ($answer === '' ? [] : ['content' => [
                    'application/json' => ['schema' => self::type($answer)], JsonApi::TYPE => ['schema' => self::type('Document')],
                ]]),
            ] + (isset($flags['customer']) ? ['401' => $wrong('Log in first')] : [])
              + ($names[1] ? ['404' => $wrong('There is no such thing')] : [])
              + ['422' => $wrong('It is not possible, the message says why')],
        ] + ($body === '' ? [] : ['requestBody' => ['content' => ['application/json' => [
            'schema' => preg_match('/^[A-Z]\w+$/', $body) ? self::type($body) : self::schema($body, true),
        ]]]])
          // a token is never forbidden: it gives the prices of the group
          + ['security' => isset($flags['customer']) ? [['customer' => []]] : [(object) [], ['customer' => []]]];
    }

    private static function parameter(string $name, string $type, ?string $about = null, string $in = 'query', bool $isRequired = false): array
    {
        return ['name' => $name, 'in' => $in] + ($about === null ? [] : ['description' => $about])
            + ($in === 'path' || $isRequired ? ['required' => true] : []) + ['schema' => ['type' => $type]];
    }

    /** @param bool $isBody in an answer all fields are there, in a request only the ones with * must be */
    private static function schema(string $fields, bool $isBody = false): array
    {
        $properties = $required = [];
        foreach (explode(',', $fields) as $field) {
            [$name, $type] = explode(':', $field) + [1 => 'string'];
            if (str_ends_with($name, '?')) {
                $type .= '?';
            }
            if (! $isBody || str_contains($name, '*')) {
                $required[] = rtrim($name, '?*');
            }
            $properties[rtrim($name, '?*')] = self::type($type);
        }

        return ['type' => 'object', 'properties' => $properties] + ($isBody && $required ? ['required' => $required] : []);
    }

    private static function optional(string $name): array
    {
        return self::schema(self::SCHEMAS[$name])['properties'];
    }

    private static function type(string $type): array
    {
        $nullable = str_ends_with($type, '?') ? ['nullable' => true] : [];
        $type = rtrim($type, '?');

        return match (true) {
            $type === 'any' => ['description' => 'A map, a list or null'],
            str_ends_with($type, '[]') => ['type' => 'array', 'items' => self::type(substr($type, 0, -2))],
            ctype_upper($type[0]) => ['$ref' => "#/components/schemas/{$type}"],
            default => ['type' => $type] + $nullable,
        };
    }
}
