<?php
declare(strict_types=1);

const DESTINAZIONE_ALSIA_URL = 'https://retestazionimeteo' . '.altervista.org/alsia_basilicata/ricevi_alsia.php';
const API_SECRET             = 'CambiaQuestaChiaveSegreta2026!';

const GEOJSON_ALSIA_URL = 'https://www.alsia.it' . '/sit/mappaStazioni/data/stazioni_meteo.geojson';
const XML_ALSIA_BASE    = 'https://www.alsia.it' . '/Sal/XmlServices?tipologia=1&source_code=';

function httpGet(string $url): string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => 25,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36',
         CURLOPT_REFERER        => 'https://www.alsia.it' . '/sit/mappaStazioni/',
    ]);
    $res = curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    if ($res === false || $res === '') {
        throw new RuntimeException("GET fallito su $url: $err");
    }
    return $res;
}

function httpPostVuoto(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => '',
        CURLOPT_HTTPHEADER     => [
            'Accept: application/xml, text/xml, */*; q=0.01',
            'Content-Length: 0',
            'Origin: https://alsia.it',
            'Referer: https://www.alsia.it' . '/sit/mappaStazioni/',
        ],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36',
    ]);
    $res = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($res === false || $code !== 200 || trim($res) === '') {
        return null;
    }
    return $res;
}

function gradiInDirezione(?float $gradi): ?string
{
    if ($gradi === null) {
        return null;
    }
    $punti = ['N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSW', 'SW', 'WSW', 'W', 'WNW', 'NW', 'NNW'];
    $indice = (int) round((fmod($gradi, 360.0) + 360.0) / 22.5) % 16;
    return $punti[$indice];
}

