<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\User;
use App\Models\SectorCaracteristica;
use App\Models\OperadorSector;
use App\Models\MonitoreoClimaRiego;
use App\Models\SueloMonitoreo;
use App\Models\SueloAnalisisRapido;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Rules\SectorUnico;
use Illuminate\Http\RedirectResponse;

class UsuarioController extends Controller
{
    // Mostrar la lista de usuarios
    public function index()
    {
        if (Gate::denies('es-administrador')) {
            abort(403, 'No tienes permisos para administrar usuarios.');
        }

        $usuarios = User::orderBy('name', 'asc')->get();

        return view('usuarios.index', compact('usuarios'));
    }

    public function store(Request $request)
    {
        $request->validate([
            'name'                => ['required', 'string', 'max:255'],
            'email'               => ['required', 'string', 'email', 'max:255', 'unique:users'],
            'password'            => ['required', 'string', 'min:8'],
            'rol'                 => ['required', 'string', 'in:dueno,operador,usuario_comercial,usuario_rechazo,admin_general,administrador,operador,usuario_comercial'],
            'dueno_id'            => ['required_if:rol,operador', 'nullable', 'exists:users,id'],
            'seleccion_sectores'  => ['required_if:rol,operador', 'nullable', 'array'],
            'invernaderos_dueno'  => ['required_if:rol,dueno', 'nullable', 'array'],
        ]);

        DB::beginTransaction();

        try {
            $user = User::create([
                'name'     => $request->name,
                'email'    => $request->email,
                'password' => Hash::make($request->password),
                'rol'      => $request->rol,
            ]);

            if ($request->rol === 'dueno' && $request->has('invernaderos_dueno')) {
                foreach ($request->invernaderos_dueno as $inv) {
                    $nombreInvernadero = trim($inv['nombre'] ?? '');
                    $sectoresTexto = trim($inv['sectores'] ?? '');

                    if (!empty($nombreInvernadero) && !empty($sectoresTexto)) {
                        $listaSectores = explode(',', $sectoresTexto);

                        foreach ($listaSectores as $num) {
                            $limpio = trim($num);
                            if (!empty($limpio)) {
                                $sectorFormateado = (stripos($limpio, 'Sector') === false) ? 'Sector ' . $limpio : $limpio;

                                SectorCaracteristica::firstOrCreate(
                                    [
                                        'user_id'     => $user->id,
                                        'invernadero' => $nombreInvernadero,
                                        'sector'      => $sectorFormateado,
                                    ],
                                    [
                                        'superficie_m2'      => 1,
                                        'numero_plantas'     => 1,
                                        'macetas_por_gotero' => 1,
                                        'variedad'           => null,
                                    ]
                                );
                            }
                        }
                    }
                }
            }

            if ($request->rol === 'operador' && $request->has('seleccion_sectores')) {
                foreach ($request->seleccion_sectores as $item) {
                    $partes = explode('|', $item);
                    if (count($partes) === 2) {
                        OperadorSector::firstOrCreate([
                            'user_id'     => $user->id,
                            'dueno_id'    => $request->dueno_id,
                            'invernadero' => trim($partes[0]),
                            'sector'      => trim($partes[1]),
                        ]);
                    }
                }
            }

            DB::commit();
            return redirect()->route('usuarios.index')->with('success', 'Usuario creado correctamente.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'Error al crear el usuario: ' . $e->getMessage())->withInput();
        }
    }

    public function update(Request $request, $id)
    {
        $usuario = User::findOrFail($id);

        $request->validate([
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', 'unique:users,email,' . $id],
            'rol'      => ['required', 'string', 'in:dueno,operador,usuario_comercial,usuario_rechazo,admin_general,administrador,operador,usuario_comercial'],
            'sectores' => ['nullable', 'string', new SectorUnico($id)],
        ]);

        $usuario->update([
            'name'  => $request->name,
            'email' => $request->email,
            'rol'   => $request->rol,
        ]);

        return redirect()->route('usuarios.index')->with('success', 'Usuario actualizado con éxito.');
    }

    // Cambiar el rol de un usuario
    public function cambiarRol(Request $request, $id)
    {
        $request->validate([
            'rol' => 'required|string',
        ]);

        $usuario = User::findOrFail($id);

        if ($usuario->id === auth()->id()) {
            return redirect()->back()->with('error', 'No puedes cambiar tu propio rol.');
        }

        $usuario->rol = trim($request->rol);
        $usuario->save();

        return redirect()->route('usuarios.index')->with('success', 'El rol del usuario se actualizó con éxito.');
    }

    // Eliminar un usuario permanentemente
    public function destroy(Request $request, $id): RedirectResponse
    {
        $user = User::findOrFail($id);

        // 1. Verificación de permisos de administrador
        $rolAdmin = auth()->user()->rol;
        if (!str_contains((string) $rolAdmin, 'admin') && !str_contains((string) $rolAdmin, 'administrador')) {
            abort(403, 'No tienes permisos de administrador para realizar esta acción.');
        }

        // 2. Prevenir autoeliminación
        if (auth()->id() === $user->id) {
            return back()->with('error', 'No puedes eliminar tu propia cuenta.');
        }

        $esDueno = str_contains((string) $user->rol, 'dueno');
        $modoBorrado = $request->input('modo_borrado', 'solo_usuario'); // 'solo_usuario' | 'todo'
        $nombreEliminado = $user->name;

        DB::beginTransaction();

        try {
            DB::statement('SET FOREIGN_KEY_CHECKS=0;');

            if ($esDueno) {
                // 1. Operadores vinculados a este dueño
                $idsOperadores = DB::table('operador_sectores')
                    ->where('dueno_id', $user->id)
                    ->pluck('user_id')
                    ->unique()
                    ->values();

                // 2. Borrar asignaciones de este dueño
                DB::table('operador_sectores')->where('dueno_id', $user->id)->delete();

                // 3. Borrar en automático cuentas de operadores que ya no tengan otros dueños asignados
                foreach ($idsOperadores as $opId) {
                    $tieneOtrasAsignaciones = DB::table('operador_sectores')
                        ->where('user_id', $opId)
                        ->exists();

                    if (!$tieneOtrasAsignaciones && (int) $opId !== auth()->id()) {
                        User::where('id', $opId)->delete();
                    }
                }

                // 4. Borrar sectores del dueño
                DB::table('sector_caracteristicas')->where('user_id', $user->id)->delete();

                // 5. Si eligió borrar todo, eliminar registros de monitoreo y suelo del dueño
                if ($modoBorrado === 'todo') {
                    $sueloIds = SueloMonitoreo::where('user_id', $user->id)->pluck('id');
                    if ($sueloIds->isNotEmpty()) {
                        SueloAnalisisRapido::whereIn('suelo_monitoreo_id', $sueloIds)->delete();
                    }

                    SueloMonitoreo::where('user_id', $user->id)->delete();
                    MonitoreoClimaRiego::where('user_id', $user->id)->delete();
                }
            } else {
                // Solo es operador (u otro rol): borrar únicamente al operador y sus asignaciones
                DB::table('operador_sectores')->where('user_id', $user->id)->delete();
                DB::table('sector_caracteristicas')->where('user_id', $user->id)->delete();
            }

            // 6. Eliminar al usuario seleccionado
            $user->delete();

            DB::statement('SET FOREIGN_KEY_CHECKS=1;');
            DB::commit();

            $mensajeExito = $esDueno
                ? ($modoBorrado === 'todo'
                    ? "El dueño {$nombreEliminado}, sus operadores y todos sus registros fueron eliminados."
                    : "El dueño {$nombreEliminado} y sus operadores fueron eliminados (registros conservados).")
                : "El usuario {$nombreEliminado} fue eliminado correctamente.";

            return redirect()->route('usuarios.index')->with('success', $mensajeExito);
        } catch (\Exception $e) {
            DB::rollBack();
            DB::statement('SET FOREIGN_KEY_CHECKS=1;');
            return redirect()->route('usuarios.index')->with('error', 'Error al eliminar usuario: ' . $e->getMessage());
        }
    }
}