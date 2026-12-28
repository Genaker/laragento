<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class RatingTitle
 * 
 * @property int $rating_id
 * @property int $store_id
 * @property string $value
 * 
 * @property Rating $rating
 * @property Store $store
 *
 * @package Laragento\Models
 */
class RatingTitle extends Model
{
	use HasCompositeKey;

	protected $table = 'rating_title';
	protected $compositeKey = ['rating_id', 'store_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'rating_id' => 'int',
		'store_id' => 'int'
	];

	protected $fillable = [
		'value',
		'rating_id',
		'store_id'
	];

	public function rating()
	{
		return $this->belongsTo(Rating::class, 'rating_id');
	}

	public function store()
	{
		return $this->belongsTo(Store::class, 'store_id');
	}
}
