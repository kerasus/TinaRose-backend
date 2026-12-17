<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Normalizable;

class ProductPart extends Model
{
    use Normalizable;

    protected $fillable = [
        'name',
        'code',
        'count_per_bunch'
    ];

    protected $normalizable = [
        'name',
        'code'
    ];

    public function requirements()
    {
        return $this->hasMany(ProductPartRequirement::class);
    }

    public function requiredInProductRequirements()
    {
        return $this->morphMany(ProductRequirement::class, 'required_item');
    }
}
