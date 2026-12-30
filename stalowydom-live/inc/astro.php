<?php
/* Podstrony zbudowane w Astro (od 1.90.0): na razie tylko PRÓBNY adres /astro-proba/<strona>/ z noindex.
   Zwykłe pliki, serwowane bez WordPressa. Żywych adresów ten moduł nie przełącza.
   POST   /sdl/v1/astro/proba  (administrator, pole „paczka”: zip z <strona>/index.html i _www/…)
   DELETE /sdl/v1/astro/proba  usuwa próbne strony. */
if (!defined('ABSPATH')) exit;

const SDL_ASTRO_PROBA = 'astro-proba';

/* Wpisuje bieżące liczby do gotowej strony: <span data-v="heiko.noel_top" data-dec="1">–</span>.
   $dane: urządzenie => metryka => wartość. Brak wartości = „–”. Reszta pliku zostaje bez zmian. */
function sdl_wpisz_liczby(string $html, array $dane): string {
    $wynik = preg_replace_callback('~(<span data-v="([a-z0-9_]+)\.([a-z0-9_]+)" data-dec="(\d)">)[^<]*(</span>)~', function ($m) use ($dane) {
        $v = $dane[$m[2]][$m[3]] ?? null;
        $t = is_numeric($v) ? number_format((float) $v, (int) $m[4], ',', abs((float) $v) >= 10000 ? "\u{00A0}" : '') : '–';
        return $m[1] . $t . $m[5];
    }, $html);
    return $wynik ?? $html;
}

/* Podmienia plik w całości (gość nigdy nie dostaje połowy strony). Zwraca false, gdy pliku nie da się zapisać. */
function sdl_odswiez_plik(string $plik, array $dane): bool {
    $html = @file_get_contents($plik);
    if ($html === false || $html === '') return false;
    $nowy = sdl_wpisz_liczby($html, $dane);
    if ($nowy === $html) return true;
    $tmp = $plik . '.' . getmypid() . '.tmp';
    if (@file_put_contents($tmp, $nowy) !== strlen($nowy)) { @unlink($tmp); return false; }
    @chmod($tmp, 0644);
    return rename($tmp, $plik);
}

/* urządzenia i metryki, których liczby są na stronie: ostatnie odczyty prosto z bazy, bez pamięci podręcznej */
function sdl_astro_dane(string $html): array {
    global $wpdb;
    preg_match_all('~ data-v="([a-z0-9_]+)\.[a-z0-9_]+"~', $html, $m);
    $t = sdl_table();
    $dane = [];
    foreach (array_unique($m[1]) as $dev) {
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.metric, r.value FROM $t r JOIN (SELECT metric, MAX(id) mid FROM $t WHERE device=%s AND ts > UTC_TIMESTAMP() - INTERVAL 2 DAY GROUP BY metric) m ON r.id = m.mid", $dev));
        foreach ($rows ?: [] as $r) $dane[$dev][$r->metric] = (float) $r->value;
    }
    return $dane;
}

/* po odebraniu danych z HA; błąd tutaj nigdy nie może zepsuć odbioru danych */
function sdl_astro_odswiez(): void {
    try {
        foreach (glob(ABSPATH . SDL_ASTRO_PROBA . '/*/index.html') ?: [] as $plik) {
            $html = (string) file_get_contents($plik);
            sdl_odswiez_plik($plik, sdl_astro_dane($html));
        }
    } catch (\Throwable $e) {
        error_log('sdl astro: ' . $e->getMessage());
    }
}

/* Zwraca [ścieżka w paczce => ścieżka na serwerze względem katalogu strony] albo komunikat błędu. */
function sdl_astro_plan(array $nazwy) {
    $plan = [];
    foreach ($nazwy as $n) {
        if (substr($n, -1) === '/') continue;
        if (preg_match('~^[a-z0-9][a-z0-9-]*/index\.html$~', $n)) $plan[$n] = SDL_ASTRO_PROBA . '/' . $n;
        elseif (preg_match('~^_www/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-][A-Za-z0-9_.-]*\.(?:css|js|webp|png|jpg|svg|woff2)$~', $n)) $plan[$n] = $n;
        else return 'Niedozwolony plik w paczce: ' . $n;
    }
    if (!preg_grep('~/index\.html$~', array_keys($plan))) return 'W paczce brakuje strony.';
    return $plan;
}

function sdl_astro_wgraj(string $zipfile) {
    $blad = function ($txt, $kod = 400) { return new WP_Error('sdl_astro', $txt, ['status' => $kod]); };
    if (!class_exists('ZipArchive')) return $blad('Serwer nie obsługuje plików zip.', 500);
    $zip = new ZipArchive();
    if ($zip->open($zipfile) !== true) return $blad('To nie jest poprawny plik zip.');
    if ($zip->numFiles > 500) return $blad('Za dużo plików (limit 500).');
    $nazwy = []; $suma = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) { $s = $zip->statIndex($i); $nazwy[] = $s['name']; $suma += $s['size']; }
    if ($suma > 40 * 1024 * 1024) return $blad('Paczka jest za duża (limit 40 MB).');
    $plan = sdl_astro_plan($nazwy);
    if (is_string($plan)) return $blad($plan);
    foreach ($plan as $z => $do) {
        if (substr($z, -5) === '.html' && !preg_match('~<meta name="robots" content="noindex~', (string) $zip->getFromName($z))) return $blad('Próbna strona musi mieć noindex: ' . $z);
    }
    uksort($plan, function ($a, $b) { return (substr($a, -5) === '.html') <=> (substr($b, -5) === '.html'); }); // strony na końcu, gdy ich pliki już są
    foreach ($plan as $z => $do) {
        $cel = ABSPATH . $do;
        $tresc = $zip->getFromName($z);
        if ($tresc === false || !wp_mkdir_p(dirname($cel)) || file_put_contents($cel . '.tmp', $tresc) !== strlen($tresc) || !rename($cel . '.tmp', $cel)) return $blad('Nie udało się zapisać: ' . $do, 500);
    }
    $zip->close();
    sdl_astro_odswiez();
    return ['ok' => true, 'pliki' => count($plan), 'strony' => array_values(array_map(function ($d) { return '/' . substr($d, 0, -10); }, preg_grep('~index\.html$~', $plan)))];
}

add_action('rest_api_init', function () {
    $admin = function () { return current_user_can('manage_options'); };
    register_rest_route('sdl/v1', '/astro/proba', [
        ['methods' => 'POST', 'permission_callback' => $admin, 'callback' => function (WP_REST_Request $r) {
            $f = $r->get_file_params()['paczka'] ?? null;
            if (!$f || !empty($f['error']) || !is_uploaded_file($f['tmp_name'])) return new WP_Error('sdl_astro', 'Brak pliku w polu „paczka”.', ['status' => 400]);
            return sdl_astro_wgraj($f['tmp_name']);
        }],
        ['methods' => 'DELETE', 'permission_callback' => $admin, 'callback' => function () {
            $n = 0;
            foreach (glob(ABSPATH . SDL_ASTRO_PROBA . '/*/index.html') ?: [] as $p) { if (unlink($p)) $n++; @rmdir(dirname($p)); }
            @rmdir(ABSPATH . SDL_ASTRO_PROBA);
            return ['ok' => true, 'usuniete' => $n];
        }],
    ]);
});
