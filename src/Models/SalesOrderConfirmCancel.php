<?php

/**
 * Laragento 2026.
 */

namespace Laragento\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Class SalesOrderConfirmCancel, key that confirms the cancellation of a guest order
 *
 * @property int $order_id
 * @property string $confirmation_key
 * @property string $reason
 * @property Carbon $created_at
 *
 * @property SalesOrder $sales_order
 *
 * @package Laragento\Models
 */
class SalesOrderConfirmCancel extends Model
{
	protected $table = 'sales_order_confirm_cancel';
	protected $primaryKey = 'order_id';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'order_id' => 'int',
		'created_at' => 'datetime'
	];

	protected $fillable = [
		'order_id',
		'confirmation_key',
		'reason'
	];

	public function sales_order()
	{
		return $this->belongsTo(SalesOrder::class, 'order_id');
	}
}
