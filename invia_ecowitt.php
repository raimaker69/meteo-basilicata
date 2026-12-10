try {
    $email     = getenv('ECOWITT_EMAIL') ?: ECOWITT_EMAIL;
    $password  = getenv('ECOWITT_PASSWORD') ?: ECOWITT_PASSWORD;
    $risultati = scaricaTuttiSensoriEcowitt($email, $password);

    $dati      = [];
    $nomiUsati = [];

    $inizializzaStazione = static function (array $f) use (&$dati, &$nomiUsati): ?int {
        $props  = $f['properties'] ?? [];
        $coords = $f['geometry']['coordinates'] ?? [];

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

            $dati[$id] = [
                'id'   => $id,
                'nome' => $nome,
                'lat'  => isset($coords[1]) ? round((float) $coords[1], 6) : null,
                'lon'  => isset($coords[0]) ? round((float) $coords[0], 6) : null,
                'ts'   => isset($props['t']) ? (int) $props['t'] : time(),
                'T'    => null,
                'UR'   => null,
                'WIND' => null,
                'PR'   => null,
                'RAIN' => null,
            ];
        } elseif (isset($props['t']) && is_numeric($props['t']) && (int) $props['t'] > $dati[$id]['ts']) {
            $dati[$id]['ts'] = (int) $props['t'];
        }

        return $id;
    };

    // 1. TEMPERATURA (converte solo se Ecowitt la manda in °F, altrimenti prende °C diretti)
    foreach ($risultati['temp'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? [];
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
        $props = $f['properties'] ?? [];
        $val   = $props['humidity_v'] ?? ($props['humidity'] ?? null);
        if (is_numeric($val)) {
            $dati[$id]['UR'] = round((float) $val, 0);
        }
    }

    // 3. VENTO (già in km/h, converte solo se arriva in mph)
    foreach ($risultati['wind'] as $f) {
        $id = $inizializzaStazione($f);
        if ($id === null) continue;
        $props = $f['properties'] ?? [];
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
        $props = $f['properties'] ?? [];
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
        $props = $f['properties'] ?? [];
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

    // Spedisce il JSON completo ad Altervista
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
