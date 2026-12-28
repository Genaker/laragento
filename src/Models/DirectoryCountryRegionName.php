<?php

/**
 * Laragento 2020.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class DirectoryCountryRegionName
 * 
 * @property string $locale
 * @property int $region_id
 * @property string|null $name
 * 
 * @property DirectoryCountryRegion $directory_country_region
 *
 * @package Laragento\Models
 */
class DirectoryCountryRegionName extends Model
{
	use HasCompositeKey;

	protected $table = 'directory_country_region_name';
	protected $compositeKey = ['locale', 'region_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'region_id' => 'int'
	];

	protected $fillable = [
		'name',
		'locale',
		'region_id'
	];

	public function directory_country_region()
	{
		return $this->belongsTo(DirectoryCountryRegion::class, 'region_id');
	}
}
