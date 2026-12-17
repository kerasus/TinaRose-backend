<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Traits\Normalizable;

class RawMaterial extends Model
{
    use Normalizable;

    protected $fillable = [
        'name',
        'code',
        'unit_large',
        'unit_small',
        'conversion_rate'
    ];

    protected $normalizable = ['name', 'code'];

    // Polymorphic Inventory
    public function inventory()
    {
        return $this->morphOne(Inventory::class, 'item');
    }

    public function transferItems()
    {
        return $this->morphMany(TransferItem::class, 'item');
    }

    public function requiredInProductRequirements()
    {
        return $this->morphMany(ProductRequirement::class, 'required_item');
    }
}
