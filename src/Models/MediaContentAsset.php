<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class MediaContentAsset
 * 
 * @property int $asset_id
 * @property string $entity_type
 * @property string $entity_id
 * @property string $field
 *
 * @package Laragento\Models
 */
class MediaContentAsset extends Model
{
	use HasCompositeKey;

	protected $table = 'media_content_asset';
	protected $compositeKey = ['entity_type', 'entity_id', 'field', 'asset_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'asset_id' => 'int'
	];

	protected $fillable = [
		'asset_id',
		'entity_type',
		'entity_id',
		'field'
	];
}
