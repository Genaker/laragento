<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Laragento\Casts\Blob;

/**
 * Class PaypalPaymentTransaction
 * 
 * @property int $transaction_id
 * @property string|null $txn_id
 * @property string|null $additional_information
 * @property Carbon|null $created_at
 *
 * @package Laragento\Models
 */
class PaypalPaymentTransaction extends Model
{
	protected $table = 'paypal_payment_transaction';
	protected $primaryKey = 'transaction_id';
	public $timestamps = false;

	protected $casts = [
		'created_at' => 'datetime',
		'additional_information' => Blob::class
	];

	protected $fillable = [
		'txn_id',
		'additional_information'
	];
}
