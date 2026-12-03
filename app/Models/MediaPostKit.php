<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaPostKit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['result' => 'array', 'regenerations' => 'integer', 'generated_at' => 'datetime'];
    }
}
