<?php

namespace App\Http\Middleware;

use App\Models\Ciclo;
use App\Models\SectorCaracteristica;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerificarRegistroSector
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!auth()->check()) {
            return $next($request);
        }

        if ($request->is('sectores/configurar-inicial*') || $request->routeIs('logout')) {
            return $next($request);
        }

        $user = auth()->user();

        if ($user->rol === 'admin_general') {
            return $next($request);
        }

        $cicloActivoId = Ciclo::activoId();

        // Buscamos en el ciclo activo si el usuario tiene algún sector cuya variedad esté pendiente (null o vacía)
        $pendiente = SectorCaracteristica::where('user_id', $user->id)
            ->where('ciclo_id', $cicloActivoId)
            ->where(function ($query) {
                $query->whereNull('variedad')->orWhere('variedad', '');
            })
            ->first();

        if ($pendiente) {
            return redirect('/sectores/configurar-inicial')
                ->with('sector_pendiente', $pendiente->sector);
        }

        return $next($request);
    }
}