<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CatalogruleGroupWebsiteReplica
 * 
 * @property int $rule_id
 * @property int $customer_group_id
 * @property int $website_id
 *
 * @package Laragento\Models
 */
class CatalogruleGroupWebsiteReplica extends Model
{
	use HasCompositeKey;

	protected $table = 'catalogrule_group_website_replica';
	protected $compositeKey = ['rule_id', 'customer_group_id', 'website_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'rule_id' => 'int',
		'customer_group_id' => 'int',
		'website_id' => 'int'
	];

	protected $fillable = [
		'rule_id',
		'customer_group_id',
		'website_id'
	];
}
