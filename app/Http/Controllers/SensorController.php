<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Models\Sensor;
use App\Models\User;
use Carbon\Carbon;

class SensorController extends Controller
{
    public function index()
    {
        $sensoresInvernadero = Sensor::whereIn('esp32_id', ['INVERNADERO 1', 'INVERNADERO_1'])
                                    ->latest()
                                    ->paginate(10, ['*'], 'inv_page');
                                    
        $sensoresInvernadero2 = Sensor::whereIn('esp32_id', ['INVERNADERO 2', 'INVERNADERO_2'])
                                    ->latest()
                                    ->paginate(10, ['*'], 'inv2_page');

        $sensoresInvernadero3 = Sensor::whereIn('esp32_id', ['INVERNADERO 3', 'INVERNADERO_3'])
                                    ->latest()
                                    ->paginate(10, ['*'], 'inv3_page');

        $sensoresElectrovalvulas = Sensor::whereIn('esp32_id', ['ELECTROVALBULAS', 'ELECTROVÁLVULAS'])
                                       ->latest()
                                       ->paginate(10, ['*'], 'electro_page');

        $configInv1 = DB::table('invernadero_configuraciones')->where('esp32_id', 'INVERNADERO 1')->first();
        $configInv2 = DB::table('invernadero_configuraciones')->where('esp32_id', 'INVERNADERO 2')->first();
        $configInv3 = DB::table('invernadero_configuraciones')->where('esp32_id', 'INVERNADERO 3')->first();
        $configElectro = DB::table('invernadero_configuraciones')->where('esp32_id', 'ELECTROVALBULAS')->first();

        // Alertas activas de HOY que aún no han sido aceptadas
        $alertasActivas = DB::table('alertas_temperatura')
            ->where('fecha', Carbon::today()->toDateString())
            ->where('aceptada', false)
            ->orderBy('updated_at', 'desc')
            ->get();
        
        return view('telemetria.index', compact(
            'sensoresInvernadero', 
            'sensoresInvernadero2', 
            'sensoresInvernadero3', 
            'sensoresElectrovalvulas',
            'configInv1',
            'configInv2',
            'configInv3',
            'configElectro',
            'alertasActivas'
        ));
    }

    public function historial(Request $request, $tipo)
    {
        $esp32Ids = match ($tipo) {
            'invernadero1'    => ['INVERNADERO 1', 'INVERNADERO_1'],
            'invernadero2'    => ['INVERNADERO 2', 'INVERNADERO_2'],
            'invernadero3'    => ['INVERNADERO 3', 'INVERNADERO_3'],
            'electrovalvulas' => ['ELECTROVALBULAS', 'ELECTROVÁLVULAS'],
            default           => abort(404),
        };

        $query = Sensor::whereIn('esp32_id', $esp32Ids);

        if ($request->filled('fecha_inicio')) {
            $query->where('created_at', '>=', $request->fecha_inicio);
        }

        if ($request->filled('fecha_fin')) {
            $query->where('created_at', '<=', $request->fecha_fin);
        }

        $registros = $query->latest()
                           ->paginate(25)
                           ->withQueryString();

        return view('telemetria.historial', compact('registros', 'tipo'));
    }

