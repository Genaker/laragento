<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Casts\Blob;

/**
 * Class Session
 * 
 * @property string $session_id
 * @property int $session_expires
 * @property string|null $session_data
 *
 * @package Laragento\Models
 */
class Session extends Model
{
	protected $table = 'session';
	protected $primaryKey = 'session_id';
	protected $keyType = 'string';
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'session_expires' => 'int',
		'session_data' => Blob::class
	];

	protected $fillable = [
		'session_expires',
		'session_data',
		'session_id'
	];
}
