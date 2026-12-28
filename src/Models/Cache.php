<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Casts\Blob;

/**
 * Class Cache
 * 
 * @property string $id
 * @property string|null $data
 * @property int|null $create_time
 * @property int|null $update_time
 * @property int|null $expire_time
 *
 * @package Laragento\Models
 */
class Cache extends Model
{
	protected $table = 'cache';
	protected $keyType = 'string';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'create_time' => 'int',
		'update_time' => 'int',
		'expire_time' => 'int',
		'data' => Blob::class
	];

	protected $fillable = [
		'data',
		'create_time',
		'update_time',
		'expire_time',
		'id'
	];
}
