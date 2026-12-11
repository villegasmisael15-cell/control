<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecepcionExportacion extends Model
{
    protected $table = 'recepcion_exportaciones';

    protected $fillable = [
        'ciclo_id',
        'semana_exportacion',
        'fecha_exportacion',
        'productor_id',
        'sector_registro',
        'cajas_exportacion',
        'peso_exportacion',
        'peso_neto_fijo',
        'restituidas',
        'pendientes',
        'capturado_por_id',
    ];

    public function productor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'productor_id');
    }

    public function recepcionesNacionales()
    {
        return $this->hasMany(RecepcionNacional::class, 'recepcion_exportacion_id');
    }
}