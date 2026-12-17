<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyRoom extends Model
{
    protected $fillable = ['branch_id', 'room_number', 'unit_type', 'details', 'utilities'];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}
