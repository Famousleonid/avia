<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkorderStdAdjustment extends Model
{
    protected $fillable = ['workorder_id', 'manual_id', 'component_id', 'std_type', 'added_qty', 'process', 'crossed_out', 'user_id'];

    protected $casts = ['added_qty' => 'integer', 'crossed_out' => 'boolean'];
}
