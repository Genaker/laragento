<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class DirectoryCurrencyRate
 * 
 * @property string $currency_from
 * @property string $currency_to
 * @property float $rate
 *
 * @package Laragento\Models
 */
class DirectoryCurrencyRate extends Model
{
	use HasCompositeKey;

	protected $table = 'directory_currency_rate';
	protected $compositeKey = ['currency_from', 'currency_to'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'rate' => 'float'
	];

	protected $fillable = [
		'rate',
		'currency_from',
		'currency_to'
	];
}
