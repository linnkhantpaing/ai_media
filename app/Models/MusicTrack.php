<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MusicTrack extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'duration' => 'float', 'bytes' => 'integer', 'profile_id' => 'integer', 'sort' => 'integer'];
    }
}
