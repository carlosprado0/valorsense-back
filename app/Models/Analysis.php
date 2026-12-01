<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Analysis extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['collection_state'];

    protected function casts(): array
    {
        return ['collection_state' => 'array'];
    }
}
