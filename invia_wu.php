<?php
declare(strict_types=1);

const DESTINAZIONE_URL = 'https://retestazionimeteo' . '.altervista.org/wu_basilicata/ricevi_wu.php';
const API_SECRET       = 'CambiaQuestaChiaveSegreta2026!';
const WU_MAP_API_KEY   = 'f6d2efe5720d47ea92efe5720df7eaa8';

function scaricaTasselloWu(int $x, int $y, int $lod, int $tStartMs, int $tEndMs): array
{
    $url = 'https://api.weather.com' . '/v2/vector-api/products/614/features?'
         . 'time=' . $tStartMs . '-' . $tEndMs . ':5'
         . '&x=' . $x
         . '&y=' . $y
         . '&lod=' . $lod
         . '&apiKey=' . WU_MAP_API_KEY
         . '&tile-size=512'
         . '&declutter=false';

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_HTTPHEADER     => [
            'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
            'Origin: https://www.wunderground.com',
            'Referer: https://www.wunderground.com/',
        ],
    ]);

   $corpo = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    echo "URL: $url | HTTP: $httpCode | Body: " . substr((string)$corpo, 0, 150) . "\n";

    if ($corpo === false || $httpCode !== 200) {
        return [];
    }

    $json = json_decode((string) $corpo, true);
    return is_array($json['features'] ?? null) ? $json['features'] : [];
}

function gradiInDirezione(mixed $gradi): ?string
{
    if ($gradi === null || !is_numeric($gradi)) {
        return null;
    }
    $punti = ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSW', 'SW', 'WSW', 'W', 'WNW', 'NW', 'NNW'];
    $indice = (int) round((fmod((float) $gradi, 360.0) + 360.0) / 22.5) % 16;
    return $punti[$indice];
}

try {
    // Finestra temporale esatta del quarto d'ora corrente (es. 12:00 -> 12:15 UTC)
    $nowSec    = time();
    $tStartSec = (int) (floor($nowSec / 900) * 900);
    $tStartMs  = $tStartSec * 1000;
    $tEndMs    = ($tStartSec + 900) * 1000;

    // 6 tasselli a lod=11 centrati su 1118, 772 (tutta la Basilicata e confini)
    $tasselli = array(
        array(1116, 771),
        array(1117, 771),
        array(1118, 771),
        array(1116, 772),
        array(1117, 772),
        array(1118, 772),
    );

    $miglioriPerStazione = [];

    foreach ($tasselli as [$x, $y]) {
        $features = scaricaTasselloWu($x, $y, 11, $tStartMs, $tEndMs);

        foreach ($features as $f) {
            $id    = trim((string) ($f['id'] ?? ''));
            $props = $f['properties'] ?? [];

            if ($id === '' || ($props['type'] ?? '') !== 'PWS') {
                continue;
            }

            $validTime = (int) ($props['validTime'] ?? 0);

            // Tiene solo il rilevamento più recente per ogni stazione
            if (!isset($miglioriPerStazione[$id]) || $validTime > $miglioriPerStazione[$id]['validTime']) {
                $miglioriPerStazione[$id] = [
                    'validTime' => $validTime,
                    'feature'   => $f,
                ];
            }
        }
    }

    $dati = [];

    foreach ($miglioriPerStazione as $id => $item) {
        $f      = $item['feature'];
        $props  = $f['properties'] ?? [];
        $coords = $f['geometry']['coordinates'] ?? [];

        $localita = trim((string) ($props['neighborhood'] ?? ($props['adm1'] ?? $id)));
        $nomeCompleto = ($localita !== '' && stripos($localita, $id) === false)
            ? "$localita ($id)"
            : $id;

        // Conversioni da unità USA a unità metriche
        $t    = (isset($props['tempf']) && is_numeric($props['tempf'])) ? round(((float) $props['tempf'] - 32) * 5 / 9, 1) : null;
        $dp   = (isset($props['dewptf']) && is_numeric($props['dewptf'])) ? round(((float) $props['dewptf'] - 32) * 5 / 9, 1) : null;
        $ur   = (isset($props['humidity']) && is_numeric($props['humidity'])) ? round((float) $props['humidity'], 1) : null;
        $wind = (isset($props['windspeedmph']) && is_numeric($props['windspeedmph'])) ? round((float) $props['windspeedmph'] * 1.60934, 1) : null;
        $pr   = (isset($props['baromin']) && is_numeric($props['baromin'])) ? round((float) $props['baromin'] * 33.8639, 1) : null;
        $rain = (isset($props['dailyrainin']) && is_numeric($props['dailyrainin'])) ? round((float) $props['dailyrainin'] * 25.4, 2) : null;

        if ($t === null && $ur === null && $wind === null && $pr === null && $rain === null) {
            continue;
        }

        $dati[$id] = [
            'id_wu'    => $id,
            'nome'     => $nomeCompleto,
            'comune'   => $localita,
            'lat'      => isset($coords[1]) ? round((float) $coords[1], 6) : null,
            'lon'      => isset($coords[0]) ? round((float) $coords[0], 6) : null,
            'ts'       => (int) floor(($item['validTime'] ?: ($nowSec * 1000)) / 1000),
            'T'        => $t,
            'DP'       => $dp,
            'UR'       => $ur,
            'WIND'     => $wind,
            'WIND_DIR' => gradiInDirezione($props['winddir'] ?? null),
            'PR'       => $pr,
            'RAIN'     => $rain,
        ];
    }

    if (empty($dati)) {
        throw new RuntimeException('Nessuna stazione Wunderground estratta dai tasselli.');
    }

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

    echo "Stazioni Wunderground elaborate: " . count($dati) . "\n";
    echo "Risposta Altervista: $risposta\n";

} catch (Throwable $e) {
    fwrite(STDERR, "Errore: " . $e->getMessage() . "\n");
    exit(1);
}
