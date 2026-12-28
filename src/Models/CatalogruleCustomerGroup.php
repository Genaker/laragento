<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CatalogruleCustomerGroup
 * 
 * @property int $rule_id
 * @property int $customer_group_id
 * 
 * @property Catalogrule $catalogrule
 * @property CustomerGroup $customer_group
 *
 * @package Laragento\Models
 */
class CatalogruleCustomerGroup extends Model
{
	use HasCompositeKey;

	protected $table = 'catalogrule_customer_group';
	protected $compositeKey = ['rule_id', 'customer_group_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'rule_id' => 'int',
		'customer_group_id' => 'int'
	];

	protected $fillable = [
		'rule_id',
		'customer_group_id'
	];

	public function catalogrule()
	{
		return $this->belongsTo(Catalogrule::class, 'rule_id');
	}

	public function customer_group()
	{
		return $this->belongsTo(CustomerGroup::class, 'customer_group_id');
	}
}
