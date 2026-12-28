<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class PaypalBillingAgreementOrder
 * 
 * @property int $agreement_id
 * @property int $order_id
 * 
 * @property SalesOrder $sales_order
 * @property PaypalBillingAgreement $paypal_billing_agreement
 *
 * @package Laragento\Models
 */
class PaypalBillingAgreementOrder extends Model
{
	use HasCompositeKey;

	protected $table = 'paypal_billing_agreement_order';
	protected $compositeKey = ['agreement_id', 'order_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'agreement_id' => 'int',
		'order_id' => 'int'
	];

	protected $fillable = [
		'agreement_id',
		'order_id'
	];

	public function sales_order()
	{
		return $this->belongsTo(SalesOrder::class, 'order_id');
	}

	public function paypal_billing_agreement()
	{
		return $this->belongsTo(PaypalBillingAgreement::class, 'agreement_id');
	}
}
