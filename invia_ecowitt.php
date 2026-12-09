<?php
declare(strict_types=1);

const DESTINAZIONE_URL = 'https://retestazionimeteo' . '.altervista.org/ecowitt_mappa/ricevi_ecowitt.php';
const API_SECRET       = 'CambiaQuestaChiaveSegreta2026!';

// Credenziali lette dai Secrets di GitHub Actions (ECOWITT_EMAIL e ECOWITT_PASSWORD)
const ECOWITT_EMAIL    = 'retestazionimeteo@gmail.com';
const ECOWITT_PASSWORD = 'rai69eco';

function scaricaMappaEcowitt(string $email, string $password): array
{
    if ($email === '' || $password === '') {
        throw new RuntimeException('Credenziali Ecowitt mancanti nei Secrets di GitHub.');
    }

    $cookieFile = sys_get_temp_dir() . '/ecowitt_cookie_' . uniqid('', true) . '.txt';
    $userAgent  = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';
    $loginUrl   = 'https://www.ecowitt' . '.net/user/site/login';
    $mapUrl     = 'https://www.ecowitt' . '.net/index/get_map_data';
    $originUrl  = 'https://www.ecowitt' . '.net';

    try {
        // 1. LOGIN AUTOMATICO SU ECOWITT
        $ch = curl_init($loginUrl);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'account'  => $email,
                'password' => $password,
            ]),
            CURLOPT_COOKIEJAR      => $cookieFile,
            CURLOPT_COOKIEFILE     => $cookieFile,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_ENCODING       => '',
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json, text/plain, */*',
                'Content-Type: application/x-www-form-urlencoded',
                'Origin: ' . $originUrl,
                'Referer: ' . $originUrl . '/home/login',
                'User-Agent: ' . $userAgent,
            ],
        ]);
        $loginResp = curl_exec($ch);
        $loginErr  = curl_error($ch);
        curl_close($ch);

        if ($loginResp === false) {
            throw new RuntimeException('Errore cURL login: ' . $loginErr);
        }

        $loginJson = json_decode($loginResp, true);
        if (!is_array($loginJson) || (string) ($loginJson['errcode'] ?? '') !== '0') {
            throw new RuntimeException('Login Ecowitt rifiutato: ' . substr($loginResp, 0, 200));
        }

        // Imposta unità metriche (°C, km/h, hPa, mm)
        $metricCookies = "lang_var=en-us; ousaite_language=english; ousaite_unit_cookie_1=1; ousaite_unit_cookie_2=3; ousaite_unit_cookie_3=7; ousaite_unit_cookie_4=12; ousaite_unit_cookie_5=16; ousaite_unit_cookie_10=24";

        // 2. SCARICA I DATI DELLA MAPPA (BASILICATA)
        $postParams = [
            'deviceid'       => '287715',
            'lngsw'          => '15.140755678306486',
            'latsw'          => '39.30063009608327',
            'lngne'          => '17.02950769200092',
            'latne'          => '41.66758924296401',
            'zoom'           => '8',
            'type'           => '1',
            'temp'           => 'select',
            'wind'           => 'select',
            'pressure'       => 'select',
            'pm25'           => 'reject',
            'humidity'       => 'select',
            'solarradiation' => 'reject',
            'hourlyrainin'   => 'reject',
            'dailyrainin'    => 'select',
            'weeklyrainin'   => 'reject',
            'monthlyrainin'  => 'reject',
            'yearlyrainin'   => 'reject',
            'last24hrainin'  => 'reject',
            'lightning_num'  => 'reject',
            'windgustmph'    => 'select',
        ];

        $ultimoErrore = 'Errore sconosciuto';
        for ($tentativo = 1; $tentativo <= 3; $tentativo++) {
            $ch = curl_init($mapUrl);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($postParams),
                CURLOPT_COOKIEFILE     => $cookieFile,
                CURLOPT_COOKIEJAR      => $cookieFile,
                CURLOPT_COOKIE         => $metricCookies,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_ENCODING       => '',
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/json, text/plain, */*',
                    'Content-Type: application/x-www-form-urlencoded;charset=UTF-8',
                    'Origin: ' . $originUrl,
                    'Referer: ' . $originUrl . '/home/index',
                    'User-Agent: ' . $userAgent,
                ],
            ]);
            $corpo = curl_exec($ch);
            $err   = curl_error($ch);
            curl_close($ch);

            if ($corpo !== false && $corpo !== '') {
                $json = json_decode($corpo, true);
                if (is_array($json) && (string) ($json['errcode'] ?? '') === '0' && isset($json['data_meter']['features'])) {
                    return $json['data_meter']['features'];
                }
                $ultimoErrore = 'Risposta mappa non valida: ' . substr($corpo, 0, 200);
            } else {
                $ultimoErrore = 'Errore cURL mappa: ' . $err;
            }

            if ($tentativo < 3) {
                sleep(2);
            }
        }

        throw new RuntimeException("Download mappa Ecowitt fallito ($ultimoErrore)");
    } finally {
        if (is_file($cookieFile)) {
            @unlink($cookieFile);
        }
    }
}

