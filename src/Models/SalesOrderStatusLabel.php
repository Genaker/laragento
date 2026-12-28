<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class SalesOrderStatusLabel
 * 
 * @property string $status
 * @property int $store_id
 * @property string $label
 * 
 * @property SalesOrderStatus $sales_order_status
 * @property Store $store
 *
 * @package Laragento\Models
 */
class SalesOrderStatusLabel extends Model
{
	use HasCompositeKey;

	protected $table = 'sales_order_status_label';
	protected $compositeKey = ['status', 'store_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'store_id' => 'int'
	];

	protected $fillable = [
		'label',
		'status',
		'store_id'
	];

	public function sales_order_status()
	{
		return $this->belongsTo(SalesOrderStatus::class, 'status');
	}

	public function store()
	{
		return $this->belongsTo(Store::class, 'store_id');
	}
}
