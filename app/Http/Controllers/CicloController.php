<?php

namespace App\Http\Controllers;

use App\Models\Ciclo;
use App\Models\SectorCaracteristica;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class CicloController extends Controller
{
    public function reiniciar(): RedirectResponse
    {
        DB::transaction(function () {
            $cicloAnterior = Ciclo::activo();

            $cicloAnterior->update([
                'activo' => false,
                'finalizado_en' => now(),
            ]);

            $siguienteNumero = (Ciclo::max('id') ?? 0) + 1;

            $nuevoCiclo = Ciclo::create([
                'nombre' => 'Ciclo ' . $siguienteNumero,
                'activo' => true,
                'iniciado_en' => now(),
            ]);

            $sectoresAnteriores = SectorCaracteristica::where('ciclo_id', $cicloAnterior->id)->get();

            foreach ($sectoresAnteriores as $sec) {
                SectorCaracteristica::create([
                    'ciclo_id'           => $nuevoCiclo->id,
                    'user_id'            => $sec->user_id,
                    'invernadero'        => $sec->invernadero,
                    'sector'             => $sec->sector,
                    'tipo'               => $sec->tipo,
                    'superficie_m2'      => null,
                    'variedad'           => null,
                    'numero_plantas'     => null,
                    'macetas_por_gotero' => null,
                    'fecha_trasplante'   => null,
                ]);
            }
        });

        return redirect()->route('dashboard')
            ->with('status', 'Ciclo reiniciado. Los registros anteriores se conservan y los sectores requieren su registro inicial.');
    }
}