    public function obtenerDatosEnVivo(Request $request)
    {
        if (!$request->expectsJson() && !$request->ajax()) {
            return redirect()->route('telemetria.index');
        }

        $inv1 = Sensor::whereIn('esp32_id', ['INVERNADERO 1', 'INVERNADERO_1'])->latest()->take(10)->get();
        $inv2 = Sensor::whereIn('esp32_id', ['INVERNADERO 2', 'INVERNADERO_2'])->latest()->take(10)->get();
        $inv3 = Sensor::whereIn('esp32_id', ['INVERNADERO 3', 'INVERNADERO_3'])->latest()->take(10)->get();
        $electro = Sensor::whereIn('esp32_id', ['ELECTROVALBULAS', 'ELECTROVÁLVULAS'])->latest()->take(10)->get();

        $alertas = DB::table('alertas_temperatura')
            ->where('fecha', Carbon::today()->toDateString())
            ->where('aceptada', false)
            ->orderBy('updated_at', 'desc')
            ->get();

        return response()->json([
            'invernadero1' => [
                'ultimo_id' => optional($inv1->first())->id,
                'datos' => $inv1
            ],
            'invernadero2' => [
                'ultimo_id' => optional($inv2->first())->id,
                'datos' => $inv2
            ],
            'invernadero3' => [
                'ultimo_id' => optional($inv3->first())->id,
                'datos' => $inv3
            ],
            'electrovalvulas' => [
                'ultimo_id' => optional($electro->first())->id,
                'datos' => $electro
            ],
            'alertas' => $alertas,
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    public function aceptarAlerta($id)
    {
        DB::table('alertas_temperatura')
            ->where('id', $id)
            ->update([
                'aceptada'    => true,
                'aceptada_at' => now(),
                'updated_at'  => now(),
            ]);

        return response()->json(['status' => 'ok']);
    }

    public function actualizarConfiguracion(Request $request)
    {
        $esp32Id = $request->input('esp32_id', 'INVERNADERO 3');

        DB::table('invernadero_configuraciones')->updateOrInsert(
            ['esp32_id' => $esp32Id],
            [
                'hora_inicio' => $request->input('hora_inicio'),
                'hora_fin' => $request->input('hora_fin'),
                'intervalo_activo_ms' => $request->input('intervalo_activo_sec') * 1000,
                'intervalo_descanso_ms' => $request->input('intervalo_descanso_min') * 60000,
            ]
        );

        return back()->with('success', 'Configuración de horarios actualizada correctamente.');
    }

    public function almacenar(Request $request)
    {
        $request->validate([
            'esp32_id' => 'required|string|in:INVERNADERO 1,INVERNADERO_1,INVERNADERO 2,INVERNADERO_2,INVERNADERO 3,INVERNADERO_3,ELECTROVALBULAS,ELECTROVÁLVULAS'
        ]);

        $esp32Id = $request->input('esp32_id');
        $tempAmbiente = $request->input('temp_ambiente', $request->input('temp_ambient'));
        $humAmbiente = $request->input('humedad_ambiente', $request->input('hum_ambient'));
        $tempDs18b20 = $request->input('temp_ds18b20');
        $pesoRecibido = $request->input('peso_hx711', $request->input('peso', 0));

        $id = DB::table('sensores_invernadero')->insertGetId([
            'esp32_id'          => $esp32Id,
            'temp_ambiente'     => $tempAmbiente,
            'humedad_ambiente'  => $humAmbiente,
            'calidad_aire_eco2' => $request->input('calidad_aire_eco2'),
            'calidad_aire_tvoc' => $request->input('calidad_aire_tvoc'),
            'luz_lux'           => $request->input('luz_lux'),
            'temp_infrarrojo'   => $request->input('temp_infrarrojo'),
            'tds_valor'         => $request->input('tds_valor'),
            'ads3_a1'           => $request->input('ads3_a1'),
            'ads3_a2'           => $request->input('ads3_a2'),
            'ads3_a3'           => $request->input('ads3_a3'),
            'he390_valor'       => $request->input('he390_valor'),
            'ads4_a1'           => $request->input('ads4_a1'),
            'ads4_a2'           => $request->input('ads4_a2'),
            'ads4_a3'           => $request->input('ads4_a3'),
            'ph_valor'          => $request->input('ph_valor'),
            'ads5_a1'           => $request->input('ads5_a1'),
            'ads5_a2'           => $request->input('ads5_a2'),
            'ads5_a3'           => $request->input('ads5_a3'),
            'temp_ds18b20'      => $tempDs18b20,
            'peso_bascula_1'    => $request->input('peso_bascula_1'),
            'peso_bascula_2'    => $request->input('peso_bascula_2'),
            'peso_hx711'        => $pesoRecibido,
            'created_at'        => now(),
        ]);

        // --- VERIFICAR ALERTAS DE TEMPERATURA (AMBIENTE EN INV 1-2, DS18B20 EN INV 1-2-3) ---
        $this->verificarAlertasTemperatura($esp32Id, $tempAmbiente, $humAmbiente, $tempDs18b20);

        // --- CONSULTAR HORARIOS DINÁMICOS DESDE LA BASE DE DATOS ---
        $config = DB::table('invernadero_configuraciones')->where('esp32_id', $esp32Id)->first();
        
        $intervaloMilisegundos = 3000;

        if ($config) {
            $horaActual = now()->format('H:i:s');
            if ($horaActual >= $config->hora_inicio && $horaActual <= $config->hora_fin) {
                $intervaloMilisegundos = $config->intervalo_activo_ms; 
            } else {
                $intervaloMilisegundos = $config->intervalo_descanso_ms; 
            }
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Datos guardados correctamente',
            'id_registro' => $id,
            'siguiente_intervalo_ms' => $intervaloMilisegundos
        ], 200);
    }

    private function verificarAlertasTemperatura($esp32Id, $tempAmbiente, $humAmbiente, $tempDs18b20)
    {
        $zona = match ($esp32Id) {
            'INVERNADERO 1', 'INVERNADERO_1' => 'INVERNADERO 1',
            'INVERNADERO 2', 'INVERNADERO_2' => 'INVERNADERO 2',
            'INVERNADERO 3', 'INVERNADERO_3' => 'INVERNADERO 3',
            default => null,
        };

        if (!$zona) {
            return;
        }

        // 1. Temperatura Ambiente (solo Invernadero 1 y 2)
        if (in_array($zona, ['INVERNADERO 1', 'INVERNADERO 2']) && $tempAmbiente !== null && $tempAmbiente !== '') {
            $temp = (float) $tempAmbiente;
            $hum  = (float) ($humAmbiente ?? 0);

            // Evita falsas alarmas si el switch físico del sensor está apagado (0°C y 0%)
            if (!($temp == 0 && $hum == 0) && ($temp > 37 || $temp < 5)) {
                $this->procesarAlerta($zona, 'ambiente', $temp);
            }
        }

        // 2. Temperatura Suelo DS18B20 (Invernadero 1, 2 y 3)
        if ($tempDs18b20 !== null && $tempDs18b20 !== '') {
            $tempSuelo = (float) $tempDs18b20;

            // Ignora -127°C (DEVICE_DISCONNECTED_C) cuando la sonda está desconectada
            if ($tempSuelo > -100 && ($tempSuelo > 37 || $tempSuelo < 5)) {
                $this->procesarAlerta($zona, 'ds18b20', $tempSuelo);
            }
        }
    }

    private function procesarAlerta($zona, $sensor, $temp)
    {
        $hoy = Carbon::today()->toDateString();
        $tipoAlerta = $temp > 37 ? 'alta' : 'baja';

        $alertaHoy = DB::table('alertas_temperatura')
            ->where('esp32_id', $zona)
            ->where('sensor', $sensor)
            ->where('fecha', $hoy)
            ->first();

        if (!$alertaHoy) {
            // Primera vez hoy: se guarda y se envía notificación push
            DB::table('alertas_temperatura')->insert([
                'esp32_id'    => $zona,
                'sensor'      => $sensor,
                'fecha'       => $hoy,
                'temperatura' => $temp,
                'tipo_alerta' => $tipoAlerta,
                'aceptada'    => false,
                'created_at'  => now(),
                'updated_at'  => now(),
            ]);

            $this->enviarAlertaAdministradores($zona, $sensor, $temp, $tipoAlerta);
        } elseif (!$alertaHoy->aceptada) {
            // Sigue activa hoy sin aceptar: solo actualiza la temperatura visible
            DB::table('alertas_temperatura')
                ->where('id', $alertaHoy->id)
                ->update([
                    'temperatura' => $temp,
                    'tipo_alerta' => $tipoAlerta,
                    'updated_at'  => now(),
                ]);
        }
    }

    private function enviarAlertaAdministradores($invernadero, $sensor, $temperatura, $tipoAlerta)
    {
        $admins = User::where('rol', 'administrador')
            ->whereNotNull('fcm_token')
            ->get();

        $projectId = "unitasrubraalertas";

        $nombreSensor = $sensor === 'ds18b20' ? 'Temp. Suelo (DS18B20)' : 'Temp. Ambiente';

        $titulo = $tipoAlerta === 'alta'
            ? "🔥 Alerta: {$nombreSensor} Alta"
            : "❄️ Alerta: {$nombreSensor} Baja";

        $rangoTexto = $tipoAlerta === 'alta' ? 'mayor a 37°C' : 'menor a 5°C';
        $mensaje = "{$invernadero} ({$nombreSensor}) registró {$temperatura}°C ({$rangoTexto}). Entra a la app para aceptar la alerta.";

        $jsonPath = storage_path('app/firebase-credentials.json');
        if (!file_exists($jsonPath)) {
            Log::error("FCM Error: No se encontró el archivo firebase-credentials.json en storage/app/");
            return;
        }

        $jsonKey = json_decode(file_get_contents($jsonPath), true);

        foreach ($admins as $admin) {
            try {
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
                    Log::error("FCM Error: No se pudo obtener el access_token. Respuesta: " . $response);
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
                    Log::error("FCM Error HTTP $httpCode al enviar al admin ID {$admin->id}: " . $result);
                }

                curl_close($ch);
            } catch (\Exception $e) {
                Log::error("FCM Exception: " . $e->getMessage());
                continue;
            }
        }
    }
}