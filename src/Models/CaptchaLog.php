<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CaptchaLog
 * 
 * @property string $type
 * @property string $value
 * @property int $count
 * @property Carbon|null $updated_at
 *
 * @package Laragento\Models
 */
class CaptchaLog extends Model
{
	use HasCompositeKey;

	protected $table = 'captcha_log';
	protected $compositeKey = ['type', 'value'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'count' => 'int',
		'updated_at' => 'datetime'
	];

	protected $fillable = [
		'count',
		'type',
		'value'
	];
}
