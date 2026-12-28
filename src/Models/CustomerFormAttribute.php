<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class CustomerFormAttribute
 * 
 * @property string $form_code
 * @property int $attribute_id
 * 
 * @property EavAttribute $eav_attribute
 *
 * @package Laragento\Models
 */
class CustomerFormAttribute extends Model
{
	use HasCompositeKey;

	protected $table = 'customer_form_attribute';
	protected $compositeKey = ['form_code', 'attribute_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'attribute_id' => 'int'
	];

	protected $fillable = [
		'form_code',
		'attribute_id'
	];

	public function eav_attribute()
	{
		return $this->belongsTo(EavAttribute::class, 'attribute_id');
	}
}
