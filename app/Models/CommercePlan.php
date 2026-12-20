<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommercePlan extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['listed' => 'boolean'];
}
