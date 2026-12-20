<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CommerceRelease extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['offer_ids' => 'array', 'replacement_offer_ids' => 'array', 'published' => 'boolean'];
}
