<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EcRegisterEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'actor', 'action', 'details'];

    protected $casts = ['details' => 'array'];
}
