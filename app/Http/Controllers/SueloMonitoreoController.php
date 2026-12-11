<?php

namespace App\Http\Controllers;

use App\Models\Ciclo;
use App\Models\OperadorSector;
use App\Models\SectorCaracteristica;
use App\Models\SueloAnalisisRapido;
use App\Models\SueloMonitoreo;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class SueloMonitoreoController extends Controller
{
    private function esAdministrador(?string $rol): bool
    {
        return in_array($rol, ['administrador', 'admin_general'], true)
            || str_contains((string) $rol, 'administrador');
    }

    public function index(Request $request)
    {
        $query = SueloMonitoreo::with('user')->orderBy('fecha', 'desc');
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
                ->where('tipo', 'suelo')
                ->get()
                ->map(fn($item) => [
                    'invernadero' => trim((string) $item->invernadero),
                    'sector'      => trim((string) $item->sector),
                ]);

            if ($sectoresDueño->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('user_id', $user->id)
                    ->where(function ($q) use ($sectoresDueño) {
                        foreach ($sectoresDueño as $par) {
                            $q->orWhere(function ($sub) use ($par) {
                                $sub->where('sector', $par['sector']);
                                if ($par['invernadero'] !== '') {
                                    $sub->where('invernadero', $par['invernadero']);
                                }
                            });
                        }
                    });
            }
        } elseif (str_contains((string) $user->rol, 'operador')) {
            // 3. OPERADOR: Filtra por la combinación exacta dueno_id + invernadero + sector
            $asignacionesOperador = OperadorSector::where('user_id', $user->id)->get();

            if ($asignacionesOperador->isEmpty()) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where(function ($q) use ($asignacionesOperador) {
                    foreach ($asignacionesOperador as $asig) {
                        $inv = trim((string) $asig->invernadero);
                        $sec = trim((string) $asig->sector);
                        $q->orWhere(function ($sub) use ($asig, $inv, $sec) {
                            $sub->where('user_id', $asig->dueno_id)
                                ->where('sector', $sec);
                            if ($inv !== '') {
                                $sub->where('invernadero', $inv);
                            }
                        });
                    }
                });
            }
        }

        // Filtros de fecha (Semana / Mes)
        $semana = $request->input('semana');
        $mes = $request->input('mes');

        if ($request->filled('semana') && $request->filled('mes')) {
            if ($request->session()->get('ultimo_filtro_suelo') === 'mes') {
                $mes = null;
                $request->merge(['mes' => null]);
            } else {
                $semana = null;
                $request->merge(['semana' => null]);
            }
        }

        if (!empty($semana)) {
            $request->session()->put('ultimo_filtro_suelo', 'semana');
            [$year, $week] = explode('-W', $semana);
            $inicioSemana = Carbon::now()->setISODate($year, $week)->startOfWeek();
            $finSemana = Carbon::now()->setISODate($year, $week)->endOfWeek();
            $query->whereBetween('fecha', [$inicioSemana, $finSemana]);
        }

        if (!empty($mes)) {
            $request->session()->put('ultimo_filtro_suelo', 'mes');
            $inicioMes = Carbon::parse($mes)->startOfMonth();
            $finMes = Carbon::parse($mes)->endOfMonth();
            $query->whereBetween('fecha', [$inicioMes, $finMes]);
        }

        if (empty($semana) && empty($mes)) {
            $request->session()->forget('ultimo_filtro_suelo');
        }

        $monitoreos = $query->get()->map(function ($monitoreo) {
            $monitoreo->dueno_sector = $monitoreo->user ? $monitoreo->user->name : 'Sin asignar / General';
            return $monitoreo;
        });

        return view('suelo.index', compact('monitoreos'));
    }

    public function create()
    {
        $user = auth()->user();
        $esAdmin = $this->esAdministrador($user->rol);
        $cicloActivoId = Ciclo::activoId();

        if ($esAdmin) {
            $sectores = SectorCaracteristica::where('tipo', 'suelo')
                ->where('ciclo_id', $cicloActivoId)
                ->get();
        } elseif ($user->rol === 'dueno') {
            $sectores = SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $cicloActivoId)
                ->where('tipo', 'suelo')
                ->get();
        } else {
            $asignaciones = OperadorSector::where('user_id', $user->id)->get();
            $sectores = collect();

            foreach ($asignaciones as $asig) {
                $encontrado = SectorCaracteristica::where('user_id', $asig->dueno_id)
                    ->where('ciclo_id', $cicloActivoId)
                    ->where('invernadero', trim($asig->invernadero))
                    ->where('sector', trim($asig->sector))
                    ->where('tipo', 'suelo')
                    ->first();

                if ($encontrado) {
                    $sectores->push($encontrado);
                }
            }
        }

        return view('suelo.create', compact('sectores'));
    }

    public function store(Request $request)
    {
        $user = auth()->user();
        $cicloActivoId = Ciclo::activoId();
        $sectorBuscado = trim((string) $request->input('sector'));
        $invernaderoBuscado = trim((string) $request->input('invernadero'));

        if (str_contains((string) $user->rol, 'operador')) {
            $tienePermiso = OperadorSector::where('user_id', $user->id)
                ->where('sector', $sectorBuscado)
                ->when($invernaderoBuscado !== '', function ($q) use ($invernaderoBuscado) {
                    return $q->where('invernadero', $invernaderoBuscado);
                })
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
                ->where('sector', $sectorBuscado)
                ->when($invernaderoBuscado !== '', function ($q) use ($invernaderoBuscado) {
                    return $q->where('invernadero', $invernaderoBuscado);
                })
                ->first();

            if ($asignacion) {
                $idDuenoReal = $asignacion->dueno_id;
            } else {
                $caracteristicaSector = SectorCaracteristica::where('sector', $sectorBuscado)
                    ->where('ciclo_id', $cicloActivoId)
                    ->where('tipo', 'suelo')
                    ->when($invernaderoBuscado !== '', function ($q) use ($invernaderoBuscado) {
                        return $q->where('invernadero', $invernaderoBuscado);
                    })
                    ->first();

                $idDuenoReal = $caracteristicaSector ? $caracteristicaSector->user_id : $user->id;
            }
        }

        $caracteristicaRef = SectorCaracteristica::where('user_id', $idDuenoReal)
            ->where('ciclo_id', $cicloActivoId)
            ->where('sector', $sectorBuscado)
            ->where('tipo', 'suelo')
            ->when($invernaderoBuscado !== '', function ($q) use ($invernaderoBuscado) {
                return $q->where('invernadero', $invernaderoBuscado);
            })
            ->first();

        $invernaderoFinal = $invernaderoBuscado !== ''
            ? $invernaderoBuscado
            : (isset($caracteristicaRef->invernadero) ? trim((string) $caracteristicaRef->invernadero) : null);

        $request->merge([
            'radiacion_hora' => now()->format('H:i:s'),
            'user_id'        => $idDuenoReal,
            'ciclo_id'       => $cicloActivoId,
        ]);

        $request->validate([
            'ciclo_id'                => 'required|integer|exists:ciclos,id',
            'fecha'                   => 'required|date',
            'sector'                  => 'required|string|max:255',
            'invernadero'             => 'nullable|string|max:255',
            'temperatura'             => 'nullable|numeric',
            'humedad'                 => 'nullable|numeric',
            'lectura_tensiometro'     => 'nullable|numeric',
            'tensiometro_estatus'     => 'nullable|string|max:100',
            'ce'                      => 'nullable|numeric',
            'ph'                      => 'nullable|numeric',
            'radiacion_hora'          => 'required',
            'radiacion_lectura'       => 'nullable|integer|min:0',
            'radiacion_semaforo'      => 'nullable|string|max:255',
            'radiacion_accion_tomada' => 'nullable|string',
            'user_id'                 => 'required|exists:users,id',
            'abejorros_flores'        => 'nullable|integer|min:0',
            'alerta_opcion'           => 'nullable|array',
            'alerta_opcion.*'         => 'string|in:EPS,ECP',
            'analisis_rapido_cumplio' => 'required|string|in:si,no',
            'tipo_analisis_lab'       => 'nullable|string|in:fertilidad,pasta_saturada',
            'eps_rapido_no3'          => 'nullable|string|max:50',
            'eps_rapido_k'            => 'nullable|string|max:50',
            'eps_rapido_ca'           => 'nullable|string|max:50',
            'eps_rapido_na'           => 'nullable|string|max:50',
            'eps_rapido_p'            => 'nullable|string|max:50',
            'eps_rapido_ph'           => 'nullable|string|max:50',
            'eps_rapido_ce'           => 'nullable|string|max:50',
            'ecp_rapido_no3'          => 'nullable|string|max:50',
            'ecp_rapido_k'            => 'nullable|string|max:50',
            'ecp_rapido_ca'           => 'nullable|string|max:50',
            'ecp_rapido_na'           => 'nullable|string|max:50',
            'ecp_rapido_p'            => 'nullable|string|max:50',
            'ecp_rapido_ph'           => 'nullable|string|max:50',
            'ecp_rapido_ce'           => 'nullable|string|max:50',
            'lab_mo'                  => 'nullable|string|max:50',
            'lab_p_bray'              => 'nullable|string|max:50',
            'lab_k'                   => 'nullable|string|max:50',
            'lab_mg'                  => 'nullable|string|max:50',
            'lab_na'                  => 'nullable|string|max:50',
            'lab_fe'                  => 'nullable|string|max:50',
            'lab_zn'                  => 'nullable|string|max:50',
            'lab_mn'                  => 'nullable|string|max:50',
            'lab_cu'                  => 'nullable|string|max:50',
            'lab_b'                   => 'nullable|string|max:50',
            'lab_s'                   => 'nullable|string|max:50',
            'lab_n_no3'               => 'nullable|string|max:50',
        ]);

        $dpv = null;
        $estatus_general = 'SIN DATOS CLIMA';

        if ($request->filled('temperatura') && $request->filled('humedad')) {
            $temp = $request->temperatura;
            $hum = $request->humedad;
            $dpv = round((0.61078 * exp((17.27 * $temp) / ($temp + 237.3))) * (1 - $hum / 100), 2);
            $estatus_general = ($dpv >= 0.8 && $dpv <= 1.4) ? 'ÓPTIMO' : 'REVISAR CLIMA';
        }

        $alertaCeOpcion = null;
        if ($request->filled('ce') && (float) $request->ce > 3.0 && $request->has('alerta_opcion')) {
            $alertaCeOpcion = implode(', ', $request->alerta_opcion);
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
            'ciclo_id'           => $cicloActivoId,
            'invernadero'        => $invernaderoFinal,
            'sector'             => $sectorBuscado,
            'user_id'            => $idDuenoReal,
            'dpv'                => $dpv,
            'estatus_general'    => $estatus_general,
            'alerta_ce_opcion'   => $alertaCeOpcion,
            'abejorros_flores'   => $request->abejorros_flores,
            'abejorros_semaforo' => $abejorrosSemaforo,
        ]);

        $monitoreo = SueloMonitoreo::create($datosAGuardar);

        if ($request->filled('eps_rapido_no3') || $request->filled('eps_rapido_ce')) {
            SueloAnalisisRapido::create([
                'suelo_monitoreo_id' => $monitoreo->id,
                'tipo_analisis'      => 'eps',
                'no3'                => $request->eps_rapido_no3,
                'k'                  => $request->eps_rapido_k,
                'ca'                 => $request->eps_rapido_ca,
                'na'                 => $request->eps_rapido_na,
                'p'                  => $request->eps_rapido_p,
                'ph'                 => $request->eps_rapido_ph,
                'ce'                 => $request->eps_rapido_ce,
            ]);
        }

        if ($request->filled('ecp_rapido_no3') || $request->filled('ecp_rapido_ce')) {
            SueloAnalisisRapido::create([
                'suelo_monitoreo_id' => $monitoreo->id,
                'tipo_analisis'      => 'ecp',
                'no3'                => $request->ecp_rapido_no3,
                'k'                  => $request->ecp_rapido_k,
                'ca'                 => $request->ecp_rapido_ca,
                'na'                 => $request->ecp_rapido_na,
                'p'                  => $request->ecp_rapido_p,
                'ph'                 => $request->ecp_rapido_ph,
                'ce'                 => $request->ecp_rapido_ce,
            ]);
        }

        if ($request->filled('lectura_tensiometro')) {
            $valTensiometro = $request->lectura_tensiometro;
            if ($valTensiometro < 5 || $valTensiometro > 25) {
                $this->enviarAlertaAdministradores($invernaderoFinal, $sectorBuscado, $valTensiometro, 'tensiometro', $idDuenoReal);
            }
        }

        return redirect()->route('suelo.index')->with('status', '¡Monitoreo de Suelo y Análisis guardados con éxito!');
    }

    public function edit($id)
    {
        $monitoreo = SueloMonitoreo::with('analisisRapidos')->findOrFail($id);
        $user = auth()->user();

        if ($this->esAdministrador($user->rol)) {
            $sectores = SectorCaracteristica::where('tipo', 'suelo')
                ->where('ciclo_id', $monitoreo->ciclo_id)
                ->get();
        } elseif ($user->rol === 'dueno') {
            $tieneAcceso = SectorCaracteristica::where('user_id', $user->id)
                ->where('sector', trim((string) $monitoreo->sector))
                ->where('tipo', 'suelo')
                ->when(!empty($monitoreo->invernadero), function ($q) use ($monitoreo) {
                    return $q->where('invernadero', trim((string) $monitoreo->invernadero));
                })
                ->exists();

            if (!$tieneAcceso && $monitoreo->user_id !== $user->id) {
                abort(403, 'No tienes permiso para editar este registro.');
            }

            $sectores = SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $monitoreo->ciclo_id)
                ->where('tipo', 'suelo')
                ->get();
        } else {
            $tieneAcceso = OperadorSector::where('user_id', $user->id)
                ->where('sector', trim((string) $monitoreo->sector))
                ->when(!empty($monitoreo->invernadero), function ($q) use ($monitoreo) {
                    return $q->where('invernadero', trim((string) $monitoreo->invernadero));
                })
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para editar este registro.');
            }

            $asignaciones = OperadorSector::where('user_id', $user->id)->get();
            $sectores = collect();
            foreach ($asignaciones as $asig) {
                $encontrado = SectorCaracteristica::where('user_id', $asig->dueno_id)
                    ->where('ciclo_id', $monitoreo->ciclo_id)
                    ->where('invernadero', trim((string) $asig->invernadero))
                    ->where('sector', trim((string) $asig->sector))
                    ->where('tipo', 'suelo')
                    ->first();
                if ($encontrado) {
                    $sectores->push($encontrado);
                }
            }
        }

        $analisisEps = $monitoreo->analisisRapidos->firstWhere('tipo_analisis', 'eps');
        $analisisEcp = $monitoreo->analisisRapidos->firstWhere('tipo_analisis', 'ecp');

        return view('suelo.edit', compact('monitoreo', 'sectores', 'analisisEps', 'analisisEcp'));
    }

    public function update(Request $request, $id)
    {
        $monitoreo = SueloMonitoreo::findOrFail($id);
        $user = auth()->user();
        $sectorBuscado = trim((string) $request->input('sector'));
        $invernaderoBuscado = trim((string) $request->input('invernadero'));

        if (str_contains((string) $user->rol, 'operador')) {
            $tieneAcceso = OperadorSector::where('user_id', $user->id)
                ->where('sector', $sectorBuscado)
                ->when($invernaderoBuscado !== '', function ($q) use ($invernaderoBuscado) {
                    return $q->where('invernadero', $invernaderoBuscado);
                })
                ->exists();

            if (!$tieneAcceso) {
                abort(403, 'No tienes permiso para actualizar este registro.');
            }
        } elseif ($user->rol === 'dueno') {
            $tieneAcceso = SectorCaracteristica::where('user_id', $user->id)
                ->where('sector', $sectorBuscado)
                ->where('tipo', 'suelo')
                ->when($invernaderoBuscado !== '', function ($q) use ($invernaderoBuscado) {
                    return $q->where('invernadero', $invernaderoBuscado);
                })
                ->exists();

            if (!$tieneAcceso && $monitoreo->user_id !== $user->id) {
                abort(403, 'No tienes permiso para actualizar este registro.');
            }
        }

        $request->validate([
            'fecha'                   => 'required|date',
            'sector'                  => 'required|string|max:255',
            'invernadero'             => 'nullable|string|max:255',
            'temperatura'             => 'nullable|numeric',
            'humedad'                 => 'nullable|numeric',
            'lectura_tensiometro'     => 'nullable|numeric',
            'tensiometro_estatus'     => 'nullable|string|max:100',
            'ce'                      => 'nullable|numeric',
            'ph'                      => 'nullable|numeric',
            'radiacion_lectura'       => 'nullable|integer|min:0',
            'radiacion_semaforo'      => 'nullable|string|max:255',
            'radiacion_accion_tomada' => 'nullable|string',
            'abejorros_flores'        => 'nullable|integer|min:0',
            'alerta_opcion'           => 'nullable|array',
            'alerta_opcion.*'         => 'string|in:EPS,ECP',
            'analisis_rapido_cumplio' => 'required|string|in:si,no',
            'tipo_analisis_lab'       => 'nullable|string|in:fertilidad,pasta_saturada',
            'eps_rapido_no3'          => 'nullable|string|max:50',
            'eps_rapido_k'            => 'nullable|string|max:50',
            'eps_rapido_ca'           => 'nullable|string|max:50',
            'eps_rapido_na'           => 'nullable|string|max:50',
            'eps_rapido_p'            => 'nullable|string|max:50',
            'eps_rapido_ph'           => 'nullable|string|max:50',
            'eps_rapido_ce'           => 'nullable|string|max:50',
            'ecp_rapido_no3'          => 'nullable|string|max:50',
            'ecp_rapido_k'            => 'nullable|string|max:50',
            'ecp_rapido_ca'           => 'nullable|string|max:50',
            'ecp_rapido_na'           => 'nullable|string|max:50',
            'ecp_rapido_p'            => 'nullable|string|max:50',
            'ecp_rapido_ph'           => 'nullable|string|max:50',
            'ecp_rapido_ce'           => 'nullable|string|max:50',
            'lab_mo'                  => 'nullable|string|max:50',
            'lab_p_bray'              => 'nullable|string|max:50',
            'lab_k'                   => 'nullable|string|max:50',
            'lab_mg'                  => 'nullable|string|max:50',
            'lab_na'                  => 'nullable|string|max:50',
            'lab_fe'                  => 'nullable|string|max:50',
            'lab_zn'                  => 'nullable|string|max:50',
            'lab_mn'                  => 'nullable|string|max:50',
            'lab_cu'                  => 'nullable|string|max:50',
            'lab_b'                   => 'nullable|string|max:50',
            'lab_s'                   => 'nullable|string|max:50',
            'lab_n_no3'               => 'nullable|string|max:50',
        ]);

        $dpv = null;
        $estatus_general = 'SIN DATOS CLIMA';
        if ($request->filled('temperatura') && $request->filled('humedad')) {
            $temp = $request->temperatura;
            $hum = $request->humedad;
            $dpv = round((0.61078 * exp((17.27 * $temp) / ($temp + 237.3))) * (1 - $hum / 100), 2);
            $estatus_general = ($dpv >= 0.8 && $dpv <= 1.4) ? 'ÓPTIMO' : 'REVISAR CLIMA';
        }

        $alertaCeOpcion = null;
        if ($request->filled('ce') && (float) $request->ce > 3.0 && $request->has('alerta_opcion')) {
            $alertaCeOpcion = implode(', ', $request->alerta_opcion);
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

        $invernaderoFinal = $invernaderoBuscado !== '' ? $invernaderoBuscado : $monitoreo->invernadero;

        $monitoreo->update(array_merge($request->all(), [
            'invernadero'        => $invernaderoFinal,
            'sector'             => $sectorBuscado,
            'dpv'                => $dpv,
            'estatus_general'    => $estatus_general,
            'alerta_ce_opcion'   => $alertaCeOpcion,
            'abejorros_flores'   => $request->abejorros_flores,
            'abejorros_semaforo' => $abejorrosSemaforo,
        ]));

        if ($request->filled('eps_rapido_no3') || $request->filled('eps_rapido_ce')) {
            SueloAnalisisRapido::updateOrCreate(
                ['suelo_monitoreo_id' => $monitoreo->id, 'tipo_analisis' => 'eps'],
                [
                    'no3' => $request->eps_rapido_no3,
                    'k'   => $request->eps_rapido_k,
                    'ca'  => $request->eps_rapido_ca,
                    'na'  => $request->eps_rapido_na,
                    'p'   => $request->eps_rapido_p,
                    'ph'  => $request->eps_rapido_ph,
                    'ce'  => $request->eps_rapido_ce,
                ]
            );
        } else {
            SueloAnalisisRapido::where('suelo_monitoreo_id', $monitoreo->id)
                ->where('tipo_analisis', 'eps')
                ->delete();
        }

        if ($request->filled('ecp_rapido_no3') || $request->filled('ecp_rapido_ce')) {
            SueloAnalisisRapido::updateOrCreate(
                ['suelo_monitoreo_id' => $monitoreo->id, 'tipo_analisis' => 'ecp'],
                [
                    'no3' => $request->ecp_rapido_no3,
                    'k'   => $request->ecp_rapido_k,
                    'ca'  => $request->ecp_rapido_ca,
                    'na'  => $request->ecp_rapido_na,
                    'p'   => $request->ecp_rapido_p,
                    'ph'  => $request->ecp_rapido_ph,
                    'ce'  => $request->ecp_rapido_ce,
                ]
            );
        } else {
            SueloAnalisisRapido::where('suelo_monitoreo_id', $monitoreo->id)
                ->where('tipo_analisis', 'ecp')
                ->delete();
        }

        return redirect()->route('suelo.index')->with('status', '¡Monitoreo de Suelo actualizado con éxito!');
    }

    public function destroy($id)
    {
        if (!$this->esAdministrador(auth()->user()->rol)) {
            abort(403, 'Acción no autorizada.');
        }

        $monitoreo = SueloMonitoreo::findOrFail($id);
        SueloAnalisisRapido::where('suelo_monitoreo_id', $monitoreo->id)->delete();
        $monitoreo->delete();

        return redirect()->route('suelo.index')->with('status', '¡El registro de monitoreo y sus análisis asociados fueron eliminados correctamente!');
    }

    private function enviarAlertaAdministradores($invernadero, $sector, $valor, $tipo = 'tensiometro', $duenoId = null)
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

        $ubicacion = "Dueño: " . $duenoNombre . " | Invernadero: " . ($invernadero ?: 'General') . " — " . $sector;

        if ($tipo === 'tensiometro') {
            $titulo = '⚠️ Alerta de Tensiómetro en Suelo';
            $mensaje = $ubicacion . " registró un nivel de tensiómetro crítico: " . $valor;
        } else {
            $titulo = '⚠️ Alerta en Suelo';
            $mensaje = $ubicacion . " registró un valor crítico de: " . $valor;
        }

        foreach ($admins as $admin) {
            try {
                $jsonPath = storage_path('app/firebase-credentials.json');
                if (!file_exists($jsonPath)) {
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

                curl_exec($ch);
                curl_close($ch);
            } catch (\Exception $e) {
                continue;
            }
        }
    }
}