<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Reporte extends Model
{
    use HasFactory;

    protected $table = 'reportes';

    protected $fillable = [
        'ciclo_id',
        'user_id',
        'sector',
        'total_kg',
        'rechazado_kg',
        'aceptados_kg',
        'empacados',
        'nacional',
        'procesado',
        'observaciones',
    ];

    public function operador()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}