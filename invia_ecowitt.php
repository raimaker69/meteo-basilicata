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

function siglaProvincia(string $nomeProv): string
{
    $mappa = [
        'potenza' => 'PZ', 'matera' => 'MT', 'bari' => 'BA', 'barletta-andria-trani' => 'BT',
        'brindisi' => 'BR', 'foggia' => 'FG', 'lecce' => 'LE', 'taranto' => 'TA',
        'salerno' => 'SA', 'avellino' => 'AV', 'benevento' => 'BN', 'caserta' => 'CE', 'napoli' => 'NA',
        'cosenza' => 'CS', 'catanzaro' => 'CZ', 'crotone' => 'KR', 'reggio calabria' => 'RC', 'vibo valentia' => 'VV',
        'campobasso' => 'CB', 'isernia' => 'IS',
    ];
    $k = strtolower(trim($nomeProv));
    foreach ($mappa as $nome => $sigla) {
        if (str_contains($k, $nome)) {
            return $sigla;
        }
    }
    return strlen($nomeProv) === 2 ? strtoupper($nomeProv) : '';
}

function trovaComuneDaCoordinate(float $lat, float $lon): ?array
{
    $url = 'https://api.bigdatacloud' . '.net/data/reverse-geocode-client' . "?latitude={$lat}&longitude={$lon}&localityLanguage=it";

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: ReteStazioniMeteoBasilicata/1.0',
        ],
    ]);
    $resp = curl_exec($ch);
    curl_close($ch);

    if ($resp !== false && $resp !== '') {
        $json = json_decode($resp, true);
        if (is_array($json)) {
            $comune = !empty($json['city']) ? $json['city'] : (!empty($json['locality']) ? $json['locality'] : null);
            $prov   = '';

            if (!empty($json['localityInfo']['administrative']) && is_array($json['localityInfo']['administrative'])) {
                foreach ($json['localityInfo']['administrative'] as $adm) {
                    if (($adm['adminLevel'] ?? 0) == 6 && !empty($adm['name'])) {
                        $prov = siglaProvincia((string) $adm['name']);
                        break;
                    }
                }
            }

            if ($comune !== null && trim((string) $comune) !== '') {
                $comuneClean = trim((string) $comune);
                return [
                    'comune' => $comuneClean . ($prov !== '' ? " ($prov)" : ''),
                    'prov'   => $prov,
                ];
            }
        }
    }

    return null;
}

function eseguiChiamataMappa(string $curlBin, string $cookieFile, string $mapUrl, string $originUrl, string $campoAttivo): array
{
    $postParams = [
        'deviceid'       => '0',
        'lngsw'          => '15.140755678306486',
        'latsw'          => '39.30063009608327',
        'lngne'          => '17.02950769200092',
        'latne'          => '41.66758924296401',
        'zoom'           => '8',
        'type'           => '1',
        'temp'           => ($campoAttivo === 'temp') ? 'select' : 'reject',
        'wind'           => ($campoAttivo === 'wind') ? 'select' : 'reject',
        'pressure'       => ($campoAttivo === 'pressure') ? 'select' : 'reject',
        'pm25'           => 'reject',
        'humidity'       => ($campoAttivo === 'humidity') ? 'select' : 'reject',
        'solarradiation' => 'reject',
        'hourlyrainin'   => 'reject',
        'dailyrainin'    => ($campoAttivo === 'dailyrainin') ? 'select' : 'reject',
        'weeklyrainin'   => 'reject',
        'monthlyrainin'  => 'reject',
        'yearlyrainin'   => 'reject',
        'last24hrainin'  => 'reject',
        'lightning_num'  => 'reject',
        'windgustmph'    => 'reject',
    ];

    for ($tentativo = 1; $tentativo <= 2; $tentativo++) {
        $cmdMap = escapeshellcmd($curlBin) . ' -sS -L --compressed --connect-timeout 10 --max-time 20 '
            . '-X POST '
            . '-b ' . escapeshellarg($cookieFile) . ' '
            . '-c ' . escapeshellarg($cookieFile) . ' '
            . '-H ' . escapeshellarg('Accept: application/json, text/plain, */*') . ' '
            . '-H ' . escapeshellarg('Content-Type: application/x-www-form-urlencoded') . ' '
            . '-H ' . escapeshellarg('Origin: ' . $originUrl) . ' '
            . '-H ' . escapeshellarg('Referer: ' . $originUrl . '/home/map') . ' '
            . '--data ' . escapeshellarg(http_build_query($postParams)) . ' '
            . escapeshellarg($mapUrl) . ' 2>&1';

        $outMap = array();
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
        }
        if ($tentativo < 2) {
            usleep(500000);
        }
    }

    return array();
}

