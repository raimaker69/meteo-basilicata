<?php
declare(strict_types=1);

date_default_timezone_set('Europe/Rome');

const DESTINAZIONE_URL = 'https://retestazionimeteo' . '.altervista.org/cfd_basilicata/ricevi_cfd.php';
const API_SECRET       = 'CambiaQuestaChiaveSegreta2026!';
const MAX_ETA_SECONDI  = 7200;

$baseCfd = 'https://centrofunzionale' . '.regione.basilicata.it/it/sensoriTempoReale.php';
$urls = array(
    'T'  => $baseCfd . '?st=T&defer=1',
    'UR' => $baseCfd . '?st=UR&defer=1',
    'VV' => $baseCfd . '?st=VV&defer=1',
    'P'  => $baseCfd . '?st=P&defer=1',
    'I'  => $baseCfd . '?st=I&defer=1',
);

function scaricaComeChrome(string $url): string
{
    $ultimoErrore = 'Errore sconosciuto';
    $binari = array('curl_chrome116', 'curl_chrome110', 'curl_chrome104', 'curl-impersonate-chrome', 'curl');
    $eseguibile = 'curl';

    foreach ($binari as $bin) {
        $check = trim((string) shell_exec("command -v $bin 2>/dev/null"));
        if ($check !== '') {
            $eseguibile = $check;
            break;
        }
    }

    for ($tentativo = 1; $tentativo <= 3; $tentativo++) {
        if ($eseguibile !== 'curl') {
            $cmd = escapeshellcmd($eseguibile) . ' -sS -L --max-time 25 ' . escapeshellarg($url) . ' 2>&1';
            $out = shell_exec($cmd);
            if ($out !== null && $out !== '' && stripos($out, 'curl:') !== 0) {
                return $out;
            }
            $ultimoErrore = trim((string) $out) ?: 'Risposta vuota da ' . $eseguibile;
        } else {
            $ch = curl_init($url);
            curl_setopt_array($ch, array(
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
                CURLOPT_HTTPHEADER     => array(
                    'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                    'Accept-Language: it-IT,it;q=0.9,en-US;q=0.8,en;q=0.7',
                ),
            ));
            $raw  = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);

            if ($raw !== false && $raw !== '' && $code >= 200 && $code < 400) {
                return $raw;
            }
            $ultimoErrore = $err !== '' ? $err : "HTTP $code";
        }

        if ($tentativo < 3) {
            sleep(2);
        }
    }

    throw new RuntimeException("Download fallito per $url ($ultimoErrore)");
}
function estraiDatiDaJs(string $js): array
{
    $markers = array();
    if (preg_match_all("/L\.marker\(\s*\[\s*([0-9.-]+)\s*,\s*([0-9.-]+)\s*\].*?bindPopup\(\s*'([^']+)'/s", $js, $matches, PREG_SET_ORDER)) {
        foreach ($matches as $match) {
            $nomeStazione = trim(strip_tags(str_replace("\\'", "'", $match[3])));
            $markers[$nomeStazione] = array(
                'lat' => (float) $match[1],
                'lon' => (float) $match[2],
            );
        }
    }

    $htmlCompleto = '';
    if (preg_match_all("/\\$\\('#rilevazioni-body'\\)\\.append\\('(.*?)'\\);/s", $js, $appends)) {
        foreach ($appends[1] as $frammento) {
            $htmlCompleto .= str_replace("\\'", "'", $frammento);
        }
    }

    if ($htmlCompleto === '') {
        return array('markers' => $markers, 'righe' => array());
    }

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="UTF-8"><table><tbody>' . $htmlCompleto . '</tbody></table>');
    libxml_clear_errors();

    $righe = array();
    foreach ($dom->getElementsByTagName('tr') as $tr) {
        $celle = array();
        foreach ($tr->getElementsByTagName('td') as $td) {
            array_push($celle, trim(preg_replace('/\s+/', ' ', $td->textContent)));
        }
        if (count($celle) >= 5) {
            array_push($righe, array_slice($celle, 0, 5));
        }
    }

    return array('markers' => $markers, 'righe' => $righe);
}

