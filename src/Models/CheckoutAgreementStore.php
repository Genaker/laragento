<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CheckoutAgreementStore
 * 
 * @property int $agreement_id
 * @property int $store_id
 * 
 * @property Store $store
 * @property CheckoutAgreement $checkout_agreement
 *
 * @package Laragento\Models
 */
class CheckoutAgreementStore extends Model
{
	use HasCompositeKey;

	protected $table = 'checkout_agreement_store';
	protected $compositeKey = ['agreement_id', 'store_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'agreement_id' => 'int',
		'store_id' => 'int'
	];

	protected $fillable = [
		'agreement_id',
		'store_id'
	];

	public function store()
	{
		return $this->belongsTo(Store::class, 'store_id');
	}

	public function checkout_agreement()
	{
		return $this->belongsTo(CheckoutAgreement::class, 'agreement_id');
	}
}
