<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SueloMonitoreo extends Model
{
    use HasFactory;

    protected $table = 'suelo_monitoreos';

    protected $fillable = [
        'ciclo_id',
        'fecha',
        'invernadero',
        'sector',
        'user_id',
        'temperatura',
        'humedad',
        'dpv',
        'estatus_general',
        'lectura_tensiometro',
        'tensiometro_estatus',
        'ce',
        'ph',
        'radiacion_hora',
        'radiacion_lectura',
        'radiacion_semaforo',
        'radiacion_accion_tomada',
        'alerta_ce_opcion',
        'analisis_rapido_cumplio',
        'rapido_no3',
        'rapido_k',
        'rapido_ca',
        'rapido_na',
        'rapido_p',
        'rapido_ph',
        'rapido_ce',
        'lab_mo',
        'lab_p_bray',
        'lab_k',
        'lab_mg',
        'lab_na',
        'lab_fe',
        'lab_zn',
        'lab_mn',
        'lab_cu',
        'lab_b',
        'lab_s',
        'lab_n_no3',
        'tipo_analisis_lab',
        'abejorros_flores',
        'abejorros_semaforo',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function analisisRapidos()
    {
        return $this->hasMany(SueloAnalisisRapido::class, 'suelo_monitoreo_id');
    }
}