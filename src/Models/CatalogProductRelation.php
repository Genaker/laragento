<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CatalogProductRelation
 * 
 * @property int $parent_id
 * @property int $child_id
 * 
 * @property CatalogProductEntity $catalog_product_entity
 * @property CatalogProductEntity|null $child
 *
 * @package Laragento\Models
 */
class CatalogProductRelation extends Model
{
	use HasCompositeKey;

	protected $table = 'catalog_product_relation';
	protected $compositeKey = ['parent_id', 'child_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'parent_id' => 'int',
		'child_id' => 'int'
	];

	protected $fillable = [
		'parent_id',
		'child_id'
	];

	public function catalog_product_entity()
	{
		return $this->belongsTo(CatalogProductEntity::class, 'parent_id');
	}

	public function child()
	{
		return $this->belongsTo(CatalogProductEntity::class, 'child_id');
	}
}
