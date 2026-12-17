<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class ProductionRequirementConsumption extends Model
{
    protected $fillable = [
        'production_id',
        'requirement_type',
        'requirement_id',
        'required_item_id',
        'required_item_type',
        'default_quantity',
        'actual_quantity',
        'unit',
    ];

    protected $casts = [
        'id' => 'integer',
        'production_id' => 'integer',
        'requirement_id' => 'integer',
        'required_item_id' => 'integer',
        'default_quantity' => 'decimal:4',
        'actual_quantity' => 'decimal:4',
    ];

    public function production(): BelongsTo
    {
        return $this->belongsTo(Production::class);
    }

    public function requiredItem(): MorphTo
    {
        return $this->morphTo('required_item', 'required_item_type', 'required_item_id');
    }
}