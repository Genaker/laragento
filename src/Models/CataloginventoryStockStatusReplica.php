<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CataloginventoryStockStatusReplica
 * 
 * @property int $product_id
 * @property int $website_id
 * @property int $stock_id
 * @property float $qty
 * @property int $stock_status
 *
 * @package Laragento\Models
 */
class CataloginventoryStockStatusReplica extends Model
{
	use HasCompositeKey;

	protected $table = 'cataloginventory_stock_status_replica';
	protected $compositeKey = ['product_id', 'website_id', 'stock_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'product_id' => 'int',
		'website_id' => 'int',
		'stock_id' => 'int',
		'qty' => 'float',
		'stock_status' => 'int'
	];

	protected $fillable = [
		'qty',
		'stock_status',
		'product_id',
		'website_id',
		'stock_id'
	];
}
