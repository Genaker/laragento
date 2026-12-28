<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CatalogProductIndexEavDecimalReplica
 * 
 * @property int $entity_id
 * @property int $attribute_id
 * @property int $store_id
 * @property float $value
 * @property int $source_id
 *
 * @package Laragento\Models
 */
class CatalogProductIndexEavDecimalReplica extends Model
{
	use HasCompositeKey;

	protected $table = 'catalog_product_index_eav_decimal_replica';
	protected $compositeKey = ['entity_id', 'attribute_id', 'store_id', 'value', 'source_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'entity_id' => 'int',
		'attribute_id' => 'int',
		'store_id' => 'int',
		'value' => 'float',
		'source_id' => 'int'
	];

	protected $fillable = [
		'entity_id',
		'attribute_id',
		'store_id',
		'value',
		'source_id'
	];
}
