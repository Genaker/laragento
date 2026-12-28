<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CatalogProductIndexTierPrice
 * 
 * @property int $entity_id
 * @property int $customer_group_id
 * @property int $website_id
 * @property float|null $min_price
 * 
 * @property CustomerGroup $customer_group
 * @property CatalogProductEntity $catalog_product_entity
 * @property StoreWebsite $store_website
 *
 * @package Laragento\Models
 */
class CatalogProductIndexTierPrice extends Model
{
	use HasCompositeKey;

	protected $table = 'catalog_product_index_tier_price';
	protected $compositeKey = ['entity_id', 'customer_group_id', 'website_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'entity_id' => 'int',
		'customer_group_id' => 'int',
		'website_id' => 'int',
		'min_price' => 'float'
	];

	protected $fillable = [
		'min_price',
		'entity_id',
		'customer_group_id',
		'website_id'
	];

	public function customer_group()
	{
		return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
	}

	public function catalog_product_entity()
	{
		return $this->belongsTo(CatalogProductEntity::class, 'entity_id');
	}

	public function store_website()
	{
		return $this->belongsTo(StoreWebsite::class, 'website_id');
	}
}
