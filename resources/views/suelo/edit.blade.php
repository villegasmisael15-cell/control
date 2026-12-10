<!DOCTYPE html>
<html lang="es" class="h-full">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Editar Monitoreo Suelo - Sistema Control</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>

<body class="bg-gray-100 font-sans antialiased min-h-full flex flex-col">

    <nav class="bg-emerald-600 text-white shadow-md">
        <div class="max-w-[95%] mx-auto px-3 sm:px-4 h-14 sm:h-16 flex items-center justify-between gap-2">
            <div class="flex items-center min-w-0">
                <i class="fa-solid fa-leaf text-lg sm:text-2xl mr-1.5 sm:mr-2 text-emerald-200"></i>
                <span class="font-bold text-sm sm:text-xl tracking-wider truncate">SISTEMA CONTROL</span>
            </div>

            <div class="flex items-center gap-1.5 sm:gap-3 text-xs shrink-0">
                <span class="bg-emerald-700/80 px-2.5 py-1 rounded-md flex items-center gap-1 max-w-[120px] sm:max-w-none truncate" title="{{ auth()->user()->name }}">
                    <i class="fa-solid fa-user text-[10px]"></i>
                    <span class="truncate">{{ auth()->user()->name }}</span>
                </span>
                <a href="{{ route('suelo.index') }}" class="bg-emerald-700 hover:bg-emerald-800 px-2.5 sm:px-3.5 py-1.5 rounded-md transition flex items-center gap-1 font-medium shadow-2xs whitespace-nowrap">
                    <i class="fa-solid fa-circle-chevron-left text-[10px]"></i>
                    <span>Volver a Bitácora</span>
                </a>
            </div>
        </div>
    </nav>

    <main class="max-w-5xl mx-auto px-4 py-8 w-full flex-grow">
        <div class="mb-6">
            <h1 class="text-2xl font-bold text-gray-800 flex items-center gap-2">
                <i class="fa-solid fa-pen-to-square text-amber-600"></i>
                Editar Registro de Monitoreo en Suelo
            </h1>
            <p class="text-gray-600 text-sm mt-1">Modifica los parámetros registrados y guarda los cambios.</p>
        </div>

        @if ($errors->any())
        <div class="mb-6 p-4 bg-red-100 border-l-4 border-red-500 text-red-900 rounded-r-lg text-sm">
            <ul class="list-disc list-inside space-y-1">
                @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
        @endif

        @php
            $alertasGuardadas = old('alerta_opcion', $monitoreo->alerta_ce_opcion ? array_map('trim', explode(',', $monitoreo->alerta_ce_opcion)) : []);
        @endphp

        <form method="POST" action="{{ route('suelo.update', $monitoreo->id) }}" class="space-y-6">
            @csrf
            @method('PUT')

            <input type="hidden" name="invernadero" id="invernadero_hidden" value="{{ old('invernadero', $monitoreo->invernadero) }}">

            {{-- 1. DATOS GENERALES --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                <h2 class="text-sm font-bold text-emerald-700 uppercase tracking-wider border-b pb-2 mb-4">
                    1. Ubicación y Fecha
                </h2>
                <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Fecha *</label>
                        <input type="date" name="fecha"
                            value="{{ old('fecha', \Carbon\Carbon::parse($monitoreo->fecha)->format('Y-m-d')) }}"
                            required
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Invernadero / Sector *</label>
                        <select name="sector" id="sector_select" onchange="actualizarInvernadero(this)" required
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                            <option value="" disabled>Seleccione sector...</option>
                            @foreach($sectores as $sec)
                                @php
                                    $seleccionado = old('sector', $monitoreo->sector) == $sec->sector
                                        && (empty(old('invernadero', $monitoreo->invernadero)) || old('invernadero', $monitoreo->invernadero) == $sec->invernadero);
                                @endphp
                                <option value="{{ $sec->sector }}"
                                    data-invernadero="{{ $sec->invernadero }}"
                                    {{ $seleccionado ? 'selected' : '' }}>
                                    {{ $sec->invernadero }} — {{ $sec->sector }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>

            {{-- 2. CLIMA, TENSIÓMETRO, CE Y PH --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                <h2 class="text-sm font-bold text-emerald-700 uppercase tracking-wider border-b pb-2 mb-4">
                    2. Clima y Parámetros Físico-Químicos
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Temperatura (°C)</label>
                        <input type="number" step="0.01" name="temperatura"
                            value="{{ old('temperatura', $monitoreo->temperatura) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Humedad (%)</label>
                        <input type="number" step="0.01" name="humedad"
                            value="{{ old('humedad', $monitoreo->humedad) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Lectura Tensiómetro (cb)</label>
                        <input type="number" step="0.01" name="lectura_tensiometro" id="lectura_tensiometro"
                            oninput="actualizarEstatusTensiometro(this.value)"
                            value="{{ old('lectura_tensiometro', $monitoreo->lectura_tensiometro) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Estatus Tensiómetro</label>
                        <select name="tensiometro_estatus" id="tensiometro_estatus"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                            <option value="">Sin diagnóstico</option>
                            <option value="SUELO SATURADO" {{ old('tensiometro_estatus', $monitoreo->tensiometro_estatus) === 'SUELO SATURADO' ? 'selected' : '' }}>SUELO SATURADO</option>
                            <option value="HUMEDAD ADECUADA" {{ old('tensiometro_estatus', $monitoreo->tensiometro_estatus) === 'HUMEDAD ADECUADA' ? 'selected' : '' }}>HUMEDAD ADECUADA</option>
                            <option value="SOLICITAR RIEGO" {{ old('tensiometro_estatus', $monitoreo->tensiometro_estatus) === 'SOLICITAR RIEGO' ? 'selected' : '' }}>SOLICITAR RIEGO</option>
                            <option value="SUELO SECO CRÍTICO" {{ old('tensiometro_estatus', $monitoreo->tensiometro_estatus) === 'SUELO SECO CRÍTICO' ? 'selected' : '' }}>SUELO SECO CRÍTICO</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Conductividad Eléctrica (CE)</label>
                        <input type="number" step="0.01" name="ce" id="input_ce"
                            oninput="verificarAlertaCe(this.value)"
                            value="{{ old('ce', $monitoreo->ce) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">pH</label>
                        <input type="number" step="0.01" name="ph"
                            value="{{ old('ph', $monitoreo->ph) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>
                </div>

                {{-- Alerta CE > 3.0 --}}
                <div id="bloque_alerta_ce" class="mt-4 p-3 bg-red-50 border border-red-200 rounded-lg {{ (float) old('ce', $monitoreo->ce) > 3.0 ? '' : 'hidden' }}">
                    <p class="text-xs font-bold text-red-700 uppercase mb-2">CE alta (&gt; 3.0) — Acción tomada:</p>
                    <div class="flex gap-4 text-sm">
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="alerta_opcion[]" value="EPS" {{ in_array('EPS', $alertasGuardadas) ? 'checked' : '' }}>
                            <span>EPS</span>
                        </label>
                        <label class="inline-flex items-center gap-2 cursor-pointer">
                            <input type="checkbox" name="alerta_opcion[]" value="ECP" {{ in_array('ECP', $alertasGuardadas) ? 'checked' : '' }}>
                            <span>ECP</span>
                        </label>
                    </div>
                </div>
            </div>

            {{-- 3. RADIACIÓN Y ABEJORROS --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6">
                <h2 class="text-sm font-bold text-emerald-700 uppercase tracking-wider border-b pb-2 mb-4">
                    3. Radiación y Polinización (Abejorros)
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-4">
                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Radiación (Lux)</label>
                        <input type="number" name="radiacion_lectura"
                            value="{{ old('radiacion_lectura', $monitoreo->radiacion_lectura) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Semáforo Radiación</label>
                        <select name="radiacion_semaforo" class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                            <option value="">Sin evaluar</option>
                            <option value="VERDE" {{ old('radiacion_semaforo', $monitoreo->radiacion_semaforo) === 'VERDE' ? 'selected' : '' }}>VERDE</option>
                            <option value="AMARILLO" {{ old('radiacion_semaforo', $monitoreo->radiacion_semaforo) === 'AMARILLO' ? 'selected' : '' }}>AMARILLO</option>
                            <option value="ROJO" {{ old('radiacion_semaforo', $monitoreo->radiacion_semaforo) === 'ROJO' ? 'selected' : '' }}>ROJO</option>
                        </select>
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Acción Radiación</label>
                        <input type="text" name="radiacion_accion_tomada"
                            value="{{ old('radiacion_accion_tomada', $monitoreo->radiacion_accion_tomada) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>

                    <div>
                        <label class="block text-xs font-bold text-gray-700 uppercase mb-1">Abejorros (Flores)</label>
                        <input type="number" name="abejorros_flores" min="0"
                            value="{{ old('abejorros_flores', $monitoreo->abejorros_flores) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2.5 text-sm">
                    </div>
                </div>
            </div>

            {{-- 4. ANÁLISIS RÁPIDO EN CAMPO (EPS / ECP) --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between border-b pb-2 gap-2">
                    <h2 class="text-sm font-bold text-cyan-700 uppercase tracking-wider">
                        4. Análisis Rápido en Campo
                    </h2>
                    <div class="flex items-center gap-2 text-xs">
                        <span class="font-bold text-gray-600 uppercase">¿Cumplió?:</span>
                        <select name="analisis_rapido_cumplio" required class="bg-gray-50 border border-gray-300 rounded-lg p-1.5 text-xs">
                            <option value="no" {{ old('analisis_rapido_cumplio', $monitoreo->analisis_rapido_cumplio) === 'no' ? 'selected' : '' }}>No</option>
                            <option value="si" {{ old('analisis_rapido_cumplio', $monitoreo->analisis_rapido_cumplio) === 'si' ? 'selected' : '' }}>Sí</option>
                        </select>
                    </div>
                </div>

                {{-- Renglón EPS --}}
                <div class="p-3 bg-cyan-50/40 border border-cyan-200 rounded-lg">
                    <h3 class="text-xs font-bold text-cyan-800 uppercase mb-2">Extracto de Pasta Saturada (EPS)</h3>
                    <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-7 gap-2">
                        @foreach(['no3' => 'NO3', 'k' => 'K', 'ca' => 'Ca', 'na' => 'Na', 'p' => 'P', 'ph' => 'pH', 'ce' => 'CE'] as $campo => $label)
                        <div>
                            <label class="block text-[10px] font-bold text-gray-600 uppercase">{{ $label }}</label>
                            <input type="text" name="eps_rapido_{{ $campo }}"
                                value="{{ old('eps_rapido_' . $campo, $analisisEps->$campo ?? '') }}"
                                class="w-full bg-white border border-gray-300 rounded p-1.5 text-xs">
                        </div>
                        @endforeach
                    </div>
                </div>

                {{-- Renglón ECP --}}
                <div class="p-3 bg-cyan-50/40 border border-cyan-200 rounded-lg">
                    <h3 class="text-xs font-bold text-cyan-800 uppercase mb-2">Extracto Celular de Pecíolo (ECP)</h3>
                    <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-7 gap-2">
                        @foreach(['no3' => 'NO3', 'k' => 'K', 'ca' => 'Ca', 'na' => 'Na', 'p' => 'P', 'ph' => 'pH', 'ce' => 'CE'] as $campo => $label)
                        <div>
                            <label class="block text-[10px] font-bold text-gray-600 uppercase">{{ $label }}</label>
                            <input type="text" name="ecp_rapido_{{ $campo }}"
                                value="{{ old('ecp_rapido_' . $campo, $analisisEcp->$campo ?? '') }}"
                                class="w-full bg-white border border-gray-300 rounded p-1.5 text-xs">
                        </div>
                        @endforeach
                    </div>
                </div>
            </div>

            {{-- 5. ANÁLISIS DE LABORATORIO --}}
            <div class="bg-white rounded-xl shadow-sm border border-gray-200 p-6 space-y-4">
                <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between border-b pb-2 gap-2">
                    <h2 class="text-sm font-bold text-emerald-700 uppercase tracking-wider">
                        5. Análisis de Laboratorio
                    </h2>
                    <select name="tipo_analisis_lab" class="bg-gray-50 border border-gray-300 rounded-lg p-1.5 text-xs">
                        <option value="">Ninguno / No especificado</option>
                        <option value="fertilidad" {{ old('tipo_analisis_lab', $monitoreo->tipo_analisis_lab) === 'fertilidad' ? 'selected' : '' }}>Fertilidad</option>
                        <option value="pasta_saturada" {{ old('tipo_analisis_lab', $monitoreo->tipo_analisis_lab) === 'pasta_saturada' ? 'selected' : '' }}>Pasta Saturada</option>
                    </select>
                </div>

                <div class="grid grid-cols-2 sm:grid-cols-4 md:grid-cols-6 gap-3">
                    @php
                        $camposLab = [
                            'lab_mo' => 'MO', 'lab_p_bray' => 'P-Bray', 'lab_k' => 'K',
                            'lab_mg' => 'Mg', 'lab_na' => 'Na', 'lab_fe' => 'Fe',
                            'lab_zn' => 'Zn', 'lab_mn' => 'Mn', 'lab_cu' => 'Cu',
                            'lab_b' => 'B', 'lab_s' => 'S', 'lab_n_no3' => 'N-NO3'
                        ];
                    @endphp
                    @foreach($camposLab as $name => $etiqueta)
                    <div>
                        <label class="block text-[10px] font-bold text-gray-600 uppercase mb-1">{{ $etiqueta }}</label>
                        <input type="text" name="{{ $name }}"
                            value="{{ old($name, $monitoreo->$name) }}"
                            class="w-full bg-gray-50 border border-gray-300 rounded-lg p-2 text-xs">
                    </div>
                    @endforeach
                </div>
            </div>

            <div class="flex items-center justify-end gap-3">
                <a href="{{ route('suelo.index') }}" class="px-5 py-2.5 bg-gray-200 hover:bg-gray-300 text-gray-800 font-bold rounded-lg text-sm transition">
                    Cancelar
                </a>
                <button type="submit" class="px-6 py-2.5 bg-amber-600 hover:bg-amber-700 text-white font-bold rounded-lg text-sm shadow transition cursor-pointer">
                    <i class="fa-solid fa-floppy-disk mr-1.5"></i> Guardar Cambios
                </button>
            </div>
        </form>
    </main>

    <footer class="bg-white border-t border-gray-200 py-4 text-center text-sm text-gray-500 w-full mt-auto">
        &copy; {{ date('Y') }} Sistema Control. Todos los derechos reservados.
    </footer>

    <script>
        function actualizarInvernadero(select) {
            const option = select.options[select.selectedIndex];
            const inv = option ? (option.getAttribute('data-invernadero') || '') : '';
            document.getElementById('invernadero_hidden').value = inv;
        }

        function verificarAlertaCe(valor) {
            const bloque = document.getElementById('bloque_alerta_ce');
            if (parseFloat(valor) > 3.0) {
                bloque.classList.remove('hidden');
            } else {
                bloque.classList.add('hidden');
            }
        }

        function actualizarEstatusTensiometro(val) {
            const select = document.getElementById('tensiometro_estatus');
            const num = parseFloat(val);
            if (isNaN(num)) {
                select.value = '';
                return;
            }
            if (num < 5) {
                select.value = 'SUELO SATURADO';
            } else if (num <= 15) {
                select.value = 'HUMEDAD ADECUADA';
            } else if (num <= 25) {
                select.value = 'SOLICITAR RIEGO';
            } else {
                select.value = 'SUELO SECO CRÍTICO';
            }
        }

        document.addEventListener('DOMContentLoaded', function() {
            const selectSector = document.getElementById('sector_select');
            if (selectSector && selectSector.value) {
                actualizarInvernadero(selectSector);
            }
        });
    </script>
</body>

</html>