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

    // Stampa la prima stazione nel log di GitHub per verificare i campi
    if (!empty($features[0]['properties'])) {
        echo "Esempio prima stazione raw: " . json_encode($features[0]['properties']) . "\n";
    }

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

        $nomeChiave = strtolower($nome);
        if ($nomeChiave === 'ecowitt' || isset($nomiUsati[$nomeChiave])) {
            $nome       = $nome . ' #' . $id;
            $nomeChiave = strtolower($nome);
        }
        $nomiUsati[$nomeChiave] = true;

        // Ecowitt invia i dati raw in unità imperiali (°F, mph, inHg, pollici) -> conversione in metriche
        $tRaw    = $props['temp_v'] ?? ($props['tempf_v'] ?? null);
        $urRaw   = $props['humidity_v'] ?? ($props['humidity'] ?? null);
        $windRaw = $props['wind_v'] ?? ($props['windspeedmph_v'] ?? null);
        $prRaw   = $props['pressure_v'] ?? ($props['baromrelin_v'] ?? null);
        $rainRaw = $props['dailyrainin_v'] ?? ($props['rain_v'] ?? null);

        $t    = (is_numeric($tRaw)) ? round(((float) $tRaw - 32.0) * 5.0 / 9.0, 1) : null;
        $ur   = (is_numeric($urRaw)) ? round((float) $urRaw, 0) : null;
        $wind = (is_numeric($windRaw)) ? round((float) $windRaw * 1.60934, 1) : null;
        $pr   = (is_numeric($prRaw)) ? round((float) $prRaw * 33.8639, 1) : null;
        $rain = (is_numeric($rainRaw)) ? round((float) $rainRaw * 25.4, 1) : null;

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
