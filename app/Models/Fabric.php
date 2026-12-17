<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\Normalizable;

class Fabric extends Model
{
    use Normalizable;

    protected $fillable = ['name', 'code', 'color_hex'];

    protected $normalizable = ['name', 'code'];
}
