<?php
declare(strict_types=1);

const DESTINAZIONE_URL = 'https://retestazionimeteo' . '.altervista.org/ecowitt_mappa/ricevi_ecowitt.php';
const API_SECRET       = 'CambiaQuestaChiaveSegreta2026!';

const ECOWITT_EMAIL    = '';
const ECOWITT_PASSWORD = '';

function trovaCurlChrome(): string
{
    $binari = ['curl_chrome116', 'curl_chrome110', 'curl_chrome104', 'curl-impersonate-chrome', 'curl'];
    foreach ($binari as $bin) {
        $check = trim((string) shell_exec("command -v $bin 2>/dev/null"));
        if ($check !== '') {
            return $check;
        }
    }
    return 'curl';
}

function scaricaMappaEcowitt(string $email, string $password): array
{
    if ($email === '' || $password === '') {
        throw new RuntimeException('Credenziali Ecowitt mancanti nei Secrets di GitHub.');
    }

    $curlBin    = trovaCurlChrome();
    $cookieFile = sys_get_temp_dir() . '/ecowitt_cookie_' . uniqid('', true) . '.txt';
    $loginUrl   = 'https://www.ecowitt' . '.net/user/site/login';
    $mapUrl     = 'https://www.ecowitt' . '.net/index/get_geojson_data';
    $originUrl  = 'https://www.ecowitt' . '.net';

    try {
        // 1. LOGIN AUTOMATICO TRAMITE CURL CHROME
        $cmdLogin = escapeshellcmd($curlBin) . ' -sS -L --compressed --connect-timeout 10 --max-time 20 '
            . '-X POST '
            . '-c ' . escapeshellarg($cookieFile) . ' '
            . '-b ' . escapeshellarg($cookieFile) . ' '
            . '-H ' . escapeshellarg('Accept: application/json, text/plain, */*') . ' '
            . '-H ' . escapeshellarg('Content-Type: application/x-www-form-urlencoded') . ' '
            . '-H ' . escapeshellarg('Origin: ' . $originUrl) . ' '
            . '-H ' . escapeshellarg('Referer: ' . $originUrl . '/home/login') . ' '
            . '--data ' . escapeshellarg(http_build_query([
                'account'  => $email,
                'password' => $password,
            ])) . ' '
            . escapeshellarg($loginUrl) . ' 2>&1';

        $outLogin = [];
        $codLogin = 0;
        exec($cmdLogin, $outLogin, $codLogin);
        $loginResp = implode("\n", $outLogin);

        $loginJson = json_decode($loginResp, true);
        if (!is_array($loginJson) || (string) ($loginJson['errcode'] ?? '') !== '0') {
            throw new RuntimeException('Login Ecowitt rifiutato: ' . substr($loginResp, 0, 200));
        }

        // Aggiunge le unità metriche (°C, km/h, hPa, mm) nel file cookie senza cancellare la sessione di login
        $extraCookies = "\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tlang_var\ten-us\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_language\tenglish\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_unit_cookie_1\t1\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_unit_cookie_2\t3\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_unit_cookie_3\t7\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_unit_cookie_4\t12\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_unit_cookie_5\t16\n"
            . ".ecowitt.net\tTRUE\t/\tFALSE\t0\tousaite_unit_cookie_10\t24\n";
        file_put_contents($cookieFile, $extraCookies, FILE_APPEND);

        // 2. SCARICA TUTTE LE STAZIONI PUBBLICHE NEL RIQUADRO DELLA BASILICATA
        $postParams = [
            'deviceid'       => '0',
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

        for ($tentativo = 1; $tentativo <= 2; $tentativo++) {
            $cmdMap = escapeshellcmd($curlBin) . ' -sS -L --compressed --connect-timeout 10 --max-time 25 '
                . '-X POST '
                . '-b ' . escapeshellarg($cookieFile) . ' '
                . '-c ' . escapeshellarg($cookieFile) . ' '
                . '-H ' . escapeshellarg('Accept: application/json, text/plain, */*') . ' '
                . '-H ' . escapeshellarg('Content-Type: application/x-www-form-urlencoded') . ' '
                . '-H ' . escapeshellarg('Origin: ' . $originUrl) . ' '
                . '-H ' . escapeshellarg('Referer: ' . $originUrl . '/home/map') . ' '
                . '--data ' . escapeshellarg(http_build_query($postParams)) . ' '
                . escapeshellarg($mapUrl) . ' 2>&1';

            $outMap = [];
            $codMap = 0;
            exec($cmdMap, $outMap, $codMap);
            $corpo = implode("\n", $outMap);

            if ($codMap === 0 && $corpo !== '') {
                $json = json_decode($corpo, true);
                if (is_array($json)) {
                    if (isset($json['data_meter']['features']) && is_array($json['data_meter']['features'])) {
                        return $json['data_meter']['features'];
                    }
                    if (isset($json['features']) && is_array($json['features'])) {
                        return $json['features'];
                    }
                    if (isset($json['data']['features']) && is_array($json['data']['features'])) {
                        return $json['data']['features'];
                    }
                }
                $ultimoErrore = 'Risposta mappa non valida: ' . substr($corpo, 0, 300);
            } else {
                $ultimoErrore = "Exit $codMap - " . substr($corpo, 0, 200);
            }

            if ($tentativo < 2) {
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

    $dati      = [];
    $nomiUsati = [];

    foreach ($features as $f) {
        $props  = $f['properties'] ?? [];
        $coords = $f['geometry']['coordinates'] ?? [];

        $id   = isset($props['id']) ? (int) $props['id'] : 0;
        $nome = trim((string) ($props['name'] ?? ''));

        if ($id <= 0 || $nome === '') {
            continue;
        }

        // Evita errori Duplicate entry sul vincolo UNIQUE uk_nome_stazione di MySQL
        $nomeChiave = strtolower($nome);
        if ($nomeChiave === 'ecowitt' || isset($nomiUsati[$nomeChiave])) {
            $nome       = $nome . ' #' . $id;
            $nomeChiave = strtolower($nome);
        }
        $nomiUsati[$nomeChiave] = true;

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
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => 25,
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