try {
    $email    = getenv('ECOWITT_EMAIL') ?: ECOWITT_EMAIL;
    $password = getenv('ECOWITT_PASSWORD') ?: ECOWITT_PASSWORD;
    $features = scaricaMappaEcowitt($email, $password);

    $dati = [];
    foreach ($features as $f) {
        $props  = $f['properties'] ?? [];
        $coords = $f['geometry']['coordinates'] ?? [];

        $id   = isset($props['id']) ? (int) $props['id'] : 0;
        $nome = trim((string) ($props['name'] ?? ''));

        if ($id <= 0 || $nome === '') {
            continue;
        }

        $t    = (isset($props['temp_v']) && is_numeric($props['temp_v'])) ? round((float) $props['temp_v'], 1) : null;
        $ur   = (isset($props['humidity_v']) && is_numeric($props['humidity_v'])) ? round((float) $props['humidity_v'], 1) : null;
        $wind = (isset($props['wind_v']) && is_numeric($props['wind_v'])) ? round((float) $props['wind_v'], 1) : null;
        $pr   = (isset($props['pressure_v']) && is_numeric($props['pressure_v'])) ? round((float) $props['pressure_v'], 1) : null;
        $rain = (isset($props['dailyrainin_v']) && is_numeric($props['dailyrainin_v'])) ? round((float) $props['dailyrainin_v'], 2) : null;

        if ($t === null && $ur === null && $wind === null && $pr === null && $rain === null) {
            continue;
        }

        $dati[$id] = [
            'id'   => $id,
            'nome' => $nome,
            'lat'  => isset($coords[1]) ? round((float) $coords[1], 6) : null,
            'lon'  => isset($coords[0]) ? round((float) $coords[0], 6) : null,
            'ts'   => isset($props['t']) ? (int) $props['t'] : time(),
            'T'    => $t,
            'UR'   => $ur,
            'WIND' => $wind,
            'PR'   => $pr,
            'RAIN' => $rain,
        ];
    }

    if (empty($dati)) {
        throw new RuntimeException('Nessuna stazione valida estratta dalla mappa Ecowitt.');
    }

    // Spedisce il JSON ad Altervista (con 2 tentativi)
    $payloadJson = json_encode(['dati' => $dati], JSON_UNESCAPED_UNICODE);
    $risposta = false;
    $ultimoErrPost = '';

    for ($t = 1; $t <= 2; $t++) {
        $ch = curl_init(DESTINAZIONE_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payloadJson,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-API-KEY: ' . API_SECRET,
            ],
            CURLOPT_TIMEOUT        => 30,
        ]);
        $risposta = curl_exec($ch);
        if ($risposta !== false) {
            curl_close($ch);
            break;
        }
        $ultimoErrPost = curl_error($ch);
        curl_close($ch);
        if ($t < 2) sleep(2);
    }

    if ($risposta === false) {
        throw new RuntimeException('Errore invio ad Altervista: ' . $ultimoErrPost);
    }

    echo "Stazioni Ecowitt elaborate: " . count($dati) . "\n";
    echo "Risposta Altervista: $risposta\n";

} catch (Throwable $e) {
    fwrite(STDERR, "Errore: " . $e->getMessage() . "\n");
    exit(1);
}
