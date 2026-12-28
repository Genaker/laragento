<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CatalogruleWebsite
 * 
 * @property int $rule_id
 * @property int $website_id
 * 
 * @property Catalogrule $catalogrule
 * @property StoreWebsite $store_website
 *
 * @package Laragento\Models
 */
class CatalogruleWebsite extends Model
{
	use HasCompositeKey;

	protected $table = 'catalogrule_website';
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

	public function catalogrule()
	{
		return $this->belongsTo(Catalogrule::class, 'rule_id');
	}

	public function store_website()
	{
		return $this->belongsTo(StoreWebsite::class, 'website_id');
	}
}
