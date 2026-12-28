<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CacheTag
 * 
 * @property string $tag
 * @property string $cache_id
 *
 * @package Laragento\Models
 */
class CacheTag extends Model
{
	use HasCompositeKey;

	protected $table = 'cache_tag';
	protected $compositeKey = ['tag', 'cache_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $fillable = [
		'tag',
		'cache_id'
	];
}