function scaricaTuttiSensoriEcowitt(string $email, string $password): array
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

        $outLogin = array();
        $codLogin = 0;
        exec($cmdLogin, $outLogin, $codLogin);
        $loginResp = implode("\n", $outLogin);

        $loginJson = json_decode($loginResp, true);
        if (!is_array($loginJson) || (string) ($loginJson['errcode'] ?? '') !== '0') {
            throw new RuntimeException('Login Ecowitt rifiutato: ' . substr($loginResp, 0, 200));
        }

        $sensori   = array('temp', 'humidity', 'wind', 'pressure', 'dailyrainin');
        $risultati = array();

        foreach ($sensori as $s) {
            $risultati[$s] = eseguiChiamataMappa($curlBin, $cookieFile, $mapUrl, $originUrl, $s);
            usleep(300000);
        }

        return $risultati;
    } finally {
        if (is_file($cookieFile)) {
            @unlink($cookieFile);
        }
    }
}
try {
    $email     = getenv('ECOWITT_EMAIL') ?: ECOWITT_EMAIL;
    $password  = getenv('ECOWITT_PASSWORD') ?: ECOWITT_PASSWORD;
    $risultati = scaricaTuttiSensoriEcowitt($email, $password);

    $dati      = array();
    $nomiUsati = array();

    $inizializzaStazione = static function (array $f) use (&$dati, &$nomiUsati): ?int {
        $props  = $f['properties'] ?? array();
        $coords = $f['geometry']['coordinates'] ?? array();

        $id   = isset($props['id']) ? (int) $props['id'] : 0;
        $nome = trim((string) ($props['name'] ?? ''));

        if ($id <= 0 || $nome === '') {
            return null;
        }

        if (!isset($dati[$id])) {
            $nomeChiave = strtolower($nome);
            if ($nomeChiave === 'ecowitt' || isset($nomiUsati[$nomeChiave])) {
                $nome       = $nome . ' #' . $id;
                $nomeChiave = strtolower($nome);
            }
            $nomiUsati[$nomeChiave] = true;

            $dati[$id] = array(
                'id'     => $id,
                'nome'   => $nome,
                'comune' => null,
                'prov'   => null,
                'lat'    => isset($coords[1]) ? round((float) $coords[1], 6) : null,
                'lon'    => isset($coords[0]) ? round((float) $coords[0], 6) : null,
                'ts'     => isset($props['t']) ? (int) $props['t'] : time(),
                'T'      => null,
                'UR'     => null,
                'WIND'   => null,
                'PR'     => null,
                'RAIN'   => null,
            );
        } elseif (isset($props['t']) && is_numeric($props['t']) && (int) $props['t'] > $dati[$id]['ts']) {
            $dati[$id]['ts'] = (int) $props['t'];
        }

        return $id;
    };

    // 1. TEMPERATURA (converte solo se arriva in °F, altrimenti prende °C diretti)
    foreach ($risultati['temp'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? array();
        $val   = $props['temp_v'] ?? null;
        $unita = (string) ($props['temp_u'] ?? '');
        if (is_numeric($val)) {
            $num = (float) $val;
            if (str_contains($unita, 'F') || str_contains($unita, '℉')) {
                $num = ($num - 32.0) * 5.0 / 9.0;
            }
            $dati[$id]['T'] = round($num, 1);
        }
    }

    // 2. UMIDITÀ (%)
    foreach ($risultati['humidity'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? array();
        $val   = $props['humidity_v'] ?? ($props['humidity'] ?? null);
        if (is_numeric($val)) {
            $dati[$id]['UR'] = round((float) $val, 0);
        }
    }

    // 3. VENTO (già in km/h, converte solo se arriva in mph)
    foreach ($risultati['wind'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? array();
        $val   = $props['wind_v'] ?? ($props['windspeed_v'] ?? ($props['windspeedmph_v'] ?? ($props['wind'] ?? null)));
        if (!is_numeric($val)) {
            foreach ($props as $k => $v) {
                if ($k !== 't_v' && str_ends_with((string) $k, '_v') && is_numeric($v)) {
                    $val = $v;
                    break;
                }
            }
        }
        if (is_numeric($val)) {
            $num   = (float) $val;
            $unita = strtolower((string) ($props['wind_u'] ?? ''));
            if (str_contains($unita, 'mph')) {
                $num *= 1.60934;
            }
            $dati[$id]['WIND'] = round($num, 1);
        }
    }

    // 4. PRESSIONE (già in hPa, converte solo se arriva in inHg)
    foreach ($risultati['pressure'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? array();
        $val   = $props['pressure_v'] ?? ($props['rel_pressure_v'] ?? ($props['baromrel_v'] ?? ($props['baromrelin_v'] ?? ($props['pressure'] ?? null))));
        if (!is_numeric($val)) {
            foreach ($props as $k => $v) {
                if ($k !== 't_v' && str_ends_with((string) $k, '_v') && is_numeric($v)) {
                    $val = $v;
                    break;
                }
            }
        }
        if (is_numeric($val)) {
            $num   = (float) $val;
            $unita = strtolower((string) ($props['pressure_u'] ?? ''));
            if (str_contains($unita, 'inhg') || $num < 100) {
                $num *= 33.8639;
            }
            $dati[$id]['PR'] = round($num, 1);
        }
    }

    // 5. PIOGGIA GIORNALIERA (già in mm, converte solo se arriva in pollici)
    foreach ($risultati['dailyrainin'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? array();
        $val   = $props['dailyrainin_v'] ?? ($props['dailyrainin'] ?? null);
        if (is_numeric($val)) {
            $num   = (float) $val;
            $unita = strtolower((string) ($props['dailyrainin_u'] ?? ($props['rain_u'] ?? '')));
            if (str_contains($unita, 'in')) {
                $num *= 25.4;
            }
            $dati[$id]['RAIN'] = round($num, 1);
        }
    }

    if (empty($dati)) {
        throw new RuntimeException('Nessuna stazione valida estratta dalla mappa Ecowitt.');
    }

    // 6. CHIEDE AD ALTERVISTA QUALI STAZIONI NON HANNO ANCORA IL COMUNE E LO RICAVA (max 50 per giro)
    $chCheck = curl_init(DESTINAZIONE_URL . '?solo_mancanti=1');
    curl_setopt_array($chCheck, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['X-API-KEY: ' . API_SECRET],
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT        => 15,
    ]);
    $respMancanti = curl_exec($chCheck);
    curl_close($chCheck);

    $idsSenzaComune = array();
    if ($respMancanti !== false) {
        $jsonM = json_decode($respMancanti, true);
        if (is_array($jsonM['senza_comune'] ?? null)) {
            $idsSenzaComune = array_flip($jsonM['senza_comune']);
        }
    }

    $comuniRisolti = 0;
    foreach ($dati as $id => &$st) {
        if ($comuniRisolti >= 50) break;
        if (isset($idsSenzaComune[$id]) && $st['lat'] !== null && $st['lon'] !== null) {
            $infoGeo = trovaComuneDaCoordinate((float) $st['lat'], (float) $st['lon']);
            if ($infoGeo !== null) {
                $st['comune'] = $infoGeo['comune'];
                $st['prov']   = $infoGeo['prov'];
                $comuniRisolti++;
                usleep(100000);
            }
        }
    }
    unset($st);

    if ($comuniRisolti > 0) {
        echo "Nuovi comuni associati automaticamente: $comuniRisolti\n";
    }

    // 7. SPEDISCE IL JSON COMPLETO AD ALTERVISTA
    $payloadJson   = json_encode(['dati' => $dati], JSON_UNESCAPED_UNICODE);
    $risposta      = false;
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
