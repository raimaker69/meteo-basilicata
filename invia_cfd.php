<?php
try {
    $dati = [];
    $avvisi = [];

    $inizializza = static function (string $staz, string $bacino, array $markers) use (&$dati): void {
        if (!isset($dati[$staz])) {
            $dati[$staz] = [
                'nome'     => $staz,
                'stazione' => $staz,
                'bacino'   => $bacino,
                'T'        => null,
                'UR'       => null,
                'WIND'     => null,
                'WIND_DIR' => null,
                'RAIN'     => null,
                'IDRO'     => null,
            ];
            if (isset($markers[$staz])) {
                $dati[$staz]['lat'] = $markers[$staz]['lat'];
                $dati[$staz]['lon'] = $markers[$staz]['lon'];
            }
        }
    };

    // 1. TEMPERATURE (st=T)
    try {
        $resT = estraiDatiDaJs(scaricaComeChrome($urls['T']));
        foreach ($resT['righe'] as [$staz, $bac, $sens, $val, $ora]) {
            $inizializza($staz, $bac, $resT['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Temperatura') !== false) {
                $dati[$staz]['T'] = pulisciNum($val);
                $dati[$staz]['ora_dato'] = $ora;
            }
        }
    } catch (Throwable $e) {
        $avvisi[] = 'T: ' . $e->getMessage();
    }

    // 2. UMIDITA RELATIVA (st=UR)
    try {
        $resUR = estraiDatiDaJs(scaricaComeChrome($urls['UR']));
        foreach ($resUR['righe'] as [$staz, $bac, $sens, $val, $ora]) {
            $inizializza($staz, $bac, $resUR['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Umidit') !== false) {
                $dati[$staz]['UR'] = pulisciNum($val);
                $dati[$staz]['ora_dato'] ??= $ora;
            }
        }
    } catch (Throwable $e) {
        $avvisi[] = 'UR: ' . $e->getMessage();
    }

    // 3. VENTO (st=VV)
    try {
        $resVV = estraiDatiDaJs(scaricaComeChrome($urls['VV']));
        foreach ($resVV['righe'] as [$staz, $bac, $sens, $val, $ora]) {
            $inizializza($staz, $bac, $resVV['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Velocit') !== false || stripos($sens, 'Intensit') !== false) {
                $dati[$staz]['WIND'] = pulisciNum($val);
                $dati[$staz]['ora_dato'] ??= $ora;
            } elseif (stripos($sens, 'Direzione') !== false) {
                $dati[$staz]['WIND_DIR'] = gradiInDirezione($val);
                $dati[$staz]['ora_dato'] ??= $ora;
            }
        }
    } catch (Throwable $e) {
        $avvisi[] = 'VV: ' . $e->getMessage();
    }

    // 4. PRECIPITAZIONI (st=P)
    try {
        $resP = estraiDatiDaJs(scaricaComeChrome($urls['P']));
        foreach ($resP['righe'] as [$staz, $bac, $sens, $val, $ora]) {
            $inizializza($staz, $bac, $resP['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'cumulat') !== false) {
                $dati[$staz]['RAIN'] = pulisciNum($val);
                $dati[$staz]['RAIN_TIPO'] = '24h';
                $dati[$staz]['RAIN_SRC'] = 'cumulata_24h';
                $dati[$staz]['ora_dato'] ??= $ora;
            } elseif ((stripos($sens, 'Pioggia 24 ore') !== false || stripos($sens, '24 ore') !== false) && ($dati[$staz]['RAIN_SRC'] ?? '') !== 'cumulata_24h') {
                $dati[$staz]['RAIN'] = pulisciNum($val);
                $dati[$staz]['RAIN_TIPO'] = '24h';
                $dati[$staz]['ora_dato'] ??= $ora;
            }
        }
    } catch (Throwable $e) {
        $avvisi[] = 'P: ' . $e->getMessage();
    }

    // 5. IDROMETRIA (st=I)
    try {
        $resI = estraiDatiDaJs(scaricaComeChrome($urls['I']));
        foreach ($resI['righe'] as [$staz, $bac, $sens, $val, $ora]) {
            $inizializza($staz, $bac, $resI['markers']);
            if ($val === '-' || !isDatoRecente($ora)) continue;
            if (stripos($sens, 'Livello') !== false || stripos($sens, 'Idro') !== false || stripos($sens, 'Altezza') !== false) {
                $dati[$staz]['IDRO'] = pulisciNum($val);
                $dati[$staz]['ora_dato'] ??= $ora;
            }
        }
    } catch (Throwable $e) {
        $avvisi[] = 'I: ' . $e->getMessage();
    }

    // Scarta stazioni che hanno tutti i sensori fermi/null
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

    // 6. SPEDISCE IL JSON AD ALTERVISTA (con 2 tentativi)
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

    if (!empty($avvisi)) {
        echo "Avvisi parziali: " . implode(' | ', $avvisi) . "\n";
    }
    echo "Stazioni elaborate: " . count($dati) . "\n";
    echo "Risposta Altervista: $risposta\n";

} catch (Throwable $e) {
    fwrite(STDERR, "Errore: " . $e->getMessage() . "\n");
    exit(1);
}
