<?php

/**
 * Laragento 2026.
 */

namespace Laragento\Models;

use Illuminate\Database\Eloquent\Model;
use Laragento\Concerns\HasCompositeKey;

/**
 * Class JwtAuthRevoked, tokens issued before this time are refused
 *
 * @property int $user_type_id
 * @property int $user_id
 * @property int $revoke_before
 *
 * @package Laragento\Models
 */
class JwtAuthRevoked extends Model
{
	use HasCompositeKey;

	protected $table = 'jwt_auth_revoked';
	protected $compositeKey = ['user_type_id', 'user_id'];
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'user_type_id' => 'int',
		'user_id' => 'int',
		'revoke_before' => 'int'
	];

	protected $fillable = [
		'user_type_id',
		'user_id',
		'revoke_before'
	];
}
