<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Ciclo extends Model
{
    protected $table = 'ciclos';

    protected $fillable = [
        'nombre',
        'activo',
        'iniciado_en',
        'finalizado_en',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'iniciado_en' => 'datetime',
        'finalizado_en' => 'datetime',
    ];

    public static function activo(): self
    {
        return self::where('activo', true)->latest('id')->first()
            ?? self::create([
                'nombre' => 'Ciclo 1',
                'activo' => true,
                'iniciado_en' => now(),
            ]);
    }

    public static function activoId(): int
    {
        return (int) self::activo()->id;
    }
}