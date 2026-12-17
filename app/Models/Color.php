<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Normalizable;

class Color extends Model
{
    use Normalizable;

    protected $fillable = ['name', 'code', 'color_hex', 'fabric_id'];

    protected $normalizable = ['name', 'code'];

    public function fabric()
    {
        return $this->belongsTo(Fabric::class);
    }
}
