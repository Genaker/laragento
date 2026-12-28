<?php

/**
 * Laragento 2026.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Class CustomerGroupExcludedWebsite, websites where a customer group does not see its prices
 *
 * @property int $entity_id
 * @property int $customer_group_id
 * @property int $website_id
 *
 * @property CustomerGroup|null $customer_group
 * @property StoreWebsite|null $store_website
 *
 * @package Laragento\Models
 */
class CustomerGroupExcludedWebsite extends Model
{
	protected $table = 'customer_group_excluded_website';
	protected $primaryKey = 'entity_id';
	public $timestamps = false;

	protected $casts = [
		'customer_group_id' => 'int',
		'website_id' => 'int'
	];

	protected $fillable = [
		'customer_group_id',
		'website_id'
	];

	public function customer_group()
	{
		return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
	}

	public function store_website()
	{
		return $this->belongsTo(StoreWebsite::class, 'website_id');
	}
}