try {
    $geoRaw = httpGet(GEOJSON_ALSIA_URL);
    $geo = json_decode($geoRaw, true);
    if (!is_array($geo) || empty($geo['features'])) {
        throw new RuntimeException('GeoJSON ALSIA non valido o vuoto');
    }

    $stazioniInviate = [];

    foreach ($geo['features'] as $feat) {
        $prop = $feat['properties'] ?? [];
        $id = isset($prop['numero']) ? (int) $prop['numero'] : 0;
        if ($id <= 0) {
            continue;
        }

        $codStaz  = trim((string) ($prop['cod_staz'] ?? ''));
        $localita = trim((string) ($prop['localita'] ?? ''));
        $comune   = trim((string) ($prop['comune'] ?? ''));
        $quota    = isset($prop['quota']) ? (int) $prop['quota'] : null;
        $lat      = isset($prop['y_lat']) ? (float) $prop['y_lat'] : null;
        $lon      = isset($prop['x_long']) ? (float) $prop['x_long'] : null;

        $xmlRaw = httpPostVuoto(XML_ALSIA_BASE . $id);
        if ($xmlRaw === null) {
            continue;
        }

        libxml_use_internal_errors(true);
        $xml = simplexml_load_string($xmlRaw);
        libxml_clear_errors();
        if ($xml === false || !isset($xml->valori)) {
            continue;
        }

        // Data dell'XML (formato gg/mm/aaaa -> Y-m-d)
        $dataAttr = trim((string) ($xml['data'] ?? ''));
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $dataAttr, $m)) {
            $dataIso = "{$m[3]}-{$m[2]}-{$m[1]}";
        } else {
            $dataIso = date('Y-m-d');
        }

        $tMin = null; $tMinOra = null;
        $tMax = null; $tMaxOra = null;
        $urMin = null; $urMinOra = null;
        $urMax = null; $urMaxOra = null;
        $windMax = null; $windMaxOra = null;
        $rainTot = 0.0; $rainOra = null;

        $ultimaOra = '00:00:00';
        $ultimoT = null;
        $ultimoUr = null;
        $ultimoWind = null;
        $ultimoDir = null;

        foreach ($xml->valori as $v) {
            $oraNum = (int) ($v['ore'] ?? 0);
            if ($oraNum < 1 || $oraNum > 24) {
                continue;
            }
            $oraStr = ($oraNum === 24) ? '23:59:00' : sprintf('%02d:00:00', $oraNum);
            $ultimaOra = $oraStr;

            $tMed  = isset($v->temperatura_med) ? (float) $v->temperatura_med : null;
            $tMinH = isset($v->temperatura_min) ? (float) $v->temperatura_min : $tMed;
            $tMaxH = isset($v->temperatura_max) ? (float) $v->temperatura_max : $tMed;

            $urMed  = isset($v->umidita_med) ? (float) $v->umidita_med : null;
            $urMinH = isset($v->umidita_min) ? (float) $v->umidita_min : $urMed;
            $urMaxH = isset($v->umidita_max) ? (float) $v->umidita_max : $urMed;

            $wMed  = isset($v->velocita_vento_med) ? (float) $v->velocita_vento_med : null;
            $wMaxH = isset($v->velocita_vento_max) ? (float) $v->velocita_vento_max : $wMed;
            $wDir  = isset($v->direzione_vento) ? (float) $v->direzione_vento : null;
            $pioggiaH = isset($v->pioggia) ? (float) $v->pioggia : 0.0;

            if ($tMinH !== null && ($tMin === null || $tMinH < $tMin)) {
                $tMin = $tMinH;
                $tMinOra = $oraStr;
            }
            if ($tMaxH !== null && ($tMax === null || $tMaxH > $tMax)) {
                $tMax = $tMaxH;
                $tMaxOra = $oraStr;
            }
            if ($urMinH !== null && $urMinH > 0 && ($urMin === null || $urMinH < $urMin)) {
                $urMin = $urMinH;
                $urMinOra = $oraStr;
            }
            if ($urMaxH !== null && $urMaxH > 0 && ($urMax === null || $urMaxH > $urMax)) {
                $urMax = $urMaxH;
                $urMaxOra = $oraStr;
            }
            if ($wMaxH !== null && ($windMax === null || $wMaxH > $windMax)) {
                $windMax = $wMaxH;
                $windMaxOra = $oraStr;
            }
            if ($pioggiaH > 0) {
                $rainTot += $pioggiaH;
                $rainOra = $oraStr;
            }

            $ultimoT    = $tMed;
            $ultimoUr   = $urMed;
            $ultimoWind = $wMed;
            $ultimoDir  = gradiInDirezione($wDir);
        }

        $stazioniInviate[$id] = [
            'id'           => $id,
            'cod_staz'     => $codStaz,
            'nome'         => $localita !== '' ? $localita : $comune,
            'comune'       => $comune,
            'quota'        => $quota,
            'lat'          => $lat,
            'lon'          => $lon,
            'data'         => $dataIso,
            'ora'          => $ultimaOra,
            'T'            => $ultimoT,
            'T_MIN'        => $tMin,
            'T_MIN_ORA'    => $tMinOra,
            'T_MAX'        => $tMax,
            'T_MAX_ORA'    => $tMaxOra,
            'UR'           => $ultimoUr,
            'UR_MIN'       => $urMin,
            'UR_MIN_ORA'   => $urMinOra,
            'UR_MAX'       => $urMax,
            'UR_MAX_ORA'   => $urMaxOra,
            'WIND'         => $ultimoWind,
            'WIND_DIR'     => $ultimoDir,
            'WIND_MAX'     => $windMax,
            'WIND_MAX_ORA' => $windMaxOra,
            'RAIN'         => round($rainTot, 2),
            'RAIN_ORA'     => $rainOra,
        ];

        usleep(120000); // 120ms di pausa cortesia verso il server ALSIA
    }

    if (empty($stazioniInviate)) {
        throw new RuntimeException('Nessuna stazione ALSIA estratta');
    }

    $payloadJson = json_encode(['dati' => $stazioniInviate], JSON_UNESCAPED_UNICODE);
    $ch = curl_init(DESTINAZIONE_ALSIA_URL);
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
    $errPost = curl_error($ch);
    curl_close($ch);

    if ($risposta === false) {
        throw new RuntimeException('Errore invio ad Altervista: ' . $errPost);
    }

    echo "Stazioni ALSIA elaborate: " . count($stazioniInviate) . "\n";
    echo "Risposta Altervista: $risposta\n";

} catch (Throwable $e) {
    fwrite(STDERR, "Errore: " . $e->getMessage() . "\n");
    exit(1);
}
