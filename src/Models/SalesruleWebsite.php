<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class SalesruleWebsite
 * 
 * @property int $rule_id
 * @property int $website_id
 * 
 * @property Salesrule $salesrule
 * @property StoreWebsite $store_website
 *
 * @package Laragento\Models
 */
class SalesruleWebsite extends Model
{
	use HasCompositeKey;

	protected $table = 'salesrule_website';
	protected $compositeKey = ['rule_id', 'website_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'rule_id' => 'int',
		'website_id' => 'int'
	];

	protected $fillable = [
		'rule_id',
		'website_id'
	];

	public function salesrule()
	{
		return $this->belongsTo(Salesrule::class, 'rule_id');
	}

	public function store_website()
	{
		return $this->belongsTo(StoreWebsite::class, 'website_id');
	}
}
