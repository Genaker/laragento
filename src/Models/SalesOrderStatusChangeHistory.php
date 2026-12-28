<?php

/**
 * Laragento 2026.
 */

namespace Laragento\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Class SalesOrderStatusChangeHistory, when the status of an order was changed
 *
 * @property int $entity_id
 * @property int $order_id
 * @property string $status
 * @property Carbon $created_at
 *
 * @property SalesOrder $sales_order
 *
 * @package Laragento\Models
 */
class SalesOrderStatusChangeHistory extends Model
{
	protected $table = 'sales_order_status_change_history';
	protected $primaryKey = 'entity_id';
	public $timestamps = false;

	protected $casts = [
		'order_id' => 'int',
		'created_at' => 'datetime'
	];

	protected $fillable = [
		'order_id',
		'status'
	];

	public function sales_order()
	{
		return $this->belongsTo(SalesOrder::class, 'order_id');
	}
}
