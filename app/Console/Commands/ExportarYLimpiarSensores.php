<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;

class ExportarYLimpiarSensores extends Command
{
    protected $signature = 'sensores:exportar-limpiar';
    protected $description = 'Exporta los registros antiguos por cada zona a archivos CSV independientes (sin ID), los envía por correo en lotes bajo el límite SMTP y los borra del servidor';

    private const MAX_BYTES_POR_CORREO = 15 * 1024 * 1024; // 15 MB bajo el límite de 20 MB

    public function handle()
    {
        $limiteFecha = Carbon::now()->subDays(7);
        $correoDestino = 'villegasmisael15@gmail.com';
        $rutaCarpeta = 'respaldos';

        if (!Storage::exists($rutaCarpeta)) {
            Storage::makeDirectory($rutaCarpeta);
        }

        $totalEnviadosYLimpiados = 0;
        $loteNumero = 0;

        while (true) {
            $limpiadosEnEstaPasada = 0;

            DB::table('sensores_invernadero')
                ->where('created_at', '<', $limiteFecha)
                ->orderBy('id', 'asc')
                ->chunkById(40000, function ($registrosChunk) use (
                    $correoDestino,
                    $limiteFecha,
                    $rutaCarpeta,
                    &$totalEnviadosYLimpiados,
                    &$limpiadosEnEstaPasada,
                    &$loteNumero
                ) {
                    $grupos = [
                        'invernadero1'    => collect(),
                        'invernadero2'    => collect(),
                        'invernadero3'    => collect(),
                        'electrovalvulas' => collect(),
                    ];

                    foreach ($registrosChunk as $reg) {
                        $idNorm = strtoupper(trim((string) $reg->esp32_id));

                        if (
                            in_array($idNorm, ['INVERNADERO 1', 'INVERNADERO_1', 'ESP32_INVERNADERO_1', 'ESP32_INVERNADERO_01'], true)
                            || (str_contains($idNorm, 'INVERNADERO') && (str_ends_with($idNorm, '1') || str_ends_with($idNorm, '01')))
                        ) {
                            $grupos['invernadero1']->push($reg);
                        } elseif (
                            in_array($idNorm, ['INVERNADERO 2', 'INVERNADERO_2', 'ESP32_INVERNADERO_2', 'ESP32_INVERNADERO_02'], true)
                            || (str_contains($idNorm, 'INVERNADERO') && (str_ends_with($idNorm, '2') || str_ends_with($idNorm, '02')))
                        ) {
                            $grupos['invernadero2']->push($reg);
                        } elseif (
                            in_array($idNorm, ['INVERNADERO 3', 'INVERNADERO_3', 'ESP32_INVERNADERO_3', 'ESP32_INVERNADERO_03'], true)
                            || (str_contains($idNorm, 'INVERNADERO') && (str_ends_with($idNorm, '3') || str_ends_with($idNorm, '03')))
                        ) {
                            $grupos['invernadero3']->push($reg);
                        } elseif (
                            str_contains($idNorm, 'ELECTROVALV')
                            || str_contains($idNorm, 'ELECTROVÁLV')
                        ) {
                            $grupos['electrovalvulas']->push($reg);
                        }
                    }

                    $archivosAdjuntos = [];
                    $idsLote = [];
                    $bytesAcumulados = 0;

                    $enviarYLimpiarSublote = function () use (
                        &$archivosAdjuntos,
                        &$idsLote,
                        &$bytesAcumulados,
                        &$loteNumero,
                        &$totalEnviadosYLimpiados,
                        &$limpiadosEnEstaPasada,
                        $correoDestino,
                        $limiteFecha
                    ) {
                        if (empty($archivosAdjuntos) || empty($idsLote)) {
                            return;
                        }

                        $loteNumero++;
                        $periodoTexto = "Registros anteriores a " . $limiteFecha->format('d/m/Y') . " (Lote {$loteNumero})";

                        Mail::send([], [], function ($message) use ($correoDestino, $archivosAdjuntos, $periodoTexto) {
                            $message->to($correoDestino)
                                ->subject('Respaldo Semanal - Telemetría (' . $periodoTexto . ')')
                                ->html('<h3>Respaldo de Telemetría</h3><p>Adjunto encontrarás los archivos CSV correspondientes a <b>' . $periodoTexto . '</b> (sin IDs). Estos datos han sido depurados del servidor.</p>');

                            foreach ($archivosAdjuntos as $path) {
                                $message->attach($path, [
                                    'mime' => 'text/csv',
                                ]);
                            }
                        });

                        $cantidad = count($idsLote);
                        $this->info("Lote {$loteNumero} enviado exitosamente a {$correoDestino} ({$cantidad} registros).");

                        DB::table('sensores_invernadero')->whereIn('id', $idsLote)->delete();
                        $totalEnviadosYLimpiados += $cantidad;
                        $limpiadosEnEstaPasada += $cantidad;

                        foreach ($archivosAdjuntos as $path) {
                            @unlink($path);
                        }

                        $archivosAdjuntos = [];
                        $idsLote = [];
                        $bytesAcumulados = 0;
                    };

                    foreach ($grupos as $key => $registros) {
                        if ($registros->isEmpty()) {
                            continue;
                        }

                        $nombreArchivo = 'respaldo_' . $key . '_' . Carbon::now()->format('Y-m-d') . '_lote' . ($loteNumero + 1) . '.csv';
                        $rutaCompleta = Storage::path($rutaCarpeta . '/' . $nombreArchivo);

                        $file = fopen($rutaCompleta, 'w');
                        fprintf($file, chr(0xEF) . chr(0xBB) . chr(0xBF));

                        if ($key === 'invernadero1') {
                            fputcsv($file, ['ESP32', 'Bascula 1', 'Bascula 2', 'pH', 'EC (mS/cm)', 'TDS (uS/cm)', 'Temp Amb', 'Hum Amb', 'Temp IR', 'Suelo HW390', 'Temp Suelo', 'eCO2', 'TVOC', 'Luz', 'Fecha y Hora']);
                            foreach ($registros as $reg) {
                                $fechaFormateada = $reg->created_at ? Carbon::parse($reg->created_at)->format('d/m/Y H:i:s') : '--';
                                $tds = $reg->tds_valor !== null ? ($reg->tds_valor * 1000) : null;
                                fputcsv($file, [$reg->esp32_id, $reg->peso_bascula_1, $reg->peso_bascula_2, $reg->ph_valor, $reg->tds_valor, $tds, $reg->temp_ambiente, $reg->humedad_ambiente, $reg->temp_infrarrojo, $reg->he390_valor, $reg->temp_ds18b20, $reg->calidad_aire_eco2, $reg->calidad_aire_tvoc, $reg->luz_lux, $fechaFormateada]);
                            }
                        } elseif ($key === 'invernadero2') {
                            fputcsv($file, ['ESP32', 'Bascula 1', 'Bascula 2', 'Suelo HW390', 'Temp Suelo', 'pH', 'EC (mS/cm)', 'TDS (uS/cm)', 'Temp Amb', 'Hum Amb', 'Temp IR', 'eCO2', 'Fecha y Hora']);
                            foreach ($registros as $reg) {
                                $fechaFormateada = $reg->created_at ? Carbon::parse($reg->created_at)->format('d/m/Y H:i:s') : '--';
                                $tds = $reg->tds_valor !== null ? ($reg->tds_valor * 1000) : null;
                                fputcsv($file, [$reg->esp32_id, $reg->peso_bascula_1, $reg->peso_bascula_2, $reg->he390_valor, $reg->temp_ds18b20, $reg->ph_valor, $reg->tds_valor, $tds, $reg->temp_ambiente, $reg->humedad_ambiente, $reg->temp_infrarrojo, $reg->calidad_aire_eco2, $fechaFormateada]);
                            }
                        } elseif ($key === 'invernadero3') {
                            fputcsv($file, ['ESP32', 'Bascula 1', 'Bascula 2', 'Suelo HW390', 'pH', 'EC (mS/cm)', 'TDS (uS/cm)', 'Temp IR', 'Luz (Lux)', 'Temp Suelo', 'Fecha y Hora']);
                            foreach ($registros as $reg) {
                                $fechaFormateada = $reg->created_at ? Carbon::parse($reg->created_at)->format('d/m/Y H:i:s') : '--';
                                $tds = $reg->tds_valor !== null ? ($reg->tds_valor * 1000) : null;
                                fputcsv($file, [$reg->esp32_id, $reg->peso_bascula_1, $reg->peso_bascula_2, $reg->he390_valor, $reg->ph_valor, $reg->tds_valor, $tds, $reg->temp_infrarrojo, $reg->luz_lux, $reg->temp_ds18b20, $fechaFormateada]);
                            }
                        } elseif ($key === 'electrovalvulas') {
                            fputcsv($file, ['ESP32', 'pH', 'EC (mS/cm)', 'TDS (uS/cm)', 'Fecha y Hora']);
                            foreach ($registros as $reg) {
                                $fechaFormateada = $reg->created_at ? Carbon::parse($reg->created_at)->format('d/m/Y H:i:s') : '--';
                                $tds = $reg->tds_valor !== null ? round($reg->tds_valor * 1000) : null;
                                fputcsv($file, [$reg->esp32_id, $reg->ph_valor, $reg->tds_valor, $tds, $fechaFormateada]);
                            }
                        }

                        fclose($file);

                        $pesoArchivo = file_exists($rutaCompleta) ? filesize($rutaCompleta) : 0;

                        if (!empty($archivosAdjuntos) && ($bytesAcumulados + $pesoArchivo) > self::MAX_BYTES_POR_CORREO) {
                            $enviarYLimpiarSublote();
                            $nuevoNombre = str_replace('_lote' . $loteNumero . '.csv', '_lote' . ($loteNumero + 1) . '.csv', $rutaCompleta);
                            @rename($rutaCompleta, $nuevoNombre);
                            $rutaCompleta = $nuevoNombre;
                        }

                        $archivosAdjuntos[] = $rutaCompleta;
                        $bytesAcumulados += $pesoArchivo;
                        $idsLote = array_merge($idsLote, $registros->pluck('id')->toArray());
                    }

                    $enviarYLimpiarSublote();
                }, 'id');

            if ($limpiadosEnEstaPasada === 0) {
                break;
            }
        }

        if ($totalEnviadosYLimpiados === 0) {
            $this->info('No se enviaron lotes ni se limpiaron registros.');
        } else {
            $this->info("Proceso completado. Total de registros respaldados y limpiados: {$totalEnviadosYLimpiados}.");
        }

        return Command::SUCCESS;
    }
}