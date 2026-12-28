---
name: laragento-model
description: Write an Eloquent model for a Magento 2 table that Laragento does not have, such as a table of Adobe Commerce (Enterprise), of a third-party module or of your own module, or add a relation to an existing model. Use when somebody asks for a model of a table, or when Mage::model() says that Laragento has no model for it.
---

# A model for a table

No generator is needed: read the real table, write the class, check it. Never guess a column or a relation.

## 1. Read the table

Take the columns, keys and foreign keys from the database of the shop, not from memory:

```php
// in the folder of the shop: php this-file.php table_name
require 'app/bootstrap.php';
\Magento\Framework\App\Bootstrap::create(BP, $_SERVER);
$schema = Laragento\DB::connectMagento(BP)->getConnection()->getSchemaBuilder();
foreach (['getColumns', 'getIndexes', 'getForeignKeys'] as $what) {
    echo json_encode($schema->$what($argv[1]), JSON_PRETTY_PRINT), "\n";
}
```

Read `etc/db_schema.xml` of the module too: it has the comments of the columns. Look for ids without a foreign key there
and in the module's resource models. They are relations as well, but say so in your answer, because the database does not
prove them.

## 2. Where the file goes

- A table of Adobe Commerce, of a third-party module or your own: in your project, for example
  `app/code/Vendor/Module/Model/Eloquent/GiftCard.php`. Never in `vendor/`, Composer deletes it there.
- A table of Magento Open Source: in `src/Models` of [Laragento](https://github.com/Genaker/laragento), as a pull request.
  The name is the table in singular, `sales_order_item` is `SalesOrderItem`: `Mage::model()` finds it by this rule.

## 3. Write the class

```php
namespace Vendor\Module\Model\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Laragento\Models\SalesOrder;

/**
 * @property int $message_id
 * @property int $order_id
 * @property string|null $text
 * @property \Carbon\Carbon $created_at
 *
 * @property SalesOrder $sales_order
 */
class OrderMessage extends Model
{
    protected $table = 'vendor_order_message';
    protected $primaryKey = 'message_id';
    public $timestamps = false;

    protected $casts = ['order_id' => 'int', 'created_at' => 'datetime'];

    protected $fillable = ['order_id', 'text'];

    public function sales_order()
    {
        return $this->belongsTo(SalesOrder::class, 'order_id');
    }
}
```

| In the table | In the model |
|---|---|
| Primary key | `$primaryKey`, always, unless it is `id` |
| Key that is not auto-increment | `public $incrementing = false;` |
| Key that is a text | also `protected $keyType = 'string';` |
| Key of several columns | `use Laragento\Concerns\HasCompositeKey;`, `protected $compositeKey = ['a', 'b'];`, `$incrementing = false`, no `$primaryKey` |
| `created_at` and `updated_at` | `$timestamps = false`: the database fills them in. `true` only when it has no default for both |
| int, smallint, bigint | cast `int`. `bool` only for a real yes/no flag |
| decimal | cast `float` for reading. For exact money `decimal:4` |
| date, datetime, timestamp | cast `datetime` |
| blob, varbinary (`bytea` in PostgreSQL) | cast `Laragento\Casts\Blob::class`, never `bool`: data would become `1` |
| Text with JSON | cast `array`, only if every row is JSON |
| Passwords, tokens | in `$hidden` |
| Every other column | in `$fillable`, except an auto-increment key |

Relations come from the foreign keys:

- the table with the foreign key has `belongsTo(Other::class, 'column')`;
- the other side has `hasMany(This::class, 'column')`, or `hasOne` only when this column alone has a unique index;
- always write the column, Laravel's guess is wrong for Magento;
- two foreign keys to one table need two relations with names that say the difference: `parent()` and `child()`;
- a column such as `entity_id` that means different things needs a condition: `->where('entity_type', 'product')`.
- do not name a relation like a column or a method of Eloquent (`query`, `save`, `parent_id`).

To add a relation to a model of Laragento, extend it: `class Order extends SalesOrder { protected $table = 'sales_order'; ... }`.

## 4. Adobe Commerce (Enterprise)

Products, categories, pages, blocks and price rules have versions there (Content Staging). Check it in the table: when it has
the columns `row_id`, `created_in` and `updated_in`, then

- `row_id` is the primary key of one version, `entity_id` is the product and is repeated;
- the values (`catalog_product_entity_varchar` and others) are connected by `row_id`, not by `entity_id`. The models of
  Laragento are for Open Source, so extend them and write these relations again with `'row_id', 'row_id'`;
- for `selectAttributes()` and `whereAttribute()` add `protected $eavLinkColumn = 'row_id';` to your model;
- a query without a condition gives all the versions. For the one of today:
  `->where('created_in', '<=', $now)->where('updated_in', '>', $now)` with `$now = time()`.

## 5. Check it

Run this in the shop, and show the output:

```php
$model = new OrderMessage();
$rows = $model->newQuery()->limit(3)->get();
echo $rows->count(), ' ', $rows->toJson(), "\n";
foreach (['sales_order'] as $relation) {
    echo $relation, ': ', $model->newQuery()->with($relation)->limit(3)->get()->pluck($relation)->filter()->count(), ' found, ',
        $model->newQuery()->whereHas($relation)->count(), " in all\n";
}
```

- Compare the numbers with plain SQL. A relation with a wrong column often gives rows too, but of something else.
- To check writing, do it in a transaction and roll it back. A model changes its table only: Magento's events, indexes and
  cache know nothing about it, so products and orders are changed with Magento's own classes.
- For a model in Laragento itself run `vendor/bin/phpunit`: `ModelsMatchTheDatabaseTest` compares every model, column, cast
  and relation with the database.
