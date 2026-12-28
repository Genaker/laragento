<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class ReviewStore
 * 
 * @property int $review_id
 * @property int $store_id
 * 
 * @property Review $review
 * @property Store $store
 *
 * @package Laragento\Models
 */
class ReviewStore extends Model
{
	use HasCompositeKey;

	protected $table = 'review_store';
	protected $compositeKey = ['review_id', 'store_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'review_id' => 'int',
		'store_id' => 'int'
	];

	protected $fillable = [
		'review_id',
		'store_id'
	];

	public function review()
	{
		return $this->belongsTo(Review::class, 'review_id');
	}

	public function store()
	{
		return $this->belongsTo(Store::class, 'store_id');
	}
}