function isDatoRecente(string $oraStr, int $maxEtaSecondi = MAX_ETA_SECONDI): bool
{
    $oraStr = trim($oraStr);
    if ($oraStr === '' || $oraStr === '-') {
        return false;
    }

    if (strpos($oraStr, '/') !== false) {
        return false;
    }

    if (!preg_match('/^(\d{1,2}):(\d{2})$/', $oraStr, $m)) {
        return false;
    }

    $adesso = new DateTimeImmutable('now');
    $datoDt = $adesso->setTime((int) $m[1], (int) $m[2], 0);

    if ($datoDt->getTimestamp() > $adesso->getTimestamp() + 900) {
        $datoDt = $datoDt->modify('-1 day');
    }

    $differenza = $adesso->getTimestamp() - $datoDt->getTimestamp();
    return $differenza >= -900 && $differenza <= $maxEtaSecondi;
}

function pulisciNum(string $v): ?float
{
    if ($v === '' || $v === '-') {
        return null;
    }
    return preg_match('/-?\d+(?:[.,]\d+)?/', $v, $m) ? (float) str_replace(',', '.', $m[0]) : null;
}

function gradiInDirezione(string $v): ?string
{
    $v = trim($v);
    if ($v === '' || $v === '-') {
        return null;
    }
    if (preg_match('/^[NESW]{1,3}$/i', $v)) {
        return strtoupper($v);
    }
    $gradi = pulisciNum($v);
    if ($gradi === null) {
        return $v;
    }
    $punti = array('N', 'NNE', 'NE', 'ENE', 'E', 'ESE', 'SE', 'SSE', 'S', 'SSW', 'SW', 'WSW', 'W', 'WNW', 'NW', 'NNW');
    $indice = (int) round((fmod($gradi, 360.0) + 360.0) / 22.5) % 16;
    return $punti[$indice];
}
try {
    $dati = array();
    $avvisi = array();

    $inizializza = static function (string $staz, string $bacino, array $markers) use (&$dati): void {
        if (!isset($dati[$staz])) {
            $dati[$staz] = array(
                'nome'     => $staz,
                'stazione' => $staz,
                'bacino'   => $bacino,
                'T'        => null,
                'UR'       => null,
                'WIND'     => null,
                'WIND_DIR' => null,
                'RAIN'     => null,
                'IDRO'     => null,
            );
            if (isset($markers[$staz])) {
                $dati[$staz]['lat'] = $markers[$staz]['lat'];
                $dati[$staz]['lon'] = $markers[$staz]['lon'];
            }
        }
    };

    try {
        $resT = estraiDatiDaJs(scaricaComeChrome($urls['T']));
        foreach ($resT['righe'] as $riga) {
            list($staz, $bac, $sens, $val, $ora) = $riga;
            $inizializza($staz, $bac, $resT['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Temperatura') !== false) {
                $dati[$staz]['T'] = pulisciNum($val);
                $dati[$staz]['ora_dato'] = $ora;
            }
        }
    } catch (Throwable $e) {
        array_push($avvisi, 'T: ' . $e->getMessage());
    }

    try {
        $resUR = estraiDatiDaJs(scaricaComeChrome($urls['UR']));
        foreach ($resUR['righe'] as $riga) {
            list($staz, $bac, $sens, $val, $ora) = $riga;
            $inizializza($staz, $bac, $resUR['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Umidit') !== false) {
                $dati[$staz]['UR'] = pulisciNum($val);
                if (!isset($dati[$staz]['ora_dato'])) $dati[$staz]['ora_dato'] = $ora;
            }
        }
    } catch (Throwable $e) {
        array_push($avvisi, 'UR: ' . $e->getMessage());
    }

    try {
        $resVV = estraiDatiDaJs(scaricaComeChrome($urls['VV']));
        foreach ($resVV['righe'] as $riga) {
            list($staz, $bac, $sens, $val, $ora) = $riga;
            $inizializza($staz, $bac, $resVV['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Velocit') !== false || stripos($sens, 'Intensit') !== false) {
                $dati[$staz]['WIND'] = pulisciNum($val);
                if (!isset($dati[$staz]['ora_dato'])) $dati[$staz]['ora_dato'] = $ora;
            } elseif (stripos($sens, 'Direzione') !== false) {
                $dati[$staz]['WIND_DIR'] = gradiInDirezione($val);
                if (!isset($dati[$staz]['ora_dato'])) $dati[$staz]['ora_dato'] = $ora;
            }
        }
    } catch (Throwable $e) {
        array_push($avvisi, 'VV: ' . $e->getMessage());
    }

    try {
        $resP = estraiDatiDaJs(scaricaComeChrome($urls['P']));
        foreach ($resP['righe'] as $riga) {
            list($staz, $bac, $sens, $val, $ora) = $riga;
            $inizializza($staz, $bac, $resP['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'cumulat') !== false) {
                $dati[$staz]['RAIN'] = pulisciNum($val);
                $dati[$staz]['RAIN_TIPO'] = '24h';
                $dati[$staz]['RAIN_SRC'] = 'cumulata_24h';
                if (!isset($dati[$staz]['ora_dato'])) $dati[$staz]['ora_dato'] = $ora;
            } elseif ((stripos($sens, 'Pioggia 24 ore') !== false || stripos($sens, '24 ore') !== false) && ($dati[$staz]['RAIN_SRC'] ?? '') !== 'cumulata_24h') {
                $dati[$staz]['RAIN'] = pulisciNum($val);
                $dati[$staz]['RAIN_TIPO'] = '24h';
                if (!isset($dati[$staz]['ora_dato'])) $dati[$staz]['ora_dato'] = $ora;
            }
        }
    } catch (Throwable $e) {
        array_push($avvisi, 'P: ' . $e->getMessage());
    }

    try {
        $resI = estraiDatiDaJs(scaricaComeChrome($urls['I']));
        foreach ($resI['righe'] as $riga) {
            list($staz, $bac, $sens, $val, $ora) = $riga;
            $inizializza($staz, $bac, $resI['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Livello') !== false || stripos($sens, 'Idro') !== false || stripos($sens, 'Altezza') !== false) {
                $dati[$staz]['IDRO'] = pulisciNum($val);
                if (!isset($dati[$staz]['ora_dato'])) $dati[$staz]['ora_dato'] = $ora;
            }
        }
    } catch (Throwable $e) {
        array_push($avvisi, 'I: ' . $e->getMessage());
    }

    $dati = array_filter($dati, static function (array $s): bool {
        return $s['T'] !== null
            || $s['UR'] !== null
            || $s['WIND'] !== null
            || $s['RAIN'] !== null
            || $s['IDRO'] !== null;
    });

    if (empty($dati)) {
        throw new RuntimeException('Nessuna rilevazione recente estratta. Dettagli: ' . implode(' | ', $avvisi));
    }

    $payloadJson = json_encode(array('dati' => $dati), JSON_UNESCAPED_UNICODE);
    $risposta = false;
    $ultimoErrPost = '';

    for ($t = 1; $t <= 2; $t++) {
        $ch = curl_init(DESTINAZIONE_URL);
        curl_setopt_array($ch, array(
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payloadJson,
            CURLOPT_HTTPHEADER     => array(
                'Content-Type: application/json',
                'X-API-KEY: ' . API_SECRET,
            ),
            CURLOPT_TIMEOUT        => 30,
        ));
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

    if (!empty($avvisi)) {
        echo "Avvisi parziali: " . implode(' | ', $avvisi) . "\n";
    }
    echo "Stazioni elaborate: " . count($dati) . "\n";
    echo "Risposta Altervista: $risposta\n";

} catch (Throwable $e) {
    fwrite(STDERR, "Errore: " . $e->getMessage() . "\n");
    exit(1);
}
