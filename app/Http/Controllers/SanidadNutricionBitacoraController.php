<?php

namespace App\Http\Controllers;

use App\Models\Ciclo;
use App\Models\ManejoAgroquimico;
use App\Models\ManejoFertilizante;
use App\Models\OperadorSector;
use App\Models\SanidadNutricionBitacora;
use App\Models\SectorCaracteristica;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class SanidadNutricionBitacoraController extends Controller
{
    private function esAdministrador(?string $rol): bool
    {
        return in_array($rol, ['administrador', 'admin_general'], true)
            || str_contains((string) $rol, 'administrador');
    }

    public function index(Request $request)
    {
        $user = auth()->user();
        $esAdmin = $this->esAdministrador($user->rol);
        $cicloActivoId = Ciclo::activoId();

        $query = SanidadNutricionBitacora::with(['operador', 'agroquimicos', 'fertilizantes'])
            ->orderBy('fecha', 'desc');

        if (!$esAdmin) {
            $query->where('ciclo_id', $cicloActivoId);
        }

        if ($user->rol === 'dueno') {
            $sectoresDueño = SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $cicloActivoId)
                ->pluck('sector')
                ->map(fn($s) => trim((string) $s))
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (empty($sectoresDueño)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('sector', $sectoresDueño);
            }
        } elseif (!$esAdmin) {
            $sectoresOperador = OperadorSector::where('user_id', $user->id)
                ->pluck('sector')
                ->map(fn($s) => trim((string) $s))
                ->filter()
                ->unique()
                ->values()
                ->toArray();

            if (empty($sectoresOperador)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('sector', $sectoresOperador);
            }
        }

        if ($request->filled('buscar_termino')) {
            $termino = $request->input('buscar_termino');
            $query->where(function ($q) use ($termino) {
                $q->where('sector', 'LIKE', '%' . $termino . '%')
                    ->orWhereHas('operador', function ($subQuery) use ($termino) {
                        $subQuery->where('name', 'LIKE', '%' . $termino . '%');
                    });
            });
        }

        $semana = $request->input('semana');
        $mes = $request->input('mes');

        if ($request->filled('semana') && $request->filled('mes')) {
            if ($request->session()->get('ultimo_filtro_sanidad') === 'mes') {
                $mes = null;
                $request->merge(['mes' => null]);
            } else {
                $semana = null;
                $request->merge(['semana' => null]);
            }
        }

        if (!empty($semana)) {
            $request->session()->put('ultimo_filtro_sanidad', 'semana');
            [$year, $week] = explode('-W', $semana);
            $inicioSemana = Carbon::now()->setISODate($year, $week)->startOfWeek();
            $finSemana = Carbon::now()->setISODate($year, $week)->endOfWeek();
            $query->whereBetween('fecha', [$inicioSemana, $finSemana]);
        }

        if (!empty($mes)) {
            $request->session()->put('ultimo_filtro_sanidad', 'mes');
            $inicioMes = Carbon::parse($mes)->startOfMonth();
            $finMes = Carbon::parse($mes)->endOfMonth();
            $query->whereBetween('fecha', [$inicioMes, $finMes]);
        }

        if (empty($semana) && empty($mes)) {
            $request->session()->forget('ultimo_filtro_sanidad');
        }

        $bitacoras = $query->get();

        return view('sanidad.index', compact('bitacoras'));
    }

    public function create()
    {
        $user = auth()->user();
        if (!$this->esAdministrador($user->rol) && $user->rol !== 'dueno') {
            return redirect()->route('sanidad.index')
                ->withErrors(['error' => 'Acceso denegado. No tiene permisos para asignar bitácoras.']);
        }

        $cicloActivoId = Ciclo::activoId();

        $operadores = User::whereIn('rol', ['dueno', 'administrador', 'admin_general'])
            ->with(['sectorCaracteristicas' => function ($q) use ($cicloActivoId) {
                $q->where('ciclo_id', $cicloActivoId);
            }])
            ->orderBy('name', 'asc')
            ->get();

        $todasCaracteristicas = SectorCaracteristica::where('ciclo_id', $cicloActivoId)->get();
        $sectoresConVariedad = [];

        foreach ($todasCaracteristicas as $carac) {
            $info = [
                'invernadero'      => $carac->invernadero,
                'sector'           => $carac->sector,
                'variedad'         => $carac->variedad ?? '',
                'fecha_trasplante' => $carac->fecha_trasplante ?? '',
                'numero_plantas'   => $carac->numero_plantas ?? '',
            ];

            $sectoresConVariedad[$carac->sector] = $info;
            $sectoresConVariedad[$carac->id] = $info;
            $sectoresConVariedad[$carac->invernadero . ' — ' . $carac->sector] = $info;
        }

        return view('sanidad.create', compact('operadores', 'sectoresConVariedad'));
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        if (!$this->esAdministrador($user->rol) && $user->rol !== 'dueno') {
            return redirect()->route('sanidad.index')
                ->withErrors(['error' => 'Acceso denegado. No tiene permisos para guardar registros.']);
        }

        $request->validate([
            'fecha'                         => 'required|date',
            'sector'                        => 'required|string|max:255',
            'operador_id'                   => 'required|exists:users,id',
            'agro_indices'                  => 'required|array',
            'tanques_indices'               => 'nullable|array',
            'variedad_sector'               => 'nullable|string|max:255',
            'numero_plantas_sector'         => 'nullable|integer',
            'fecha_trasplante_sector'       => 'nullable|date',
            'labores_culturales'            => 'nullable|string|max:255',
            'fertilizantes_observaciones' => 'nullable|string|max:255',
        ]);

        $cicloActivoId = Ciclo::activoId();

        DB::beginTransaction();

        try {
            $bitacora = SanidadNutricionBitacora::create([
                'ciclo_id'    => $cicloActivoId,
                'fecha'       => $request->fecha,
                'sector'      => $request->sector,
                'operador_id' => $request->operador_id,
            ]);

            foreach ($request->agro_indices as $agId) {
                $fAplicacion = $request->input("fecha_aplicacion_{$agId}");
                $tAplicacion = $request->input("aplicacion_{$agId}");
                $productos   = $request->input("producto_{$agId}", []);
                $dosis       = $request->input("dosis_{$agId}", []);
                $unidades    = $request->input("unidad_dosis_{$agId}", []);
                $isValores   = $request->input("is_intervalo_seguridad_{$agId}", []);
                $obsValores  = $request->input("agroquimicos_observaciones_{$agId}", []);

                foreach ($productos as $pIdx => $nombreProducto) {
                    ManejoAgroquimico::create([
                        'ciclo_id'               => $cicloActivoId,
                        'bitacora_id'            => $bitacora->id,
                        'fecha_aplicacion'       => $fAplicacion,
                        'aplicacion'             => $tAplicacion,
                        'producto'               => $nombreProducto,
                        'dosis'                  => $dosis[$pIdx] ?? 0,
                        'unidad_dosis'           => $unidades[$pIdx] ?? 'mL',
                        'is_intervalo_seguridad' => $isValores[$pIdx] ?? null,
                        'variedad'               => $request->variedad_sector,
                        'numero_plantas'         => $request->numero_plantas_sector,
                        'fecha_trasplante'       => $request->fecha_trasplante_sector,
                        'solucion_madre'         => null,
                        'solucion_diaria'        => null,
                        'observaciones'          => $obsValores[$pIdx] ?? null,
                    ]);
                }
            }

            if ($request->filled('tanques_indices') && is_array($request->tanques_indices)) {
                foreach ($request->tanques_indices as $tIdx) {
                    $nombreTanque = $request->input("tanque_{$tIdx}");
                    $tipoSolucion = $request->input("tipo_solucion_{$tIdx}");
                    $acciones     = $request->input("accion_texto_{$tIdx}", []);
                    $cantidades   = $request->input("cantidad_{$tIdx}", []);
                    $unidadesFilt = $request->input("unidad_cantidad_{$tIdx}", []);

                    foreach ($acciones as $aIdx => $accionTexto) {
                        ManejoFertilizante::create([
                            'ciclo_id'           => $cicloActivoId,
                            'bitacora_id'        => $bitacora->id,
                            'tanque'             => $nombreTanque,
                            'tipo_solucion'      => $tipoSolucion,
                            'accion'             => $accionTexto,
                            'cantidad'           => $cantidades[$aIdx] ?? 0,
                            'unidad_cantidad'    => $unidadesFilt[$aIdx] ?? 'g',
                            'labores_culturales' => $request->labores_culturales ?? null,
                            'observaciones'      => $request->fertilizantes_observaciones ?? null,
                        ]);
                    }
                }
            }

            DB::commit();

            return redirect()->route('sanidad.index')->with('status', '¡Bitácora de Sanidad y Nutrición guardada con éxito!');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->withErrors(['error' => 'Error al guardar el registro: ' . $e->getMessage()]);
        }
    }

    public function edit($id)
    {
        $user = auth()->user();
        if (!$this->esAdministrador($user->rol) && $user->rol !== 'dueno') {
            return redirect()->route('sanidad.index')
                ->withErrors(['error' => 'Acceso denegado. No tiene permisos para editar bitácoras.']);
        }

        $bitacora = SanidadNutricionBitacora::with(['agroquimicos', 'fertilizantes'])->findOrFail($id);
        $cicloBitacora = $bitacora->ciclo_id ?: Ciclo::activoId();

        $operadores = User::whereIn('rol', ['dueno', 'administrador', 'admin_general'])
            ->with(['sectorCaracteristicas' => function ($q) use ($cicloBitacora) {
                $q->where('ciclo_id', $cicloBitacora);
            }])
            ->select('id', 'name', 'rol')
            ->orderBy('name', 'asc')
            ->get();

        $todasCaracteristicas = SectorCaracteristica::where('ciclo_id', $cicloBitacora)->get();
        $sectoresConVariedad = [];

        foreach ($todasCaracteristicas as $carac) {
            $info = [
                'invernadero'      => $carac->invernadero,
                'sector'           => $carac->sector,
                'variedad'         => $carac->variedad ?? '',
                'fecha_trasplante' => $carac->fecha_trasplante ?? '',
                'numero_plantas'   => $carac->numero_plantas ?? '',
            ];

            $sectoresConVariedad[$carac->sector] = $info;
            $sectoresConVariedad[$carac->id] = $info;
            $sectoresConVariedad[$carac->invernadero . ' — ' . $carac->sector] = $info;
        }

        ksort($sectoresConVariedad);

        return view('sanidad.edit', compact('bitacora', 'operadores', 'sectoresConVariedad'));
    }

    public function update(Request $request, $id)
    {
        $user = auth()->user();
        if (!$this->esAdministrador($user->rol) && $user->rol !== 'dueno') {
            return redirect()->route('sanidad.index')
                ->withErrors(['error' => 'Acceso denegado. No tiene permisos para modificar registros.']);
        }

        $request->validate([
            'fecha'                         => 'required|date',
            'sector'                        => 'required|string|max:255',
            'operador_id'                   => 'required|exists:users,id',
            'agro_indices'                  => 'required|array',
            'tanques_indices'               => 'nullable|array',
            'variedad_sector'               => 'nullable|string|max:255',
            'numero_plantas_sector'         => 'nullable|integer',
            'fecha_trasplante_sector'       => 'nullable|date',
            'labores_culturales'            => 'nullable|string|max:255',
            'fertilizantes_observaciones' => 'nullable|string|max:255',
        ]);

        DB::beginTransaction();

        try {
            $bitacora = SanidadNutricionBitacora::findOrFail($id);
            $cicloRegistro = $bitacora->ciclo_id ?: Ciclo::activoId();

            $bitacora->update([
                'fecha'       => $request->fecha,
                'sector'      => $request->sector,
                'operador_id' => $request->operador_id,
            ]);

            $bitacora->agroquimicos()->delete();
            $bitacora->fertilizantes()->delete();

            foreach ($request->agro_indices as $agId) {
                $fAplicacion = $request->input("fecha_aplicacion_{$agId}");
                $tAplicacion = $request->input("aplicacion_{$agId}");
                $productos   = $request->input("producto_{$agId}", []);
                $dosis       = $request->input("dosis_{$agId}", []);
                $unidades    = $request->input("unidad_dosis_{$agId}", []);
                $isValores   = $request->input("is_intervalo_seguridad_{$agId}", []);
                $obsValores  = $request->input("agroquimicos_observaciones_{$agId}", []);

                foreach ($productos as $pIdx => $nombreProducto) {
                    ManejoAgroquimico::create([
                        'ciclo_id'               => $cicloRegistro,
                        'bitacora_id'            => $bitacora->id,
                        'fecha_aplicacion'       => $fAplicacion,
                        'aplicacion'             => $tAplicacion,
                        'producto'               => $nombreProducto,
                        'dosis'                  => $dosis[$pIdx] ?? 0,
                        'unidad_dosis'           => $unidades[$pIdx] ?? 'mL',
                        'is_intervalo_seguridad' => $isValores[$pIdx] ?? null,
                        'variedad'               => $request->variedad_sector,
                        'numero_plantas'         => $request->numero_plantas_sector,
                        'fecha_trasplante'       => $request->fecha_trasplante_sector,
                        'observaciones'          => $obsValores[$pIdx] ?? null,
                    ]);
                }
            }

            if ($request->filled('tanques_indices') && is_array($request->tanques_indices)) {
                foreach ($request->tanques_indices as $tIdx) {
                    $nombreTanque = $request->input("tanque_{$tIdx}");
                    $tipoSolucion = $request->input("tipo_solucion_{$tIdx}");
                    $acciones     = $request->input("accion_texto_{$tIdx}", []);
                    $cantidades   = $request->input("cantidad_{$tIdx}", []);
                    $unidadesFilt = $request->input("unidad_cantidad_{$tIdx}", []);

                    foreach ($acciones as $aIdx => $accionTexto) {
                        ManejoFertilizante::create([
                            'ciclo_id'           => $cicloRegistro,
                            'bitacora_id'        => $bitacora->id,
                            'tanque'             => $nombreTanque,
                            'tipo_solucion'      => $tipoSolucion,
                            'accion'             => $accionTexto,
                            'cantidad'           => $cantidades[$aIdx] ?? 0,
                            'unidad_cantidad'    => $unidadesFilt[$aIdx] ?? 'g',
                            'labores_culturales' => $request->labores_culturales ?? null,
                            'observaciones'      => $request->fertilizantes_observaciones ?? null,
                        ]);
                    }
                }
            }

            DB::commit();

            return redirect()->route('sanidad.index')->with('status', '¡Bitácora actualizada con éxito!');
        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->withInput()->withErrors(['error' => 'Error al actualizar el registro: ' . $e->getMessage()]);
        }
    }

    public function destroy($id)
    {
        $bitacora = SanidadNutricionBitacora::findOrFail($id);

        $bitacora->agroquimicos()->delete();
        $bitacora->fertilizantes()->delete();

        $bitacora->delete();

        return redirect()->route('sanidad.index')->with('status', '¡La bitácora de sanidad y nutrición fue eliminada permanentemente!');
    }

    public function pdf($id)
    {
        $bitacora = SanidadNutricionBitacora::with(['operador', 'agroquimicos', 'fertilizantes'])->findOrFail($id);

        $pdf = Pdf::loadView('sanidad.pdf', compact('bitacora'));

        $pdf->setPaper('letter', 'portrait');

        return $pdf->stream('Bitacora-Sanidad-Sector-' . $bitacora->sector . '-' . $bitacora->fecha . '.pdf');
    }
}