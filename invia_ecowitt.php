<?php
declare(strict_types=1);

const DESTINAZIONE_URL = 'https://retestazionimeteo' . '.altervista.org/ecowitt_mappa/ricevi_ecowitt.php';
const API_SECRET       = 'CambiaQuestaChiaveSegreta2026!';

// Puoi metterlo qui oppure nei Secrets di GitHub Actions come ECOWITT_COOKIE
const ECOWITT_COOKIE   = '_ga=GA1.1.1044615146.1773339198; _gcl_au=1.1.1741400483.1791486030; lang_var=en-us; ousaite_language=english; ousaite_unit_cookie_1=1; ousaite_unit_cookie_2=3; ousaite_unit_cookie_3=7; ousaite_unit_cookie_4=12; ousaite_unit_cookie_5=16; ousaite_unit_cookie_10=24; acw_tc=2ff62ea117968410071241024e7bd638f9383ad2c3d5a3475940874b3c; cdn_sec_tc=2ff62ea117968410071241024e7bd638f9383ad2c3d5a3475940874b3c; ousaite_frompath=auth; _ga_5S7H0SR6SK=GS2.1.s1796843025$o39$g1$t1796843040$j45$l0$h1699547397; ousaite_session=7p0bv0tltuvfu9mj2r20h9qvv9asagjo; ousaite_loginstatus=1';


function scaricaMappaEcowitt(string $cookie): array
{
     $url = 'https://ecowitt.net' . '/index/get_geojson_data';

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

    $binari = ['curl_chrome116', 'curl_chrome110', 'curl_chrome104', 'curl-impersonate-chrome', 'curl'];
    $eseguibile = 'curl';

    foreach ($binari as $bin) {
        $check = trim((string) shell_exec("command -v $bin 2>/dev/null"));
        if ($check !== '') {
            $eseguibile = $check;
            break;
        }
    }

    $ultimoErrore = 'Errore sconosciuto';

    for ($tentativo = 1; $tentativo <= 3; $tentativo++) {
        $cmd = escapeshellcmd($eseguibile) . ' -sS -L --compressed --max-time 30 '
             . '-X POST '
             . '-H ' . escapeshellarg('Accept: application/json, text/plain, */*') . ' '
             . '-H ' . escapeshellarg('Content-Type: application/x-www-form-urlencoded;charset=UTF-8') . ' '
             . '-H ' . escapeshellarg('Origin: https://ecowitt.net') . ' '
             . '-H ' . escapeshellarg('Referer: https://ecowitt.net') . ' '
             . '-H ' . escapeshellarg('Cookie: ' . $cookie) . ' '
             . '--data ' . escapeshellarg(http_build_query($postParams)) . ' '
             . escapeshellarg($url) . ' 2>&1';

        $output = [];
        $codice = 0;
        exec($cmd, $output, $codice);
        $corpo = implode("\n", $output);

        if ($codice === 0 && $corpo !== '') {
            $json = json_decode($corpo, true);
            if (is_array($json) && ($json['errcode'] ?? '') === '0' && isset($json['data_meter']['features'])) {
                return $json['data_meter']['features'];
            }
            $ultimoErrore = 'JSON non valido o sessione scaduta: ' . substr($corpo, 0, 180);
        } else {
            $ultimoErrore = "Exit $codice - " . substr($corpo, 0, 180);
        }

        if ($tentativo < 3) {
            sleep(2);
        }
    }

    throw new RuntimeException("Download Ecowitt fallito ($ultimoErrore)");
}

try {
    $cookie = getenv('ECOWITT_COOKIE') ?: ECOWITT_COOKIE;
    $features = scaricaMappaEcowitt($cookie);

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
