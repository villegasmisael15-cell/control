<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SectorCaracteristica extends Model
{
    protected $fillable = [
        'ciclo_id',
        'user_id',
        'invernadero',
        'sector',
        'tipo',
        'superficie_m2',
        'variedad',
        'numero_plantas',
        'macetas_por_gotero',
        'fecha_trasplante',
    ];
}