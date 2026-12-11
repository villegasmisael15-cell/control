<?php

namespace App\Http\Controllers;

use App\Models\Ciclo;
use App\Models\MonitoreoClimaRiego;
use App\Models\OperadorSector;
use App\Models\SectorCaracteristica;
use App\Models\User;
use App\Models\SueloMonitoreo;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use App\Exports\ReporteMonitoreoExport;
use Maatwebsite\Excel\Facades\Excel;

class MonitoreoClimaRiegoController extends Controller
{
    private function esAdministrador(?string $rol): bool
    {
        return in_array($rol, ['administrador', 'admin_general'], true)
            || str_contains((string) $rol, 'administrador');
    }

    public function index(Request $request)
    {
        $query = MonitoreoClimaRiego::with('user')->orderBy('fecha', 'desc');
        $user = auth()->user();
        $esAdmin = $this->esAdministrador($user->rol);
        $cicloActivoId = Ciclo::activoId();

        if (!$esAdmin) {
            $query->where('ciclo_id', $cicloActivoId);
        }

        if ($esAdmin) {
            // 1. ADMINISTRADORES: Ven todos los registros de todos los dueños y ciclos
            if ($request->filled('buscar_termino')) {
                $termino = $request->input('buscar_termino');
                $query->where(function ($q) use ($termino) {
                    $q->where('sector', 'LIKE', '%' . $termino . '%')
                        ->orWhere('invernadero', 'LIKE', '%' . $termino . '%')
                        ->orWhereHas('user', function ($subQuery) use ($termino) {
                            $subQuery->where('name', 'LIKE', '%' . $termino . '%');
                        });
                });
            }
        } elseif ($user->rol === 'dueno') {
            // 2. DUEÑO: Ve ÚNICAMENTE los registros del ciclo activo cuyo user_id sea SU PROPIO ID
            $sectoresDueño = SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $cicloActivoId)
                ->get()
                ->map(fn($item) => ['invernadero' => trim($item->invernadero), 'sector' => trim($item->sector)]);

            if ($sectoresDueño->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('user_id', $user->id)
                    ->where(function ($q) use ($sectoresDueño) {
                        foreach ($sectoresDueño as $par) {
                            $q->orWhere(function ($sub) use ($par) {
                                $sub->where('invernadero', $par['invernadero'])
                                    ->where('sector', $par['sector']);
                            });
                        }
                    });
            }
        } elseif (str_contains($user->rol, 'operador')) {
            // 3. OPERADOR: Obtenemos las asignaciones con su dueño, invernadero y sector en el ciclo activo
            $asignacionesOperador = OperadorSector::where('user_id', $user->id)->get();

            if ($asignacionesOperador->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($q) use ($asignacionesOperador) {
                    foreach ($asignacionesOperador as $asig) {
                        $q->orWhere(function ($sub) use ($asig) {
                            $sub->where('user_id', $asig->dueno_id)
                                ->where('invernadero', trim($asig->invernadero))
                                ->where('sector', trim($asig->sector));
                        });
                    }
                });
            }
        }

        // ==========================================
        // FILTROS DE FECHA (SEMANA / MES) INTACTOS
        // ==========================================
        $semana = $request->input('semana');
        $mes = $request->input('mes');

        if ($request->filled('semana') && $request->filled('mes')) {
            if ($request->session()->get('ultimo_filtro') === 'mes') {
                $mes = null;
                $request->merge(['mes' => null]);
            } else {
                $semana = null;
                $request->merge(['semana' => null]);
            }
        }

        if (!empty($semana)) {
            $request->session()->put('ultimo_filtro', 'semana');
            [$year, $week] = explode('-W', $semana);
            $inicioSemana = Carbon::now()->setISODate($year, $week)->startOfWeek();
            $finSemana = Carbon::now()->setISODate($year, $week)->endOfWeek();
            $query->whereBetween('fecha', [$inicioSemana, $finSemana]);
        }

        if (!empty($mes)) {
            $request->session()->put('ultimo_filtro', 'mes');
            $inicioMes = Carbon::parse($mes)->startOfMonth();
            $finMes = Carbon::parse($mes)->endOfMonth();
            $query->whereBetween('fecha', [$inicioMes, $finMes]);
        }

        if (empty($semana) && empty($mes)) {
            $request->session()->forget('ultimo_filtro');
        }

        $monitoreos = $query->get();

        return view('monitoreo.index', compact('monitoreos'));
    }

    public function create()
    {
        $user = auth()->user();
        $esAdmin = $this->esAdministrador($user->rol);
        $cicloActivoId = Ciclo::activoId();

        if ($esAdmin) {
            $sectores = SectorCaracteristica::where('tipo', 'hidroponia')
                ->where('ciclo_id', $cicloActivoId)
                ->get();
        } elseif ($user->rol === 'dueno') {
            $sectores = SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $cicloActivoId)
                ->where('tipo', 'hidroponia')
                ->get();
        } else {
            $asignaciones = OperadorSector::where('user_id', $user->id)->get();
            $sectores = collect();

            foreach ($asignaciones as $asig) {
                $encontrado = SectorCaracteristica::where('user_id', $asig->dueno_id)
                    ->where('ciclo_id', $cicloActivoId)
                    ->where('invernadero', trim($asig->invernadero))
                    ->where('sector', trim($asig->sector))
                    ->where('tipo', 'hidroponia')
                    ->first();

                if ($encontrado) {
                    $sectores->push($encontrado);
                }
            }
        }

        return view('monitoreo.create', compact('sectores'));
    }

    public function store(Request $request)
    {
        try {
            $user = auth()->user();
            $cicloActivoId = Ciclo::activoId();
            $sectorBuscado = trim($request->input('sector'));
            $invernaderoBuscado = trim($request->input('invernadero'));

            if ($user->rol === 'operador') {
                $tienePermiso = OperadorSector::where('user_id', $user->id)
                    ->where('invernadero', $invernaderoBuscado)
                    ->where('sector', $sectorBuscado)
                    ->exists();

                if (!$tienePermiso) {
                    abort(403, 'No tienes permiso para registrar en este invernadero y sector.');
                }
            }

            if ($user->rol === 'dueno') {
                $idDuenoReal = $user->id;
            } elseif ($request->filled('dueno_id')) {
                $idDuenoReal = (int) $request->input('dueno_id');
            } else {
                $asignacion = OperadorSector::where('user_id', $user->id)
                    ->where('invernadero', $invernaderoBuscado)
                    ->where('sector', $sectorBuscado)
                    ->first();

                $idDuenoReal = $asignacion ? $asignacion->dueno_id : $user->id;
            }

            $request->merge([
                'radiacion_hora' => now()->format('H:i:s'),
                'user_id'        => $idDuenoReal,
                'ciclo_id'       => $cicloActivoId,
            ]);

            $request->validate([
                'ciclo_id'                => 'required|integer|exists:ciclos,id',
                'fecha'                   => 'required|date',
                'sector'                  => 'required|string|max:255',
                'invernadero'             => 'required|string|max:255',
                'temperatura'             => 'nullable|numeric',
                'humedad'                 => 'nullable|numeric',
                'vol_riego_entrada'       => 'nullable|numeric',
                'vol_drenaje_salida'      => 'nullable|numeric',
                'ce_entrada'              => 'nullable|numeric',
                'ce_salida'               => 'nullable|numeric',
                'ph_entrada'              => 'nullable|numeric',
                'ph_salida'               => 'nullable|numeric',
                'peso_tarde_anterior'     => 'nullable|numeric',
                'peso_manana'             => 'nullable|numeric',
                'radiacion_lectura'       => 'nullable|integer|min:0',
                'radiacion_semaforo'      => 'nullable|string|max:255',
                'radiacion_accion_tomada' => 'nullable|string',
                'user_id'                 => 'required|exists:users,id',
                'abejorros_flores'        => 'nullable|integer|min:0',
            ]);

            $volRiego = $request->vol_riego_entrada;
            if (!is_null($volRiego)) {
                $caracteristica = SectorCaracteristica::where('sector', $request->sector)
                    ->where('invernadero', $request->invernadero)
                    ->where('ciclo_id', $cicloActivoId)
                    ->first();
                $macetas = $caracteristica ? $caracteristica->macetas_por_gotero : 1;
                if ($macetas > 0) {
                    $volRiego = (int) round($volRiego / $macetas);
                }
            }

            $dpv = null;
            $estatus_general = 'SIN DATOS CLIMA';

            if ($request->filled('temperatura') && $request->filled('humedad')) {
                $temp = $request->temperatura;
                $hum = $request->humedad;
                $dpv = round((0.61078 * exp((17.27 * $temp) / ($temp + 237.3))) * (1 - $hum / 100), 2);

                if ($dpv < 0.4) {
                    $estatus_general = 'MUY BAJO';
                } elseif ($dpv >= 0.4 && $dpv <= 0.8) {
                    $estatus_general = 'BAJO';
                } elseif ($dpv > 0.8 && $dpv <= 1.2) {
                    $estatus_general = 'ÓPTIMO';
                } elseif ($dpv > 1.2 && $dpv <= 1.6) {
                    $estatus_general = 'MOD. ALTO';
                } else {
                    $estatus_general = 'ALTO';
                }
            }

            $porcentaje_drenaje = null;
            if (!is_null($volRiego) && $request->filled('vol_drenaje_salida') && $volRiego > 0) {
                $porcentaje_drenaje = round(($request->vol_drenaje_salida / $volRiego) * 100, 1);
            }

            $diferencia_ce = null;
            if ($request->filled('ce_entrada') && $request->filled('ce_salida')) {
                $diferencia_ce = round($request->ce_salida - $request->ce_entrada, 2);
            }

            $diferencia_ph = null;
            if ($request->filled('ph_entrada') && $request->filled('ph_salida')) {
                $diferencia_ph = round($request->ph_salida - $request->ph_entrada, 2);
            }

            $porcentaje_caida_nocturna = null;
            if ($request->filled('peso_tarde_anterior') && $request->filled('peso_manana') && $request->peso_tarde_anterior > 0) {
                $porcentaje_caida_nocturna = round((($request->peso_tarde_anterior - $request->peso_manana) / $request->peso_tarde_anterior) * 100, 1);
            }

            $abejorrosSemaforo = null;
            if ($request->filled('abejorros_flores')) {
                $flores = (int) $request->abejorros_flores;
                if ($flores >= 25 && $flores <= 30) {
                    $abejorrosSemaforo = 'VERDE';
                } elseif ($flores >= 20 && $flores <= 24) {
                    $abejorrosSemaforo = 'AMARILLO';
                } else {
                    $abejorrosSemaforo = 'ROJO';
                }
            }

            $datosAGuardar = array_merge($request->all(), [
                'ciclo_id'                   => $cicloActivoId,
                'dpv'                        => $dpv,
                'porcentaje_drenaje'         => $porcentaje_drenaje,
                'diferencia_ce'              => $diferencia_ce,
                'diferencia_ph'              => $diferencia_ph,
                'porcentaje_caida_nocturna'  => $porcentaje_caida_nocturna,
                'estatus_general'            => $estatus_general,
                'vol_riego_entrada'          => $volRiego,
                'abejorros_flores'           => $request->abejorros_flores,
                'abejorros_semaforo'         => $abejorrosSemaforo,
            ]);

            MonitoreoClimaRiego::create($datosAGuardar);

            if (!is_null($porcentaje_drenaje) && ($porcentaje_drenaje < 10 || $porcentaje_drenaje > 35)) {
                $this->enviarAlertaAdministradores($request->invernadero, $request->sector, $porcentaje_drenaje, 'drenaje', $idDuenoReal);
            }

            if ($request->filled('temperatura')) {
                $tempVal = $request->temperatura;
                if ($tempVal > 35 || $tempVal < 4) {
                    $this->enviarAlertaAdministradores($request->invernadero, $request->sector, $tempVal, 'temperatura', $idDuenoReal);
                }
            }

            return redirect()->route('monitoreo.index')->with('status', '¡Registro guardado con éxito!');
        } catch (\Exception $e) {
            return response()->json([
                'error' => true,
                'mensaje' => $e->getMessage(),
                'archivo' => $e->getFile(),
                'linea' => $e->getLine()
            ], 500);
        }
    }

    public function show($id)
    {
        $monitoreo = MonitoreoClimaRiego::with('user')->findOrFail($id);
        $user = auth()->user();

        if ($user->rol === 'operador') {
            $tieneAcceso = OperadorSector::where('user_id', $user->id)
                ->where('invernadero', $monitoreo->invernadero)
                ->where('sector', $monitoreo->sector)
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para ver este registro.');
            }
        } elseif ($user->rol === 'dueno') {
            $tieneAcceso = SectorCaracteristica::where('user_id', $user->id)
                ->where('invernadero', $monitoreo->invernadero)
                ->where('sector', $monitoreo->sector)
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para ver este registro.');
            }
        }

        $caracteristicas = SectorCaracteristica::where('user_id', $monitoreo->user_id)
            ->where('invernadero', $monitoreo->invernadero)
            ->where('sector', $monitoreo->sector)
            ->where('ciclo_id', $monitoreo->ciclo_id)
            ->first();

        return view('monitoreo.show', compact('monitoreo', 'caracteristicas'));
    }

    public function edit($id)
    {
        $monitoreo = MonitoreoClimaRiego::findOrFail($id);
        $user = auth()->user();

        if ($this->esAdministrador($user->rol)) {
            $sectores = SectorCaracteristica::where('ciclo_id', $monitoreo->ciclo_id)->get();
        } elseif ($user->rol === 'dueno') {
            $sectores = SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $monitoreo->ciclo_id)
                ->get();
        } else {
            $tieneAcceso = OperadorSector::where('user_id', $user->id)
                ->where('invernadero', $monitoreo->invernadero)
                ->where('sector', $monitoreo->sector)
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para editar este registro.');
            }
            $asignaciones = OperadorSector::where('user_id', $user->id)->get();
            $sectores = collect();
            foreach ($asignaciones as $asig) {
                $encontrado = SectorCaracteristica::where('user_id', $asig->dueno_id)
                    ->where('ciclo_id', $monitoreo->ciclo_id)
                    ->where('invernadero', trim($asig->invernadero))
                    ->where('sector', trim($asig->sector))
                    ->first();
                if ($encontrado) {
                    $sectores->push($encontrado);
                }
            }
        }

        return view('monitoreo.edit', compact('monitoreo', 'sectores'));
    }

    public function update(Request $request, $id)
    {
        $monitoreo = MonitoreoClimaRiego::findOrFail($id);
        $user = auth()->user();

        if ($user->rol === 'operador') {
            $tieneAcceso = OperadorSector::where('user_id', $user->id)
                ->where('invernadero', $monitoreo->invernadero)
                ->where('sector', $monitoreo->sector)
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para actualizar este registro.');
            }
        } elseif ($user->rol === 'dueno') {
            $tieneAcceso = SectorCaracteristica::where('user_id', $user->id)
                ->where('invernadero', $monitoreo->invernadero)
                ->where('sector', $monitoreo->sector)
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para actualizar este registro.');
            }
        }

        $request->validate([
            'fecha' => 'required|date',
            'sector' => 'required|string|max:255',
            'invernadero' => 'required|string|max:255',
            'temperatura' => 'nullable|numeric',
            'humedad' => 'nullable|numeric',
            'vol_riego_entrada' => 'nullable|numeric',
            'vol_drenaje_salida' => 'nullable|numeric',
            'ce_entrada' => 'nullable|numeric',
            'ce_salida' => 'nullable|numeric',
            'ph_entrada' => 'nullable|numeric',
            'ph_salida' => 'nullable|numeric',
            'peso_tarde_anterior' => 'nullable|numeric',
            'peso_manana' => 'nullable|numeric',
            'radiacion_lectura' => 'nullable|integer|min:0',
            'radiacion_semaforo' => 'nullable|string|max:255',
            'radiacion_accion_tomada' => 'nullable|string',
            'abejorros_flores' => 'nullable|integer|min:0',
        ]);

        $volRiego = $request->vol_riego_entrada;
        if (!is_null($volRiego)) {
            $caracteristica = SectorCaracteristica::where('sector', $request->sector)
                ->where('invernadero', $request->invernadero)
                ->where('ciclo_id', $monitoreo->ciclo_id)
                ->first();
            $macetas = $caracteristica ? $caracteristica->macetas_por_gotero : 1;
            if ($macetas > 0) {
                $volRiego = (int) round($volRiego / $macetas);
            }
        }

        $dpv = null;
        $estatus_general = 'SIN DATOS CLIMA';

        if ($request->filled('temperatura') && $request->filled('humedad')) {
            $temp = $request->temperatura;
            $hum = $request->humedad;
            $dpv = round((0.61078 * exp((17.27 * $temp) / ($temp + 237.3))) * (1 - $hum / 100), 2);

            if ($dpv < 0.4) {
                $estatus_general = 'MUY BAJO';
            } elseif ($dpv >= 0.4 && $dpv <= 0.8) {
                $estatus_general = 'BAJO';
            } elseif ($dpv > 0.8 && $dpv <= 1.2) {
                $estatus_general = 'ÓPTIMO';
            } elseif ($dpv > 1.2 && $dpv <= 1.6) {
                $estatus_general = 'MOD. ALTO';
            } else {
                $estatus_general = 'ALTO';
            }
        }

        $porcentaje_drenaje = null;
        if (!is_null($volRiego) && $request->filled('vol_drenaje_salida') && $volRiego > 0) {
            $porcentaje_drenaje = round(($request->vol_drenaje_salida / $volRiego) * 100, 1);
        }

        $diferencia_ce = null;
        if ($request->filled('ce_entrada') && $request->filled('ce_salida')) {
            $diferencia_ce = round($request->ce_salida - $request->ce_entrada, 2);
        }

        $diferencia_ph = null;
        if ($request->filled('ph_entrada') && $request->filled('ph_salida')) {
            $diferencia_ph = round($request->ph_salida - $request->ph_entrada, 2);
        }

        $porcentaje_caida_nocturna = null;
        if ($request->filled('peso_tarde_anterior') && $request->filled('peso_manana') && $request->peso_tarde_anterior > 0) {
            $porcentaje_caida_nocturna = round((($request->peso_tarde_anterior - $request->peso_manana) / $request->peso_tarde_anterior) * 100, 1);
        }

        $abejorrosSemaforo = null;
        if ($request->filled('abejorros_flores')) {
            $flores = (int) $request->abejorros_flores;
            if ($flores >= 25 && $flores <= 30) {
                $abejorrosSemaforo = 'VERDE';
            } elseif ($flores >= 20 && $flores <= 24) {
                $abejorrosSemaforo = 'AMARILLO';
            } else {
                $abejorrosSemaforo = 'ROJO';
            }
        }

        $monitoreo->update(array_merge($request->all(), [
            'dpv' => $dpv,
            'porcentaje_drenaje' => $porcentaje_drenaje,
            'diferencia_ce' => $diferencia_ce,
            'diferencia_ph' => $diferencia_ph,
            'porcentaje_caida_nocturna' => $porcentaje_caida_nocturna,
            'estatus_general' => $estatus_general,
            'vol_riego_entrada' => $volRiego,
            'abejorros_flores' => $request->abejorros_flores,
            'abejorros_semaforo' => $abejorrosSemaforo,
        ]));

        if (!is_null($porcentaje_drenaje) && ($porcentaje_drenaje < 10 || $porcentaje_drenaje > 35)) {
            $this->enviarAlertaAdministradores($request->invernadero, $request->sector, $porcentaje_drenaje, 'drenaje', $monitoreo->user_id);
        }

        if ($request->filled('temperatura')) {
            $tempVal = $request->temperatura;
            if ($tempVal > 35 || $tempVal < 4) {
                $this->enviarAlertaAdministradores($request->invernadero, $request->sector, $tempVal, 'temperatura', $monitoreo->user_id);
            }
        }

        return redirect()->route('monitoreo.index')->with('status', '¡Registro actualizado con éxito!');
    }

    public function destroy($id)
    {
        if (!$this->esAdministrador(auth()->user()->rol)) {
            abort(403, 'Acción no autorizada.');
        }

        $monitoreo = MonitoreoClimaRiego::findOrFail($id);
        $monitoreo->delete();

        return redirect()->route('monitoreo.index')->with('status', 'El registro ha sido eliminado.');
    }

    public function graficas(Request $request)
    {
        $modulo = $request->input('modulo', 'hidroponia');
        $user = auth()->user();
        $esAdmin = $this->esAdministrador($user->rol);
        $cicloActivoId = Ciclo::activoId();

        $dueños = User::whereIn('rol', ['dueno', 'administrador', 'admin_general'])->orderBy('name')->get();

        $invernaderos = [];
        if ($request->filled('dueno_id')) {
            $invQuery = SectorCaracteristica::where('user_id', $request->dueno_id)
                ->whereNotNull('invernadero');
            if (!$esAdmin) {
                $invQuery->where('ciclo_id', $cicloActivoId);
            }
            $invernaderos = $invQuery->distinct()->pluck('invernadero');
        }

        $sectores = [];
        if ($request->filled('dueno_id') && $request->filled('invernadero')) {
            $secQuery = SectorCaracteristica::where('user_id', $request->dueno_id)
                ->where('invernadero', $request->invernadero)
                ->whereNotNull('sector');
            if (!$esAdmin) {
                $secQuery->where('ciclo_id', $cicloActivoId);
            }
            $sectores = $secQuery->distinct()->pluck('sector');
        }

        if ($modulo === 'suelo') {
            $query = SueloMonitoreo::query();

            if (!$esAdmin) {
                $query->where('ciclo_id', $cicloActivoId);
            }

            if ($user->rol === 'operador') {
                $sectoresOperador = OperadorSector::where('user_id', $user->id)
                    ->pluck('sector')->map(fn($item) => trim($item))->toArray();
                $query->whereIn('sector', $sectoresOperador);
            } elseif ($user->rol === 'dueno') {
                $sectoresDueño = SectorCaracteristica::where('user_id', $user->id)
                    ->where('ciclo_id', $cicloActivoId)
                    ->pluck('sector')->map(fn($item) => trim($item))->toArray();
                $query->whereIn('sector', $sectoresDueño);
            } else {
                if ($request->filled('dueno_id')) {
                    $duenoSecQuery = SectorCaracteristica::where('user_id', $request->dueno_id);
                    if (!$esAdmin) {
                        $duenoSecQuery->where('ciclo_id', $cicloActivoId);
                    }
                    $sectoresDelDueno = $duenoSecQuery->pluck('sector')->map(fn($item) => trim($item))->toArray();
                    $query->whereIn('sector', $sectoresDelDueno);
                }
            }

            if ($request->filled('buscar_sector')) {
                $query->where('sector', $request->input('buscar_sector'));
            }

            if ($request->filled('mes')) {
                $mesInput = $request->input('mes');
                $query->whereYear('fecha', '=', substr($mesInput, 0, 4))
                    ->whereMonth('fecha', '=', substr($mesInput, 5, 2));
                $historico = $query->orderBy('fecha', 'asc')->get();
            } else {
                $historico = $query->orderBy('fecha', 'desc')->take(15)->get()->reverse();
            }

            $fechas      = $historico->pluck('fecha')->map(fn($f) => Carbon::parse($f)->format('d/m'))->toArray();
            $dpv         = $historico->pluck('dpv')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $tensiometro = $historico->pluck('lectura_tensiometro')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $radiacion   = $historico->pluck('radiacion_lectura')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $ce          = $historico->pluck('ce')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $ph          = $historico->pluck('ph')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();

            $mesesQuery = SueloMonitoreo::whereNotNull('fecha');
            if (!$esAdmin) {
                $mesesQuery->where('ciclo_id', $cicloActivoId);
            }
            $mesesDisponibles = $mesesQuery->selectRaw('DATE_FORMAT(fecha, "%Y-%m") as anio_mes')
                ->distinct()
                ->orderBy('anio_mes', 'desc')
                ->pluck('anio_mes');

            return view('graficas.index', compact(
                'modulo',
                'fechas',
                'dpv',
                'tensiometro',
                'radiacion',
                'ce',
                'ph',
                'dueños',
                'invernaderos',
                'sectores',
                'mesesDisponibles'
            ));
        } else {
            $query = MonitoreoClimaRiego::query();

            if (!$esAdmin) {
                $query->where('ciclo_id', $cicloActivoId);
            }

            if ($user->rol === 'operador') {
                $sectoresOperador = OperadorSector::where('user_id', $user->id)
                    ->get()
                    ->map(fn($item) => ['invernadero' => trim($item->invernadero), 'sector' => trim($item->sector)]);

                $query->where(function ($q) use ($sectoresOperador) {
                    foreach ($sectoresOperador as $par) {
                        $q->orWhere(function ($sub) use ($par) {
                            $sub->where('invernadero', $par['invernadero'])
                                ->where('sector', $par['sector']);
                        });
                    }
                    if ($sectoresOperador->isEmpty()) {
                        $q->whereRaw('1 = 0');
                    }
                });
            } elseif ($user->rol === 'dueno') {
                $sectoresDueño = SectorCaracteristica::where('user_id', $user->id)
                    ->where('ciclo_id', $cicloActivoId)
                    ->get()
                    ->map(fn($item) => ['invernadero' => trim($item->invernadero), 'sector' => trim($item->sector)]);

                $query->where(function ($q) use ($sectoresDueño) {
                    foreach ($sectoresDueño as $par) {
                        $q->orWhere(function ($sub) use ($par) {
                            $sub->where('invernadero', $par['invernadero'])
                                ->where('sector', $par['sector']);
                        });
                    }
                    if ($sectoresDueño->isEmpty()) {
                        $q->whereRaw('1 = 0');
                    }
                });
            } else {
                if ($request->filled('dueno_id')) {
                    $duenoSecQuery = SectorCaracteristica::where('user_id', $request->dueno_id);
                    if (!$esAdmin) {
                        $duenoSecQuery->where('ciclo_id', $cicloActivoId);
                    }
                    $sectoresDelDueno = $duenoSecQuery->get()
                        ->map(fn($item) => ['invernadero' => trim($item->invernadero), 'sector' => trim($item->sector)]);

                    $query->where(function ($q) use ($sectoresDelDueno) {
                        foreach ($sectoresDelDueno as $par) {
                            $q->orWhere(function ($sub) use ($par) {
                                $sub->where('invernadero', $par['invernadero'])
                                    ->where('sector', $par['sector']);
                            });
                        }
                        if ($sectoresDelDueno->isEmpty()) {
                            $q->whereRaw('1 = 0');
                        }
                    });
                }

                if ($request->filled('invernadero')) {
                    $query->where('invernadero', $request->input('invernadero'));
                }

                if ($request->filled('buscar_sector')) {
                    $query->where('sector', $request->input('buscar_sector'));
                }
            }

            if ($request->filled('mes')) {
                $mesInput = $request->input('mes');
                $query->whereYear('fecha', '=', substr($mesInput, 0, 4))
                    ->whereMonth('fecha', '=', substr($mesInput, 5, 2));

                $historicoReciente = $query->orderBy('fecha', 'asc')->get();
            } else {
                $historicoReciente = $query->orderBy('fecha', 'desc')->take(15)->get()->reverse();
            }

            $historico = $historicoReciente;

            $fechas  = $historico->pluck('fecha')->map(fn($f) => Carbon::parse($f)->format('d/m'))->toArray();
            $dpv     = $historico->pluck('dpv')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $drenaje = $historico->pluck('porcentaje_drenaje')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $difCe   = $historico->pluck('diferencia_ce')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $lux     = $historico->pluck('radiacion_lectura')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $ceEntrada = $historico->pluck('ce_entrada')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $ceSalida  = $historico->pluck('ce_salida')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $phEntrada = $historico->pluck('ph_entrada')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $phSalida  = $historico->pluck('ph_salida')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();
            $difPh     = $historico->pluck('diferencia_ph')->map(fn($val) => is_numeric($val) ? floatval($val) : 0)->toArray();

            $mesesQuery = MonitoreoClimaRiego::whereNotNull('fecha');
            if (!$esAdmin) {
                $mesesQuery->where('ciclo_id', $cicloActivoId);
            }
            $mesesDisponibles = $mesesQuery->selectRaw('DATE_FORMAT(fecha, "%Y-%m") as anio_mes')
                ->distinct()
                ->orderBy('anio_mes', 'desc')
                ->pluck('anio_mes');

            return view('graficas.index', compact(
                'modulo',
                'fechas',
                'dpv',
                'drenaje',
                'difCe',
                'lux',
                'ceEntrada',
                'ceSalida',
                'phEntrada',
                'phSalida',
                'difPh',
                'dueños',
                'invernaderos',
                'sectores',
                'mesesDisponibles'
            ));
        }
    }

   public function exportarExcel($id)
    {
        $monitoreo = MonitoreoClimaRiego::with('user')->findOrFail($id);
        $user = auth()->user();
        $esAdmin = $this->esAdministrador($user->rol);
        $cicloActivoId = Ciclo::activoId();

        if (!$esAdmin && (int) $monitoreo->ciclo_id !== (int) $cicloActivoId) {
            abort(403, 'El registro no pertenece al ciclo activo.');
        }

        $sectorLimpio = trim((string) $monitoreo->sector);
        $invernaderoLimpio = trim((string) $monitoreo->invernadero);

        $caracteristicas = SectorCaracteristica::whereRaw('LOWER(TRIM(sector)) = ?', [mb_strtolower($sectorLimpio)])
            ->when($invernaderoLimpio !== '', function ($q) use ($invernaderoLimpio) {
                $q->whereRaw('LOWER(TRIM(invernadero)) = ?', [mb_strtolower($invernaderoLimpio)]);
            })
            ->where('tipo', 'hidroponia')
            ->when($monitoreo->ciclo_id, function ($q) use ($monitoreo) {
                $q->where('ciclo_id', $monitoreo->ciclo_id);
            })
            ->first();

        if (!$caracteristicas) {
            $caracteristicas = SectorCaracteristica::whereRaw('LOWER(TRIM(sector)) = ?', [mb_strtolower($sectorLimpio)])
                ->when($invernaderoLimpio !== '', function ($q) use ($invernaderoLimpio) {
                    $q->whereRaw('LOWER(TRIM(invernadero)) = ?', [mb_strtolower($invernaderoLimpio)]);
                })
                ->where('tipo', 'hidroponia')
                ->orderByDesc('id')
                ->first();
        }

        $operadorDueno = $monitoreo->user->name ?? 'Sin asignar';

        $nombreArchivo = 'Bitacora-Hidroponica-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $sectorLimpio) . '-' . $monitoreo->fecha . '.xlsx';

        return Excel::download(
            new ReporteMonitoreoExport($monitoreo, $caracteristicas, $operadorDueno),
            $nombreArchivo
        );
    }
    
    private function enviarAlertaAdministradores($invernadero, $sector, $valor, $tipo = 'drenaje', $duenoId = null)
    {
        $admins = User::where('rol', 'administrador')
            ->whereNotNull('fcm_token')
            ->get();

        $projectId = "unitasrubraalertas";

        $duenoNombre = 'No asignado';
        if ($duenoId) {
            $dueno = User::find($duenoId);
            if ($dueno) {
                $duenoNombre = $dueno->name;
            }
        }

        $ubicacion = "Dueño: " . $duenoNombre . " | Invernadero: " . ($invernadero ?? 'General') . " | — " . $sector;

        if ($tipo === 'temperatura') {
            $titulo = '⚠️ Alerta de Temperatura Crítica';
            $mensaje = $ubicacion . " registró una temperatura fuera de rango: " . $valor . "°C";
        } else {
            $titulo = '⚠️ Alerta de Drenaje en Hidroponía';
            $mensaje = $ubicacion . " registró un drenaje crítico de: " . $valor . "%";
        }

        foreach ($admins as $admin) {
            try {
                $jsonPath = storage_path('app/firebase-credentials.json');
                if (!file_exists($jsonPath)) {
                    \Illuminate\Support\Facades\Log::error("FCM Error: No se encontró el archivo firebase-credentials.json en storage/app/");
                    continue;
                }

                $jsonKey = json_decode(file_get_contents($jsonPath), true);

                $now = time();
                $header = json_encode(['alg' => 'RS256', 'typ' => 'JWT']);
                $payload = json_encode([
                    'iss' => $jsonKey['client_email'],
                    'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                    'aud' => $jsonKey['token_uri'],
                    'iat' => $now,
                    'exp' => $now + 3600
                ]);

                $base64UrlHeader = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($header));
                $base64UrlPayload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($payload));

                $signature = '';
                openssl_sign($base64UrlHeader . "." . $base64UrlPayload, $signature, $jsonKey['private_key'], OPENSSL_ALGO_SHA256);
                $base64UrlSignature = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode($signature));

                $jwt = $base64UrlHeader . "." . $base64UrlPayload . "." . $base64UrlSignature;

                $ch = curl_init($jsonKey['token_uri']);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt
                ]));
                $response = curl_exec($ch);
                curl_close($ch);

                $tokenData = json_decode($response, true);
                if (!isset($tokenData['access_token'])) {
                    \Illuminate\Support\Facades\Log::error("FCM Error: No se pudo obtener el access_token de Google. Respuesta: " . $response);
                    continue;
                }
                $accessToken = $tokenData['access_token'];

                $fcmPayload = [
                    'message' => [
                        'token' => $admin->fcm_token,
                        'notification' => [
                            'title' => $titulo,
                            'body' => $mensaje
                        ],
                        'android' => [
                            'priority' => 'HIGH',
                            'notification' => [
                                'sound' => 'default',
                                'default_sound' => true,
                                'default_vibrate_timings' => true
                            ]
                        ]
                    ]
                ];

                $ch = curl_init('https://fcm.googleapis.com/v1/projects/' . $projectId . '/messages:send');
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "POST");
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fcmPayload));
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $accessToken
                ]);

                $result = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

                if ($httpCode !== 200) {
                    \Illuminate\Support\Facades\Log::error("FCM Error HTTP $httpCode al enviar notificación al administrador ID {$admin->id}: " . $result);
                }

                curl_close($ch);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("FCM Exception: " . $e->getMessage());
                continue;
            }
        }
    }
}