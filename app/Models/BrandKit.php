<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BrandKit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['defaults' => 'array', 'outro_backgrounds' => 'array', 'logo_profile_id' => 'integer', 'logo_width' => 'integer', 'logo_height' => 'integer', 'logo_bytes' => 'integer'];
    }
}
