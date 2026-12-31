# GraphQL for the Laragento Storefront

A module of the [Laragento Storefront](../../README.md): the questions of Magento's GraphQL that a storefront asks, with the same names,
types and answers. A frontend that is made for Magento (React, Vue, a mobile application) reads the catalog here and does not start Magento.

```
composer require genaker/laragento-graphql:@dev
```

Then in `.env` of the store: `STORE_ENTERPRISE=graphql`. Without it the address is not there. No tables, no changes in Magento.

```
curl -H 'Content-Type: application/json' http://localhost:8000/graphql \
     -d '{"query": "{products(filter: {sku: {eq: \"MH01\"}}) {items {name price_range {minimum_price {final_price {value currency}}}}}}"}'
```

## What it answers

| | |
|---|---|
| `products` | Search, filters, sorts, pages, `aggregations`; every type of product: configurable with variants, swatches and `configurable_product_options_selection`, grouped, bundle, downloadable; tier prices, pictures, videos, reviews, related products, custom options |
| `categories`, `categoryList`, `category` | The tree, breadcrumbs, products, CMS blocks |
| `route`, `urlResolver` | What is at an address |
| `cmsPage`, `cmsBlocks` | Texts with their widgets. Links get the address of the shop, because who asks can be at another one |
| `storeConfig`, `availableStores`, `currency`, `countries`, `country` | Settings of the store view |
| `customAttributeMetadata`, `customAttributeMetadataV2`, `productReviewRatingsMetadata` | Attributes and ratings |
| `cart`, `customerCart` | A cart is read, with its products, prices, taxes and discounts |
| `customer`, `generateCustomerToken`, `revokeCustomerToken` | The login |

The attributes of your shop are fields, filters and sorts too, by the same rules as in Magento: a new attribute with "Used in Product Listing"
is in the schema at once.

Not here: adding to a cart, the checkout, the account, wish lists, comparison. A question for them gets the usual
`Cannot query field "..."`. The [API of the store](../../README.md), `/api`, does these things.

## Headers

`Store` is the code of the store view, `Content-Currency` the currency, `Authorization: Bearer <token>` the customer. The tokens are the ones of
Magento, signed with the key of the shop: a token from `generateCustomerToken` here is good in the REST and GraphQL of Magento, and the other way.
A token that is wrong, old or revoked gets the status 401.

## Differences from Magento

- The search takes products that have all the words, and only when there are none, products with one of them. Magento shows every product with any word.
- `applied_taxes` is one line, "Tax", without the names of the rates.
- `sample_url` of a download is null when there is no sample; Magento gives an address where nothing is.
- Prices in the catalog are as they are in the admin panel, without the setting "Display Product Prices In Catalog: Including Tax".
- `default_title` and other settings of the design are null until somebody saves them in the admin panel: the defaults are in the files of a theme of Magento.
- A cart with a bundle has the sums that Magento has counted last.
- A few old fields that Magento calls deprecated are not here, such as `price`, `tier_prices` and `websites` of a product.

## Settings

| `.env` | |
|---|---|
| `GRAPHQL_PATH=graphql` | The address |
| `GRAPHQL_LIMIT=300` | Requests in a minute from one address, 0 is without a limit. A frontend with its own server asks for all its visitors from one address |
| `GRAPHQL_INTROSPECTION=true` | Can a program ask what types there are |
| `GRAPHQL_DEPTH=20`, `GRAPHQL_COMPLEXITY=1000` | A deeper or bigger question is refused; the numbers are the ones of Magento |

## Change it

It is made as in Magento: files `.graphqls` and a resolver, one class, for a field. A field of your own is two of them:

```graphql
# graphql/delivery.graphqls
interface ProductInterface {
    delivery_days: Int
}
```

```php
use GraphQL\Type\Definition\ResolveInfo;
use Laragento\GraphQl\{Context, Resolver};

class DeliveryDays implements Resolver
{
    public function resolve(mixed $value, array $args, Context $context, ResolveInfo $info): mixed
    {
        // $value is the product. value() reads an attribute for all products of the answer with one query
        return $value->value('type_id') === 'virtual' ? 0 : 3;
    }
}
```

```php
// config/graphql.php of the store
'schemas' => [base_path('graphql/delivery.graphqls')],
'resolvers' => ['ProductInterface.delivery_days' => App\GraphQl\DeliveryDays::class],
```

A field of an interface is in every type that has it. `resolvers` also replaces a class of the module. Arguments of the constructor come from the
container of Laravel. For something that is not an attribute use `$value->part('name', fn (array $ids) => [...])`: the function gets the IDs of all
products of the answer and gives an array by ID, so twenty products are one query and not twenty.
A list with pages takes `Page::of($args)`: it refuses a `currentPage` or `pageSize` below 1 with the words of Magento, and gives the part of the list and its `page_info`.

The schema is put together once and kept in `storage/framework/cache/graphql`; it is made again when a file or an attribute changes.

A question that was checked by the rules of GraphQL and was right is remembered, also by its settings, and the next time it is not checked again
(`STORE_CACHE` has to have `data`). Only its complexity is counted always, because the variables change it. The answers themselves are not kept.

## Tests

`vendor/bin/phpunit --testsuite GraphQl` in the folder of the store, on the sample products of Magento.

`SameAsMagentoTest` compares Laragento with a real Magento. Every question is a file in [tests/magento](tests/magento), and what Magento has
answered is next to it. The values, their types and their order must be the same. The order of the keys, `45` or `45.0` and the address of the shop do not matter,
and neither does the order where Magento itself has none, such as the options of a product. Discounts, prices for a quantity or for a group and sold out
variants are made for the test, because the sample products have almost none. A mistake as an answer is right only in the files `mistake-*`. The
products, lists, filters and the menu of `/api` are compared with the same answers.

To ask a Magento now, on the same database, and write its answers again:

```
MAGENTO_URL=http://localhost:8080 vendor/bin/phpunit --filter SameAsMagento
```

Flush the cache of that Magento before. The test makes one guest cart there, and changes the prices and the stock of some products for a moment, so do
not run it on a real shop. GitHub Actions does it with the newest Magento, 2.4.9, on MySQL and with PostGento on PostgreSQL. A new question is a new `.graphql` file and one run with `MAGENTO_URL`.
