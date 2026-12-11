<!DOCTYPE html>
<html lang="es" class="h-full">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard - Sistema Control</title>
    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
</head>

<body class="bg-gray-100 font-sans antialiased min-h-full flex flex-col">

    <nav class="bg-emerald-600 text-white shadow-md">
        <div class="max-w-[95%] mx-auto px-3 sm:px-4 h-14 sm:h-16 flex items-center justify-between gap-2">
            <!-- Logotipo compacto -->
            <div class="flex items-center min-w-0">
                <i class="fa-solid fa-leaf text-lg sm:text-2xl mr-1.5 sm:mr-2 text-emerald-200"></i>
                <span class="font-bold text-sm sm:text-xl tracking-wider truncate">SISTEMA CONTROL</span>
            </div>

            <!-- Acciones: Nombre del usuario y botón de Salir -->
            <div class="flex items-center gap-1.5 sm:gap-3 text-xs shrink-0">
                <span class="bg-emerald-700/80 px-2.5 py-1 rounded-md flex items-center gap-1 max-w-[110px] sm:max-w-none truncate" title="{{ auth()->user()->name }}">
                    <i class="fa-solid fa-user text-[10px]"></i>
                    <span class="truncate">{{ auth()->user()->name }}</span>
                </span>

                <form method="POST" action="{{ route('logout') }}" class="inline">
                    @csrf
                    <button type="submit" class="bg-red-600 hover:bg-red-700 text-white font-bold px-2.5 sm:px-3 py-1.5 rounded-md transition flex items-center gap-1 shadow-2xs cursor-pointer whitespace-nowrap">
                        <i class="fa-solid fa-right-from-bracket text-[10px]"></i> Salir
                    </button>
                </form>
            </div>
        </div>
    </nav>

    <main class="max-w-[95%] mx-auto px-4 py-8 w-full flex-grow">
        @php
            $cicloActivo = \App\Models\Ciclo::activo();
            $esAdmin = str_contains((string) auth()->user()->rol, 'administrador') || auth()->user()->rol === 'admin_general';
        @endphp

        @if (session('status'))
        <div class="mb-6 p-4 bg-emerald-50 border-l-4 border-emerald-500 rounded-r-xl text-emerald-800 text-sm font-semibold shadow-sm">
            {{ session('status') }}
        </div>
        @endif

        <div class="mb-8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-800">Panel Principal</h1>
                <p class="text-gray-600 text-sm mt-1">
                    Bienvenido al sistema. Selecciona un módulo para comenzar a trabajar.
                    <span class="ml-2 inline-flex items-center gap-1 bg-emerald-100 text-emerald-800 text-xs font-bold px-2.5 py-0.5 rounded-full">
                        <i class="fa-solid fa-rotate text-[10px]"></i> {{ $cicloActivo->nombre }}
                    </span>
                </p>
            </div>

            @if($esAdmin)
            <button type="button" onclick="abrirModalReinicioCiclo()" class="bg-red-600 hover:bg-red-700 text-white font-bold px-4 py-2.5 rounded-lg text-xs sm:text-sm transition shadow flex items-center gap-2 cursor-pointer">
                <i class="fa-solid fa-rotate-right"></i> Reiniciar Ciclo
            </button>
            @endif
        </div>

        {{-- ⚙️ RECUADRO DE GESTIÓN / MODIFICACIÓN DE CARACTERÍSTICAS DE SECTORES (Solo para Dueños/Operadores) --}}
        @if(auth()->user()->rol !== 'admin_general')
        @php
            $user = auth()->user();
            $misSectores = \App\Models\SectorCaracteristica::where('user_id', $user->id)
                ->where('ciclo_id', $cicloActivo->id)
                ->get();
        @endphp

        @if($misSectores->count() > 0)
        <div class="mb-8 bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden">
            <div class="bg-emerald-50 px-5 py-3 border-b border-emerald-100 flex items-center justify-between">
                <div class="flex items-center gap-2 text-emerald-800 font-bold text-sm">
                    <i class="fa-solid fa-seedling"></i> Mis Sectores e Invernaderos Asignados
                </div>
                <div class="flex items-center gap-2">
                    <span class="text-[11px] bg-emerald-100 text-emerald-800 font-semibold px-2.5 py-0.5 rounded-full">
                        {{ $misSectores->count() }} registrados
                    </span>
                    <a href="{{ route('sectores.crear') }}" class="bg-emerald-600 hover:bg-emerald-700 text-white px-2.5 py-1 rounded-md text-xs font-bold transition flex items-center gap-1 shadow-2xs">
                        <i class="fa-solid fa-plus text-[10px]"></i> Nuevo Sector
                    </a>
                </div>
            </div>
            <div class="p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach($misSectores as $sec)
                <div class="bg-gray-50 border border-gray-200 rounded-lg p-3.5 flex items-center justify-between gap-3 hover:border-emerald-300 transition">
                    <div class="min-w-0">
                        <span class="block text-xs font-bold text-emerald-700 uppercase truncate">
                            @if($sec->tipo === 'hidroponia')
                                <i class="fa-solid fa-cloud-sun-rain text-emerald-600 mr-1" title="Hidroponía"></i>
                            @else
                                <i class="fa-solid fa-mound text-stone-600 mr-1" title="Suelo"></i>
                            @endif
                            {{ $sec->invernadero }} — {{ $sec->sector }}
                        </span>
                        <span class="block text-[11px] text-gray-500 truncate mt-0.5">
                            Variedad: <strong class="text-gray-700">{{ $sec->variedad ?? 'Sin definir' }}</strong>
                            <span class="text-[9px] font-normal uppercase ml-1">({{ $sec->tipo ?? 'N/A' }})</span>
                        </span>
                    </div>
                    <a href="{{ route('sectores.editar', ['sector' => $sec->sector, 'invernadero' => $sec->invernadero]) }}" class="bg-white hover:bg-emerald-600 hover:text-white text-emerald-700 border border-emerald-300 px-3 py-1.5 rounded-lg text-xs font-bold transition shadow-2xs shrink-0 flex items-center gap-1" title="Modificar datos de este sector">
                        <i class="fa-solid fa-pen-to-square"></i> Editar
                    </a>
                </div>
                @endforeach
            </div>
        </div>
        @endif
        @endif

        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">

            <!-- MÓDULO: HIDROPONÍA -->
            @if(str_contains(auth()->user()->rol, 'administrador') || str_contains(auth()->user()->rol, 'admin_general') || str_contains(auth()->user()->rol, 'operador') || str_contains(auth()->user()->rol, 'dueno' ))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-emerald-100 rounded-lg flex items-center justify-center text-emerald-600 text-xl mb-4">
                        <i class="fa-solid fa-cloud-sun-rain"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Hidroponía</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Bitácora automatizada para el registro de parámetros de temperatura, humedad, DPV, pH, conductividad eléctrica y balance hídrico.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('monitoreo.index') }}" class="text-sm text-emerald-600 hover:text-emerald-700 font-bold flex items-center gap-1">
                        Ingresar al módulo <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: SUELO -->
            @if(str_contains(auth()->user()->rol, 'administrador') || str_contains(auth()->user()->rol, 'admin_general') || str_contains(auth()->user()->rol, 'operador') || str_contains(auth()->user()->rol, 'dueno' ))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-stone-100 rounded-lg flex items-center justify-center text-stone-700 text-xl mb-4">
                        <i class="fa-solid fa-mound"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Suelo</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Monitoreo periódico y control de las condiciones directas del suelo, humedad de la tierra, nutrients y análisis edafológicos del cultivo.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('suelo.index') }}" class="text-sm text-stone-600 hover:text-stone-700 font-bold flex items-center gap-1">
                        Ingresar al módulo <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: SANIDAD Y NUTRICIÓN -->
            @if(in_array(auth()->user()->rol, ['administrador', 'admin_general', 'dueno']))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center text-red-600 text-xl mb-4">
                        <i class="fa-solid fa-prescription-bottle-medical"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Sanidad y Nutrición</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Bitácora unificada para el manejo fitosanitario de agroquímicos y control nutricional de tanques de fertilizantes.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('sanidad.index') }}" class="text-sm text-red-600 hover:text-red-700 font-bold flex items-center gap-1">
                        Ingresar al módulo <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: GRÁFICAS Y ANÁLISIS -->
            @if(in_array(auth()->user()->rol, ['administrador', 'admin_general']))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center text-blue-600 text-xl mb-4">
                        <i class="fa-solid fa-chart-pie"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Gráficas y Análisis</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Visualización de tendencias bioclimáticas en tiempo real. Análisis comparativos del comportamiento de DPV, variaciones de pH y drenajes por sector.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('graficas.index') }}" class="text-sm text-blue-600 hover:text-blue-700 font-bold flex items-center gap-1">
                        Visualizar reportes <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: RECEPCIÓN -->
            @if(count(array_intersect(explode(',', auth()->user()->rol), ['administrador', 'admin_general', 'usuario_comercial', 'usuario_rechazo'])) > 0)
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-amber-100 rounded-lg flex items-center justify-center text-amber-600 text-xl mb-4">
                        <i class="fa-solid fa-boxes-packing"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Recepción</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Control de entrada de material vegetal e insumos al invernadero. Registro de lotes, procedencia, cantidad y auditoría de calidad en la entrega.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('recepcion.index') }}" class="text-sm text-amber-600 hover:text-amber-700 font-bold flex items-center gap-1">
                        Gestionar entradas <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: REPORTES COMERCIALES -->
            @if(in_array(auth()->user()->rol, ['administrador', 'admin_general', 'dueno']))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-indigo-100 rounded-lg flex items-center justify-center text-indigo-600 text-xl mb-4">
                        <i class="fa-solid fa-chart-simple"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Reportes</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Módulo de Reportes de la Bitácora de Embarques de Exportación. Consulta de estatus de contenedores, aduanas y seguimiento logístico.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('reportes.index') }}" class="text-sm text-indigo-600 hover:text-indigo-700 font-bold flex items-center gap-1">
                        Ver reportes <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: TELEMETRÍA E IoT -->
            @if(in_array(auth()->user()->rol, ['administrador', 'admin_general']))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-cyan-100 rounded-lg flex items-center justify-center text-cyan-600 text-xl mb-4">
                        <i class="fa-solid fa-microchip"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Telemetría e IoT</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Monitoreo en tiempo real de variables físicas transmitidas por dispositivos ESP32.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('telemetria.index') }}" class="text-sm text-cyan-600 hover:text-cyan-700 font-bold flex items-center gap-1">
                        Ver lecturas <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

            <!-- MÓDULO: CONTROL DE USUARIOS -->
            @if(in_array(auth()->user()->rol, ['administrador', 'admin_general']))
            <div class="bg-white rounded-xl shadow-md border border-gray-200 overflow-hidden hover:shadow-lg transition duration-200 flex flex-col">
                <div class="p-6 flex-grow">
                    <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center text-purple-600 text-xl mb-4">
                        <i class="fa-solid fa-users-gear"></i>
                    </div>
                    <h3 class="text-lg font-bold text-gray-800 mb-2">Control de Usuarios</h3>
                    <p class="text-gray-600 text-sm leading-relaxed">Administración de personal, asignación de roles y permisos específicos para limitar los accesos de escritura y lectura.</p>
                </div>
                <div class="bg-gray-50 px-6 py-3 border-t border-gray-100 flex justify-end">
                    <a href="{{ route('usuarios.index') }}" class="text-sm text-purple-600 hover:text-purple-700 font-bold flex items-center gap-1">
                        Configurar accesos <i class="fa-solid fa-arrow-right text-xs"></i>
                    </a>
                </div>
            </div>
            @endif

        </div>
    </main>

    @if($esAdmin)
    <div id="modalReinicioCiclo" class="fixed inset-0 z-50 hidden items-center justify-center bg-black/50 p-4">
        <div class="bg-white rounded-xl shadow-xl border border-gray-200 max-w-md w-full overflow-hidden">
            <div class="bg-red-50 px-5 py-4 border-b border-red-100 flex items-center gap-3">
                <div class="w-10 h-10 rounded-full bg-red-100 text-red-600 flex items-center justify-center shrink-0">
                    <i class="fa-solid fa-triangle-exclamation"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold text-gray-900">Reiniciar Ciclo</h3>
                    <p class="text-xs text-gray-600">Se abrirá un nuevo ciclo operativo.</p>
                </div>
            </div>

            <div class="p-5 text-sm text-gray-700">
                <p>Los registros anteriores se conservarán para el administrador, pero los usuarios deberán volver a hacer su registro inicial.</p>
            </div>

            <div class="bg-gray-50 px-5 py-3.5 border-t border-gray-100 flex items-center justify-end gap-2">
                <button type="button" onclick="cerrarModalReinicioCiclo()" class="px-4 py-2 rounded-lg text-xs sm:text-sm font-semibold text-gray-700 bg-white border border-gray-300 hover:bg-gray-100 transition cursor-pointer">
                    Cancelar
                </button>

                <form method="POST" action="{{ route('ciclo.reiniciar') }}">
                    @csrf
                    <button type="submit" class="px-4 py-2 rounded-lg text-xs sm:text-sm font-bold text-white bg-red-600 hover:bg-red-700 transition shadow flex items-center gap-2 cursor-pointer">
                        <i class="fa-solid fa-rotate-right"></i> Confirmar reinicio
                    </button>
                </form>
            </div>
        </div>
    </div>

    <script>
        function abrirModalReinicioCiclo() {
            const modal = document.getElementById('modalReinicioCiclo');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function cerrarModalReinicioCiclo() {
            const modal = document.getElementById('modalReinicioCiclo');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }

        document.getElementById('modalReinicioCiclo')?.addEventListener('click', function (e) {
            if (e.target === this) {
                cerrarModalReinicioCiclo();
            }
        });
    </script>
    @endif

    <footer class="bg-white border-t border-gray-200 py-4 text-center text-sm text-gray-500 w-full mt-auto">
        &copy; {{ date('Y') }} Sistema Control. Todos los derechos reservados.
    </footer>

</body>

</html>