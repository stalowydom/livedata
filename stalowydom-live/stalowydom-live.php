<?php
/*
Plugin Name: StalowyDOM Live Data
Description: Odbiera odczyty z Home Assistant i pokazuje je na stronie jako kafelki i wykresy. Shortcode: [sdl_heiko].
Version: 1.92.1
Author: StalowyDOM
Requires PHP: 7.4
*/

if (!defined('ABSPATH')) exit;

define('SDL_VER', '1.92.1');
define('SDL_URL', plugin_dir_url(__FILE__));

function sdl_table() { global $wpdb; return $wpdb->prefix . 'sdl_readings'; }

/* ---------- Divi: szablony nagłówka/stopki i formularze WPForms edytowalne przez REST (tylko administrator) ---------- */

add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/layout/(?P<id>\d+)', [
        'methods'             => ['GET', 'POST'],
        'permission_callback' => function () { return current_user_can('edit_theme_options'); },
        'callback'            => function (WP_REST_Request $r) {
            $p = get_post((int) $r['id']);
            if (!$p || !in_array($p->post_type, ['et_header_layout', 'et_footer_layout', 'et_body_layout', 'wpforms'], true)) {
                return new WP_Error('sdl_not_layout', 'To nie jest szablon Divi ani formularz.', ['status' => 404]);
            }
            if ($r->get_method() === 'POST') {
                $c = $r->get_param('content');
                if (!is_string($c) || $c === '') return new WP_Error('sdl_empty', 'Brak treści.', ['status' => 400]);
                $res = wp_update_post(['ID' => $p->ID, 'post_content' => wp_slash($c)], true);
                if (is_wp_error($res)) return $res;
                clean_post_cache($p->ID);
                $p = get_post($p->ID);
            }
            return ['id' => $p->ID, 'type' => $p->post_type, 'title' => $p->post_title, 'content' => $p->post_content];
        },
    ]);
});

require_once __DIR__ . '/inc/privacy.php';
require_once __DIR__ . '/inc/security.php';
require_once __DIR__ . '/inc/wirtualny.php';
require_once __DIR__ . '/inc/antispam.php';
require_once __DIR__ . '/inc/astro.php';
require_once __DIR__ . '/inc/kontakt.php';

/* ---------- instalacja ---------- */

register_activation_hook(__FILE__, function () {
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = sdl_table();
    $c = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE $t (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        device varchar(32) NOT NULL,
        metric varchar(32) NOT NULL,
        ts datetime NOT NULL,
        value double NOT NULL,
        PRIMARY KEY  (id),
        KEY dmt (device,metric,ts)
    ) $c;");
    if (!get_option('sdl_token')) update_option('sdl_token', wp_generate_password(40, false), false);
    if (!wp_next_scheduled('sdl_cleanup')) wp_schedule_event(time() + 3600, 'daily', 'sdl_cleanup');
});

register_deactivation_hook(__FILE__, function () { wp_clear_scheduled_hook('sdl_cleanup'); });

add_action('sdl_cleanup', function () {
    global $wpdb;
    $t = sdl_table();
    $wpdb->query("DELETE FROM $t WHERE ts < UTC_TIMESTAMP() - INTERVAL 800 DAY");
});

/* przesunięcie strefy czasowej strony względem UTC (sekundy) */
function sdl_tz() {
    /* gdy w WordPressie ustawiono samo przesunięcie UTC (np. UTC+0), liczymy doby wg czasu polskiego */
    $name = get_option('timezone_string');
    return new DateTimeZone($name ? $name : 'Europe/Warsaw');
}
function sdl_offset() {
    return sdl_tz()->getOffset(new DateTime('now', new DateTimeZone('UTC')));
}

/* Czas lokalny odczytu w SQL – z właściwym przesunięciem dla daty odczytu (czas letni / zimowy),
   a nie dzisiejszym. */
function sdl_local_sql() {
    $tr = sdl_tz()->getTransitions(time() - 800 * 86400, time() + 86400);
    $w = '';
    for ($i = count($tr) - 1; $i > 0; $i--) $w .= " WHEN ts >= '" . gmdate('Y-m-d H:i:s', $tr[$i]['ts']) . "' THEN " . (int) $tr[$i]['offset'];
    $off = $w === '' ? (string) (int) $tr[0]['offset'] : "(CASE$w ELSE " . (int) $tr[0]['offset'] . ' END)';
    return "DATE_ADD(ts, INTERVAL $off SECOND)";
}

/* Liczniki „od północy” (starty, czas pracy): odczyt z pierwszych minut doby potrafi mieć jeszcze
   stan z poprzedniej doby (wysyłka o 00:00 przed wyzerowaniem w HA), więc go pomijamy przy szukaniu
   najwyższego stanu w dobie. */
const SDL_RESET_GRACE = '00:04:00';

function sdl_key_ok($s) { return is_string($s) && preg_match('/^[a-z0-9_]{1,32}$/', $s); }

/* ---------- REST API ---------- */

add_action('rest_api_init', function () {

    register_rest_route('sdl/v1', '/push', [
        'methods'  => 'POST',
        'callback' => 'sdl_push',
        'permission_callback' => function (WP_REST_Request $r) {
            $token = (string) get_option('sdl_token');
            $given = (string) $r->get_header('x-sdl-token');
            return $token !== '' && $given !== '' && hash_equals($token, $given);
        },
    ]);

    /* jednorazowy import historii – tylko zalogowany administrator */
    register_rest_route('sdl/v1', '/backfill', [
        'methods'  => 'POST',
        'callback' => 'sdl_backfill',
        'permission_callback' => function () { return current_user_can('manage_options'); },
    ]);

    /* statystyki kodów QR – dla Home Assistant (ten sam token co przy wysyłaniu odczytów) */
    register_rest_route('sdl/v1', '/qr', [
        'methods'  => 'GET',
        'callback' => function () { return ['codes' => (object) get_option('sdl_qr', [])]; },
        'permission_callback' => function (WP_REST_Request $r) {
            $token = (string) get_option('sdl_token');
            $given = (string) $r->get_header('x-sdl-token');
            return current_user_can('manage_options') || ($token !== '' && $given !== '' && hash_equals($token, $given));
        },
    ]);

    /* odwiedziny strony z Google Analytics 4 (przez Site Kit) – dla Home Assistant, ten sam token */
    register_rest_route('sdl/v1', '/ga', [
        'methods'  => 'GET',
        'callback' => function () { $o = sdl_ga_stats(); if (is_array($o) && current_user_can('manage_options')) $o['last_error'] = get_option('sdl_ga_err_log', null); return $o; },
        'permission_callback' => function (WP_REST_Request $r) {
            $token = (string) get_option('sdl_token');
            $given = (string) $r->get_header('x-sdl-token');
            return current_user_can('manage_options') || ($token !== '' && $given !== '' && hash_equals($token, $given));
        },
    ]);

    /* pozycje w Google (Search Console przez Site Kit) – dla Home Assistant, ten sam token */
    register_rest_route('sdl/v1', '/gsc', [
        'methods'  => 'GET',
        'callback' => 'sdl_gsc_stats',
        'permission_callback' => function (WP_REST_Request $r) {
            $token = (string) get_option('sdl_token');
            $given = (string) $r->get_header('x-sdl-token');
            return current_user_can('manage_options') || ($token !== '' && $given !== '' && hash_equals($token, $given));
        },
    ]);

    /* zerowanie liczników QR – tylko administrator; bez parametru "code" zeruje wszystkie */
    register_rest_route('sdl/v1', '/qr/reset', [
        'methods'  => 'POST',
        'callback' => function (WP_REST_Request $r) {
            $all = get_option('sdl_qr', []);
            $code = sanitize_key((string) $r->get_param('code'));
            $codes = $code !== '' ? [$code] : array_keys($all);
            foreach ($codes as $c) { unset($all[$c]); delete_transient('sdl_qr_seen_' . $c); }
            update_option('sdl_qr', $all, false);
            return ['reset' => $codes, 'codes' => (object) $all];
        },
        'permission_callback' => function () { return current_user_can('manage_options'); },
    ]);

    $public = function () { return true; };
    register_rest_route('sdl/v1', '/latest', ['methods' => 'GET', 'callback' => 'sdl_latest', 'permission_callback' => $public]);
    register_rest_route('sdl/v1', '/series', ['methods' => 'GET', 'callback' => 'sdl_series', 'permission_callback' => $public]);
    register_rest_route('sdl/v1', '/daily',  ['methods' => 'GET', 'callback' => 'sdl_daily',  'permission_callback' => $public]);
    register_rest_route('sdl/v1', '/events', ['methods' => 'GET', 'callback' => 'sdl_events', 'permission_callback' => $public]);
});

/* Jedno urządzenie {device, values} albo paczka {batch: [{device, values}, …]} – jedno zapytanie zamiast wielu.
   Błędna pozycja paczki nie wstrzymuje pozostałych; numery odrzuconych są w „errors”. */
function sdl_push(WP_REST_Request $r) {
    $wynik = sdl_push_zapisz($r);
    sdl_astro_odswiez();
    return $wynik;
}

function sdl_push_zapisz(WP_REST_Request $r) {
    $body = $r->get_json_params();
    if (!isset($body['batch'])) return sdl_push_one($body['device'] ?? '', $body['values'] ?? null);
    $batch = $body['batch'];
    if (!is_array($batch) || !$batch || count($batch) > 20) {
        return new WP_Error('sdl_bad', 'Nieprawidłowe dane', ['status' => 400]);
    }
    $saved = 0;
    $errors = [];
    foreach (array_values($batch) as $i => $item) {
        $res = is_array($item) ? sdl_push_one($item['device'] ?? '', $item['values'] ?? null) : null;
        if (!is_array($res)) { $errors[] = $i; continue; }
        $saved += $res['saved'] ?? 0;
    }
    return ['ok' => !$errors, 'saved' => $saved, 'errors' => $errors];
}

function sdl_push_one($device, $values) {
    global $wpdb;
    if (!sdl_key_ok($device) || !is_array($values) || count($values) > 40) {
        return new WP_Error('sdl_bad', 'Nieprawidłowe dane', ['status' => 400]);
    }
    /* czujniki pokojowe dla wirtualnego domu: tylko prywatny schowek, nigdy do publicznej tabeli odczytów */
    if ($device === 'wirtualny') return sdl_wd_zapisz_odczyty(sdl_wd_z_push($values));
    /* stan świateł zdradza obecność w domu: też tylko prywatny schowek */
    if ($device === 'wirtualny_swiatla') {
        $g = sdl_wd_czysc_swiatla($values);
        update_option('sdl_wd_swiatla', ['grupy' => $g, 'at' => time()], false);
        return ['ok' => true, 'grupy' => count($g)];
    }
    /* prywatność: danych, których nie publikujemy, nie zapisujemy */
    if ($device === 'pompa_cwu') unset($values['power']);
    $now = current_time('mysql', true);
    $n = 0;
    foreach ($values as $metric => $v) {
        if (!sdl_key_ok($metric) || !is_numeric($v)) continue;
        $v = (float) $v;
        if (!is_finite($v) || $v <= -90) continue;
        $wpdb->insert(sdl_table(), ['device' => $device, 'metric' => $metric, 'ts' => $now, 'value' => $v], ['%s', '%s', '%s', '%f']);
        $n++;
    }
    return ['ok' => true, 'saved' => $n];
}

/* rows: [[metric, unix_ts, value], ...]
   Import historii: dla każdej metryki usuwa istniejące odczyty z zakresu czasu paczki i wstawia nowe.
   Paczka nie może sięgać ostatnich 6 godzin, żeby nie ruszać danych na żywo. */
function sdl_backfill(WP_REST_Request $r) {
    global $wpdb;
    $t = sdl_table();
    $body   = $r->get_json_params();
    $device = $body['device'] ?? '';
    $rows   = $body['rows'] ?? null;
    if (!sdl_key_ok($device) || !is_array($rows) || count($rows) > 5000) {
        return new WP_Error('sdl_bad', 'Nieprawidłowe dane', ['status' => 400]);
    }
    $limit = time() - 6 * 3600;
    $by = [];
    foreach ($rows as $row) {
        if (!is_array($row) || count($row) !== 3) continue;
        [$metric, $ts, $v] = $row;
        if (!sdl_key_ok($metric) || !is_numeric($ts) || !is_numeric($v)) continue;
        $ts = (int) $ts;
        if ($ts >= $limit || $ts < time() - 400 * 86400) continue;
        $by[$metric][] = [$ts, (float) $v];
    }
    $n = 0;
    foreach ($by as $metric => $list) {
        $min = min(array_column($list, 0));
        $max = max(array_column($list, 0));
        $wpdb->query($wpdb->prepare("DELETE FROM $t WHERE device=%s AND metric=%s AND ts BETWEEN %s AND %s",
            $device, $metric, gmdate('Y-m-d H:i:s', $min), gmdate('Y-m-d H:i:s', $max)));
        foreach ($list as [$ts, $v]) {
            $wpdb->insert($t, ['device' => $device, 'metric' => $metric, 'ts' => gmdate('Y-m-d H:i:s', $ts), 'value' => $v], ['%s', '%s', '%s', '%f']);
            $n++;
        }
    }
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_sdl\\_%' OR option_name LIKE '\\_transient\\_timeout\\_sdl\\_%'");
    return ['ok' => true, 'saved' => $n];
}

function sdl_events(WP_REST_Request $r) {
    $device = $r->get_param('device');
    $days   = min(31, max(0, (int) $r->get_param('days')));
    $limit  = $days ? 400 : min(50, max(1, (int) $r->get_param('limit') ?: 10));
    if (!sdl_key_ok($device)) return new WP_Error('sdl_bad', 'device', ['status' => 400]);
    return sdl_cached("events|$device|$limit|$days", function () use ($device, $limit, $days) {
        global $wpdb;
        $t = sdl_table();
        $since = $days ? $wpdb->prepare(' AND ts >= UTC_TIMESTAMP() - INTERVAL %d DAY', $days) : '';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT ts, metric, value FROM $t WHERE device=%s$since ORDER BY ts DESC, id DESC LIMIT %d", $device, $limit * 12));
        $ev = [];
        foreach ($rows as $row) {
            if (!isset($ev[$row->ts])) { if (count($ev) >= $limit) break; $ev[$row->ts] = ['ts' => strtotime($row->ts . ' UTC'), 'values' => []]; }
            $ev[$row->ts]['values'][$row->metric] = round((float) $row->value, 2);
        }
        return array_values($ev);
    }, 120);
}

function sdl_cached($key, $fn, $ttl = 120) {
    $k = 'sdl_' . md5($key);
    $v = get_transient($k);
    if ($v === false) { $v = $fn(); set_transient($k, $v, $ttl); }
    return $v;
}

function sdl_latest(WP_REST_Request $r) {
    $device = $r->get_param('device');
    if (!sdl_key_ok($device)) return new WP_Error('sdl_bad', 'device', ['status' => 400]);
    return sdl_cached("latest|$device", function () use ($device) {
        global $wpdb;
        $t = sdl_table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT r.metric, r.value, r.ts FROM $t r
             JOIN (SELECT metric, MAX(id) mid FROM $t WHERE device=%s AND ts > UTC_TIMESTAMP() - INTERVAL 2 DAY GROUP BY metric) m
             ON r.id = m.mid", $device));
        $out = ['values' => [], 'ts' => null];
        foreach ($rows as $row) {
            $out['values'][$row->metric] = (float) $row->value;
            $ts = strtotime($row->ts . ' UTC');
            if ($out['ts'] === null || $ts > $out['ts']) $out['ts'] = $ts;
        }
        /* zużycie dziś (lokalny dzień) z licznika energii */
        $off = sdl_offset();
        $today = $wpdb->get_row($wpdb->prepare(
            "SELECT MAX(value) - MIN(value) AS kwh FROM $t
             WHERE device=%s AND metric='energy_total'
             AND DATE(DATE_ADD(ts, INTERVAL %d SECOND)) = DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND))",
            $device, $off, $off));
        $out['today_kwh'] = $today && $today->kwh !== null ? round((float) $today->kwh, 4) : null;
        /* zużycie dziś z liczników CO / CWU (licznik z taryfami w HA) */
        foreach (['energy_co' => 'today_co', 'energy_cwu' => 'today_cwu', 'energy_standby' => 'today_standby'] as $m => $k) {
            $v = $wpdb->get_var($wpdb->prepare(
                "SELECT MAX(value) - MIN(value) FROM $t WHERE device=%s AND metric=%s
                 AND DATE(DATE_ADD(ts, INTERVAL %d SECOND)) = DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND))",
                $device, $m, $off, $off));
            $out[$k] = $v !== null ? round((float) $v, $m === 'energy_standby' ? 4 : 2) : null;
        }
        /* liczba startów wczoraj = najwyższy stan dziennego licznika 'starts' z poprzedniej doby */
        $local = sdl_local_sql();
        $yday = "DATE($local) = DATE(DATE_ADD(UTC_TIMESTAMP(), INTERVAL %d SECOND)) - INTERVAL 1 DAY AND TIME($local) >= '" . SDL_RESET_GRACE . "'";
        $y = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(value) FROM $t WHERE device=%s AND metric='starts' AND ts >= UTC_TIMESTAMP() - INTERVAL 3 DAY AND $yday",
            $device, $off));
        $out['starts_yday'] = $y !== null ? (int) round((float) $y) : null;
        foreach (['starts_co', 'starts_cwu'] as $mm) {
            $yy = $wpdb->get_var($wpdb->prepare(
                "SELECT MAX(value) FROM $t WHERE device=%s AND metric=%s AND ts >= UTC_TIMESTAMP() - INTERVAL 3 DAY AND $yday",
                $device, $mm, $off));
            $out[$mm . '_yday'] = $yy !== null ? (int) round((float) $yy) : null;
        }
        if ($device === 'heiko') { $out = array_merge($out, sdl_heiko_totals()); $out['trend'] = sdl_heiko_trend($out); }
        return $out;
    }, 60);
}

function sdl_series(WP_REST_Request $r) {
    $device  = $r->get_param('device');
    $metrics = array_values(array_filter(explode(',', (string) $r->get_param('metrics')), 'sdl_key_ok'));
    $ranges  = ['12h' => [43200, 300], '24h' => [86400, 900], '48h' => [172800, 300], '7d' => [604800, 3600], '30d' => [2592000, 14400]];
    $range   = $r->get_param('range');
    if (!sdl_key_ok($device) || !$metrics || count($metrics) > 8 || !isset($ranges[$range])) {
        return new WP_Error('sdl_bad', 'params', ['status' => 400]);
    }
    [$span, $bucket] = $ranges[$range];
    return sdl_cached("series|$device|" . implode(',', $metrics) . "|$range", function () use ($device, $metrics, $span, $bucket) {
        global $wpdb;
        $t  = sdl_table();
        $in = implode(',', array_fill(0, count($metrics), '%s'));
        $sql = "SELECT metric, FLOOR(TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', ts) / %d) * %d AS t, AVG(value) AS v
                FROM $t WHERE device=%s AND metric IN ($in) AND ts >= UTC_TIMESTAMP() - INTERVAL %d SECOND
                GROUP BY metric, t ORDER BY t";
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge([$bucket, $bucket, $device], $metrics, [$span])));
        $out = [];
        foreach ($metrics as $m) $out[$m] = [];
        foreach ($rows as $row) $out[$row->metric][] = [(int) $row->t, round((float) $row->v, 2)];
        return $out;
    }, 120);
}

function sdl_daily(WP_REST_Request $r) {
    $device = $r->get_param('device');
    $metric = $r->get_param('metric');
    $agg    = in_array($r->get_param('agg'), ['avg', 'stats'], true) ? $r->get_param('agg') : 'delta';
    $days   = min(400, max(1, (int) $r->get_param('days') ?: 30));
    if (!sdl_key_ok($device) || !sdl_key_ok($metric)) return new WP_Error('sdl_bad', 'params', ['status' => 400]);
    return sdl_cached("daily|$device|$metric|$agg|$days", function () use ($device, $metric, $agg, $days) {
        global $wpdb;
        $t   = sdl_table();
        $off = sdl_offset();
        $expr = [
            'avg'   => 'AVG(value) AS v',
            'delta' => 'MAX(value) - MIN(value) AS v',
            'stats' => 'AVG(value) AS v, MIN(value) AS vmin, MAX(value) AS vmax',
        ][$agg];
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(DATE_ADD(ts, INTERVAL %d SECOND)) AS d, $expr FROM $t
             WHERE device=%s AND metric=%s AND ts >= UTC_TIMESTAMP() - INTERVAL %d DAY
             GROUP BY d ORDER BY d", $off, $device, $metric, $days));
        return array_map(function ($row) use ($agg) {
            $out = [$row->d, round((float) $row->v, 4)];
            if ($agg === 'stats') { $out[] = round((float) $row->vmin, 1); $out[] = round((float) $row->vmax, 1); }
            return $out;
        }, $rows);
    }, 600);
}

/* ---------- pompa ciepła: doby od początku roku (zużycie, starty, czas pracy) ----------
   Źródła: bieżące odczyty (energy_total – przyrost w dobie, starts i run_h – największy stan licznika w dobie)
   oraz jednorazowo zaimportowane z historii HA wartości dobowe (kwh_day, starts_day, run_day), które mają pierwszeństwo. */
function sdl_heiko_days($since) {
    return sdl_cached("heiko_days4|$since", function () use ($since) {
        global $wpdb;
        $t = sdl_table(); $local = sdl_local_sql();
        $q = function ($metric, $expr, $dev = 'heiko', $daily = false) use ($wpdb, $t, $local, $since) {
            $skip = $daily ? " AND TIME($local) >= '" . SDL_RESET_GRACE . "'" : '';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT DATE($local) AS d, $expr AS v FROM $t
                 WHERE device=%s AND metric=%s AND ts >= %s - INTERVAL 1 DAY$skip GROUP BY d", $dev, $metric, $since));
            $o = [];
            foreach ($rows as $r) if ($r->d >= $since && $r->v !== null) $o[$r->d] = (float) $r->v;
            return $o;
        };
        $live = ['kwh' => $q('energy_total', 'MAX(value) - MIN(value)'), 'starts' => $q('starts', 'MAX(value)', 'heiko', true), 'run' => $q('run_h', 'MAX(value)', 'heiko', true), 'tout' => $q('outdoor', 'AVG(value)'), 'mat' => $q('zawor_temp', 'AVG(value)', 'maty')];
        $imp  = ['kwh' => $q('kwh_day', 'MAX(value)'), 'starts' => $q('starts_day', 'MAX(value)'), 'run' => $q('run_day', 'MAX(value)'), 'tout' => $q('tout_day', 'MAX(value)'), 'mat' => $q('mat_day', 'MAX(value)')];
        $days = [];
        foreach (['kwh', 'starts', 'run', 'tout', 'mat'] as $k) {
            foreach ($live[$k] + [] as $d => $v) $days[$d][$k] = $v;
            foreach ($imp[$k] as $d => $v) $days[$d][$k] = $v;      /* import z HA ma pierwszeństwo */
        }
        ksort($days);
        return $days;
    }, 600);
}

function sdl_heiko_totals() {
    $tz = sdl_tz();
    $now = new DateTime('now', $tz);
    $today = $now->format('Y-m-d');
    $days = sdl_heiko_days($now->format('Y') . '-01-01');
    $sum = function ($from, $k) use ($days, $today) { $s = 0; $n = 0; foreach ($days as $d => $v) if ($d >= $from && $d <= $today && isset($v[$k])) { $s += $v[$k]; $n++; } return [$s, $n]; };
    $week = (clone $now)->modify('monday this week')->format('Y-m-d');
    $month = $now->format('Y-m-01');
    $daysIn = function ($from) use ($now, $tz) { return (int) (new DateTime($from, $tz))->diff(new DateTime($now->format('Y-m-d'), $tz))->days + 1; };
    [$ws] = $sum($week, 'starts'); [$ms] = $sum($month, 'starts');
    [$yk] = $sum('0000', 'kwh'); [$ys] = $sum('0000', 'starts'); [$yr] = $sum('0000', 'run');
    $months = [];
    for ($i = 0; $i < 5; $i++) {
        $m = (new DateTime($now->format('Y-m-01'), $tz))->modify("-$i month")->format('Y-m');
        $k = 0; $any = false; $rh = 0; $anyr = false;
        foreach (sdl_heiko_days($m . '-01') as $d => $v) {
            if (substr($d, 0, 7) !== $m) continue;
            if (isset($v['kwh'])) { $k += $v['kwh']; $any = true; }
            if (isset($v['run'])) { $rh += $v['run']; $anyr = true; }
        }
        $months[] = [$m, $any ? round($k, 1) : null, $anyr ? round($rh, 1) : null];
    }
    return [
        'months' => $months,
        'starts_week_avg'  => round($ws / $daysIn($week), 1),
        'starts_month_avg' => round($ms / $daysIn($month), 1),
        'year_kwh'   => round($yk, 1),
        'year_starts'=> (int) round($ys),
        'year_starts_avg' => $days ? round($ys / $daysIn(array_key_first($days)), 1) : null,
        'year_run_h' => round($yr, 1),
        'year_since' => $days ? array_key_first($days) : null,
    ];
}

/* Tendencje do kafelków /heiko/: dziś kontra wczoraj o tej samej porze, wczoraj kontra przedwczoraj na stopień,
   tydzień kontra poprzedni tydzień, temperatura zewnętrzna teraz kontra 3 h temu. Pary [teraz, odniesienie]. */
function sdl_heiko_trend($L) {
    global $wpdb;
    $t = sdl_table(); $tz = sdl_tz(); $now = time();
    $at = function ($metric, $ts) use ($wpdb, $t) {
        $v = $wpdb->get_var($wpdb->prepare(
            "SELECT value FROM $t WHERE device='heiko' AND metric=%s AND ts <= %s AND ts > %s ORDER BY ts DESC LIMIT 1",
            $metric, gmdate('Y-m-d H:i:s', $ts), gmdate('Y-m-d H:i:s', $ts - 1800)));
        return $v === null ? null : (float) $v;
    };
    $tr = [];
    $d0 = new DateTime('now', $tz);
    $yStart = (new DateTime($d0->format('Y-m-d') . ' 00:00:00', $tz))->modify('-1 day')->getTimestamp();
    /* zużycie: wczoraj od północy do tej samej godziny */
    $eNowY = $at('energy_total', $now - 86400); $eY0 = $at('energy_total', $yStart + 600);
    if ($eNowY !== null && $eY0 !== null && isset($L['today_kwh'])) $tr['today_kwh'] = [$L['today_kwh'], round(max(0, $eNowY - $eY0), 2)];
    $v = $L['values'] ?? [];
    $sy = $at('starts', $now - 86400); if ($sy !== null && isset($v['starts'])) $tr['starts'] = [$v['starts'], $sy];
    $ry = $at('run_h', $now - 86400);  if ($ry !== null && isset($v['run_h'])) $tr['run_h'] = [$v['run_h'], $ry];
    $o3 = $at('outdoor', $now - 10800); if ($o3 !== null && isset($v['outdoor'])) $tr['outdoor'] = [$v['outdoor'], $o3];
    /* wczoraj kontra przedwczoraj: kWh na stopień (20 °C − śr. temp. zewn.) */
    $days = sdl_heiko_days((clone $d0)->modify('-16 day')->format('Y-m-d'));
    $kpd = function ($d) use ($days) { $x = $days[$d] ?? null; if (!$x || !isset($x['kwh'], $x['tout']) || $x['tout'] > 15) return null; return $x['kwh'] / (20 - $x['tout']); };
    $dy = (clone $d0)->modify('-1 day')->format('Y-m-d'); $dp = (clone $d0)->modify('-2 day')->format('Y-m-d');
    $a = $kpd($dy); $b = $kpd($dp);
    if ($a !== null && $b !== null) $tr['yday_kpd'] = [round($a, 3), round($b, 3), $days[$dy]['tout'], $days[$dp]['tout']];
    /* starty na dobę: ten tydzień kontra poprzedni */
    $mon = (clone $d0)->modify('monday this week'); $pm = (clone $mon)->modify('-7 day'); $s = 0; $n = 0;
    for ($i = 0; $i < 7; $i++) { $d = (clone $pm)->modify("+$i day")->format('Y-m-d'); if (isset($days[$d]['starts'])) { $s += $days[$d]['starts']; $n++; } }
    if ($n >= 5 && isset($L['starts_week_avg'])) $tr['st_week'] = [$L['starts_week_avg'], round($s / $n, 1)];
    return $tr;
}

/* ---------- dane po stronie serwera: dla czytników ekranu, wyszukiwarek i agentów AI (wygląd bez zmian) ---------- */

function sdl_now_latest($dev) {
    static $c = [];
    if (!isset($c[$dev])) {
        $r = new WP_REST_Request('GET', '/sdl/v1/latest');
        $r->set_param('device', $dev);
        $res = sdl_latest($r);
        $c[$dev] = is_array($res) ? $res : ['values' => [], 'ts' => null];
    }
    return $c[$dev];
}

function sdl_now_daily($dev, $metric, $days = 30, $agg = 'delta') {
    $r = new WP_REST_Request('GET', '/sdl/v1/daily');
    foreach (['device' => $dev, 'metric' => $metric, 'days' => $days, 'agg' => $agg] as $k => $v) $r->set_param($k, $v);
    $res = sdl_daily($r);
    return is_array($res) ? $res : [];
}

function sdl_num($v, $d = 1) {
    if ($v === null || !is_numeric($v)) return '–';
    return number_format((float) $v, $d, ',', abs((float) $v) >= 10000 ? "\u{00A0}" : '');
}

function sdl_kwh_txt($kwh) {
    if ($kwh === null) return '–';
    return $kwh < 1 ? sdl_num($kwh * 1000, 0) . ' Wh' : sdl_num($kwh, $kwh < 10 ? 2 : 1) . ' kWh';
}

function sdl_dur_txt($h) {
    if ($h === null) return '–';
    $m = (int) round($h * 60);
    return $m < 60 ? $m . ' min' : intdiv($m, 60) . ' h ' . ($m % 60) . ' min';
}

function sdl_when($ts) {
    return $ts ? wp_date('j.m.Y, H:i', $ts, sdl_tz()) : '–';
}

function sdl_month_sums($rows) {
    $tz = sdl_tz();
    $cur = wp_date('Y-m', null, $tz);
    $prev = wp_date('Y-m', strtotime('first day of last month', current_time('timestamp')), $tz);
    $sum = function ($k) use ($rows) { $f = array_filter($rows, function ($x) use ($k) { return substr($x[0], 0, 7) === $k; }); return $f ? array_sum(array_column($f, 1)) : null; };
    return [$sum($cur), $sum($prev)];
}

function sdl_day_val($rows, $day) { foreach ($rows as $x) if ($x[0] === $day) return $x[1]; return null; }

/* tekstowe podsumowanie pompy ciepła */
function sdl_summary_heiko($dev = 'heiko') {
    $L = sdl_now_latest($dev); $v = $L['values'];
    $tz = sdl_tz();
    $daily = sdl_now_daily($dev, 'energy_total', 62);
    $co = sdl_now_daily($dev, 'energy_co', 30); $cwu = sdl_now_daily($dev, 'energy_cwu', 30);
    $out = sdl_now_daily($dev, 'outdoor', 30, 'stats');
    $yday = wp_date('Y-m-d', strtotime('-1 day', current_time('timestamp')), $tz);
    [$mc, $mp] = sdl_month_sums($daily);
    $t = [];
    $t[] = 'Stan na ' . sdl_when($L['ts']) . ' (czas polski).';
    $t[] = 'Moc pobierana teraz: ' . sdl_num($v['power'] ?? null, 0) . ' W. Temperatura na zewnątrz: ' . sdl_num($v['outdoor'] ?? null) . ' °C.';
    $t[] = 'Zużycie energii dziś: ' . sdl_kwh_txt($L['today_kwh'] ?? null)
        . (isset($L['today_co'], $L['today_cwu']) ? ' (ogrzewanie CO ' . sdl_num($L['today_co']) . ' kWh, ciepła woda CWU ' . sdl_num($L['today_cwu']) . ' kWh)' : '')
        . '; wczoraj: ' . sdl_kwh_txt(sdl_day_val($daily, $yday)) . '.';
    $t[] = 'Bieżący miesiąc (do dziś): ' . sdl_num($mc, 0) . ' kWh; poprzedni miesiąc: ' . sdl_num($mp, 0) . ' kWh.';
    if (isset($v['noel_top'])) $t[] = 'Bufor NOEL 625 l – góra ' . sdl_num($v['noel_top']) . ' °C, środek ' . sdl_num($v['noel_mid'] ?? null) . ' °C, dół ' . sdl_num($v['noel_bot'] ?? null) . ' °C.';
    $F = sdl_frost($v['outdoor'] ?? null, $v['rh_out'] ?? null, $v['tp'] ?? null, ($v['power'] ?? 0) > 300);
    if ($F) $t[] = 'Warunki szronienia: wilgotność na zewnątrz ' . sdl_num($F['rh'], 0) . ' %, woda w powietrzu ' . sdl_num($F['ah']) . ' g/m³, punkt rosy ' . sdl_num($F['dew']) . ' °C, punkt szronu ' . sdl_num($F['frost']) . ' °C, parownik ' . sdl_num($F['ts']) . ' °C' . ($F['est'] ? ' (szacunek)' : '') . ', potencjał szronienia ' . sdl_num($F['pot']) . ' g/m³ (' . sdl_frost_level($F['pot']) . ').';
    if (isset($L['year_kwh'])) $t[] = 'Starty na dobę: średnio ' . sdl_num($L['starts_week_avg'] ?? null) . ' w tym tygodniu i ' . sdl_num($L['starts_month_avg'] ?? null) . ' w tym miesiącu; wczoraj ' . sdl_num($L['starts_yday'] ?? null, 0) . '. Od ' . esc_html($L['year_since'] ?? '') . ': zużycie ' . sdl_num($L['year_kwh'], 0) . ' kWh, ' . sdl_num($L['year_starts'] ?? null, 0) . ' startów (średnio ' . sdl_num($L['year_starts_avg'] ?? null) . ' na dobę), czas pracy sprężarki ' . sdl_num($L['year_run_h'] ?? null, 0) . ' h.';
    $t[] = 'Starty sprężarki dziś: ' . sdl_num($v['starts'] ?? null, 0) . '. Odszraniania dziś: ' . sdl_num($v['defrost_n'] ?? null, 0) . ' (łącznie ' . sdl_num(isset($v['defrost_h']) ? $v['defrost_h'] * 60 : null) . ' min).';
    if (isset($L['today_standby'])) $t[] = 'Czuwanie dziś (sprężarka stoi: elektronika i pompa obiegowa): ' . sdl_kwh_txt($L['today_standby']) . ', starty pompy obiegowej: ' . sdl_num($v['circ_starts'] ?? null, 0) . '.';
    $o = [];
    foreach ($out as $x) $o[$x[0]] = $x;
    $cm = []; foreach ($co as $x) $cm[$x[0]] = $x[1];
    $wm = []; foreach ($cwu as $x) $wm[$x[0]] = $x[1];
    $rows = '';
    foreach (array_slice(array_values(array_filter($daily, function ($x) { return $x[1] > 0; })), -14) as $x) {
        $d = $x[0];
        $rows .= '<tr><td>' . esc_html(wp_date('d.m', strtotime($d . ' 12:00'), $tz)) . '</td><td>' . sdl_num($x[1]) . '</td><td>'
            . (isset($cm[$d], $wm[$d]) && ($cm[$d] + $wm[$d]) >= 0.95 * $x[1] ? sdl_num($cm[$d]) . ' / ' . sdl_num($wm[$d]) : '–') . '</td><td>'
            . (isset($o[$d]) ? sdl_num($o[$d][2]) . ' … ' . sdl_num($o[$d][3]) : '–') . '</td></tr>';
    }
    $html = '<p>' . esc_html(implode(' ', $t)) . '</p>';
    if ($rows) $html .= '<table><caption>Dobowe zużycie energii pompy ciepła – ostatnie dni</caption><thead><tr><th>Dzień</th><th>Zużycie [kWh]</th><th>CO / CWU [kWh]</th><th>Temp. zewn. min … maks. [°C]</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    return $html;
}

/* tekstowe podsumowanie całego domu */
function sdl_summary_dom() {
    $d = []; foreach (['dom', 'heiko', 'reqnet', 'maty', 'pompa_cwu', 'serwer'] as $k) $d[$k] = sdl_now_latest($k);
    $s30 = function ($dev) { $r = sdl_now_daily($dev, 'energy_total', 30); return $r ? array_sum(array_column($r, 1)) : null; };
    $ts = max(array_map(function ($x) { return (int) $x['ts']; }, $d));
    $dv = $d['dom']['values']; $hv = $d['heiko']['values']; $rv = $d['reqnet']['values']; $mv = $d['maty']['values']; $cv = $d['pompa_cwu']['values']; $sv = $d['serwer']['values'];
    $li = [];
    $li[] = 'Cały dom: moc pobierana teraz ' . sdl_num(isset($dv['power']) ? $dv['power'] / 1000 : null, 2) . ' kW; zużycie dziś ' . sdl_num($d['dom']['today_kwh'] ?? null) . ' kWh; ostatnie 30 dni ' . sdl_num($s30('dom'), 0) . ' kWh. Na zewnątrz ' . sdl_num($dv['outdoor'] ?? ($hv['outdoor'] ?? null)) . ' °C.';
    $li[] = 'Pompa ciepła Heiko 15 kW: moc teraz ' . sdl_num($hv['power'] ?? null, 0) . ' W; dziś ' . sdl_kwh_txt($d['heiko']['today_kwh'] ?? null)
        . (isset($d['heiko']['today_co'], $d['heiko']['today_cwu']) ? ' (CO ' . sdl_num($d['heiko']['today_co']) . ' / CWU ' . sdl_num($d['heiko']['today_cwu']) . ' kWh)' : '') . '; starty dziś ' . sdl_num($hv['starts'] ?? null, 0) . '; odszraniania dziś ' . sdl_num($hv['defrost_n'] ?? null, 0) . '.';
    $li[] = 'Bufor NOEL 625 l: góra ' . sdl_num($hv['noel_top'] ?? null) . ' °C, środek ' . sdl_num($hv['noel_mid'] ?? null) . ' °C, dół ' . sdl_num($hv['noel_bot'] ?? null) . ' °C.';
    $li[] = 'Rekuperator reQnet: wymiana powietrza ' . sdl_num($rv['flow_in'] ?? null, 0) . ' / ' . sdl_num($rv['flow_out'] ?? null, 0) . ' m³/h (nawiew / wyciąg); czerpnia ' . sdl_num($rv['czerpnia'] ?? null) . ' °C, nawiew ' . sdl_num($rv['nawiew'] ?? null) . ' °C, wyciąg ' . sdl_num($rv['wyciag'] ?? null) . ' °C, wyrzutnia ' . sdl_num($rv['wyrzutnia'] ?? null) . ' °C; moc ' . sdl_num($rv['power'] ?? null, 0) . ' W; dziś ' . sdl_kwh_txt($d['reqnet']['today_kwh'] ?? null) . '.';
    $li[] = 'Maty kapilarne (temperatury pomieszczeń): salon ' . sdl_num($mv['salon'] ?? null) . ' °C, sypialnia ' . sdl_num($mv['sypialnia'] ?? null) . ' °C, łazienka ' . sdl_num($mv['lazienka'] ?? null) . ' °C; punkt rosy ' . sdl_num($mv['rosa'] ?? null) . ' °C. Zawór mieszający: temperatura zadana ' . sdl_num($mv['zawor_zadana'] ?? null, 0) . ' °C, zasilanie mat ' . sdl_num($mv['zawor_temp'] ?? null) . ' °C, powrót z mat ' . sdl_num($mv['zawor_powrot'] ?? null) . ' °C, woda w buforze przy wężownicy ' . sdl_num($mv['zawor_co'] ?? null) . ' °C, woda z wężownicy przed zaworem ' . sdl_num($mv['zawor_przed'] ?? null) . ' °C, otwarcie zaworu ' . sdl_num($mv['zawor_otwarcie'] ?? null, 0) . ' %.';
    $li[] = 'Pompa cyrkulacyjna CWU: dziś ' . sdl_kwh_txt($d['pompa_cwu']['today_kwh'] ?? null) . '; czas pracy dziś ' . sdl_dur_txt($cv['run_h'] ?? null) . ', wczoraj ' . sdl_dur_txt($cv['run_h_yday'] ?? null) . '; włączeń dziś ' . sdl_num($cv['starts'] ?? null, 0) . ', wczoraj ' . sdl_num($d['pompa_cwu']['starts_yday'] ?? null, 0) . '.';
    $li[] = 'Serwer domowy: moc ' . sdl_num($sv['power'] ?? null, 0) . ' W; dziś ' . sdl_kwh_txt($d['serwer']['today_kwh'] ?? null) . '.';
    return '<p>Stan na ' . esc_html(sdl_when($ts ?: null)) . ' (czas polski).</p><ul><li>' . implode('</li><li>', array_map('esc_html', $li)) . '</li></ul>';
}

/* podpowiedź „obróć telefon” – tylko na stronach z danymi, tylko telefon w pionie, raz na wizytę */
function sdl_rotate_hint() {
    static $done = false;
    if ($done) return '';
    $done = true;
    return '<div class="sdl-rot" role="status" hidden>'
        . '<svg class="sdl-rot-ico" viewBox="0 0 24 24" aria-hidden="true"><rect x="7" y="2.5" width="10" height="19" rx="2.2" fill="none" stroke="currentColor" stroke-width="1.8"/><circle cx="12" cy="18.3" r="1" fill="currentColor"/></svg>'
        . '<span>Obróć telefon poziomo – wykresy i kafelki będą czytelniejsze.</span>'
        . '<button type="button" class="sdl-rot-x" aria-label="Zamknij podpowiedź">✕</button></div>'
        /* raz na wizytę: po zamknięciu lub obróceniu telefonu wraca dopiero po 30 min przerwy (sessionStorage w mobilnym Chrome żyje tyle co karta, czyli dniami) */
        . '<script>(function(){var el=document.currentScript.previousElementSibling,K="sdl_rot_ts",q;'
        . 'try{var t=+localStorage.getItem(K);if(t&&Date.now()-t<18e5){localStorage.setItem(K,Date.now());return}}catch(e){}'
        . 'q=window.matchMedia("(orientation: portrait) and (max-width: 600px)");'
        . 'function upd(){el.hidden=!q.matches}'
        . 'function off(){el.hidden=true;try{localStorage.setItem(K,Date.now())}catch(e){}q.removeEventListener?q.removeEventListener("change",upd):q.removeListener(upd)}'
        . 'el.querySelector(".sdl-rot-x").addEventListener("click",off);'
        . 'q.addEventListener?q.addEventListener("change",function(){if(!q.matches)off();else upd()}):q.addListener(upd);'
        . 'setTimeout(upd,1200);})();</script>';
}

function sdl_sr_block($html) {
    return '<section class="sdl-sr" aria-label="Dane w formie tekstu"><h2>Dane w formie tekstu</h2>' . $html
        . '<p>Te same dane w formacie JSON: ' . esc_html(rest_url('sdl/v1/')) . ' (opis w ' . esc_html(home_url('/llms.txt')) . ').</p></section>';
}

function sdl_dataset_ld($name, $desc, $vars) {
    $ld = [
        '@context' => 'https://schema.org', '@type' => 'Dataset',
        'name' => $name, 'description' => $desc, 'url' => get_permalink(),
        'inLanguage' => 'pl-PL', 'isAccessibleForFree' => true,
        'creator' => ['@type' => 'Organization', 'name' => 'StalowyDOM', 'url' => home_url('/')],
        'spatialCoverage' => ['@type' => 'Place', 'name' => 'okolice Poznania, Polska'],
        'temporalCoverage' => '2026-10-01/..',
        'variableMeasured' => $vars,
        'distribution' => [['@type' => 'DataDownload', 'encodingFormat' => 'application/json', 'contentUrl' => rest_url('sdl/v1/latest')]],
    ];
    return '<script type="application/ld+json">' . wp_json_encode($ld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '</script>';
}

/* ---------- shortcode ---------- */

function sdl_enqueue() {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl', SDL_URL . 'assets/sdl.js', ['chartjs'], SDL_VER, true);
    wp_localize_script('sdl', 'SDL', ['api' => esc_url_raw(rest_url('sdl/v1/'))]);
}

add_shortcode('sdl_heiko', function ($atts) {
    $a = shortcode_atts(['device' => 'heiko', 'tank' => 'Bufor NOEL 625 l'], $atts);
    if (!sdl_key_ok($a['device'])) return '';
    sdl_enqueue();
    ob_start(); ?>
<div class="sdl-wrap" data-sdl-device="<?php echo esc_attr($a['device']); ?>">
  <div class="sdl-status"><span class="sdl-dot"></span><span class="sdl-status-text">Ładowanie danych…</span></div>

  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Zużycie dziś</div><div class="sdl-kpi-val"><span data-k="today">–</span> <small>kWh</small> <span class="sdl-trend" data-t="today_kwh"></span></div><div class="sdl-kpi-sub" data-k="today_split"></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Wczoraj</div><div class="sdl-kpi-val"><span data-k="yesterday">–</span> <small>kWh</small> <span class="sdl-trend" data-t="yday_kpd"></span></div><div class="sdl-kpi-sub" data-k="yesterday_split"></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Moc teraz</div><div class="sdl-kpi-val"><span data-k="power">–</span> <small data-k="power_unit">W</small></div></div>
    <div class="sdl-kpi" title="Energia pobrana, gdy sprężarka stoi: elektronika (ok. 12 W) i okresowe włączenia pompy obiegowej (ok. 109 W)."><div class="sdl-kpi-label">Czuwanie dziś</div><div class="sdl-kpi-val"><span data-k="standby">–</span> <small data-k="standby_unit">Wh</small></div><div class="sdl-kpi-sub">starty pompy obiegowej: <span data-k="circ">–</span></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Na zewnątrz</div><div class="sdl-kpi-val"><span data-k="outdoor">–</span> <small>°C</small> <span class="sdl-trend" data-t="outdoor"></span></div><div class="sdl-kpi-sub" data-k="feels" title="Temperatura odczuwalna z uwzględnieniem wiatru (wzór wind chill). Wiatr: prognoza met.no dla naszej okolicy."></div></div>
  </div>
  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Starty dziś</div><div class="sdl-kpi-val"><span data-k="st_today">–</span> <span class="sdl-trend" data-t="starts"></span></div><div class="sdl-kpi-sub" data-k="st_today_sub"></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Starty wczoraj</div><div class="sdl-kpi-val"><span data-k="st_yday">–</span></div><div class="sdl-kpi-sub" data-k="st_yday_sub"></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Starty – ten tydzień</div><div class="sdl-kpi-val"><span data-k="st_week">–</span> <small>/ dobę</small> <span class="sdl-trend" data-t="st_week"></span></div><div class="sdl-kpi-sub">średnio od poniedziałku</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Starty – ten miesiąc</div><div class="sdl-kpi-val"><span data-k="st_month">–</span> <small>/ dobę</small></div><div class="sdl-kpi-sub">średnio od 1. dnia miesiąca</div></div>
    <div class="sdl-kpi" title="Suma czasu, w którym sprężarka pracowała od północy (wg poboru mocy)."><div class="sdl-kpi-label">Praca sprężarki dziś</div><div class="sdl-kpi-val"><span data-k="run">–</span> <span class="sdl-trend" data-t="run_h"></span></div></div>
  </div>
  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label" data-k="m0_name">Ten miesiąc (do dziś)</div><div class="sdl-kpi-val"><span data-k="m0">–</span> <small>kWh</small></div><div class="sdl-kpi-sub" data-k="m0_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label" data-k="m1_name">–</div><div class="sdl-kpi-val"><span data-k="m1">–</span> <small>kWh</small></div><div class="sdl-kpi-sub" data-k="m1_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label" data-k="m2_name">–</div><div class="sdl-kpi-val"><span data-k="m2">–</span> <small>kWh</small></div><div class="sdl-kpi-sub" data-k="m2_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label" data-k="m3_name">–</div><div class="sdl-kpi-val"><span data-k="m3">–</span> <small>kWh</small></div><div class="sdl-kpi-sub" data-k="m3_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label" data-k="m4_name">–</div><div class="sdl-kpi-val"><span data-k="m4">–</span> <small>kWh</small></div><div class="sdl-kpi-sub" data-k="m4_sub"></div></div>
  </div>
  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi" style="border-top-color:#84cc16"><div class="sdl-kpi-label" data-k="r0_name">Praca sprężarki – ten miesiąc</div><div class="sdl-kpi-val" data-k="r0">–</div><div class="sdl-kpi-sub" data-k="r0_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#84cc16"><div class="sdl-kpi-label" data-k="r1_name">–</div><div class="sdl-kpi-val" data-k="r1">–</div><div class="sdl-kpi-sub" data-k="r1_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#84cc16"><div class="sdl-kpi-label" data-k="r2_name">–</div><div class="sdl-kpi-val" data-k="r2">–</div><div class="sdl-kpi-sub" data-k="r2_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#84cc16"><div class="sdl-kpi-label" data-k="r3_name">–</div><div class="sdl-kpi-val" data-k="r3">–</div><div class="sdl-kpi-sub" data-k="r3_sub"></div></div>
    <div class="sdl-kpi" style="border-top-color:#84cc16"><div class="sdl-kpi-label" data-k="r4_name">–</div><div class="sdl-kpi-val" data-k="r4">–</div><div class="sdl-kpi-sub" data-k="r4_sub"></div></div>
  </div>
  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi sdl-kpi-year"><div class="sdl-kpi-label"><span data-k="y_label">Od początku roku</span>: zużycie</div><div class="sdl-kpi-val"><span data-k="y_kwh">–</span> <small>kWh</small></div></div>
    <div class="sdl-kpi sdl-kpi-year"><div class="sdl-kpi-label"><span data-k="y_label2">Od początku roku</span>: starty</div><div class="sdl-kpi-val"><span data-k="y_starts">–</span></div></div>
    <div class="sdl-kpi sdl-kpi-year"><div class="sdl-kpi-label"><span data-k="y_label3">Od początku roku</span>: czas pracy</div><div class="sdl-kpi-val" data-k="y_run">–</div><div class="sdl-kpi-sub" data-k="y_run_sub"></div></div>
    <div class="sdl-kpi sdl-kpi-year"><div class="sdl-kpi-label"><span data-k="y_label4">Od początku roku</span>: starty na dobę</div><div class="sdl-kpi-val"><span data-k="y_starts_avg">–</span> <small>/ dobę</small></div><div class="sdl-kpi-sub">średnia dobowa</div></div>
    <?php $SCk = sdl_scop_est(sdl_cop_data()); $sy = (int) wp_date('Y'); if ((int) wp_date('n') < 9) $sy--; ?>
    <a class="sdl-kpi sdl-kpi-link" href="#scop" onclick="if(window.sdlGoTo){sdlGoTo('scop');return false}" style="border-top-color:#facc15;text-decoration:none;color:inherit" title="SCOP – średnia sprawność pompy w całym sezonie grzewczym: ciepło ÷ prąd. Prognoza z naszych cykli bufora i temperatur sezonu; kliknij, aby zobaczyć wyliczenie."><div class="sdl-kpi-label">SCOP – sezon <?php echo $sy . '/' . substr($sy + 1, 2); ?></div><div class="sdl-kpi-val" style="color:#facc15"><?php echo $SCk ? '≈ ' . sdl_num($SCk['est']['all'], 1) : '–'; ?></div><div class="sdl-kpi-sub"><?php echo $SCk ? 'prognoza · zmierzone od ' . esc_html(wp_date('j.m', $SCk['from'], sdl_tz())) . ': ' . sdl_num($SCk['spf'], 2) : 'zbieramy dane'; ?></div></a>
  </div>

  <hr class="sdl-hr">
  <div class="sdl-mode" aria-label="Tryb pracy i harmonogram pompy ciepła">
    <div class="sdl-mode-item" title="Co pompa robi w tej chwili (odczyt z pompy co 5 minut)."><div class="sdl-kpi-label">Teraz</div><div class="sdl-mode-val" data-k="mode_now">–</div></div>
    <div class="sdl-mode-item" title="Tryb ustawiony w pompie: Ogrzewanie = tylko maty (CO), Auto = maty i ciepła woda (CO + CWU)."><div class="sdl-kpi-label">Tryb pompy</div><div class="sdl-mode-val" data-k="mode_sel">–</div></div>
    <div class="sdl-mode-item" title="Częstotliwość pracy sprężarki inwerterowej: im wyższa, tym większa moc grzewcza (i pobór prądu). 0 Hz = sprężarka stoi."><div class="sdl-kpi-label">Sprężarka</div><div class="sdl-mode-val"><span data-k="hz">–</span> <small>Hz</small></div></div>
    <div class="sdl-mode-item sdl-mode-wide" title="Harmonogram w Home Assistant przełącza tryb pompy o stałych godzinach – CWU grzejemy raz na dobę, wieczorem."><div class="sdl-kpi-label">Harmonogram</div><div class="sdl-mode-val" data-k="sched">–</div><div class="sdl-kpi-sub" data-k="sched_sub"></div></div>
  </div>
  <hr class="sdl-hr">

  <div class="sdl-row">
    <div class="sdl-card sdl-tank-card">
      <svg class="sdl-tank" viewBox="0 0 380 560" role="img" aria-label="<?php echo esc_attr($a['tank']); ?> – przekrój: wężownica CWU u góry, wężownica mat kapilarnych pod środkiem, temperatury warstw wody">
  <defs>
    <linearGradient id="sdl-water-<?php echo esc_attr($a['device']); ?>" x1="0" y1="0" x2="0" y2="1">
      <stop data-stop="noel_top" offset="0.08" stop-color="#ef4444"/><stop data-stop="noel_mid" offset="0.5" stop-color="#f97316"/><stop data-stop="noel_bot" offset="0.92" stop-color="#3b82f6"/>
    </linearGradient>
    <linearGradient id="sdl-shell-<?php echo esc_attr($a['device']); ?>" x1="0" y1="0" x2="1" y2="0">
      <stop offset="0" stop-color="#b9c0c9"/><stop offset=".22" stop-color="#e9ecef"/><stop offset=".55" stop-color="#ffffff"/><stop offset="1" stop-color="#f1f3f5"/>
    </linearGradient>
    <linearGradient id="sdl-stripe-<?php echo esc_attr($a['device']); ?>" x1="0" y1="0" x2="1" y2="0">
      <stop offset="0" stop-color="#f07a2c"/><stop offset="1" stop-color="#e8661a"/>
    </linearGradient>
    <linearGradient id="sdl-cu-<?php echo esc_attr($a['device']); ?>" x1="0" y1="0" x2="1" y2="0">
      <stop offset="0" stop-color="#8a3d14"/><stop offset=".3" stop-color="#e9935a"/><stop offset=".55" stop-color="#ffc79a"/><stop offset=".8" stop-color="#c8662d"/><stop offset="1" stop-color="#7a3512"/>
    </linearGradient>
    <pattern id="sdl-ins-<?php echo esc_attr($a['device']); ?>" width="6" height="6" patternUnits="userSpaceOnUse"><rect width="6" height="6" fill="#d9dde2"/><circle cx="2" cy="2" r=".9" fill="#b3b9c1"/><circle cx="5" cy="4.6" r=".7" fill="#c4c9cf"/></pattern>
    <clipPath id="sdl-water-clip-<?php echo esc_attr($a['device']); ?>"><path d="M180 72 H246 a16 16 0 0 1 16 16 V478 H180 Z"/></clipPath>
  </defs>

  <text x="190" y="24" text-anchor="middle" class="sdl-tank-title"><?php echo esc_html($a['tank']); ?> · przekrój</text>

  <!-- rury: lewa strona = pompa ciepła (woda grzewcza w zbiorniku) -->
  <path class="sdl-pipe sdl-hot" d="M8 190 H100"/>
  <path class="sdl-pipe sdl-cold" d="M100 462 H8"/>
  <text x="8" y="178" class="sdl-ts">zasilanie z PC</text><text x="8" y="208" class="sdl-tv"><tspan data-t="supply">–</tspan> °C</text>
  <text x="8" y="482" class="sdl-ts">powrót do PC</text>

  <!-- rury: prawa strona = wężownice -->
  <path class="sdl-pipe sdl-hot sdl-thin" d="M260 92 H372"/>
  <path class="sdl-pipe sdl-cold sdl-thin" d="M372 232 H260"/>
  <path class="sdl-pipe sdl-warm sdl-thin" d="M262 292 H372"/>
  <path class="sdl-pipe sdl-cold sdl-thin" d="M372 352 H262"/>
  <text x="372" y="82" text-anchor="end" class="sdl-ts">ciepła woda (CWU)</text>
  <text x="372" y="250" text-anchor="end" class="sdl-ts">zimna woda</text>
  <text x="372" y="282" text-anchor="end" class="sdl-ts">maty – zasilanie</text>
  <text x="372" y="370" text-anchor="end" class="sdl-ts">maty – powrót</text>

  <!-- cień i nóżki -->
  <ellipse cx="180" cy="512" rx="112" ry="10" fill="#0d141a" opacity=".55"/>
  <rect x="112" y="494" width="12" height="14" rx="2" fill="#4b5563"/><rect x="236" y="494" width="12" height="14" rx="2" fill="#4b5563"/>

  <!-- lewa połowa: widok z zewnątrz -->
  <path d="M116 50 H180 V500 H116 a16 16 0 0 1 -16 -16 V66 a16 16 0 0 1 16 -16 Z" fill="url(#sdl-shell-<?php echo esc_attr($a['device']); ?>) #f4f6f8"/>
  <rect x="158" y="50" width="22" height="450" fill="url(#sdl-stripe-<?php echo esc_attr($a['device']); ?>) #ee7024"/>
  <g class="sdl-gauge"><circle cx="169" cy="96" r="9"/><path d="M169 96 L174 91"/></g>
  <g class="sdl-gauge"><circle cx="169" cy="458" r="9"/><path d="M169 458 L164 453"/></g>

  <!-- prawa połowa: przekrój -->
  <path d="M180 50 H244 a16 16 0 0 1 16 16 V484 a16 16 0 0 1 -16 16 H180 Z" fill="url(#sdl-ins-<?php echo esc_attr($a['device']); ?>) #d9dde2"/>
  <path d="M180 72 H246 a16 16 0 0 1 16 16 V478 H180 Z" fill="url(#sdl-water-<?php echo esc_attr($a['device']); ?>) #f97316"/>
  <g clip-path="url(#sdl-water-clip-<?php echo esc_attr($a['device']); ?>)" stroke="url(#sdl-cu-<?php echo esc_attr($a['device']); ?>) #d07a45" fill="none" stroke-linecap="round">
    <g class="sdl-coil"><path d="M184 92 Q223.0 99 262 91"/><path d="M184 102 Q223.0 109 262 101"/><path d="M184 112 Q223.0 119 262 111"/><path d="M184 122 Q223.0 129 262 121"/><path d="M184 132 Q223.0 139 262 131"/><path d="M184 142 Q223.0 149 262 141"/><path d="M184 152 Q223.0 159 262 151"/><path d="M184 162 Q223.0 169 262 161"/><path d="M184 172 Q223.0 179 262 171"/><path d="M184 182 Q223.0 189 262 181"/><path d="M184 192 Q223.0 199 262 191"/><path d="M184 202 Q223.0 209 262 201"/><path d="M184 212 Q223.0 219 262 211"/><path d="M184 222 Q223.0 229 262 221"/><path d="M184 232 Q223.0 239 262 231"/></g>
    <g class="sdl-coil"><path d="M192 292 Q222.0 299 252 291"/><path d="M192 302 Q222.0 309 252 301"/><path d="M192 312 Q222.0 319 252 311"/><path d="M192 322 Q222.0 329 252 321"/><path d="M192 332 Q222.0 339 252 331"/><path d="M192 342 Q222.0 349 252 341"/><path d="M192 352 Q222.0 359 252 351"/></g>
  </g>
  <path d="M180 50 V500" stroke="#ffffff" stroke-width="2"/>
  <path d="M180 72 H246 a16 16 0 0 1 16 16 V478 H180" fill="none" stroke="#6b7280" stroke-width="1.5"/>

  <!-- etykiety wężownic -->
  <path class="sdl-callout" d="M228 160 H296"/>
  <text x="300" y="158" class="sdl-cl">wężownica</text><text x="300" y="174" class="sdl-cl">CWU</text>
  <path class="sdl-callout" d="M224 314 H296"/>
  <text x="300" y="312" class="sdl-cl">wężownica</text><text x="300" y="328" class="sdl-cl">mat</text>

  <!-- czujniki temperatury (w wodzie, na linii przekroju) -->
  <g class="sdl-sensor"><circle cx="180" cy="122" r="5"/><path d="M175 122 H156"/></g>
  <g class="sdl-sensor"><circle cx="180" cy="275" r="5"/><path d="M175 275 H156"/></g>
  <g class="sdl-sensor"><circle cx="180" cy="430" r="5"/><path d="M175 430 H156"/></g>
  <g class="sdl-chip"><rect x="76" y="108" width="80" height="28" rx="14"/><text x="116" y="127" text-anchor="middle"><tspan data-t="noel_top">–</tspan> °C</text></g>
  <g class="sdl-chip"><rect x="76" y="261" width="80" height="28" rx="14"/><text x="116" y="280" text-anchor="middle"><tspan data-t="noel_mid">–</tspan> °C</text></g>
  <g class="sdl-chip"><rect x="76" y="416" width="80" height="28" rx="14"/><text x="116" y="435" text-anchor="middle"><tspan data-t="noel_bot">–</tspan> °C</text></g>
  <text x="116" y="102" text-anchor="middle" class="sdl-cs">góra</text>
  <text x="116" y="255" text-anchor="middle" class="sdl-cs">środek</text>
  <text x="116" y="410" text-anchor="middle" class="sdl-cs">dół</text>
</svg>
    </div>
    <div class="sdl-card sdl-chart-card">
      <div class="sdl-head">
        <h3>Moc pompy ciepła</h3>
        <div class="sdl-range" role="group" aria-label="Zakres czasu">
          <button type="button" data-range="24h" class="on">24 h</button><button type="button" data-range="7d">7 dni</button><button type="button" data-range="30d">30 dni</button>
        </div>
      </div>
      <div class="sdl-canvas"><canvas data-chart="power" role="img" aria-label="Wykres mocy pompy ciepła"></canvas></div>
    </div>
  </div>

  <div class="sdl-card">
    <div class="sdl-head"><h3>Temperatury w buforze</h3></div>
    <div class="sdl-legend">
      <span><i style="background:#ef4444"></i>Góra</span><span><i style="background:#f97316"></i>Środek</span><span><i style="background:#3b82f6"></i>Dół</span><span><i class="dash"></i>Zasilanie z PC</span>
    </div>
    <div class="sdl-canvas"><canvas data-chart="temps" role="img" aria-label="Wykres temperatur w buforze NOEL"></canvas></div>
  </div>

  <div class="sdl-card">
    <div class="sdl-head"><h3>Dobowe zużycie energii – ostatnie 30 dni</h3></div>
    <div class="sdl-canvas"><canvas data-chart="daily" role="img" aria-label="Dobowe zużycie energii pompy ciepła z ostatnich 30 dni"></canvas></div>
    <h3 class="sdl-subh">Zużycie na każdy stopień różnicy temperatur <small>(kWh/°C)</small></h3>
    <div class="sdl-canvas sdl-canvas-sm"><canvas data-chart="dailykd" role="img" aria-label="Zużycie energii pompy ciepła w kWh na stopień różnicy między 20 °C w domu a średnią temperaturą zewnętrzną, doby ze średnią do 12 °C"></canvas></div>
    <p class="sdl-note"><span data-kd-note></span>Dzielimy zużycie doby przez różnicę między 20 °C w domu a średnią temperaturą na zewnątrz – tylko w doby ze średnią do 12 °C, gdy dom faktycznie trzeba ogrzewać. Dzięki temu chłodne i ciepłe dni da się uczciwie porównać: im niżej, tym mniej prądu na każdy stopień mrozu. Wartość obejmuje też ciepłą wodę (CWU).</p>
    <div class="sdl-legend sdl-legend-temp"><span><i style="background:#f97316"></i>Temperatura zewnętrzna – maks. w ciągu dnia</span><span><i style="background:#3b82f6"></i>min. w ciągu dnia</span></div>
    <div class="sdl-canvas sdl-canvas-sm"><canvas data-chart="dailytemp" role="img" aria-label="Najniższa, średnia i najwyższa temperatura zewnętrzna w kolejnych dniach"></canvas></div>
    <p class="sdl-note">Pomarańczowy – ogrzewanie domu (CO), niebieski – podgrzewanie ciepłej wody (CWU); podział liczymy od 22.11.2026. Po najechaniu na słupek widać zużycie oraz najniższą i najwyższą temperaturę zewnętrzną z tego dnia.</p>
  </div>
  <?php echo sdl_rotate_hint(); echo sdl_sr_block(sdl_summary_heiko($a['device'])); echo sdl_dataset_ld('Pompa ciepła Heiko Thermal 15 kW – dane na żywo', 'Moc, zużycie energii (z podziałem na ogrzewanie CO i ciepłą wodę CWU), temperatury bufora NOEL 625 l, starty i odszraniania pompy ciepła powietrze–woda w domu z kontenerów pod Poznaniem. Odczyty co 5 minut.', ['moc [W]', 'zużycie energii [kWh]', 'zużycie CO i CWU [kWh]', 'temperatura zewnętrzna [°C]', 'temperatury bufora [°C]', 'starty sprężarki', 'odszraniania', 'energia w czuwaniu [kWh]']); ?>
  <?php echo sdl_footer_note(); ?>
</div>
<?php
    return ob_get_clean();
});

/* ---------- strona zbiorcza: [sdl_dom heiko="/heiko/"] ---------- */

function sdl_dom_kpi($label, $key, $unit, $sub = '', $accent = '#f97316') {
    return '<div class="sdl-kpi" style="border-top-color:' . esc_attr($accent) . '"><div class="sdl-kpi-label">' . esc_html($label) . '</div>'
        . '<div class="sdl-kpi-val"><span data-d="' . esc_attr($key) . '">–</span> <small>' . esc_html($unit) . '</small></div>'
        . ($sub !== '' ? '<div class="sdl-kpi-sub">' . $sub . '</div>' : '') . '</div>';
}

function sdl_heiko_mode_txt() {
    $v = sdl_now_latest('heiko')['values'];
    if (!isset($v['mode'])) return '–';
    return [0 => 'postój', 1 => 'grzanie CWU', 2 => 'ogrzewanie (CO)'][(int) round($v['mode'])] ?? '–';
}
function sdl_heiko_sched_txt() {
    $v = sdl_now_latest('heiko')['values'];
    if (!isset($v['sched_on'])) return '–';
    if (!$v['sched_on']) return 'wyłączony';
    $hm = function ($m) { $m = (int) round($m); return intdiv($m, 60) . ':' . str_pad((string) ($m % 60), 2, '0', STR_PAD_LEFT); };
    return isset($v['auto_from'], $v['co_from']) ? 'CWU od ' . $hm($v['auto_from']) . ', CO od ' . $hm($v['co_from']) : 'włączony';
}

function sdl_dom_row($name, $nameClass, $title, $desc, $kpis, $link) {
    $k = '';
    $rows = in_array('br', $kpis, true); /* 'br' = nowy wiersz kafelków */
    foreach ($kpis as $kp) {
        if ($kp === 'br') { $k .= '</div><div class="sdl-dev-grp">'; continue; }
        $k .= '<div class="sdl-dev-kpi"' . (!empty($kp[2]) ? ' data-only="' . esc_attr($kp[2]) . '" hidden' : '') . '><p class="sdl-dev-l">' . wp_kses($kp[0], ['span' => ['data-d' => true]]) . '</p><p class="sdl-dev-v">' . $kp[1] . '</p></div>';
    }
    $btn = $link
        ? '<a class="sdl-btn" href="' . esc_url($link) . '">zobacz więcej</a>'
        : '<span class="sdl-btn sdl-btn-soon">podstrona wkrótce</span>';
    return '<article class="sdl-dev"><div class="sdl-dev-main"><p class="sdl-dev-name ' . esc_attr($nameClass) . '">' . esc_html($name) . '</p>'
        . '<h3>' . esc_html($title) . '</h3><p class="sdl-dev-desc">' . esc_html($desc) . '</p></div>'
        . ($rows ? '<div class="sdl-dev-kpis sdl-dev-rows"><div class="sdl-dev-grp">' . $k . '</div></div>' : '<div class="sdl-dev-kpis">' . $k . '</div>') . '<div class="sdl-dev-act">' . $btn . '</div></article>';
}

function sdl_v($dev, $key, $unit = '', $dec = 1) {
    $L = sdl_now_latest($dev);
    $v = $L['values'][$key] ?? null;
    return '<span data-v="' . esc_attr($dev . '.' . $key) . '" data-dec="' . (int) $dec . '">' . sdl_num($v, $dec) . '</span>' . ($unit !== '' ? ' ' . esc_html($unit) : '');
}

/* ---------- Aquilo: bieżący poziom baterii czujnika szamba ([sdl_aquilo_bateria]) ----------
   Urządzenie `aquilo`, metryka `battery` [%] – HA wysyła wyłącznie poziom baterii (nie poziomu w zbiorniku). */
add_shortcode('sdl_aquilo_bateria', function () {
    $L = sdl_now_latest('aquilo');
    $v = $L['values']['battery'] ?? null;
    if ($v === null) return '<span class="sdl-aq-bat">brak świeżego odczytu</span>';
    return '<span class="sdl-aq-bat">' . esc_html(sdl_num($v, 0)) . '&nbsp;%</span>';
});
add_shortcode('sdl_aquilo_bateria_data', function () {
    $L = sdl_now_latest('aquilo');
    if (!isset($L['values']['battery'])) return '';
    return esc_html('odczyt z ' . wp_date('d.m.Y, H:i', (int) $L['ts'], sdl_tz()));
});

add_shortcode('sdl_dom', function ($atts) {
    $a = shortcode_atts(['heiko' => '/heiko/'], $atts);
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    wp_enqueue_script('sdl-dom', SDL_URL . 'assets/sdl-dom.js', [], SDL_VER, true);
    wp_localize_script('sdl-dom', 'SDL', ['api' => esc_url_raw(rest_url('sdl/v1/'))]);
    $heiko = $a['heiko'] ? home_url($a['heiko']) : '';
    ob_start(); ?>
<div class="sdl-wrap sdl-dom" data-sdl-dom>
  <div class="sdl-status"><span class="sdl-dot"></span><span class="sdl-status-text">Ładowanie danych…</span></div>

  <h2 class="sdl-sec">Cały dom</h2>
  <div class="sdl-kpis">
    <?php
    echo sdl_dom_kpi('Moc pobierana teraz', 'dom_power', 'kW', 'L1 ' . sdl_v('dom', 'l1', 'W', 0) . ' · L2 ' . sdl_v('dom', 'l2', 'W', 0) . ' · L3 ' . sdl_v('dom', 'l3', 'W', 0));
    echo sdl_dom_kpi('Zużycie dziś', 'dom_today', 'kWh', 'z głównego licznika domu');
    echo sdl_dom_kpi('Ostatnie 30 dni', 'dom_30', 'kWh', 'w tym pompa ciepła: <span data-d="heiko_30">–</span> kWh');
    echo sdl_dom_kpi('Na zewnątrz', 'outdoor', '°C', '', '#3b82f6');
    ?>
  </div>

  <div class="sdl-card">
    <div class="sdl-head"><h3>Na co idzie prąd – dziś</h3></div>
    <div class="sdl-share" role="img" aria-label="Podział mocy pobieranej przez dom"></div>
    <div class="sdl-share-legend"></div>
    <p class="sdl-share-max" data-d="share_max" hidden></p>
    <p class="sdl-note">Zużycie energii od północy, w kWh i jako udział w zużyciu całego domu.</p>
  </div>

  <h2 class="sdl-sec">Urządzenia</h2>
  <div class="sdl-devs">
    <?php
    echo sdl_dom_row('HEIKO', 'sdl-n-heiko', 'Pompa ciepła 15 kW', 'Powietrze–woda, sterowana lokalnie z Home Assistant.',
        [['Teraz', '<span data-d="heiko_mode">' . esc_html(sdl_heiko_mode_txt()) . '</span>'], ['Sprężarka', sdl_v('heiko', 'hz', 'Hz', 0)], ['Harmonogram', '<span data-d="heiko_sched">' . esc_html(sdl_heiko_sched_txt()) . '</span>'], 'br', ['Moc teraz', sdl_v('heiko', 'power', 'W', 0)], ['Wczoraj', '<span data-d="heiko_yday">–</span> kWh'], ['Dziś: CO / CWU', '<span data-d="heiko_co">–</span> / <span data-d="heiko_cwu">–</span> kWh'], ['Starty dziś', sdl_v('heiko', 'starts', '', 0)], ['<span data-d="heiko_mcur_name">Ten miesiąc</span>', '<span data-d="heiko_mcur">–</span> kWh'], ['<span data-d="heiko_mprev_name">Poprzedni miesiąc</span>', '<span data-d="heiko_mprev">–</span> kWh'], ['Odszranianie dziś', '<span data-d="heiko_defrost">–</span>'], ['Zasilanie z PC', sdl_v('heiko', 'supply', '°C'), 'running']], $heiko);
    echo sdl_dom_row('NOEL', 'sdl-n-noel', 'Bufor 625 l z wężownicą CWU', 'Woda grzewcza z pompy, wężownica CWU i wężownica mat kapilarnych.',
        [['Góra', sdl_v('heiko', 'noel_top', '°C')], ['Środek', sdl_v('heiko', 'noel_mid', '°C')], ['Dół', sdl_v('heiko', 'noel_bot', '°C')]], home_url('/zbiornik-noel/'));
    echo sdl_dom_row('reQnet', '', 'Rekuperator entalpiczny', 'Wentylacja z odzyskiem ciepła i wilgoci.',
        [['Wymiana powietrza (nawiew / wyciąg)', sdl_v('reqnet', 'flow_in', '', 0) . ' / ' . sdl_v('reqnet', 'flow_out', 'm³/h', 0)], 'br',
         ['Czerpnia', sdl_v('reqnet', 'czerpnia', '°C')], ['Nawiew', sdl_v('reqnet', 'nawiew', '°C')], ['Wyciąg / wyrzutnia', sdl_v('reqnet', 'wyciag', '', 1) . ' / ' . sdl_v('reqnet', 'wyrzutnia', '°C')], 'br',
         ['Moc', sdl_v('reqnet', 'power', 'W', 0)], ['Dziś', '<span data-e="reqnet_today">–</span>'], ['30 dni', '<span data-e="reqnet_30">–</span>']], home_url('/reqnet/'));
    echo sdl_dom_row('Maty kapilarne', 'sdl-n-small', 'Ogrzewanie i chłodzenie sufitowe', 'Temperatury pomieszczeń z termostatów Sinum i zawór mieszający, który zasila maty wodą z wężownicy w buforze.',
        [['Salon', sdl_v('maty', 'salon', '°C')], ['Sypialnia', sdl_v('maty', 'sypialnia', '°C')], ['Łazienka', sdl_v('maty', 'lazienka', '°C')], 'br',
         ['Punkt rosy', sdl_v('maty', 'rosa', '°C')], ['Zawór: temp. zadana', sdl_v('maty', 'zawor_zadana', '°C', 0)], ['Otwarcie zaworu', sdl_v('maty', 'zawor_otwarcie', '%', 0)], 'br',
         ['Bufor przy wężownicy', sdl_v('maty', 'zawor_co', '°C')], ['Przed zaworem (z wężownicy)', sdl_v('maty', 'zawor_przed', '°C')], 'br',
         ['Zasilanie mat', sdl_v('maty', 'zawor_temp', '°C')], ['Powrót z mat', sdl_v('maty', 'zawor_powrot', '°C')], 'br',
         ['Strata wężownicy (bufor – przed zaworem)', '<span data-d="maty_loss">–</span> K'], ['Zasilanie – powrót mat', '<span data-d="maty_dt">–</span> K']], home_url('/maty-kapilarne/'));
    echo sdl_dom_row('Pompa CWU', 'sdl-n-small', 'Cyrkulacja ciepłej wody', 'Pompa cyrkulacyjna – ciepła woda od razu w kranie.',
        [['Dziś', '<span data-e="pompa_cwu_today">–</span>'], ['30 dni', '<span data-e="pompa_cwu_30">–</span>'], 'br',
         ['Czas pracy dziś', '<span data-d="cwu_run">–</span>'], ['Włączeń dziś', sdl_v('pompa_cwu', 'starts', '', 0)], 'br',
         ['Czas pracy wczoraj', '<span data-d="cwu_run_y">–</span>'], ['Włączeń wczoraj', '<span data-d="cwu_starts_y">' . sdl_num(sdl_now_latest('pompa_cwu')['starts_yday'] ?? null, 0) . '</span>']], '');
    echo sdl_dom_row('Serwer', '', 'Serwer domowy (NAS)', 'Pliki, zdjęcia i multimedia całej rodziny.',
        [['Moc teraz', sdl_v('serwer', 'power', 'W', 0)], ['Dziś', '<span data-e="serwer_today">–</span>'], ['30 dni', '<span data-e="serwer_30">–</span>']], '');
    ?>
  </div>

  <div class="sdl-card sdl-pv">
    <div class="sdl-head"><h3>Przepływ energii</h3><span class="sdl-pv-soon">po montażu fotowoltaiki</span></div>
    <div class="sdl-pv-grid">
      <div><p class="sdl-pv-t" style="color:#fbbf24">Fotowoltaika</p><p class="sdl-dev-l">9,6 kWp</p><p class="sdl-dev-v">–</p></div>
      <div><p class="sdl-pv-t" style="color:#1baf7a">Magazyn</p><p class="sdl-dev-l">20 kWh</p><p class="sdl-dev-v">–</p></div>
      <div><p class="sdl-pv-t">Dom</p><p class="sdl-dev-l">zużycie</p><p class="sdl-dev-v"><span data-d="dom_power">–</span> kW</p></div>
      <div><p class="sdl-pv-t" style="color:#60a5fa">Sieć</p><p class="sdl-dev-l">pobór / oddanie</p><p class="sdl-dev-v">–</p></div>
    </div>
    <p class="sdl-note">Tu pojawi się animowany schemat: skąd w danej chwili płynie prąd i dokąd trafia.</p>
  </div>
  <?php echo sdl_rotate_hint(); echo sdl_sr_block(sdl_summary_dom()); echo sdl_dataset_ld('Dom z kontenerów na żywo – zużycie energii i parametry urządzeń', 'Zużycie energii całego domu i urządzeń (pompa ciepła, rekuperator, pompa cyrkulacyjna CWU, serwer), temperatury pomieszczeń i parametry wentylacji w domu z kontenerów pod Poznaniem. Odczyty co 5 minut.', ['moc całego domu [W]', 'zużycie energii [kWh]', 'wymiana powietrza [m³/h]', 'temperatury pomieszczeń [°C]', 'czas pracy pompy CWU [h]']); ?>
  <?php echo sdl_footer_note(); ?>
</div>
<?php
    return ob_get_clean();
});

/* ---------- szronienie parownika: punkt rosy, punkt szronu, woda w powietrzu (wzory Magnusa) ---------- */
function sdl_frost($t, $rh, $tp = null, $running = true) {
    if (!is_numeric($t) || !is_numeric($rh) || $rh <= 0) return null;
    $t = (float) $t; $rh = min(100.0, (float) $rh);
    $es = function ($x) { return 6.112 * exp(17.62 * $x / (243.12 + $x)); };   /* nad wodą, hPa */
    $ei = function ($x) { return 6.112 * exp(22.46 * $x / (272.62 + $x)); };   /* nad lodem, hPa */
    $e = $rh / 100 * $es($t);
    $l = log($e / 6.112);
    $ah = function ($p, $x) { return 216.7 * $p / (273.15 + $x); };           /* g/m³ */
    $est = !is_numeric($tp) || !$running;   /* sprężarka stoi: parownik ma temperaturę otoczenia, liczymy dla pracy */
    $ts = $est ? $t - 7 : (float) $tp;                                          /* bez odczytu: parownik ok. 7 K zimniejszy */
    $sat = $ah($ts < 0 ? $ei($ts) : $es($ts), $ts);
    $air = $ah($e, $t);
    $pot = $ts < 0 ? max(0, $air - $sat) : 0;
    return ['t' => $t, 'rh' => $rh, 'dew' => 243.12 * $l / (17.62 - $l), 'frost' => 272.62 * $l / (22.46 - $l),
            'ah' => $air, 'ts' => $ts, 'est' => $est, 'pot' => $pot];
}

function sdl_frost_level($pot) {
    if ($pot < 0.3) return 'minimalny';
    if ($pot < 1) return 'mały';
    if ($pot < 2) return 'umiarkowany';
    return 'duży';
}

function sdl_frost_story($f) {
    if (!$f) return 'Czekam na odczyt temperatury i wilgotności powietrza zewnętrznego.';
    $sg = function ($v) { return ($v > 0.05 ? '+' : ($v < -0.05 ? '−' : '')) . sdl_num(abs($v)); };
    $s = 'Na zewnątrz jest ' . $sg($f['t']) . ' °C przy wilgotności ' . sdl_num($f['rh'], 0) . ' %. W każdym metrze sześciennym powietrza jest '
       . sdl_num($f['ah']) . ' g wody. Punkt rosy wypada przy ' . $sg($f['dew']) . ' °C, a punkt szronu przy ' . $sg($f['frost']) . ' °C – '
       . 'każda powierzchnia zimniejsza od tej temperatury zbiera z powietrza lód. ';
    $s .= ($f['est'] ? 'Sprężarka teraz stoi. Gdy pracuje, parownik jest zwykle ok. 7 K zimniejszy od powietrza, czyli ma ok. ' . $sg($f['ts']) . ' °C. '
                     : 'Parownik ma teraz ' . $sg($f['ts']) . ' °C. ');
    if ($f['pot'] < 0.05) {
        $s .= $f['ts'] >= 0 ? 'Jest cieplejszy niż 0 °C, więc szron się nie tworzy – wilgoć najwyżej skrapla się i spływa.'
                            : 'Mimo mrozu na lamelach nie ma z czego osiąść lodu – powietrze jest tak suche, że parownik nie schodzi poniżej jego punktu szronu.';
    } else {
        $s .= 'Z każdego metra sześciennego przepływającego powietrza może na nim osiąść do ' . sdl_num($f['pot']) . ' g lodu – potencjał szronienia jest '
            . sdl_frost_level($f['pot']) . '. ';
        $s .= $f['pot'] >= 1 ? 'Wentylator przetłacza tysiące metrów sześciennych na godzinę, więc lamele zarastają szybko i pompa musi się często odszraniać.'
                             : 'Lód przybywa powoli, więc odszraniania powinny być rzadkie.';
    }
    $s .= ' Najgorsze dla pompy są temperatury w okolicy zera przy dużej wilgotności: ciepłe powietrze niesie dużo wody. W siarczysty mróz powietrze jest suche i szronu przybywa kilka razy wolniej.';
    return $s;
}

/* ---------- bilans cieplny domu: [sdl_bilans] na stronie /projekt ----------
   Liczby z obliczeń OZC (PN-EN 12831, -18 °C) + porównanie sezonów z liczników: zużycie prądu pompy na dobę
   w funkcji średniej temperatury zewnętrznej (prosta regresja dla dni do 14 °C). */
function sdl_ozc() {
    return [
        'load_kw' => 3.6, 'load_wm2' => 34, 'heat_kwh' => 6042, 'heat_kwhm2' => 57, 'area' => 105.7,
        'load_thick_kw' => 3.4, 'garage_kw' => 3.2, 'garage_kwh' => 3909, 'pump_kw' => 15,
        'split' => [['Podłoga na gruncie', 27.2, '#f97316'], ['Wentylacja', 23.4, '#3b82f6'], ['Okna', 19.7, '#60a5fa'],
                    ['Ściany zewnętrzne', 16.3, '#94a3b8'], ['Dach', 10.5, '#64748b'], ['Drzwi', 2.8, '#475569']],
    ];
}

function sdl_season_of($d) { $y = (int) substr($d, 0, 4); $m = (int) substr($d, 5, 2); return $m >= 8 ? $y . '/' . substr($y + 1, 2) : ($y - 1) . '/' . substr($y, 2); }

function sdl_fit_seasons($by) {
    $fits = [];
    foreach ($by as $se => $xy) {
        $n = count($xy); if ($n < 10) continue;
        $mx = array_sum(array_column($xy, 0)) / $n; $my = array_sum(array_column($xy, 1)) / $n;
        $sxx = 0; $sxy = 0; foreach ($xy as [$x, $y]) { $sxx += ($x - $mx) ** 2; $sxy += ($x - $mx) * ($y - $my); }
        if ($sxx <= 0) continue;
        $b = $sxy / $sxx; $a = $my - $b * $mx;
        $fits[$se] = ['a' => round($a, 3), 'b' => round($b, 3), 'n' => $n, 'tmin' => round(min(array_column($xy, 0)), 1), 'tmax' => round(max(array_column($xy, 0)), 1), 'tmean' => round($mx, 1)];
    }
    ksort($fits);
    $cmp = null; $keys = array_keys($fits);
    if (count($keys) >= 2) {
        $new = $fits[end($keys)]; $old = $fits[$keys[count($keys) - 2]];
        $t = $new['tmean'];
        $yo = $old['a'] + $old['b'] * $t; $yn = $new['a'] + $new['b'] * $t;
        if ($yo > 0) $cmp = ['old' => $keys[count($keys) - 2], 'new' => end($keys), 't' => $t, 'old_v' => round($yo, 1), 'new_v' => round($yn, 1), 'diff' => round($yn - $yo, 1), 'pct' => round(($yn - $yo) / $yo * 100)];
    }
    return [(object) $fits, $cmp];
}

function sdl_seasons() {
    return sdl_cached('seasons2', function () {
        $today = (new DateTime('now', sdl_tz()))->format('Y-m-d');
        $pts = []; $mpts = []; $by = []; $mby = [];
        foreach (sdl_heiko_days('2025-08-01') as $d => $v) {
            if ($d >= $today || !isset($v['tout'])) continue;
            $se = sdl_season_of($d);
            if (isset($v['kwh'])) { $pts[] = [$d, round($v['tout'], 1), round($v['kwh'], 2), $se]; if ($v['tout'] <= 14) $by[$se][] = [$v['tout'], $v['kwh']]; }
            if (isset($v['mat']) && $v['tout'] <= 12 && $v['mat'] > 20) { $mpts[] = [$d, round($v['tout'], 1), round($v['mat'], 1), $se]; $mby[$se][] = [$v['tout'], $v['mat']]; }
        }
        [$fits, $cmp] = sdl_fit_seasons($by);
        [$mfits, $mcmp] = sdl_fit_seasons($mby);
        if ($cmp) { $cmp['kwh_old'] = $cmp['old_v']; $cmp['kwh_new'] = $cmp['new_v']; }
        return ['points' => $pts, 'fits' => $fits, 'compare' => $cmp, 'mat_points' => $mpts, 'mat_fits' => $mfits, 'mat_compare' => $mcmp];
    }, 600);
}

add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/seasons', ['methods' => 'GET', 'callback' => function () { return sdl_seasons(); }, 'permission_callback' => '__return_true']);
});

/* „Czy 3,6 kW to realne?” – szacunek straty domu z wczorajszego zużycia prądu na ogrzewanie (CO) i średniej temperatury.
   COP przyjęty orientacyjnie (brak ciepłomierza), dlatego wynik podajemy jako przybliżenie. */
function sdl_reality_check() {
    return sdl_cached('reality1', function () {
        $tz = sdl_tz();
        $co = sdl_now_daily('heiko', 'energy_co', 10);
        $days = sdl_heiko_days((new DateTime('-12 days', $tz))->format('Y-m-d'));
        $today = (new DateTime('now', $tz))->format('Y-m-d');
        $cos = []; foreach ((array) $co as $r) $cos[$r[0]] = $r[1];
        krsort($days);
        foreach ($days as $d => $v) {
            if ($d >= $today || !isset($cos[$d], $v['tout']) || $v['tout'] > 8 || $cos[$d] < 3) continue;
            $cop = 3.0; $tin = 20;
            $pel = $cos[$d] / 24; $heat = $pel * $cop; $dt = $tin - $v['tout'];
            return ['day' => $d, 'tout' => round($v['tout'], 1), 'co_kwh' => round($cos[$d], 1), 'pel' => round($pel, 2), 'cop' => $cop,
                    'heat' => round($heat, 1), 'dt' => round($dt), 'at18' => round($heat / $dt * 38, 1)];
        }
        return null;
    }, 1800);
}

function sdl_donut($split) {
    $r = 70; $c = 2 * M_PI * $r; $off = 0; $seg = '';
    foreach ($split as [$label, $pct, $col]) {
        $len = $c * $pct / 100;
        $seg .= sprintf('<circle r="%d" cx="90" cy="90" fill="none" stroke="%s" stroke-width="28" stroke-dasharray="%.2f %.2f" stroke-dashoffset="%.2f" transform="rotate(-90 90 90)"><title>%s: %s%%</title></circle>',
            $r, $col, $len, $c - $len, -$off, esc_attr($label), sdl_num($pct));
        $off += $len;
    }
    return '<svg class="sdl-donut" viewBox="0 0 180 180" role="img" aria-label="Struktura strat ciepła">' . $seg . '<text x="90" y="86" text-anchor="middle" class="sdl-donut-big">27%</text><text x="90" y="106" text-anchor="middle" class="sdl-donut-small">przez podłogę</text></svg>';
}

add_shortcode('sdl_bilans', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl-bilans', SDL_URL . 'assets/sdl-bilans.js', ['chartjs'], SDL_VER, true);
    wp_localize_script('sdl-bilans', 'SDL', ['api' => esc_url_raw(rest_url('sdl/v1/'))]);
    $o = sdl_ozc(); $S = sdl_seasons(); $c = $S['compare'];
    $legend = '';
    foreach ($o['split'] as [$l, $p, $col]) $legend .= '<li><span style="background:' . $col . '"></span>' . esc_html($l) . ' <b>' . sdl_num($p) . '%</b></li>';
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans">
  <h3 class="sdl-bil-h">Ile ciepła potrzebuje ten dom</h3>
  <p>Przed budową policzyliśmy straty ciepła zgodnie z normą (obliczenia OZC dla mroźnego dnia: −18 °C na zewnątrz, 20 °C w środku). W rzeczywistości ocieplenie jest nawet lepsze niż w obliczeniach – pianą wypełniliśmy przetłoczenia ścian na płasko.</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Moc potrzebna przy −18 °C</div><div class="sdl-kpi-val"><?php echo sdl_num($o['load_kw']); ?> <small>kW</small></div><div class="sdl-kpi-sub"><?php echo (int) $o['load_wm2']; ?> W na m² podłogi</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Ciepło na ogrzewanie w roku</div><div class="sdl-kpi-val"><?php echo number_format($o['heat_kwh'], 0, ',', ' '); ?> <small>kWh</small></div><div class="sdl-kpi-sub"><?php echo (int) $o['heat_kwhm2']; ?> kWh na m² (sezon standardowy)</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Zainstalowana pompa ciepła</div><div class="sdl-kpi-val"><?php echo (int) $o['pump_kw']; ?> <small>kW</small></div><div class="sdl-kpi-sub">ok. 4 × więcej niż strata ciepła</div></div>
  </div>
  <p>Dlaczego aż tyle? Pompa trafiła do nas „rzutem na taśmę”: ostatnia sztuka z wyprzedaży, w cenie tak niskiej, że zbrodnią byłoby nie skorzystać (<a href="https://youtu.be/XT13_MKPdKc" target="_blank" rel="noopener">zobacz film „Pompa ciepła za 2999 zł??”</a>). Do tego w drugim etapie dojdzie garaż z kolejnych czterech kontenerów (według obliczeń kolejne <?php echo sdl_num($o['garage_kw']); ?> kW). Duża pompa w małym domu zwykle włącza się i wyłącza co chwilę – u nas tak się nie dzieje, bo pracuje na bufor 625 l i startuje średnio kilka razy na dobę. <a href="/heiko/">Zobacz, jak pracuje na żywo →</a></p>

  <h3 class="sdl-bil-h">Czy 3,6 kW przy −18 °C to w ogóle możliwe?</h3>
  <?php $R = sdl_reality_check(); ?>
  <p>Brzmi nieprawdopodobnie mało – ale trzeba odróżnić prąd od ciepła. Pompa ciepła z 1 kWh prądu daje kilka kWh ciepła, bo resztę pobiera z powietrza. Ile dokładnie, zależy od temperatury na zewnątrz i temperatury wody: przy wodzie ok. 30 °C do mat sufitowych i lekkim mrozie to mniej więcej 3 kWh ciepła z 1 kWh prądu.</p>
  <?php if ($R) { $dl = wp_date('j.m', strtotime($R['day'] . ' 12:00'), $tz = sdl_tz()); ?>
  <p class="sdl-bil-calc">Policzmy na prawdziwych danych. <b><?php echo esc_html($dl); ?></b> średnio na zewnątrz było <b><?php echo sdl_num($R['tout']); ?> °C</b>, a pompa zużyła na samo ogrzewanie (bez ciepłej wody) <b><?php echo sdl_num($R['co_kwh']); ?> kWh prądu</b> – średnio <?php echo sdl_num($R['pel'], 2); ?> kW. Razy ok. <?php echo sdl_num($R['cop'], 0); ?> to <b>ok. <?php echo sdl_num($R['heat']); ?> kW ciepła</b> przy różnicy <?php echo (int) $R['dt']; ?> stopni między środkiem a zewnątrz. Przy −18 °C ta różnica wynosi 38 stopni, więc wychodzi <b>ok. <?php echo sdl_num($R['at18']); ?> kW</b>.</p>
  <?php } ?>
  <p><?php
    $verdict = !$R ? 'Z pomiarów zimowych wychodzi strata tego samego rzędu co w obliczeniach – nie kilka razy większa.'
      : ($R['at18'] > 3.9 ? 'Rzeczywista strata wychodzi więc trochę większa niż 3,6 kW z obliczeń, ale tego samego rzędu – nie kilka razy większa.'
      : ($R['at18'] >= 3.2 ? 'To praktycznie tyle, ile wyszło z obliczeń.' : 'To nawet mniej niż w obliczeniach – ale pamiętajmy, że COP przyjęliśmy szacunkowo.'));
    echo esc_html($verdict); ?> Na wynik wpływa kilka rzeczy: w górę – energia zużywana na odszranianie, straty bufora i wężownicy (woda z wężownicy jest o kilka stopni chłodniejsza niż w zbiorniku) i to, że obliczenia zakładają idealne wykonanie; w dół – domownicy i urządzenia, które oddają ciepło, więc część strat pokrywają oni, a nie pompa.</p>
  <h3 class="sdl-bil-h">Sprawdzian z czasów grzałek: 3,4 kW</h3>
  <p>Najprościej stratę domu widać na grzałkach elektrycznych – grzałka zamienia 1 kWh prądu dokładnie w 1 kWh ciepła, więc nie trzeba zgadywać żadnego COP. A do 25 grudnia 2025 nasz dom grzały właśnie grzałki w buforze.</p>
  <p class="sdl-bil-calc">W najzimniejsze dni przed Wigilią 2025 (ok. −10 °C) same grzałki zużyły do <b>92 kWh na dobę</b>. W sierpniu, bez ogrzewania, ciepła woda brała średnio ok. 9,5 kWh na dobę. Zostaje <b>92 − 10 = 82 kWh</b> na ogrzewanie, czyli przez 24 godziny <b>ok. 3,4 kW</b> – to zmierzona licznikiem strata domu przy −10 °C. <?php echo sdl_yt('rKTyAxtBmX8', 1358, 'liczę to w filmie'); ?></p>
  <p>Według obliczeń przy −10 °C powinno to być ok. 2,8 kW (3,6 kW przy −18 °C, przeliczone na mniejszą różnicę temperatur). Wyszło ok. 20% więcej – mniej więcej tyle, ile szacuję straty przez wychłodzoną podłogę, zanim powstał murek (25–30%, <?php echo sdl_yt('CftcsQWNF08', 872, 'mówię o tym tutaj'); ?>). Jedno i drugie to wciąż ten sam rząd wielkości: kilka kilowatów, a nie kilkanaście.</p>
  <p>Kolejne sprawdziany: ciepłomierz na wyjściu z pompy pokaże prawdziwy COP zamiast przyjętego „ok. 3”, a pełne dane dobowe z grzałek ze sterownika bufora dołączymy do wykresów, gdy tylko go podłączymy. Porównanie grzałek z pompą krok po kroku jest na <a href="/heiko/">stronie pompy ciepła</a>.</p>

  <h3 class="sdl-bil-h">Drugi sprawdzian: doba z pompą ciepła (27.11.2026)</h3>
  <p class="sdl-bil-calc">Średnio −1,0 °C na zewnątrz. Według OZC dom potrzebuje wtedy 3,6 kW × 21/38 ≈ <b>2,0 kW, czyli ok. 48 kWh ciepła na dobę</b>. Pompa zużyła 22,8 kWh prądu; po odjęciu ok. 4,3 kWh na ciepłą wodę zostaje ok. 18,5 kWh na ogrzewanie. Przy COP ok. 2,65 (zmierzonym metodą bufora) to <b>ok. 49 kWh ciepła</b> – praktycznie dokładnie tyle, ile przewiduje projekt.</p>
  <p>Zimą 2025, na grzałkach i przed murkiem, instalacja musiała dawać o ok. 20% więcej, niż wynikało z obliczeń. Teraz – z murkiem – trafia w OZC. To dwa niezależne pomiary (licznik grzałek, w których nie ma żadnego COP, i bilans bufora pompy), a razem mówią to samo: obliczenia były dobre, a nadwyżkę zjadała wychłodzona podłoga. Uczciwe zastrzeżenie: w obu przypadkach dom dostaje dodatkowo ciepło od ludzi i ok. 12 kWh prądu na dobę z pozostałych urządzeń, więc jego całkowita strata jest wyższa niż samo ciepło z instalacji – ale porównanie „przed i po” jest liczone tak samo.</p>

  <h4 class="sdl-bil-h">Ile dał murek?</h4>
  <p>Łatwo tu o pomyłkę: 20% to nie „20% z 27% strat przez podłogę”, tylko 20% <b>całego</b> zapotrzebowania na ogrzewanie. OZC od początku zakłada podłogę nad zamkniętą przestrzenią pod domem – czyli taką, jaką mamy dopiero z murkiem. Przyjmijmy zapotrzebowanie z OZC za 100:</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col"></th><th scope="col">Bez murku (zima 2025)</th><th scope="col">Z murkiem (teraz)</th><th scope="col">OZC</th></tr></thead>
    <tbody>
      <tr><td>Całe zapotrzebowanie na ogrzewanie</td><td><b>ok. 120</b></td><td><b>ok. 100</b></td><td>100</td></tr>
      <tr><td>z tego podłoga</td><td>ok. 47</td><td>ok. 27</td><td>27</td></tr>
      <tr><td>reszta (ściany, okna, dach, wentylacja)</td><td>ok. 73</td><td>ok. 73</td><td>73</td></tr>
    </tbody>
  </table></div>
  <p>Bez murku pod kontenerami hulał wiatr i podłoga traciła prawie dwa razy więcej, niż zakłada projekt. Murek zamknął tę przestrzeń i podłoga wróciła do wartości z obliczeń. W efekcie <b>całe ogrzewanie spadło o ok. 17–20%</b>, a <b>same straty przez podłogę o ok. 40%</b> – bardzo dużo jak na ścianę z bloczków. To na razie wynik z dwóch porównanych dób (z dokładnością pomiaru COP ±10–15%); pewniejszą liczbę da sezon na wykresie „zima przed i po murku” niżej.</p>

  <h3 class="sdl-bil-h">Gdzie ucieka ciepło</h3>
  <div class="sdl-bil-split">
    <div><?php echo sdl_donut($o['split']); ?><ul class="sdl-legend"><?php echo $legend; ?></ul></div>
    <div>
      <p>Według obliczeń najwięcej ciepła – ponad jedna czwarta – ucieka przez podłogę. Sama stal ścian, której wszyscy się boją w domach z kontenerów, wcale nie jest największym problemem.</p>
      <p>Obliczenia zakładają podłogę szczelnie przylegającą do gruntu. Pierwszej zimy było gorzej. Grunt pod kontenerami osiadł i pod podłogą zrobiła się pustka, przez którą hulał mroźny wiatr. Podłoga była chłodniejsza, więc trzeba było mocniej dogrzewać: wyższa temperatura wody w matach i więcej prądu zużytego przez pompę. W tym roku obmurowaliśmy dom dookoła bloczkami betonowymi – podłoga jest teraz wyraźnie cieplejsza. Ile to dało, pokazuje wykres niżej.</p>
      <figure class="sdl-bil-photo"><img src="<?php echo esc_url(SDL_URL . 'assets/img/murek-fundament.webp'); ?>" width="730" height="800" loading="lazy" alt="Murek z bloczków betonowych zamykający przestrzeń pod kontenerami domu"><figcaption>Murek z bloczków zamknął przestrzeń pod kontenerami.</figcaption></figure>
    </div>
  </div>

  <h3 class="sdl-bil-h">Projekt kontra rzeczywistość: zima przed i po murku</h3>
  <p class="sdl-bil-lead" data-b="lead"><?php
    if ($c) echo esc_html('Przy średniej temperaturze ' . sdl_num($c['t']) . ' °C pompa zużywa teraz ok. ' . sdl_num($c['kwh_new']) . ' kWh prądu na dobę, a zeszłej zimy przy tej samej temperaturze zużywała ok. ' . sdl_num($c['kwh_old']) . ' kWh – to ' . ($c['pct'] <= 0 ? abs($c['pct']) . '% mniej' : $c['pct'] . '% więcej') . '.');
    else echo 'Porównanie pojawi się, gdy w nowym sezonie zbierze się co najmniej 10 dni grzewczych.';
  ?></p>
  <div class="sdl-card"><div class="sdl-canvas sdl-chart-tall"><canvas data-b="chart" role="img" aria-label="Dobowe zużycie prądu pompy w funkcji temperatury zewnętrznej – sezon przed i po murku"></canvas></div>
  <p class="sdl-note">Każdy punkt to jedna doba: średnia temperatura zewnętrzna i zużycie prądu przez pompę (ogrzewanie razem z ciepłą wodą, ok. 2–3 kWh na dobę przez cały rok). Linie pokazują trend dla dni do 14 °C. Porównujemy zużycie przy tej samej temperaturze, więc łagodniejsza czy ostrzejsza zima nie zafałszowuje wyniku. Dane z pomiarów od stycznia 2026; wykres uzupełnia się sam każdego dnia.</p></div>

  <h3 class="sdl-bil-h">Temperatura wody w matach: zeszła zima i teraz</h3>
  <?php $mc = $S['mat_compare']; ?>
  <p class="sdl-bil-lead"><?php
    if ($mc) echo esc_html('Przy średniej ' . sdl_num($mc['t']) . ' °C na zewnątrz woda do mat sufitowych ma teraz ok. ' . sdl_num($mc['new_v']) . ' °C, a zeszłej zimy przy tej samej temperaturze potrzebowała ok. ' . sdl_num($mc['old_v']) . ' °C – o ' . sdl_num(abs($mc['diff'])) . ' °C ' . ($mc['diff'] <= 0 ? 'mniej' : 'więcej') . '.');
    else echo 'Porównanie pojawi się, gdy w nowym sezonie zbierze się co najmniej 10 dni grzewczych.';
  ?></p>
  <p>To drugi, niezależny dowód. Nie zależy od wydajności pompy: im mniej ciepła ucieka, tym chłodniejsza woda wystarcza, żeby w domu było tak samo ciepło. W mrozy zeszłej zimy trzeba było ustawiać na zaworze mieszającym nawet 37 °C. Temperaturę wody ustawiamy sami – zawsze tak, żeby w domu było komfortowo – więc ten wykres pokazuje, ile ciepła dom realnie potrzebował, a nie tylko automatykę.</p>
  <div class="sdl-card"><div class="sdl-canvas sdl-chart-tall"><canvas data-b="chart-mat" role="img" aria-label="Średnia dobowa temperatura wody zasilającej maty w funkcji temperatury zewnętrznej – sezon przed i po murku"></canvas></div>
  <p class="sdl-note">Średnia dobowa temperatura wody za zaworem mieszającym (zasilanie mat sufitowych) – dane z historii sterownika Sinum i z Home Assistant, dla dni grzewczych do 12 °C. Temperatura zewnętrzna z tego samego czujnika co na wykresie wyżej.</p></div>
</div>
<?php
    return ob_get_clean();
});

/* ---------- łączność: [sdl_starlink] – sprzęt, dlaczego satelita i ile danych dom wysyła na tę stronę ---------- */
function sdl_stream_stats() {
    return sdl_cached('stream1', function () {
        global $wpdb; $t = sdl_table();
        $rows = $wpdb->get_results("SELECT device, COUNT(*) AS n, COUNT(DISTINCT metric) AS m FROM $t WHERE ts >= UTC_TIMESTAMP() - INTERVAL 1 DAY GROUP BY device ORDER BY n DESC");
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t");
        $first = $wpdb->get_var("SELECT MIN(ts) FROM $t WHERE metric NOT IN ('kwh_day','starts_day','run_day','tout_day','mat_day')");
        $dev = []; $day = 0;
        foreach ($rows as $r) { if (in_array($r->device, ['heiko_defrost', 'heiko_cop'], true)) continue; $dev[] = [$r->device, (int) $r->n, (int) $r->m]; $day += (int) $r->n; }
        return ['devices' => $dev, 'day' => $day, 'total' => $total, 'first' => $first];
    }, 600);
}

/* cena prądu do przeliczeń kosztów (zł/kWh brutto) – zmienna w Ustawienia → StalowyDOM Live */
function sdl_kwh_price() { $p = (float) get_option('sdl_kwh_price', 1.10); return $p > 0 ? $p : 1.10; }

/* ---------- Starlink: odczyty z HA co 5 min (urządzenie `starlink`) ----------
   ping [ms] i drop [%] – chwilowe odczyty z anteny (HA odpytuje ją co 5 s, wysyła stan z chwili wysyłki);
   energy_total [kWh], dl_gb, ul_gb – liczniki integracji (zerują się przy restarcie HA / zmianie anteny);
   outages, outage_s – liczniki przerw z automatyzacji HA (przerwa = utrata pakietów ≥ 50 % lub brak odczytu, rozdzielczość 5 s);
   online/obstructed/heating 0/1; dish: 1 = Mini, 2 = Standard (z wersji sprzętu anteny). */
function sdl_starlink_samples() {
    return sdl_cached('sl_samples2', function () {
        global $wpdb; $t = sdl_table();
        $rows = $wpdb->get_results("SELECT ts, metric, value FROM $t WHERE device='starlink' AND ts >= UTC_TIMESTAMP() - INTERVAL 400 DAY ORDER BY ts");
        $by = [];   /* ts w bazie to UTC – czas liczymy w PHP (UNIX_TIMESTAMP zależy od strefy sesji MySQL) */
        foreach ($rows as $r) $by[strtotime($r->ts . ' UTC')][$r->metric] = (float) $r->value;
        $out = []; $prev = null; $dish = 1;
        foreach ($by as $t => $v) {
            if (isset($v['dish'])) $dish = (int) $v['dish'];
            $s = ['t' => $t, 'dish' => $dish, 'ping' => $v['ping'] ?? null, 'drop' => $v['drop'] ?? null, 'power' => $v['power'] ?? null, 'dt' => 0, 'e' => 0.0, 'gb' => 0.0, 'n' => 0, 'os' => 0];
            if ($prev) {
                $dt = $t - $prev['t'];
                $s['dt'] = $dt <= 900 ? $dt : 0;                 /* dłuższa luka w danych = czas nieznany, nie liczymy go */
                $inc = function ($k) use ($v, $prev) {           /* przyrost licznika; spadek = licznik wyzerowany */
                    if (!isset($v[$k]) || !isset($prev['raw'][$k])) return 0.0;
                    $d = $v[$k] - $prev['raw'][$k];
                    return $d >= 0 ? $d : $v[$k];
                };
                $s['e'] = $inc('energy_total'); $s['gb'] = $inc('dl_gb') + $inc('ul_gb');
                $s['n'] = (int) round($inc('outages')); $s['os'] = (int) round($inc('outage_s'));
            }
            $s['raw'] = array_intersect_key($v, array_flip(['energy_total', 'dl_gb', 'ul_gb', 'outages', 'outage_s']));
            $out[] = $s; $prev = $s;
        }
        foreach ($out as &$s) unset($s['raw']);
        return $out;
    }, 300);
}

function sdl_pct($a, $p) {
    if (!$a) return null;
    sort($a); $i = ($p / 100) * (count($a) - 1); $lo = (int) floor($i); $hi = (int) ceil($i);
    return $a[$lo] + ($a[$hi] - $a[$lo]) * ($i - $lo);
}

function sdl_starlink_agg($S) {
    $sec = 0; $e = 0; $gb = 0; $n = 0; $os = 0; $ping = []; $drop = []; $pw = []; $long = null;
    foreach ($S as $s) {
        $sec += $s['dt']; $e += $s['e']; $gb += $s['gb']; $n += $s['n']; $os += $s['os'];
        if ($s['ping'] !== null) $ping[] = $s['ping'];
        if ($s['drop'] !== null) $drop[] = $s['drop'];
        if ($s['power'] !== null) $pw[] = $s['power'];
        if ($s['n'] >= 1 && (!$long || $s['os'] / $s['n'] > $long[0])) $long = [$s['os'] / $s['n'], $s['t']];
    }
    $h = $sec / 3600;
    $w = $h >= 1 && $e > 0 ? $e * 1000 / $h : ($pw ? array_sum($pw) / count($pw) : null);
    return [
        'hours' => $h, 'from' => $S ? $S[0]['t'] : null, 'to' => $S ? end($S)['t'] : null,
        'ping_med' => sdl_pct($ping, 50), 'ping_p95' => sdl_pct($ping, 95),
        'drop' => $drop ? array_sum($drop) / count($drop) : null,
        'watt' => $w, 'kwh_day' => $w !== null ? $w * 24 / 1000 : null,
        'gb' => $gb, 'wh_gb' => $gb > 1 && $e > 0 ? $e * 1000 / $gb : null,
        'outages' => $n, 'outage_s' => $os, 'per_day' => $h >= 1 ? $n / ($h / 24) : null,
        'avail' => $sec > 0 ? max(0, 1 - $os / $sec) * 100 : null, 'longest' => $long,
    ];
}

function sdl_starlink_data() {
    return sdl_cached('sl_data2', function () {
        $S = sdl_starlink_samples();
        $now = time();
        $win = function ($days) use ($S, $now) { return array_values(array_filter($S, function ($s) use ($days, $now) { return $s['t'] >= $now - $days * 86400; })); };
        $w7 = $win(7); $w30 = $win(30);
        $a7 = sdl_starlink_agg($w7); $a30 = sdl_starlink_agg($w30);
        /* udział w zużyciu domu – licznik całego domu w tym samym oknie */
        $share = null;
        if ($a7['from'] && $a7['hours'] >= 1) {
            global $wpdb; $t = sdl_table();
            $dom = $wpdb->get_row($wpdb->prepare("SELECT MAX(value) - MIN(value) AS kwh FROM $t WHERE device='dom' AND metric='energy_total' AND ts BETWEEN %s AND %s", gmdate('Y-m-d H:i:s', $a7['from']), gmdate('Y-m-d H:i:s', $a7['to'])));
            $dom_kwh = $dom && $dom->kwh > 0 ? (float) $dom->kwh : null;
            $sl_kwh = array_sum(array_column($w7, 'e'));
            if ($dom_kwh && $sl_kwh > 0) $share = $sl_kwh / $dom_kwh * 100;
        }
        $hours = array_fill(0, 24, 0);
        foreach ($w30 as $s) if ($s['n'] > 0) $hours[(int) wp_date('G', $s['t'], sdl_tz())] += $s['n'];
        $dish = [];
        foreach ([1, 2] as $d) { $x = array_values(array_filter($S, function ($s) use ($d) { return $s['dish'] === $d; })); $dish[$d] = $x ? sdl_starlink_agg($x) : null; }
        return ['w7' => $a7, 'w30' => $a30, 'share' => $share, 'hours' => $hours, 'dish' => $dish];
    }, 300);
}

/* opis okna pomiaru: „ostatnie 7 dni” albo „od 8.12 (14 h pomiaru)” */
function sdl_sl_period($a, $days) {
    if (!$a['from']) return 'czekamy na pierwsze dane';
    if ($a['hours'] >= $days * 24 - 12) return 'ostatnie ' . $days . ' dni';
    $h = $a['hours'];
    return 'od ' . wp_date('j.m', $a['from'], sdl_tz()) . ' (' . ($h < 48 ? round($h) . ' h' : sdl_num($h / 24, 0) . ' dni') . ' pomiaru)';
}

add_shortcode('sdl_starlink', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl-starlink', SDL_URL . 'assets/sdl-starlink.js', ['chartjs'], SDL_VER, true);
    $st = sdl_stream_stats();
    $names = ['heiko' => 'Pompa ciepła', 'dom' => 'Cały dom (licznik)', 'reqnet' => 'Rekuperator', 'maty' => 'Maty i zawór mieszający', 'pompa_cwu' => 'Pompa cyrkulacyjna CWU', 'serwer' => 'Serwer domowy', 'starlink' => 'Antena Starlink'];
    $pushes = 288; $bytes_push = 1200;                         /* jedna wysyłka: wszystkie urządzenia, ok. 1,2 KB danych */
    $mb_day = $pushes * $bytes_push / 1e6; $mb_https = 3.5;
    $up = 40;                                                   /* wysyłanie (upload) Mbit/s – test w aplikacji Starlink 8.12.2026 */
    $sec = $mb_https * 8 / $up;
    $nf = function ($v) { return number_format((float) $v, 0, ',', ' '); };
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-starlink">
  <h3 class="sdl-bil-h">Dlaczego internet z kosmosu</h3>
  <p>Zasięg komórkowy na naszej działce jest beznadziejny. Od najbliższych nadajników skutecznie odcinają nas dwie ściany lasu, a jedyny maszt z dobrą, niczym nieprzesłoniętą widocznością stoi ok. 12 km dalej w linii prostej.</p>
  <p>Do tego sam dom działa jak klatka Faradaya – cztery stalowe kontenery tłumią sygnał komórkowy prawie do zera. Ratuje nas stabilne i szybkie Wi-Fi z satelity: na planie 200 Mb/s ok. <b>200 Mbit/s</b>, na planie Max więcej (zob. <a href="#abonament">abonament</a>). Rozmowy telefoniczne idą przez internet (VoIP i połączenia przez Wi-Fi – Wi-Fi Calling), więc w domu dzwonimy normalnie, mimo że telefon „nie widzi” sieci.</p>

  <h3 class="sdl-bil-h">Sprzęt</h3>
  <div class="sdl-kpis sdl-starlink-hw">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Antena</div><div class="sdl-kpi-val sdl-kpi-txt">Starlink Mini</div><div class="sdl-kpi-sub">terminal satelitarny</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Router główny</div><div class="sdl-kpi-val sdl-kpi-txt">Router Gen3</div><div class="sdl-kpi-sub">serce sieci w domu</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Sieć mesh</div><div class="sdl-kpi-val sdl-kpi-txt">2 × Router Mini</div><div class="sdl-kpi-sub">Wi-Fi w całym domu i gniazda LAN dla komputerów stacjonarnych</div></div>
  </div>
  <p>Stalowe ściany zatrzymują nie tylko sygnał z zewnątrz, ale też Wi-Fi między kontenerami. Dlatego oprócz głównego routera pracują dwa routery Mini w sieci mesh – rozprowadzają Wi-Fi po całym domu, a komputery stacjonarne są podłączone do nich przewodem LAN.</p>
<?php $L = sdl_now_latest('starlink'); $lv = $L['values']; $fresh = $L['ts'] && $L['ts'] > time() - 1200;
        $D = sdl_starlink_data(); $a7 = $D['w7']; $a30 = $D['w30']; $price = sdl_kwh_price();
        $dname = [1 => 'Starlink Mini', 2 => 'Starlink Standard']; $cur = (int) ($lv['dish'] ?? 1);
        $ago = $L['ts'] ? max(0, (int) round((time() - $L['ts']) / 60)) : null;
        $kwh_m = $a7['kwh_day'] !== null ? $a7['kwh_day'] * 30.4 : null;
        $sky = !$fresh ? '–' : (!empty($lv['obstructed']) ? 'coś zasłania' : 'bez przeszkód');
        $hmax = max(1, max($D['hours'])); ?>
  <h3 class="sdl-bil-h" id="lacze-na-zywo">Łącze na żywo</h3>
  <div class="sdl-status sdl-sl-status"><span class="sdl-dot<?php echo $fresh && ($lv['online'] ?? 1) ? ' sdl-dot-on' : ''; ?>"></span><span><?php
    if (!$L['ts']) echo 'czekamy na pierwsze odczyty z anteny';
    elseif (!$fresh) echo 'brak świeżych odczytów (ostatni ' . esc_html(sdl_when($L['ts'])) . ') – łącze lub wysyłka danych chwilowo nie działa';
    else echo (($lv['online'] ?? 1) ? 'połączone' : 'brak połączenia z siecią Starlink') . ' · pracuje antena <b>' . esc_html($dname[$cur] ?? 'Starlink') . '</b> · odczyt sprzed ' . (int) $ago . ' min'; ?></span></div>
  <div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Opóźnienie (ping)</div><div class="sdl-kpi-val"><?php echo $fresh ? sdl_num($lv['ping'] ?? null, 0) : '–'; ?> <small>ms</small></div><div class="sdl-kpi-sub">ostatni odczyt z anteny</div></div>
    <div class="sdl-kpi" style="border-top-color:#22c55e"><div class="sdl-kpi-label">Utracone pakiety</div><div class="sdl-kpi-val"><?php echo $fresh ? sdl_num($lv['drop'] ?? null, 1) : '–'; ?> <small>%</small></div><div class="sdl-kpi-sub">ostatni odczyt z anteny</div></div>
    <div class="sdl-kpi" style="border-top-color:#eab308"><div class="sdl-kpi-label">Pobór prądu</div><div class="sdl-kpi-val"><?php echo $fresh ? sdl_num($lv['power'] ?? null, 0) : '–'; ?> <small>W</small></div><div class="sdl-kpi-sub">antena wg własnego pomiaru</div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Widok nieba</div><div class="sdl-kpi-val sdl-kpi-txt"><?php echo esc_html($sky); ?></div><div class="sdl-kpi-sub">ogrzewanie (topienie śniegu): <?php echo $fresh ? (!empty($lv['heating']) ? 'włączone' : 'wyłączone') : '–'; ?></div></div>
  </div>
  <div class="sdl-card sdl-sl-chart" data-sl-url="<?php echo esc_attr(rest_url('sdl/v1/series')); ?>">
    <div class="sdl-head"><h3>Opóźnienie i pobór prądu</h3><div class="sdl-range"><button type="button" class="on" data-sl-range="48h">48 h</button><button type="button" data-sl-range="7d">7 dni</button><button type="button" data-sl-range="30d">30 dni</button></div></div>
    <div class="sdl-canvas"><canvas data-sl="chart" role="img" aria-label="Wykres opóźnienia (ping), poboru prądu anteny Starlink i przerw w łączności"></canvas></div>
    <p class="sdl-note">Odczyty co 5 minut (dla 7 i 30 dni – średnie godzinne i 4-godzinne). Czerwone słupki to okresy, w których łącze choć na chwilę zniknęło.</p>
  </div>

  <h3 class="sdl-bil-h" id="stabilnosc-lacza">Jak stabilne jest łącze</h3>
  <p>Satelita to nie światłowód: antena co kilkanaście sekund przełącza się między satelitami, a w nocy instaluje aktualizacje. Zamiast obietnic z katalogu – liczby z naszego dachu.</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi" style="border-top-color:#22c55e"><div class="sdl-kpi-label">Dostępność</div><div class="sdl-kpi-val"><?php echo sdl_num($a7['avail'], 2); ?> <small>%</small></div><div class="sdl-kpi-sub">czas z działającym łączem · <?php echo esc_html(sdl_sl_period($a7, 7)); ?></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Przerwy na dobę</div><div class="sdl-kpi-val"><?php echo sdl_num($a7['per_day'], 1); ?></div><div class="sdl-kpi-sub"><?php echo (int) $a7['outages']; ?> przerw, łącznie <?php echo $a7['outage_s'] < 120 ? (int) $a7['outage_s'] . ' s' : sdl_num($a7['outage_s'] / 60, 0) . ' min'; ?> · <?php echo esc_html(sdl_sl_period($a7, 7)); ?></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Najdłuższa przerwa</div><div class="sdl-kpi-val"><?php echo $a30['longest'] ? ($a30['longest'][0] < 120 ? sdl_num($a30['longest'][0], 0) . ' <small>s</small>' : sdl_num($a30['longest'][0] / 60, 0) . ' <small>min</small>') : '–'; ?></div><div class="sdl-kpi-sub"><?php echo $a30['longest'] ? esc_html(sdl_when($a30['longest'][1])) . ' · ' : 'brak przerw · '; echo esc_html(sdl_sl_period($a30, 30)); ?></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Ping: typowy / gorszy</div><div class="sdl-kpi-val"><?php echo sdl_num($a7['ping_med'], 0); ?> <small>/ <?php echo sdl_num($a7['ping_p95'], 0); ?> ms</small></div><div class="sdl-kpi-sub">mediana / 95% odczytów poniżej · <?php echo esc_html(sdl_sl_period($a7, 7)); ?></div></div>
  </div>
  <div class="sdl-card">
    <div class="sdl-head"><h3>O której zdarzają się przerwy</h3><span class="sdl-note" style="margin:0"><?php echo esc_html(sdl_sl_period($a30, 30)); ?></span></div>
    <div class="sdl-sl-hours" role="img" aria-label="Liczba przerw w łączności według godziny doby"><?php foreach ($D['hours'] as $h => $c) echo '<span style="height:' . ($c ? max(4, round($c / $hmax * 100)) : 2) . '%" title="' . $h . ':00–' . $h . ':59 – przerw: ' . (int) $c . '"></span>'; ?></div>
    <div class="sdl-sl-hl"><span>0:00</span><span>6:00</span><span>12:00</span><span>18:00</span></div>
    <p class="sdl-note">Przerwa to co najmniej kilka sekund, w których antena gubi co najmniej połowę pakietów albo w ogóle nie odpowiada (Home Assistant sprawdza ją co 5 sekund). Krótsze „mrugnięcia” nie są liczone. Pomiar od 8.12.2026.</p>
  </div>

  <h3 class="sdl-bil-h" id="prad-starlinka">Ile prądu zjada internet</h3>
  <p>Antena pracuje całą dobę, więc nawet niewielka moc się sumuje. Katalog Starlinka podaje dla anteny Mini średnio 25–40 W<?php if ($D['dish'][1] && $D['dish'][1]['watt']) echo ' – u nas Mini bierze średnio ' . sdl_num($D['dish'][1]['watt'], 0) . ' W'; ?>.</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi" style="border-top-color:#eab308"><div class="sdl-kpi-label">Średnio na dobę</div><div class="sdl-kpi-val"><?php echo sdl_num($a7['kwh_day'], 2); ?> <small>kWh</small></div><div class="sdl-kpi-sub">śr. moc <?php echo sdl_num($a7['watt'], 0); ?> W · <?php echo esc_html(sdl_sl_period($a7, 7)); ?></div></div>
    <div class="sdl-kpi" style="border-top-color:#eab308"><div class="sdl-kpi-label">Na miesiąc</div><div class="sdl-kpi-val"><?php echo sdl_num($kwh_m, 0); ?> <small>kWh</small></div><div class="sdl-kpi-sub">ok. <?php echo sdl_num($kwh_m !== null ? $kwh_m * $price : null, 0); ?> zł przy <?php echo sdl_num($price, 2); ?> zł/kWh</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Udział w zużyciu domu</div><div class="sdl-kpi-val"><?php echo sdl_num($D['share'], 1); ?> <small>%</small></div><div class="sdl-kpi-sub">licznik całego domu, ten sam okres</div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Za 1 GB danych</div><div class="sdl-kpi-val"><?php echo sdl_num($a7['wh_gb'], 1); ?> <small>Wh</small></div><div class="sdl-kpi-sub">prąd anteny / pobrane i wysłane dane (<?php echo sdl_num($a7['gb'], 0); ?> GB)</div></div>
  </div>

  <h3 class="sdl-bil-h" id="abonament">Abonament: plan 200 Mb/s i test planu Max</h3>
  <p>Do 8 grudnia 2026 korzystaliśmy z planu <b>W domu – 200 Mb/s</b> (190 zł/mies.). Prędkość pobierania jest w nim ograniczona do 200 Mbit/s – i dokładnie tyle widzieliśmy.</p>
  <ul class="sdl-sl-list">
    <li><b>Pierwszy rok – promocja.</b> Do wyboru były plany „W domu priorytetowy” i „W domu Lite”. Antena i router bez opłat przysługiwały tylko do planu priorytetowego, więc wzięliśmy go – za 215 zł/mies. na rok.</li>
    <li><b>Nowe plany.</b> Tuż przed końcem tego roku Starlink wprowadził plany 100 Mb/s, 200 Mb/s i Max, a nas przełączył na 200 Mb/s.</li>
    <li><b>Próba planu Max.</b> Antena Mini dawała zwykle 240–270 Mbit/s, a Max kosztuje 265 zł zamiast 190 zł. Łącze ma większy potencjał (Starlink podaje dla Maxa ponad 400 Mbit/s), ale mała antena go nie wykorzysta. Płacić za Maxa, nie mając Maxa? Jak przystało na poznaniaka – bez sensu. Dlatego zamówiliśmy na testy antenę Standard.</li>
  </ul>
  <p><b>Od 8 grudnia 2026 mamy plan Max</b> – żeby porównanie było pełne, obie anteny pracują na tym samym planie: najpierw Mini, potem Standard. Wyniki trafiają do tabeli „Mini kontra Standard” niżej.</p>
  <div class="sdl-card">
    <div class="sdl-table-wrap"><table class="sdl-table sdl-sl-plans">
      <thead><tr><th scope="col">Plan</th><th scope="col">Prędkość pobierania</th><th scope="col">Cena regularna</th><th scope="col">Co wyciąga antena Mini</th></tr></thead>
      <tbody>
        <tr><td data-label="Plan">W domu – 100 Mb/s</td><td data-label="Prędkość pobierania">do 100 Mbit/s</td><td data-label="Cena regularna">135 zł/mies.</td><td data-label="Co wyciąga antena Mini">pełne 100 Mbit/s</td></tr>
        <tr><td data-label="Plan">W domu – 200 Mb/s</td><td data-label="Prędkość pobierania">do 200 Mbit/s</td><td data-label="Cena regularna">190 zł/mies.</td><td data-label="Co wyciąga antena Mini">pełne 200 Mbit/s (nasz plan do 8.12)</td></tr>
        <tr><td data-label="Plan">W domu – Max</td><td data-label="Prędkość pobierania">ponad 400 Mbit/s, najwyższy priorytet w sieci</td><td data-label="Cena regularna">265 zł/mies.</td><td data-label="Co wyciąga antena Mini">zwykle 240–270 Mbit/s</td></tr>
      </tbody>
    </table></div>
    <p class="sdl-note">Ceny regularne planów domowych w Polsce (grudzień 2026), bez promocji dla nowych klientów. Prędkości wg Starlinka to wartości maksymalne, niegwarantowane – w godzinach szczytu bywają niższe.</p>
  </div>
  <h4 class="sdl-subh" id="testy-predkosci">Przykładowe testy prędkości (aplikacja Starlink)</h4>
  <div class="sdl-sl-tests">
      <figure class="sdl-sl-test"><img src="<?php echo esc_url(SDL_URL . 'assets/img/starlink-test-286-50.webp'); ?>" width="540" height="194" loading="lazy" alt="Test prędkości w aplikacji Starlink: pobieranie 286 Mb/s, wysyłanie 50 Mb/s, ping 21 ms"><figcaption><b>286 / 50 Mbit/s · 21 ms</b><br>antena Mini, plan Max</figcaption></figure>
      <figure class="sdl-sl-test"><img src="<?php echo esc_url(SDL_URL . 'assets/img/starlink-test-247-44.webp'); ?>" width="540" height="194" loading="lazy" alt="Test prędkości w aplikacji Starlink: pobieranie 247 Mb/s, wysyłanie 44 Mb/s, ping 21 ms"><figcaption><b>247 / 44 Mbit/s · 21 ms</b><br>antena Mini, plan Max</figcaption></figure>
      <figure class="sdl-sl-test"><img src="<?php echo esc_url(SDL_URL . 'assets/img/starlink-test-174-39.webp'); ?>" width="540" height="194" loading="lazy" alt="Test prędkości w aplikacji Starlink: pobieranie 174 Mb/s, wysyłanie 39 Mb/s, ping 24 ms"><figcaption><b>174 / 39 Mbit/s · 24 ms</b><br>antena Mini, 8.12.2026</figcaption></figure>
      <figure class="sdl-sl-test"><img src="<?php echo esc_url(SDL_URL . 'assets/img/starlink-test-104-41.webp'); ?>" width="540" height="194" loading="lazy" alt="Test prędkości w aplikacji Starlink: pobieranie 104 Mb/s, wysyłanie 41 Mb/s, ping 23 ms"><figcaption><b>104 / 41 Mbit/s · 23 ms</b><br>antena Mini – słabszy moment</figcaption></figure>
  </div>
  <p class="sdl-note">Pobieranie / wysyłanie i ping z testu w aplikacji Starlink, antena Mini. Wyniki mocno się wahają – zależą od pory dnia, obciążenia sieci i położenia satelitów, więc liczy się zakres, a nie pojedynczy pomiar: u nas zwykle ok. 100–290 Mbit/s pobierania i ok. 40–50 Mbit/s wysyłania (bywa i ok. 20) przy pingu 20–24 ms. Wyniki powyżej 200 Mbit/s to plan Max. Plan 200 Mb/s ogranicza pobieranie do 200 Mbit/s – i robi to precyzyjnie: nasze testy na nim kończyły się na 195–199 Mbit/s. Testy anteny Standard dodamy po jej podłączeniu.</p>

  <h3 class="sdl-bil-h" id="mini-kontra-standard">Mini kontra Standard</h3>
  <p>Mamy obie anteny. Każda popracuje na tym samym dachu, z tym samym routerem i tym samym domem w tle – porównanie rośnie z każdym dniem pomiaru.</p>
  <?php $M = $D['dish'][1]; $St = $D['dish'][2];
        $cell = function ($a, $f) { return $a ? $f($a) : '<span class="sdl-sl-wait">czeka na podłączenie</span>'; };
        $rows = [
          ['Dni pomiaru', function ($a) { return sdl_num($a['hours'] / 24, 1); }],
          ['Ping – mediana', function ($a) { return sdl_num($a['ping_med'], 0) . ' ms'; }],
          ['Ping – 95% odczytów poniżej', function ($a) { return sdl_num($a['ping_p95'], 0) . ' ms'; }],
          ['Utracone pakiety (średnio)', function ($a) { return sdl_num($a['drop'], 2) . ' %'; }],
          ['Dostępność', function ($a) { return sdl_num($a['avail'], 2) . ' %'; }],
          ['Przerwy na dobę', function ($a) { return sdl_num($a['per_day'], 1); }],
          ['Pobór średni', function ($a) { return sdl_num($a['watt'], 0) . ' W'; }],
          ['Energia na dobę / miesiąc', function ($a) { return sdl_num($a['kwh_day'], 2) . ' / ' . sdl_num($a['kwh_day'] !== null ? $a['kwh_day'] * 30.4 : null, 0) . ' kWh'; }],
        ]; ?>
  <div class="sdl-card">
    <div class="sdl-table-wrap"><table class="sdl-table sdl-sl-cmp">
      <thead><tr><th scope="col"></th><th scope="col">Starlink Mini</th><th scope="col">Starlink Standard</th></tr></thead>
      <tbody>
      <?php foreach ($rows as [$lab, $f]) echo '<tr><td>' . esc_html($lab) . '</td><td>' . $cell($M, $f) . '</td><td>' . $cell($St, $f) . '</td></tr>'; ?>
      <tr><td>Prędkość pobierania / wysyłania</td><td colspan="2" class="sdl-sl-wait">jeszcze nie mierzymy – opis pod tabelą</td></tr>
      <tr><td>Katalog: pobór średni</td><td>25–40 W</td><td>ok. 75–100 W*</td></tr>
      </tbody>
    </table></div>
    <p class="sdl-note">Anteny pracują w różnych dniach, więc pogoda i obciążenie sieci nie są identyczne – porównanie nabierze sensu po kilku tygodniach każdej z nich. Prędkości łącza na razie nie podajemy: Home Assistant widzi tylko bieżący ruch w domu, a nie możliwości łącza – do uczciwego porównania potrzebne są osobne testy prędkości o stałych porach. * wg danych sprzedawców, sprawdzimy pomiarem.</p>
  </div>
<?php echo sdl_sr_block('<p>Starlink na żywo (' . esc_html(sdl_when($L['ts'])) . '): antena ' . esc_html($dname[$cur] ?? 'Starlink') . ', ping ' . sdl_num($lv['ping'] ?? null, 0) . ' ms, utracone pakiety ' . sdl_num($lv['drop'] ?? null, 1) . ' %, pobór ' . sdl_num($lv['power'] ?? null, 0) . ' W. ' . esc_html(ucfirst(sdl_sl_period($a7, 7))) . ': dostępność ' . sdl_num($a7['avail'], 2) . ' %, przerwy na dobę ' . sdl_num($a7['per_day'], 1) . ', ping mediana ' . sdl_num($a7['ping_med'], 0) . ' ms, 95% poniżej ' . sdl_num($a7['ping_p95'], 0) . ' ms, energia ' . sdl_num($a7['kwh_day'], 2) . ' kWh/dobę.</p>'); ?>

  <h3 class="sdl-bil-h">Ciekawostka: ile danych dom wysyła na tę stronę</h3>
  <p>Wszystkie liczby, wykresy i kafelki na tej stronie przychodzą prosto z naszego domu – przez to samo łącze satelitarne. Co 5 minut Home Assistant zbiera odczyty ze wszystkich urządzeń i wysyła je tutaj: to <?php echo (int) $pushes; ?> wysyłek na dobę, za każdym razem ok. 56 wartości (temperatury, moce, liczniki energii, przepływy powietrza).</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Odczytów w ostatniej dobie</div><div class="sdl-kpi-val"><?php echo $nf($st['day']); ?></div><div class="sdl-kpi-sub">zapisanych w bazie strony</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Dane na dobę</div><div class="sdl-kpi-val">ok. <?php echo sdl_num($mb_day, 2); ?> <small>MB</small></div><div class="sdl-kpi-sub">z szyfrowaniem i nagłówkami ok. <?php echo sdl_num($mb_https, 1); ?> MB</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Przy wysyłaniu ok. <?php echo (int) $up; ?> Mbit/s to</div><div class="sdl-kpi-val"><?php echo sdl_num($sec, 1); ?> <small>s</small></div><div class="sdl-kpi-sub">tyle trwałoby wysłanie danych z całej doby naraz</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Odczytów w bazie łącznie</div><div class="sdl-kpi-val"><?php echo $nf($st['total']); ?></div><div class="sdl-kpi-sub"><?php echo $st['first'] ? 'pomiary od ' . esc_html(wp_date('j.m.Y', strtotime($st['first'] . ' UTC'), sdl_tz())) . ' + historia z Home Assistant' : ''; ?></div></div>
  </div>
  <p class="sdl-note">Czas liczymy dla wysyłania, bo odczyty płyną z domu na stronę. Wysyłanie (upload) Starlinka jest kilka razy wolniejsze niż pobieranie: test w aplikacji Starlink (8.12.2026, antena Mini) pokazał ok. 170 Mbit/s pobierania i ok. 40 Mbit/s wysyłania – <a href="#testy-predkosci">więcej testów</a>.</p>
  <?php $use = [['maj', 1.17], ['czerwiec', 2.00], ['lipiec', 1.40], ['sierpień', 2.03], ['wrzesień', 1.46], ['październik', 1.46], ['listopad*', 1.02]];
        $u_sum = array_sum(array_column($use, 1)); $u_days = 210; $u_gb_day = $u_sum * 1000 / $u_days; $u_max = max(array_column($use, 1));
        $u_share = $mb_https / ($u_gb_day * 1000) * 100; ?>
  <h3 class="sdl-bil-h">A ile danych pobieramy</h3>
  <p>Wysyłanie odczytów na stronę to drobiazg. W drugą stronę płynie znacznie więcej: praca zdalna, wideorozmowy, filmy, aktualizacje i kopie zapasowe. Od maja przez łącze satelitarne przeszło łącznie ok. <b><?php echo sdl_num($u_sum, 1); ?> TB</b> danych – średnio ok. <b><?php echo sdl_num($u_gb_day, 0); ?> GB na dobę</b>. Bez dobrego internetu ten dom po prostu by nie działał.</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Łącznie od maja</div><div class="sdl-kpi-val"><?php echo sdl_num($u_sum, 1); ?> <small>TB</small></div><div class="sdl-kpi-sub">dane z aplikacji Starlink</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Średnio na miesiąc</div><div class="sdl-kpi-val"><?php echo sdl_num(($u_sum - 1.02) / 6, 1); ?> <small>TB</small></div><div class="sdl-kpi-sub">pełne miesiące maj–październik</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Rekordowa doba</div><div class="sdl-kpi-val">ok. 500 <small>GB</small></div><div class="sdl-kpi-sub">koniec czerwca</div></div>
  </div>
  <div class="sdl-card">
    <div class="sdl-head"><h3>Pobrane dane – miesiąc po miesiącu</h3></div>
    <div class="sdl-ubars"><?php foreach ($use as [$m, $tb]) { echo '<div class="sdl-ubar"><span class="sdl-ubar-m">' . esc_html($m) . '</span><span class="sdl-ubar-t"><span style="width:' . round($tb / $u_max * 100) . '%"></span></span><span class="sdl-ubar-v">' . sdl_num($tb, 2) . ' TB</span></div>'; } ?></div>
    <p class="sdl-note">* listopad do 26 dnia miesiąca. Dane wg aplikacji Starlink (liczone w czasie UTC). Na tle tego ruchu odczyty wysyłane na tę stronę to ok. <?php echo sdl_num($u_share, 3); ?>% – ułamek promila.</p>
  </div>
  <div class="sdl-card">
    <div class="sdl-head"><h3>Kto ile „mówi” – ostatnia doba</h3></div>
    <div class="sdl-table-wrap"><table class="sdl-table">
      <thead><tr><th scope="col">Urządzenie</th><th scope="col">Rodzajów odczytów</th><th scope="col">Odczytów na dobę</th></tr></thead>
      <tbody><?php foreach ($st['devices'] as [$d, $n, $m]) { echo '<tr><td>' . esc_html($names[$d] ?? $d) . '</td><td>' . (int) $m . '</td><td>' . $nf($n) . '</td></tr>'; } ?></tbody>
    </table></div>
    <p class="sdl-note">Wysyłane są tylko odczyty urządzeń – bez adresów, nazw komputerów czy innych informacji o domowej sieci. Gdy łącze na chwilę zniknie (np. w nocy, gdy Starlink instaluje aktualizacje), na stronie pojawi się przerwa w danych, a odczyty popłyną dalej po powrocie sieci.</p>
  </div>
</div>
<?php
    return ob_get_clean();
});

/* link do konkretnej minuty filmu na YouTube */
function sdl_yt($id, $sec, $label = 'zobacz w filmie') {
    $t = sprintf('%d:%02d', intdiv($sec, 60), $sec % 60);
    return '<a class="sdl-yt" href="' . esc_url('https://youtu.be/' . $id . '?t=' . (int) $sec) . '" target="_blank" rel="noopener">▶ ' . esc_html($label) . ' (' . $t . ')</a>';
}

/* ---------- [sdl_prad] – prąd z sieci: pobór z faktur i średnia cena za kWh (dane wpisane ręcznie z faktur i odczytów licznika) ----------
   Aktualizować co miesiąc po fakturze: dopisać miesiąc do $m (kWh pobrane z sieci wg licznika, średnia cena brutto = faktura ÷ kWh po bilansowaniu).
   Miesiąc w trakcie można dodać jako szacunek w $est (z licznika w rozdzielnicy × 1,037, bo względem ENEA zaniża ok. 3,7% – sprawdzone na październiku i listopadzie 2026);
   nie wchodzi do sum. Po fakturze przenieść go do $m i $gm i wyczyścić $est.
   Nie publikujemy kwot z faktur, tylko kWh i średnią cenę. PV 9,7 kWp i magazyn jeszcze nie działają (stan 08.12.2026) – gdy ruszą, dopisać porównanie. */
add_shortcode('sdl_prad', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $f = function ($v, $d = 0) { return number_format((float) $v, $d, ',', "\xc2\xa0"); };
    /* [skrót, nazwa, kWh z sieci, średnia cena zł/kWh brutto] */
    $m = [
        ['sty', 'styczeń (cena od 13.01)', 1582, 1.00], ['lut', 'luty', 1281, 1.01], ['mar', 'marzec', 808, 1.03],
        ['kwi', 'kwiecień', 644, 1.08], ['maj', 'maj', 517, 1.08], ['cze', 'czerwiec', 584, 1.07],
        ['lip', 'lipiec', 502, 1.08], ['sie', 'sierpień', 566, 1.07], ['wrz', 'wrzesień', 582, 1.07],
        ['paź', 'październik', 716, 1.03], ['lis', 'listopad', 1045, 1.01],
    ];
    /* szacunek za miesiąc bez faktury: skrót, nazwa, ostatni dzień, kWh z sieci (po korekcie), kWh pompy */
    $est = ['gru', 'grudzień', '25.12', 960, 483];
    $est_n = $est[1] . ' (1–' . $est[2] . ', szacunek)';
    /* okresy z faktur: [okres, kWh, dni, opis, kolor] – kWh = różnica odczytów licznika (pobór z sieci) */
    $okresy = [
        ['04.2023–12.2024', 4463, 641, 'budowa i rozruch instalacji', '#64748b'],
        ['01–12.2025', 12148, 365, 'grzałki w zbiorniku, od 25.12.2025 pompa ciepła', '#ef4444'],
        ['01.01–30.11.2026', 8827, 334, 'pompa ciepła, od 13.01 nowa taryfa G11', '#3b82f6'],
    ];
    $tot = 0; $maxk = 0; $maxn = '';
    foreach ($m as $r) { $tot += $r[2]; if ($r[2] > $maxk) { $maxk = $r[2]; $maxn = $r[1]; } }
    /* na wykresach i w tabelach szacunek stoi po pełnych miesiącach; brak ceny = null */
    $mw = $m; $mw[] = [$est[0], $est_n, $est[3], null];
    $avg = 1.04;
    $maxo = max(array_column($okresy, 1));
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-prad">
  <p class="sdl-bil-lead">Ile energii dom pobiera z sieci i ile kosztuje 1&nbsp;kWh. Dane z faktur i odczytów licznika, nie z szacunków (wyjątek: grudzień, który jeszcze trwa). Duża fotowoltaika (9,7&nbsp;kWp) z magazynem energii jeszcze nie działa, a mała instalacja 0,32&nbsp;kW pokrywa tylko drobną część, więc pobór z sieci to <b>prawie całe zużycie domu</b> – punkt odniesienia „przed PV”.</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Od 1 stycznia 2026</div><div class="sdl-kpi-val"><?php echo $f($tot); ?> <small>kWh</small></div><div class="sdl-kpi-sub">do 30 listopada (bez grudnia, który jeszcze trwa), w tym 607 kWh z 1–12 stycznia</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Średnia cena od 13.01</div><div class="sdl-kpi-val"><?php echo $f($avg, 2); ?> <small>zł/kWh</small></div><div class="sdl-kpi-sub">brutto, wszystko wliczone (nowa taryfa)</div></div>
    <div class="sdl-kpi" style="border-top-color:#ef4444"><div class="sdl-kpi-label">Najwięcej w miesiącu</div><div class="sdl-kpi-val"><?php echo $f($maxk); ?> <small>kWh</small></div><div class="sdl-kpi-sub"><?php echo esc_html($maxn); ?> 2026</div></div>
  </div>

  <h3 class="sdl-bil-h" id="pobor-2026">Pobór z sieci w 2026</h3>
  <div class="sdl-card">
    <div class="sdl-legend"><span><b style="color:#3b82f6">▮</b> kWh z sieci (lewa oś)</span><span><b style="color:#93b4e3">▨</b> szacunek, miesiąc w trakcie</span><span><b style="color:#f97316">●</b> średnia cena zł/kWh brutto (prawa oś)</span></div>
    <?php
    $W = 860; $H = 330; $L = 50; $R = 54; $T = 30; $B = 40; $mx = 1600; $n = count($mw); $bw = ($W - $L - $R) / $n;
    $svg = ''; $pts = ''; $dots = '';
    foreach ([0, 400, 800, 1200, 1600] as $g) {
        $y = $H - $B - ($H - $B - $T) * $g / $mx;
        $svg .= '<line x1="' . $L . '" x2="' . ($W - $R) . '" y1="' . round($y) . '" y2="' . round($y) . '" stroke="#334150"/><text x="' . ($L - 8) . '" y="' . round($y + 4) . '" text-anchor="end" class="sdl-ts">' . $g . '</text>';
    }
    foreach ([0.9, 1.0, 1.1] as $v) {
        $py = $T + ($H - $B - $T) * (1 - ($v - 0.9) / 0.25);
        $svg .= '<text x="' . ($W - $R + 8) . '" y="' . round($py + 4) . '" class="sdl-ts" style="fill:#f97316">' . number_format($v, 2, ',', '') . '</text>';
    }
    $hatch = function ($id, $c) { return '<defs><pattern id="' . $id . '" width="8" height="8" patternUnits="userSpaceOnUse" patternTransform="rotate(45)"><rect width="8" height="8" fill="' . $c . '" fill-opacity=".35"/><rect width="3" height="8" fill="' . $c . '"/></pattern></defs>'; };
    $svg .= $hatch('sdl-est-a', '#5b8fd6');
    foreach ($mw as $i => $r) {
        $x = $L + $i * $bw + $bw * .18; $h = ($H - $B - $T) * $r[2] / $mx; $y = $H - $B - $h; $cx = $x + $bw * .32;
        $svg .= '<rect x="' . round($x) . '" y="' . round($y) . '" width="' . round($bw * .64) . '" height="' . round($h) . '" rx="4" fill="' . ($r[3] === null ? 'url(#sdl-est-a)" stroke="#93b4e3" stroke-dasharray="4 3' : ($r[2] >= 800 ? '#3b82f6' : '#5b8fd6')) . '"/>'
            . '<text x="' . round($cx) . '" y="' . ($H - $B - 10) . '" text-anchor="middle" fill="#fff" font-size="13" font-weight="600">' . $r[2] . '</text>'
            . '<text x="' . round($cx) . '" y="' . ($H - $B + 18) . '" text-anchor="middle" class="sdl-ts">' . esc_html($r[0]) . '</text>';
        if ($r[3] === null) continue;
        $py = $T + ($H - $B - $T) * (1 - ($r[3] - 0.9) / 0.25);
        $pts .= round($cx) . ',' . round($py) . ' ';
        $dots .= '<circle cx="' . round($cx) . '" cy="' . round($py) . '" r="4" fill="#f97316"/>';
    }
    ?>
    <div class="sdl-prad-scroll"><svg viewBox="0 0 <?php echo $W; ?> <?php echo $H; ?>" role="img" aria-label="Wykres słupkowy poboru energii z sieci w kolejnych miesiącach 2026 i linia średniej ceny za kWh, dane w tabeli poniżej"><?php echo $svg; ?><polyline points="<?php echo trim($pts); ?>" fill="none" stroke="#f97316" stroke-width="2.5"/><?php echo $dots; ?></svg></div>
    <p class="sdl-note">Styczeń pokazuje cały miesiąc (1 582 kWh, w tym 607 kWh z 1–12.01 po starej umowie); średnia cena dotyczy tylko okresu od 13.01. Grudzień to na razie szacunek z licznika w rozdzielnicy, poprawiony o jego stałą różnicę wobec licznika ENEA (ok. 3,7%); cena i ostateczna liczba będą po fakturze. Latem cena za kWh jest wyższa o kilka groszy: stałe opłaty (ok. 42 zł brutto miesięcznie) rozkładają się na mniej kilowatogodzin.</p>
  </div>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Miesiąc 2026</th><th scope="col">kWh z sieci</th><th scope="col">Średnia cena, zł/kWh brutto</th></tr></thead>
    <tbody>
    <?php foreach ($mw as $r) : ?><tr><td><?php echo esc_html($r[1]); ?></td><td><b><?php echo $f($r[2]); ?></b></td><td><?php echo $r[3] === null ? 'po fakturze' : $f($r[3], 2); ?></td></tr><?php endforeach; ?>
    </tbody>
  </table></div>
  <p class="sdl-note">Średnia cena = kwota faktury brutto ÷ rozliczone kWh (energia, dystrybucja i opłaty stałe razem).</p>

  <h3 class="sdl-bil-h" id="od-budowy">Od budowy do pompy ciepła</h3>
  <p>Poniżej cała historia poboru z sieci od początku, z licznika ENEA. Wszystkie liczby to <b>energia pobrana z sieci</b> w danym okresie (różnica odczytów licznika). Dużej fotowoltaiki jeszcze nie mamy (jest tylko mała instalacja 0,32 kW), więc to jest prawie całe zużycie domu: ogrzewanie, ciepła woda, rekuperator, kuchnia, serwer i wszystko inne.</p>
  <p><b>Skąd takie okresy, a nie miesiące?</b> Do końca 2025 roku faktury rozliczały nas w dłuższych okresach (rok, potem kilka miesięcy), a odczyty licznika są w nich tylko co kilka miesięcy. Miesięczne wartości mamy dopiero od 13 stycznia 2026, kiedy przeszliśmy na rozliczenie miesięczne i nową taryfę. Dlatego do porównań używamy <b>kWh na dobę</b>: okresy o różnej długości można wtedy zestawić.</p>
  <p><b>Jak to czytać:</b> pasek pokazuje sumę kWh w okresie (najdłuższy pasek = największy pobór), a pod nią średnie zużycie na dobę. Kolor mówi o źródle ciepła: szary to budowa i rozruch instalacji, czerwony to ogrzewanie grzałkami (pompa ciepła dopiero od 25 grudnia 2025, więc w 2025 roku to ostatnie siedem dni), niebieski to pompa ciepła.</p>
  <div class="sdl-card sdl-prad-tl">
    <?php foreach ($okresy as $o) : ?>
    <div class="sdl-prad-row"><div class="sdl-prad-n"><?php echo esc_html($o[0]); ?><small><?php echo (int) $o[2]; ?> dób</small></div><div class="sdl-prad-b"><span style="width:<?php echo round(100 * $o[1] / $maxo); ?>%;background:<?php echo esc_attr($o[4]); ?>"></span></div><div class="sdl-prad-v"><b><?php echo $f($o[1]); ?></b> kWh · <?php echo $f($o[1] / $o[2], 1); ?> kWh na dobę<small><?php echo esc_html($o[3]); ?></small></div></div>
    <?php endforeach; ?>
    <p class="sdl-note"><b>Czego z tego nie wolno wyciągać:</b> okresów nie da się porównać wprost. Mają różną długość i inną porę roku, a instalacja była w tym czasie uruchamiana i zmieniana: najpierw grzałki, od końca 2025 roku pompa ciepła. Uczciwe porównanie miesiąc do miesiąca pokażemy, gdy będziemy mieć miesięczne odczyty z 2025 roku.</p>
    <h4 class="sdl-subh" id="zima-2025-26">Jaka to była zima</h4>
    <p>Styczeń i luty 2026 były wyraźnie chłodniejsze od normy, a grudzień 2025 bardzo ciepły. Według IMGW w Poznaniu styczeń miał średnią −2,9&nbsp;°C (o 2,5&nbsp;°C poniżej normy 1991–2020) i minimum −14,1&nbsp;°C, a luty średnią −0,6&nbsp;°C (o 1,1&nbsp;°C poniżej normy) i minimum −13,8&nbsp;°C. Nasz czujnik na polu pokazał w lutym średnią −1,1&nbsp;°C i minimum −14,1&nbsp;°C (3 lutego), czyli zgadza się z IMGW co do minimum i jest o pół stopnia chłodniejszy w średniej. Od 20 stycznia do 28 lutego naliczył 14 dni mroźnych (cała doba poniżej 0&nbsp;°C), w tym 8 pod rząd od 29 stycznia do 5 lutego, oraz 5 dób z minimum poniżej −10&nbsp;°C. Najzimniejsza doba, 2 lutego, miała średnio −11,2&nbsp;°C. To była mroźna, ale nie rekordowa zima: według IMGW styczeń 2026 nie dorównał styczniom 2010, 2006, 1987 i 1963, a luty lutym 2012, 2018 i 2003.</p>
    <p class="sdl-note">Źródła: IMGW, Biuletyn PSHM styczeń i luty 2026 (tabela dla stacji Poznań); IMGW, „Obserwator IMGW” (podsumowanie zimy 2025/26); czujnik na polu w Home Assistant (dane od 19.01.2026, więc grudzień i początek stycznia opieramy tylko na IMGW).</p>
  </div>
  <h3 class="sdl-bil-h" id="gdzie-idzie-prad">Gdzie idzie prąd</h3>
  <?php
  /* 2026: pobór z sieci (faktury ENEA, styczeń cały) i pompa ciepła (licznik pompy), kWh; reszta = pobór − pompa. Aktualizować co miesiąc. */
  $gm = [['sty', 'styczeń', 1582, 1059], ['lut', 'luty', 1281, 804], ['mar', 'marzec', 808, 449], ['kwi', 'kwiecień', 644, 316],
         ['maj', 'maj', 517, 146], ['cze', 'czerwiec', 584, 184], ['lip', 'lipiec', 502, 80], ['sie', 'sierpień', 566, 81],
         ['wrz', 'wrzesień', 582, 114], ['paź', 'październik', 716, 205], ['lis', 'listopad', 1045, 542]];
  $gs = 0; $gp = 0;
  foreach ($gm as $r) { $gs += $r[2]; $gp += $r[3]; }
  $gr = $gs - $gp; $gpd = $gr / 334;
  $W2 = 860; $H2 = 330; $L2 = 50; $R2 = 20; $T2 = 34; $B2 = 40; $mx2 = 1600; $gw = $gm; $gw[] = [$est[0], $est_n, $est[3], $est[4]];
  $bw2 = ($W2 - $L2 - $R2) / count($gw);
  $svg2 = '';
  foreach ([0, 400, 800, 1200, 1600] as $g) {
      $y = $H2 - $B2 - ($H2 - $B2 - $T2) * $g / $mx2;
      $svg2 .= '<line x1="' . $L2 . '" x2="' . ($W2 - $R2) . '" y1="' . round($y) . '" y2="' . round($y) . '" stroke="#334150"/><text x="' . ($L2 - 8) . '" y="' . round($y + 4) . '" text-anchor="end" class="sdl-ts">' . $g . '</text>';
  }
  $svg2 .= $hatch('sdl-est-p', '#3b82f6') . $hatch('sdl-est-r', '#64748b');
  foreach ($gw as $i => $r) {
      $e = $i >= count($gm);
      $x = $L2 + $i * $bw2 + $bw2 * .18; $w = $bw2 * .64; $ph = ($H2 - $B2 - $T2) * $r[3] / $mx2; $rh = ($H2 - $B2 - $T2) * ($r[2] - $r[3]) / $mx2;
      $y0 = $H2 - $B2; $cx = $x + $w / 2;
      $svg2 .= '<rect x="' . round($x) . '" y="' . round($y0 - $ph) . '" width="' . round($w) . '" height="' . round($ph) . '" fill="' . ($e ? 'url(#sdl-est-p)' : '#3b82f6') . '"/>'
          . '<rect x="' . round($x) . '" y="' . round($y0 - $ph - $rh) . '" width="' . round($w) . '" height="' . round($rh) . '" rx="3" fill="' . ($e ? 'url(#sdl-est-r)' : '#64748b') . '"/>'
          . '<text x="' . round($cx) . '" y="' . round($y0 - $ph - $rh - 8) . '" text-anchor="middle" fill="#fff" font-size="13" font-weight="600">' . round(100 * $r[3] / $r[2]) . '%</text>'
          . '<text x="' . round($cx) . '" y="' . ($H2 - $B2 + 18) . '" text-anchor="middle" class="sdl-ts">' . esc_html($r[0]) . '</text>';
  }
  ?>
  <p>Od stycznia do listopada 2026 pompa ciepła (ogrzewanie i ciepła woda) zużyła <b><?php echo $f($gp); ?> kWh, czyli <?php echo round(100 * $gp / $gs); ?>%</b> poboru z sieci. Pozostałe <b><?php echo $f($gr); ?> kWh (<?php echo round(100 * $gr / $gs); ?>%)</b> poszło na resztę domu i to jest wartość prawie stała: około <?php echo $f($gpd, 1); ?> kWh na dobę przez cały rok, także latem, gdy pompa prawie stoi. W lipcu i sierpniu pompa to 14–16% poboru, a zimą jej udział rośnie do 56–67%.</p>
  <div class="sdl-card">
    <div class="sdl-legend"><span><b style="color:#3b82f6">▮</b> pompa ciepła</span><span><b style="color:#64748b">▮</b> reszta domu</span><span>liczba nad słupkiem = udział pompy</span><span>kreskowane = szacunek</span></div>
    <div class="sdl-prad-scroll"><svg viewBox="0 0 <?php echo $W2; ?> <?php echo $H2; ?>" role="img" aria-label="Wykres słupkowy skumulowany: pobór z sieci w 2026 podzielony na pompę ciepła i resztę domu, dane w tabeli poniżej"><?php echo $svg2; ?></svg></div>
  </div>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Miesiąc 2026</th><th scope="col">Z sieci, kWh</th><th scope="col">Pompa ciepła, kWh</th><th scope="col">Udział pompy</th><th scope="col">Reszta domu, kWh</th></tr></thead>
    <tbody>
    <?php foreach ($gm as $r) : ?><tr><td><?php echo esc_html($r[1]); ?></td><td><?php echo $f($r[2]); ?></td><td><?php echo $f($r[3]); ?></td><td><?php echo round(100 * $r[3] / $r[2]); ?>%</td><td><?php echo $f($r[2] - $r[3]); ?></td></tr><?php endforeach; ?>
    <?php $r = end($gw); ?><tr><td><?php echo esc_html($r[1]); ?></td><td><?php echo $f($r[2]); ?></td><td><?php echo $f($r[3]); ?></td><td><?php echo round(100 * $r[3] / $r[2]); ?>%</td><td><?php echo $f($r[2] - $r[3]); ?></td></tr>
    <tr><td><b>razem styczeń–listopad</b></td><td><b><?php echo $f($gs); ?></b></td><td><b><?php echo $f($gp); ?></b></td><td><b><?php echo round(100 * $gp / $gs); ?>%</b></td><td><b><?php echo $f($gr); ?></b></td></tr>
    </tbody>
  </table></div>
  <p class="sdl-note">Pobór z sieci z faktur (styczeń cały, razem z 1–12.01), pompa z licznika pompy ciepła, reszta domu to różnica. Grudzień: pobór to szacunek z licznika w rozdzielnicy i nie wchodzi do sumy.</p>
  <p><b>Co jest w tej reszcie.</b> Z pomiarów w Home Assistant wiemy, że rekuperator bierze ok. 1,6 kWh na dobę, serwer domowy pracujący całą dobę ok. 2 kWh na dobę (ok. 85–90 W), a Starlink ok. 0,4 kWh na dobę (ok. 17 W, pomiar mamy od grudnia). Do tego komputery, drukarka 3D i gniazdka z pomiarem: razem poza pompą latem ok. 6 kWh na dobę zmierzonych. Pozostałe ok. 8–9 kWh na dobę to odbiorniki bez pomiaru: kuchnia, pralka, zmywarka, czajnik, ładowarki i oświetlenie. Światła jeszcze nie mierzymy: w domu jest ok. 25 żarówek i lamp, a docelowo ma ich być ok. 40, więc to zużycie będzie rosło.</p>
  <p><b>Co z tego wynika, a co nie.</b> Duża część rachunku nie ma związku z ogrzewaniem, więc samo porównanie sum rocznych z okresem na grzałkach nie mówi, czy pompa się opłaca. Do tego trzeba porównać same kWh ogrzewania przy podobnej pogodzie, i to właśnie robimy na stronie pompy ciepła (kWh na stopień i COP). Zanim to się uda, nie twierdzimy ani że pompa się opłaca, ani że nie: pokazujemy dane takie, jakie są.</p>

  <div class="sdl-prad-soon"><b>Wkrótce: fotowoltaika 9,7 kWp i magazyn energii 20 kWh</b><br>Gdy instalacja ruszy, dołożymy tu, ile z tego poboru zniknie.</div>
  <?php echo sdl_sr_block('<p>Pobór energii z sieci (prawie całe zużycie domu, bez dużej fotowoltaiki): od 1.01 do 30.11.2026 ' . $f($tot) . ' kWh, średnia cena od 13.01 ' . $f($avg, 2) . ' zł/kWh brutto. Miesiące 2026 (kWh): ' . esc_html(implode(', ', array_map(function ($r) { return $r[1] . ' ' . $r[2]; }, $m))) . '. ' . esc_html(ucfirst($est_n)) . ': ' . $f($est[3]) . ' kWh, w tym pompa ciepła ' . $f($est[4]) . ' kWh. Okresy: ' . esc_html(implode('; ', array_map(function ($o) use ($f) { return $o[0] . ' ' . $f($o[1]) . ' kWh, ' . $f($o[1] / $o[2], 1) . ' kWh na dobę (' . $o[3] . ')'; }, $okresy))) . '.</p>'); ?>
</div>
<?php
    return ob_get_clean();
});

/* ---------- [sdl_grzalki] – rok na grzałkach kontra pompa ciepła (liczby z liczników, pokazywane w filmach) ---------- */
add_shortcode('sdl_grzalki', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $A = 'rKTyAxtBmX8'; $B = 'CftcsQWNF08';
    $kpi = function ($label, $val, $unit, $sub, $yt, $accent = '#f97316') {
        return '<div class="sdl-kpi" style="border-top-color:' . $accent . '"><div class="sdl-kpi-label">' . esc_html($label) . '</div><div class="sdl-kpi-val">' . $val . ($unit ? ' <small>' . esc_html($unit) . '</small>' : '') . '</div><div class="sdl-kpi-sub">' . $sub . '</div><div class="sdl-kpi-sub">' . $yt . '</div></div>';
    };
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-grzalki">
  <p class="sdl-bil-lead">Zanim pojawiła się pompa, dom przez cały 2025 rok grzały grzałki elektryczne w buforze. Grzałka zamienia 1 kWh prądu w 1 kWh ciepła – więc to idealny punkt odniesienia. Od 25 grudnia 2025 grzeje pompa ciepła. Poniżej liczby z liczników, które pokazuję w filmach – przy każdej jest link do minuty, w której o tym mówię.</p>
  <div class="sdl-kpis">
    <?php
    echo $kpi('Rok 2025 na grzałkach', '9 213', 'kWh', 'ogrzewanie i ciepła woda, od połowy kwietnia, 5 osób', sdl_yt($A, 1320, 'film'), '#7c8794');
    echo $kpi('Grudzień 2025 – grzałki', '61', 'kWh/dobę', '1 546 kWh w 25 dni, najwięcej 92 kWh w dobę', sdl_yt($B, 1327, 'film'), '#7c8794');
    echo $kpi('Styczeń 2026 – pompa', '33', 'kWh/dobę', '1 059 kWh w miesiącu (mediana 34,3), mrozy do −13 °C', sdl_yt($B, 861, 'film'));
    echo $kpi('O połowę mniej prądu', 'COP ≈ 2', '', 'przy ok. −12 °C, z porównania grzałek i pompy', sdl_yt($B, 1384, 'film'));
    echo $kpi('Przy ok. 0 °C', 'COP ≈ 3', '', '625 l wody o 8 °C cieplej = 5,8 kWh ciepła za 2 kWh prądu', sdl_yt($A, 2088, 'film'));
    echo $kpi('Starty sprężarki', '15', 'na dobę', 'średnio w styczniu, najwięcej 23 – czyli najwyżej raz na godzinę', sdl_yt($B, 1143, 'film'));
    ?>
  </div>
  <h3 class="sdl-bil-h">Ile mocy naprawdę potrzebuje ten dom</h3>
  <p class="sdl-bil-calc">Z grzałek da się to policzyć wprost. W najzimniejsze dni przed Wigilią 2025 (ok. −10 °C) grzałki zużyły 92 kWh na dobę. Ciepła woda brała wtedy ok. 10 kWh (w sierpniu, bez ogrzewania, średnio 9,5 kWh na dobę). Zostaje 82 kWh na ogrzewanie, czyli <b>ok. 3,4 kW</b> przez całą dobę. <?php echo sdl_yt($A, 1358, 'liczę to w filmie'); ?></p>
  <p>Dlatego pompa 15 kW w tym domu wcale się nie męczy: pracuje długo i spokojnie na bufor 625 l, zamiast co chwilę się włączać. Więcej o tym, skąd się biorą te liczby i ile według obliczeń traci dom, jest na <a href="/projekt/">stronie projektu</a>.</p>
  <h3 class="sdl-bil-h">„Pompa stanęła na mrozie”? Nie mróz, tylko prąd</h3>
  <p>Na początku lutego 2026, przy −15 °C, rano pompa stała. Nie zamarzła – w sieci było kilka bardzo krótkich zaników napięcia, po których elektronika weszła w tryb awaryjny. Wystarczyło ją wyłączyć i włączyć. Przy mrozie pracowała cały czas bez grzałek, a bufor zdążył przez ten czas utrzymać ciepło w domu. <?php echo sdl_yt($B, 60, 'opowiadam o tym'); ?></p>
  <h3 class="sdl-bil-h">Prognoza do sprawdzenia: styczeń 2027</h3>
  <p>W styczniu 2026 część ciepła uciekała przez podłogę – ziemia pod kontenerami siadła i pod domem hulał mróz. Szacowałem, że to 25–30% zużycia i że po naprawie styczeń powinien zamknąć się w <b>ok. 700 kWh zamiast 1 059</b>. <?php echo sdl_yt($B, 872, 'prognoza w filmie'); ?> Murek jest już zrobiony – w styczniu 2027 sprawdzimy to tutaj na żywo. Pierwszy sygnał już jest: na wykresie „zużycie na każdy stopień” wyżej ta jesień wychodzi wyraźnie poniżej średniej z zeszłej zimy.</p>
  <p class="sdl-note">Filmy: „Pompa ciepła zimą – czy działa i ile bierze prądu?” oraz „I mnie dopadło… Pompa ciepła stanęła przy mrozach”. Szczegółowe dane dobowe z grzałek (ze sterownika bufora) dołączymy do wykresów, gdy tylko go podłączymy – wtedy porównamy grzałki i pompę dzień po dniu przy tych samych temperaturach.</p>
</div>
<?php
    return ob_get_clean();
});

/* ---------- [sdl_miesiace] – zużycie energii przez pompę miesiąc po miesiącu od 1.01.2026 ----------
   Dane: sdl_heiko_days() (doby z bazy: kwh_day z importu z HA + bieżące odczyty). Wszystko liczone po stronie serwera, bez JS.
   Miejsce na etap 2: dane z automatyki zbiornika NOEL (dołożyć kolumnę/wiersz, gdy dane będą). */
function sdl_miesiace_data() {
    $tz = sdl_tz(); $now = new DateTime('now', $tz);
    $today = $now->format('Y-m-d');
    $days = sdl_heiko_days('2026-01-01');
    $M = [];
    foreach ($days as $d => $v) {
        if ($d < '2026-01-01' || $d >= $today || !isset($v['kwh'])) continue;   /* bieżącej doby nie liczymy – niepełna */
        $m = substr($d, 0, 7);
        if (!isset($M[$m])) $M[$m] = ['kwh' => 0, 'n' => 0, 'tn' => 0, 'ts' => 0, 'ck' => 0, 'cd' => 0, 'cn' => 0];
        $M[$m]['kwh'] += $v['kwh']; $M[$m]['n']++;
        if (isset($v['tout'])) {
            $M[$m]['tn']++; $M[$m]['ts'] += $v['tout'];
            if ($v['tout'] <= 12) { $M[$m]['ck'] += $v['kwh']; $M[$m]['cd'] += 20 - $v['tout']; $M[$m]['cn']++; }
        }
    }
    ksort($M);
    $out = [];
    foreach ($M as $m => $x) {
        $dim = (int) (new DateTime($m . '-01', $tz))->format('t');
        $out[] = [
            'm' => $m, 'kwh' => $x['kwh'], 'n' => $x['n'], 'dim' => $dim, 'full' => $x['n'] >= $dim,
            'perday' => $x['n'] ? $x['kwh'] / $x['n'] : null,
            'tavg' => $x['tn'] ? $x['ts'] / $x['tn'] : null, 'tn' => $x['tn'],
            'kpd' => $x['cn'] >= 5 && $x['cd'] > 0 ? $x['ck'] / $x['cd'] : null,
        ];
    }
    return $out;
}
add_shortcode('sdl_miesiace', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $rows = sdl_miesiace_data();
    if (!$rows) return '<div class="sdl-wrap sdl-bilans sdl-mies"><p>Brak danych.</p></div>';
    $mn = ['01' => 'styczeń', '02' => 'luty', '03' => 'marzec', '04' => 'kwiecień', '05' => 'maj', '06' => 'czerwiec', '07' => 'lipiec', '08' => 'sierpień', '09' => 'wrzesień', '10' => 'październik', '11' => 'listopad', '12' => 'grudzień'];
    $rom = ['01' => 'I', '02' => 'II', '03' => 'III', '04' => 'IV', '05' => 'V', '06' => 'VI', '07' => 'VII', '08' => 'VIII', '09' => 'IX', '10' => 'X', '11' => 'XI', '12' => 'XII'];
    $f = function ($x, $d = 0) { return number_format((float) $x, $d, ',', "\u{00A0}"); };
    $tot = 0; $max = 0; $maxm = null; $minm = null; $min = null;
    foreach ($rows as $r) {
        $tot += $r['kwh'];
        if ($r['full']) {
            if ($r['kwh'] > $max) { $max = $r['kwh']; $maxm = $r; }
            if ($min === null || $r['kwh'] < $min) { $min = $r['kwh']; $minm = $r; }
        }
    }
    $top = max(array_column($rows, 'kwh'));
    $first = $rows[0]['m'];
    $last = end($rows);
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-mies" id="zuzycie-miesiace">
  <p class="sdl-bil-lead">Ile prądu pobrała pompa ciepła w kolejnych miesiącach – od pierwszego pełnego miesiąca na pompie, czyli od stycznia 2026. To licznik całej pompy: sprężarka, wentylator, sterowanie i czuwanie. Ciepłą wodę i ogrzewanie liczymy razem; podział na CO i CWU mamy dopiero od 22 listopada.</p>
  <div class="sdl-kpis">
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Od 1 stycznia</div><div class="sdl-kpi-val"><?php echo $f($tot); ?> <small>kWh</small></div><div class="sdl-kpi-sub">do wczoraj, <?php echo count($rows); ?> kolejnych miesięcy</div></div>
    <?php if ($maxm) : ?><div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Najwięcej</div><div class="sdl-kpi-val"><?php echo $f($maxm['kwh']); ?> <small>kWh</small></div><div class="sdl-kpi-sub"><?php echo esc_html($mn[substr($maxm['m'], 5)]); ?> – średnio <?php echo $f($maxm['perday'], 1); ?> kWh na dobę</div></div><?php endif; ?>
    <?php if ($minm) : ?><div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Najmniej</div><div class="sdl-kpi-val"><?php echo $f($minm['kwh']); ?> <small>kWh</small></div><div class="sdl-kpi-sub"><?php echo esc_html($mn[substr($minm['m'], 5)]); ?> – średnio <?php echo $f($minm['perday'], 1); ?> kWh na dobę</div></div><?php endif; ?>
  </div>
  <h3 class="sdl-bil-h" id="zuzycie-wykres">Zużycie w miesiącach</h3>
  <div class="sdl-mies-chart" role="img" aria-label="Wykres słupkowy zużycia energii przez pompę w kolejnych miesiącach 2026, dane w tabeli poniżej">
    <?php foreach ($rows as $r) :
        $h = $top > 0 ? max(2, round(100 * $r['kwh'] / $top)) : 2; ?>
      <div class="sdl-mies-col<?php echo $r['full'] ? '' : ' is-part'; ?>">
        <div class="sdl-mies-val"><?php echo $f($r['kwh']); ?></div>
        <div class="sdl-mies-bar" style="height:<?php echo (int) $h; ?>%"></div>
        <div class="sdl-mies-lab"><?php echo esc_html($rom[substr($r['m'], 5)]); ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if (!$last['full']) : ?><p class="sdl-note">Ostatni słupek (<?php echo esc_html($mn[substr($last['m'], 5)]); ?>) jest niepełny: <?php echo (int) $last['n']; ?> z <?php echo (int) $last['dim']; ?> dób, bez dzisiejszej.</p><?php endif; ?>
  <h3 class="sdl-bil-h" id="zuzycie-tabela">Tabela</h3>
  <div class="sdl-table-wrap"><table class="sdl-table sdl-mies-table">
    <thead><tr><th>Miesiąc</th><th>kWh</th><th>Doby</th><th>kWh na dobę</th><th>Śr. temp. zewn.</th><th>kWh na stopień</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r) : ?>
      <tr>
        <td><?php echo esc_html($mn[substr($r['m'], 5)]); echo $r['full'] ? '' : ' <small>(niepełny)</small>'; ?></td>
        <td><b><?php echo $f($r['kwh'], 1); ?></b></td>
        <td><?php echo (int) $r['n']; ?>/<?php echo (int) $r['dim']; ?></td>
        <td><?php echo $r['perday'] !== null ? $f($r['perday'], 1) : '–'; ?></td>
        <td><?php echo $r['tavg'] !== null ? $f($r['tavg'], 1) . ' °C' : '–'; echo ($r['tavg'] !== null && $r['tn'] < $r['n']) ? ' <small>z ' . (int) $r['tn'] . ' dób</small>' : ''; ?></td>
        <td><?php echo $r['kpd'] !== null ? $f($r['kpd'], 2) : '–'; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <p class="sdl-note">„kWh na stopień” = zużycie ÷ (20 °C − średnia temperatura zewnętrzna doby), liczone tylko z dób o średniej do 12 °C, gdy jest ich co najmniej 5; w cieplejszych miesiącach pompa grzeje głównie wodę, więc ten wskaźnik nic nie mówi. Temperaturę zewnętrzną mamy od 20 stycznia 2026, więc styczeń jest policzony tylko z części dób. Czerwiec wyszedł wyżej niż maj i lipiec, choć był ciepły – na razie nie umiemy tego wyjaśnić z danych.</p>
  <div class="sdl-mies-next">
    <div class="sdl-mies-next-t">Zbiornik NOEL – dane z automatyki</div>
    <p>Tu dołożymy dane z automatyki zbiornika NOEL, obok zużycia pompy, miesiąc po miesiącu: ile ciepła faktycznie poszło do domu i do ciepłej wody, a ile prądu na to zużyła pompa. Na razie miejsce czeka na dane.</p>
  </div>
</div>
<?php
    return ob_get_clean();
});

/* ---------- [sdl_cop] – co naprawdę mówi COP: laboratorium kontra prawdziwa instalacja ---------- */
add_shortcode('sdl_cop', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $A = 'rKTyAxtBmX8'; $B = 'CftcsQWNF08';
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-cop">
  <p class="sdl-bil-lead">Producenci chwalą się COP 4,5 i więcej. U nas zimą wychodzi ok. 2–3. Czy to znaczy, że pompa jest słaba? Nie – to znaczy, że porównujemy dwie zupełnie różne rzeczy. Poniżej porządkujemy, co i jak mierzymy, z czym to porównujemy i dlaczego na prawdziwej instalacji łatwo się rozczarować.</p>

  <h3 class="sdl-bil-h">Uczciwe zastrzeżenie: COP na razie szacujemy</h3>
  <p>COP to stosunek ciepła oddanego przez pompę do zużytego prądu. Prąd mierzymy dokładnie, ale ciepła – jeszcze nie, bo nie mamy ciepłomierza. Dlatego wszystkie liczby poniżej to szacunki z dwóch niezależnych metod, a nie pomiar.</p>

  <h3 class="sdl-bil-h">Co już wiemy z naszych danych</h3>
  <div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Przy ok. −10…−12 °C</div><div class="sdl-kpi-val">≈ 1,9–2</div><div class="sdl-kpi-sub">porównanie zużycia grzałek i pompy przy podobnych mrozach</div><div class="sdl-kpi-sub"><?php echo sdl_yt($B, 1384, 'film'); ?></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Punkt biwalentny, ok. −7 °C</div><div class="sdl-kpi-val">≈ 2,3–2,6</div><div class="sdl-kpi-sub">szacunek – wartość pośrednia między dwoma pomiarami obok, nie pomiar</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Przy ok. 0 °C</div><div class="sdl-kpi-val">≈ 3</div><div class="sdl-kpi-sub">bufor 625 l ogrzany o 8 °C: 5,8 kWh ciepła za 2 kWh prądu</div><div class="sdl-kpi-sub"><?php echo sdl_yt($A, 2088, 'film'); ?></div></div>
  </div>
  <p>Punkt biwalentny to temperatura zewnętrzna, poniżej której sama pompa przestaje wystarczać i trzeba ją wspierać (np. grzałką). W naszym klimacie przyjmuje się go zwykle w okolicach −7 °C – i to jest też jeden ze standardowych punktów, w których bada się pompy (A-7/W35). Nasza pompa 15 kW przy tej temperaturze ma jeszcze ogromny zapas mocy, więc w praktyce pracuje bez grzałki nawet w największe mrozy.</p>

  <h3 class="sdl-bil-h">Skąd u producentów COP 4,5 i więcej</h3>
  <p>Te liczby są prawdziwe – ale zmierzone w zupełnie innych warunkach niż u nas zimą. Najczęściej podaje się punkt <b>A7/W35</b>: +7 °C powietrza na zewnątrz i woda 35 °C, w laboratorium, w stanie ustalonym. Bez odszraniania, bez strat bufora i wężownicy, bez podgrzewania ciepłej wody do 48 °C.</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Warunki badania</th><th scope="col">Na zewnątrz</th><th scope="col">Woda</th><th scope="col">Typowy COP nowoczesnej pompy inwerterowej</th></tr></thead>
    <tbody>
      <tr><td>A7/W35 – „katalogowy”</td><td>+7 °C</td><td>35 °C</td><td>4–5</td></tr>
      <tr><td>A2/W35</td><td>+2 °C</td><td>35 °C</td><td>3,5–4</td></tr>
      <tr><td>A-7/W35 – okolice punktu biwalentnego</td><td>−7 °C</td><td>35 °C</td><td>2,5–3</td></tr>
    </tbody>
  </table></div>
  <p>W warunkach A7/W35 COP 4–5 osiąga większość nowoczesnych pomp inwerterowych – także te tańsze. O wyniku decyduje przede wszystkim różnica między temperaturą powietrza a temperaturą wody, a dopiero potem marka. Każdy stopień niższej temperatury wody to mniej więcej 2–3% lepszy COP.</p>

  <h3 class="sdl-bil-h">Dlaczego u nas zimą wychodzi mniej</h3>
  <ul>
    <li><b>Bufor grzejemy do 41–44 °C</b>, a nie do 35 °C.</li>
    <li><b>Wężownica w buforze zabiera 2–3 stopnie.</b> Ciepło na maty odbieramy miedzianą wężownicą w dolnej części zbiornika. Żeby wymiana w ogóle zaszła, woda w zbiorniku musi być cieplejsza od wody w wężownicy – u nas o co najmniej 2–3 K. <?php echo sdl_yt($B, 632, 'pokazuję to w filmie'); ?></li>
    <li><b>Maty dostają ok. 35–38 °C</b> zamiast ok. 30 °C – przez wychłodzoną podłogę (zanim powstał murek) i za małą powierzchnię mat (88 m² na 102 m² domu).</li>
    <li><b>W zużyciu jest też ciepła woda 48 °C i odszranianie</b> – a tego w teście katalogowym nie ma.</li>
  </ul>
  <p>W sumie pompa pracuje na wodzie o 8–10 stopni cieplejszej niż w teście A/W35. Samo to obniża COP o 20–25% – niezależnie od tego, jaka to pompa.</p>
  <p class="sdl-bil-calc">Przykład z dziś: jeśli na zaworze mieszającym potrzebuję 31 °C na maty, nie mogę trzymać w zbiorniku 30–35 °C ani 31–36 °C. Muszę mieć więcej, bo co najmniej 3 K tracę na wężownicy – i pompa musi grzać wodę do wyższej temperatury, czyli z gorszym COP. Gdyby zamiast wężownicy pracował wymiennik płytowy dobrany do układu pompa – bufor – wymiennik – maty, strata na wymianie spadłaby do ok. 0,6–1 K. To 2–2,5 stopnia niższa temperatura w zbiorniku, czyli ok. 5–7% lepszy COP tylko z tego jednego powodu.</p>

  <h3 class="sdl-bil-h">Jakość instalacji też ma znaczenie</h3>
  <p>Na wynik pompy wpływa nie tylko temperatura wody, ale cała hydraulika. Za małe przekroje rur, źle dobrane przepływy, a nawet kształtki i zawory – w tym samym nominalnym wymiarze dwóch producentów potrafi mieć wyraźnie inny przekrój wewnętrzny, a więc inne opory i inny przepływ w l/min. Każdy taki opór to większa różnica temperatur na wymienniku pompy, wyższa temperatura zasilania potrzebna do oddania tego samego ciepła i więcej pracy pompy obiegowej. Na papierze dwie instalacje z tą samą pompą wyglądają identycznie, w praktyce mogą różnić się COP o kilkadziesiąt procent. <?php echo sdl_yt($A, 686, 'mówię o tym w filmie'); ?></p>

  <h3 class="sdl-bil-h">Czy nasze Heiko osiągnie COP 4–5?</h3>
  <p>Spodziewam się, że tak – w ciepłe dni jesieni i wiosny, przy +7…+12 °C na zewnątrz i buforze ok. 35 °C. A po naprawie podłogi (murek już jest) i z większym buforem w garażu, czyli z niższą temperaturą wody, także częściej zimą. Sprawdzimy to na prawdziwych danych, na trzy sposoby:</p>
  <ol>
    <li><b>Z cykli bufora w Home Assistant</b> – wybierzemy cykle grzania, w których maty prawie nie odbierały ciepła, policzymy ciepło z przyrostu temperatur w buforze i prąd z licznika, a wyniki pogrupujemy według temperatury na zewnątrz. Zobaczymy COP przy 0, +5 i +10 °C.</li>
    <li><b>Z danych z grzałek</b> – to najlepsza metoda dla całego sezonu. Grzałka ma COP równy 1, więc stosunek „kWh na stopień” na grzałkach i na pompie to prawdziwy sezonowy COP.</li>
    <li><b>Z ciepłomierza</b> – dokładny pomiar w każdej chwili, bez szacowania.</li>
  </ol>
  <p class="sdl-note">Typowe wartości COP w tabeli to orientacyjne zakresy dla nowoczesnych pomp powietrze–woda w warunkach badań według norm (woda 35 °C); konkretne modele różnią się między sobą. Nasze wartości to szacunki do czasu montażu ciepłomierza.</p>
</div>
<?php
    return ob_get_clean();
});

/* ---------- COP z cykli bufora: bilans energii zbiornika NOEL (bez ciepłomierza) ----------
   Ciepło cyklu = przyrost energii w buforze (0,727 kWh/K = 625 l wody netto, średnia z trzech czujników)
   + ciepło oddane w tym czasie na maty (z tempa stygnięcia bufora przed i po cyklu). Prąd = przyrost licznika pompy.
   Cykle zapisujemy jako urządzenie heiko_cop (metryki cop, tout, kind 0=CO/1=CWU, el, dur, tb, te) – zaczytane z HA
   (dokładność 1 min) albo wykrywane tutaj z odczytów co 5 min. */
define('SDL_TANK_KWH_K', 0.727);

/* Jednorazowo (1.65.3): zapisane cykle COP liczono z 0,738 kWh/K (635 l); pojemność netto to 625 l = 0,727 kWh/K.
   Ciepło z bufora = (te − tb) · k, więc COP_nowy = COP − (te − tb) · 0,011 / prąd cyklu. */
add_action('init', function () {
    if (get_option('sdl_cop_rescale_625')) return;
    global $wpdb; $t = sdl_table();
    $rows = $wpdb->get_results("SELECT ts, metric, value FROM $t WHERE device='heiko_cop' AND metric IN ('cop','el','tb','te')");
    $c = [];
    foreach ($rows as $r) $c[$r->ts][$r->metric] = (float) $r->value;
    $n = 0;
    foreach ($c as $ts => $m) {
        if (!isset($m['cop'], $m['el'], $m['tb'], $m['te']) || $m['el'] <= 0) continue;
        $new = round($m['cop'] - ($m['te'] - $m['tb']) * (0.738 - 0.727) / $m['el'], 2);
        $wpdb->update($t, ['value' => $new], ['device' => 'heiko_cop', 'metric' => 'cop', 'ts' => $ts], ['%f'], ['%s', '%s', '%s']);
        $n++;
    }
    update_option('sdl_cop_rescale_625', $n . ' @ ' . gmdate('c'), false);
});

function sdl_cop_catalog() {
    /* instrukcja Heiko Thermal 15, tabela wydajności grzewczej, sprężarka 49 Hz (typowa modulacja) */
    return [
        'w35' => [[-15, 2.51], [-7, 3.17], [2, 4.47], [7, 5.18], [12, 5.88]],
        'w55' => [[-15, 1.26], [-7, 1.69], [2, 2.29], [7, 2.74], [12, 3.12]],
    ];
}

/* Heiko Thermal 15 – wydajność grzewcza z instrukcji montażu (2023), str. 26–27: [kW ciepła, kW prądu] */
function sdl_heiko_moce() {
    return [
        'w35' => [
            12 => [36 => [8.456, 1.380], 49 => [11.328, 1.928], 55 => [12.706, 2.196], 66 => [15.327, 2.706]],
            7  => [36 => [7.345, 1.538], 49 => [10.224, 1.975], 55 => [11.548, 2.251], 66 => [13.661, 2.801], 76 => [15.516, 3.297]],
            2  => [36 => [6.276, 1.436], 49 => [8.942, 2.001], 55 => [10.155, 2.280], 66 => [11.914, 2.778], 76 => [13.829, 3.271]],
            -7 => [36 => [4.477, 1.498], 49 => [6.479, 2.047], 55 => [7.375, 2.288], 66 => [8.981, 2.730], 76 => [10.570, 3.150]],
            -15 => [36 => [3.385, 1.493], 49 => [4.791, 1.910], 55 => [5.448, 2.147], 66 => [6.752, 2.602], 76 => [8.026, 3.022]],
        ],
        'w55' => [
            12 => [36 => [6.380, 2.245], 49 => [9.555, 3.062], 55 => [10.519, 3.446], 66 => [12.550, 4.129]],
            7  => [36 => [5.317, 2.249], 49 => [8.388, 3.066], 55 => [9.396, 3.429], 66 => [11.063, 4.100], 76 => [12.916, 4.804]],
            2  => [36 => [4.450, 2.193], 49 => [6.987, 3.047], 55 => [8.202, 3.373], 66 => [9.600, 4.133], 76 => [11.552, 4.819]],
            -7 => [36 => [3.238, 2.097], 49 => [4.799, 2.833], 55 => [5.587, 3.247], 66 => [6.985, 3.868], 76 => [8.367, 4.537]],
            -15 => [36 => [2.065, 2.062], 49 => [3.396, 2.687], 55 => [4.009, 3.022], 66 => [5.360, 3.690], 76 => [6.233, 4.253]],
        ],
    ];
}

function sdl_heiko_moce_html() {
    $D = sdl_heiko_moce(); $hz = [36, 49, 55, 66, 76];
    $need = function ($t) { return max(0, 0.097 * (20 - $t)); };   /* strata domu ok. 97 W/K */
    $out = '<div class="sdl-cap"><input type="radio" name="sdl-cap-w" id="sdl-cap-35" checked><input type="radio" name="sdl-cap-w" id="sdl-cap-55">'
         . '<div class="sdl-cap-head"><span class="sdl-cap-title">Heiko Thermal 15 – ile ciepła daje przy różnych temperaturach</span>'
         . '<span class="sdl-range"><label for="sdl-cap-35">woda 35 °C</label><label for="sdl-cap-55">woda 55 °C</label></span></div>';
    foreach ($D as $w => $rows) {
        $out .= '<div class="sdl-cap-tbl sdl-cap-' . $w . '"><div class="sdl-table-wrap"><table class="sdl-table"><caption class="sdl-sr">Wydajność grzewcza Heiko Thermal 15 przy wodzie ' . ($w === 'w35' ? '35' : '55') . ' °C: moc grzewcza w kW i COP dla częstotliwości sprężarki</caption><thead><tr><th scope="col">Na zewnątrz</th>';
        foreach ($hz as $h) $out .= '<th scope="col">' . $h . ' Hz</th>';
        $out .= '<th scope="col">Dom potrzebuje</th></tr></thead><tbody>';
        foreach ($rows as $t => $r) {
            $n = $need($t);
            $out .= '<tr><th scope="row">' . ($t > 0 ? '+' : ($t < 0 ? '−' : '')) . abs($t) . ' °C</th>';
            foreach ($hz as $h) {
                if (!isset($r[$h])) { $out .= '<td class="sdl-cap-na">–</td>'; continue; }
                [$q, $p] = $r[$h]; $cop = $q / $p; $a = round(0.12 + 0.55 * min(1, $q / 15.5), 2);
                $out .= '<td style="background:rgba(249,115,22,' . $a . ')"><b>' . sdl_num($q, 1) . '</b> kW<span>COP ' . sdl_num($cop, 1) . '</span></td>';
            }
            $out .= '<td class="sdl-cap-need"><b>' . sdl_num($n, 1) . '</b> kW</td></tr>';
        }
        $out .= '</tbody></table></div></div>';
    }
    $out .= '<p class="sdl-cap-mob">Na telefonie widać kolumny 36 i 66 Hz – obróć telefon poziomo, żeby zobaczyć wszystkie.</p>';
    $out .= '<p class="sdl-note">Źródło: instrukcja montażu Heiko Thermal (2023), tabele wydajności grzewczej modelu Thermal 15 (str. 26–27); COP = moc grzewcza ÷ moc pobierana. Przy +12 °C producent nie podaje 76 Hz. „Dom potrzebuje” – nasze pomiary: ok. 97 W na każdy stopień różnicy między 20 °C w domu a temperaturą na zewnątrz.</p></div>';
    return $out;
}

function sdl_cop_detect() {
    global $wpdb; $t = sdl_table();
    $last = $wpdb->get_var("SELECT MAX(ts) FROM $t WHERE device='heiko_cop' AND metric='cop'");
    $from = max($last ? strtotime($last . ' UTC') + 3600 : 0, time() - 4 * 86400);
    $to = time() - 5400;
    if ($to - $from < 3 * 3600) return 0;
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT ts, metric, value FROM $t WHERE device='heiko' AND metric IN ('power','noel_top','noel_mid','noel_bot','energy_total','energy_cwu','outdoor') AND ts BETWEEN %s AND %s ORDER BY ts",
        gmdate('Y-m-d H:i:s', $from - 7200), gmdate('Y-m-d H:i:s', $to)));
    $by = [];
    foreach ($rows as $r) $by[$r->ts][$r->metric] = (float) $r->value;
    $P = [];
    foreach ($by as $ts => $v) {
        if (!isset($v['power'], $v['noel_top'], $v['noel_mid'], $v['noel_bot'], $v['energy_total'])) continue;
        $P[] = ['t' => strtotime($ts . ' UTC'), 'p' => $v['power'], 'E' => SDL_TANK_KWH_K * ($v['noel_top'] + $v['noel_mid'] + $v['noel_bot']) / 3,
                'kwh' => $v['energy_total'], 'cwu' => $v['energy_cwu'] ?? null, 'o' => $v['outdoor'] ?? null];
    }
    $n = count($P); if ($n < 40) return 0;
    $on = function ($i) use ($P) { return $P[$i]['p'] > 300; };
    $runs = []; $i = 0;
    while ($i < $n) {
        if (!$on($i)) { $i++; continue; }
        $a = $i; $b = $i;
        while ($b + 1 < $n && ($on($b + 1) || ($b + 2 < $n && $on($b + 2)))) $b++;
        $runs[] = [$a, $b]; $i = $b + 1;
    }
    $slope = function ($a, $b) use ($P) {
        $x = []; $y = [];
        for ($k = $a; $k <= $b; $k++) { $x[] = $P[$k]['t'] / 3600; $y[] = $P[$k]['E']; }
        $m = count($x); if ($m < 6) return null;
        $mx = array_sum($x) / $m; $my = array_sum($y) / $m; $sxx = 0; $sxy = 0;
        for ($k = 0; $k < $m; $k++) { $sxx += ($x[$k] - $mx) ** 2; $sxy += ($x[$k] - $mx) * ($y[$k] - $my); }
        return $sxx > 0 ? $sxy / $sxx : null;
    };
    $found = 0;
    foreach ($runs as $r => [$a, $b]) {
        if ($b - $a < 3 || $a < 7 || $b + 8 >= $n) continue;
        if ($P[$a]['t'] < $from) continue;
        $prevEnd = $r > 0 ? $runs[$r - 1][1] : -100; $nextStart = isset($runs[$r + 1]) ? $runs[$r + 1][0] : $n + 100;
        $pa = max($a - 12, $prevEnd + 2); $pb = $a - 1; $qa = $b + 2; $qb = min($b + 14, $nextStart - 1, $n - 1);
        if ($pb - $pa < 5 || $qb - $qa < 5) continue;
        $s1 = $slope($pa, $pb); $s2 = $slope($qa, $qb);
        if ($s1 === null || $s2 === null) continue;
        $i0 = $a - 1; $i1 = $b + 2;
        $dh = ($P[$i1]['t'] - $P[$i0]['t']) / 3600;
        $heat = ($P[$i1]['E'] - $P[$i0]['E']) - ($s1 + $s2) / 2 * $dh;
        $el = $P[$i1]['kwh'] - $P[$i0]['kwh'];
        if ($el < 0.4) continue;
        $cop = $heat / $el;
        if ($cop < 1 || $cop > 7) continue;
        $cw = ($P[$i1]['cwu'] !== null && $P[$i0]['cwu'] !== null) ? ($P[$i1]['cwu'] - $P[$i0]['cwu']) / $el : 0;
        $os = []; for ($k = $a; $k <= $b; $k++) if ($P[$k]['o'] !== null) $os[] = $P[$k]['o'];
        if (!$os) continue;
        $ts = gmdate('Y-m-d H:i:s', $P[$a]['t']);
        if ($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $t WHERE device='heiko_cop' AND metric='cop' AND ts BETWEEN %s AND %s",
            gmdate('Y-m-d H:i:s', $P[$a]['t'] - 1800), gmdate('Y-m-d H:i:s', $P[$a]['t'] + 1800)))) continue;
        $vals = ['cop' => round($cop, 2), 'tout' => round(array_sum($os) / count($os), 1), 'kind' => $cw > 0.5 ? 1 : 0, 'el' => round($el, 2),
                 'dur' => round(($P[$b]['t'] - $P[$a]['t']) / 3600 + 1 / 12, 2), 'tb' => round($P[$i0]['E'] / SDL_TANK_KWH_K, 1), 'te' => round($P[$i1]['E'] / SDL_TANK_KWH_K, 1)];
        foreach ($vals as $m => $v) $wpdb->insert($t, ['device' => 'heiko_cop', 'metric' => $m, 'ts' => $ts, 'value' => $v], ['%s', '%s', '%s', '%f']);
        $found++;
    }
    return $found;
}

function sdl_cop_bins($cyc) {
    $edges = [[-30, -5, 'poniżej −5 °C'], [-5, -1, '−5…−1 °C'], [-1, 1, 'ok. 0 °C'], [1, 3, '+1…+3 °C'], [3, 6, '+3…+6 °C'], [6, 10, '+6…+10 °C'], [10, 40, 'powyżej +10 °C']];
    $out = [];
    foreach ($edges as [$lo, $hi, $label]) {
        $v = []; foreach ($cyc as $c) if ($c['kind'] == 0 && $c['tout'] >= $lo && $c['tout'] < $hi) $v[] = $c['cop'];
        if (!$v) continue;
        $out[] = ['label' => $label, 'n' => count($v), 'avg' => round(array_sum($v) / count($v), 2), 'max' => max($v)];
    }
    return $out;
}

function sdl_cop_data() {
    return sdl_cached('cop2', function () {
        global $wpdb; $t = sdl_table();
        sdl_cop_detect();
        $rows = $wpdb->get_results("SELECT ts, metric, value FROM $t WHERE device='heiko_cop' ORDER BY ts");
        $by = [];
        foreach ($rows as $r) $by[$r->ts][$r->metric] = (float) $r->value;
        $cyc = [];
        foreach ($by as $ts => $v) {
            if (!isset($v['cop'], $v['tout'])) continue;
            $cyc[] = ['ts' => strtotime($ts . ' UTC'), 'cop' => $v['cop'], 'tout' => $v['tout'], 'kind' => (int) ($v['kind'] ?? 0),
                      'el' => $v['el'] ?? null, 'dur' => $v['dur'] ?? null, 'tb' => $v['tb'] ?? null, 'te' => $v['te'] ?? null];
        }
        $co = array_values(array_filter($cyc, function ($c) { return $c['kind'] == 0; }));
        $best = null; foreach ($co as $c) if (!$best || $c['cop'] > $best['cop']) $best = $c;
        return ['cycles' => $cyc, 'bins' => sdl_cop_bins($cyc), 'catalog' => sdl_cop_catalog(), 'n' => count($cyc), 'n_co' => count($co),
                'best' => $best, 'first' => $cyc ? $cyc[0]['ts'] : null];
    }, 1800);
}

/* SCOP – (1) SPF zmierzony: suma ciepła ÷ suma prądu ze wszystkich cykli bufora (CO + CWU);
   (2) prognoza sezonu metodą przedziałów temperatury: COP z cykli w przedziałach 3 K (ważony prądem),
   poza zmierzonym zakresem – katalog Heiko (woda ok. 40 °C) przeskalowany do naszego wyniku na skraju zakresu,
   w mrozie dodatkowo −2 %/K (krzywa grzewcza podnosi temperaturę wody); doby sezonu (IX–V, śr. < 15 °C)
   z historii temperatury, brakujące doby (np. XII–połowa I) z rozkładu normalnego 0,6 ± 4 °C (klimat Poznania).
   Zapotrzebowanie CO ∝ (16 °C − t), CWU – średnie zmierzone ciepło na dobę. */
function sdl_scop_est($D) {
    return sdl_cached('scop3', function () use ($D) {
        $cyc = $D['cycles']; if (!$cyc) return null;
        $Q = [0 => 0, 1 => 0]; $E = [0 => 0, 1 => 0]; $bins = [0 => [], 1 => []]; $dayq = []; $tz = sdl_tz();
        foreach ($cyc as $c) {
            if (empty($c['el'])) continue;
            $k = $c['kind'] ? 1 : 0; $q = $c['cop'] * $c['el'];
            $Q[$k] += $q; $E[$k] += $c['el']; $tw = ($tw ?? 0) + $c['tout'] * $c['el'];
            $b = (int) (floor(($c['tout'] + 7) / 3) * 3 - 7);
            $bins[$k][$b]['q'] = ($bins[$k][$b]['q'] ?? 0) + $q; $bins[$k][$b]['e'] = ($bins[$k][$b]['e'] ?? 0) + $c['el'];
            $d = wp_date('Y-m-d', $c['ts'], $tz); $dayq[$d][$k] = ($dayq[$d][$k] ?? 0) + $q;
        }
        if ($E[0] + $E[1] <= 0) return null;
        $cat = sdl_cop_catalog(); $catx = array_column($cat['w35'], 0);
        $cat40 = function ($t) use ($cat, $catx) {
            $a = []; foreach ($cat['w35'] as $i => [$x, $v]) $a[] = $v + 0.25 * ($cat['w55'][$i][1] - $v);
            return sdl_interp($t, $catx, $a);
        };
        $curve = function ($k) use ($bins, $cat40) {
            $pts = []; ksort($bins[$k]);
            foreach ($bins[$k] as $b => $v) if ($v['e'] >= 2) $pts[] = [$b + 1.5, $v['q'] / $v['e']];
            if (!$pts) return null;
            $lo = $pts[0]; $hi = end($pts); $rl = $lo[1] / $cat40($lo[0]); $rh = $hi[1] / $cat40($hi[0]);
            for ($t = floor($lo[0]) - 1; $t >= -20; $t -= 1) array_unshift($pts, [$t, $rl * $cat40($t) * max(0.6, 1 - 0.02 * ($lo[0] - $t))]);
            for ($t = ceil($hi[0]) + 1; $t <= 16; $t += 1) $pts[] = [$t, $rh * $cat40($t)];
            return $pts;
        };
        $cv = [0 => $curve(0), 1 => $curve(1)]; if (!$cv[0]) return null;
        $at = function ($k, $t) use ($cv) { $p = $cv[$k] ?: $cv[0]; return sdl_interp($t, array_column($p, 0), array_column($p, 1)); };
        /* temperatury sezonu: dla każdego dnia IX–V najnowszy dostępny rok */
        $days = sdl_heiko_days('2025-08-01'); $md = [];
        foreach ($days as $d => $v) if (isset($v['tout'])) { $m = (int) substr($d, 5, 2); if ($m >= 9 || $m <= 5) $md[substr($d, 5)] = $v['tout']; }
        $T = []; $miss = 0;
        for ($i = 0; $i < 273; $i++) { $key = date('m-d', strtotime("2026-09-01 +$i day")); if (isset($md[$key])) $T[] = $md[$key]; else $miss++; }
        for ($i = 0; $i < $miss; $i++) { $p = ($i + 0.5) / $miss; $T[] = 0.6 + 4.0 * sdl_norm_inv($p); }
        /* współczynnik zapotrzebowania CO i ciepło CWU na dobę z pełnych dób pomiaru */
        $hs = 0; $hd = 0; $wq = 0; $wn = 0; $first = wp_date('Y-m-d', $cyc[0]['ts'], $tz); $last = wp_date('Y-m-d', end($cyc)['ts'], $tz);
        foreach ($dayq as $d => $q) {
            if ($d == $first || $d == $last || empty($q[0]) || !isset($days[$d]['tout'])) continue;
            $hs += $q[0] + ($q[1] ?? 0); $hd += max(1, 16 - $days[$d]['tout']); $wn++;
        }
        /* ciepła woda: ok. 10 kWh ciepła na dobę (sierpień 2025 na grzałkach: 9,5 kWh/dobę z prądu = z ciepła);
           cykle CWU z bufora grzeją też dolną część zbiornika, więc ich ciepło to nie samo zapotrzebowanie CWU */
        $W = 10.0; $H = $hd ? max(0.5, ($hs - $W * $wn) / $hd) : 2.0;
        $run = function ($shift) use ($T, $H, $W, $at) {
            $qc = 0; $ec = 0; $qw = 0; $ew = 0;
            foreach ($T as $t0) { $t = $t0 + $shift; if ($t0 >= 15) continue;
                $q = $H * max(0, 16 - $t); $qc += $q; $ec += $q / $at(0, $t); $qw += $W; $ew += $W / $at(1, $t); }
            return ['co' => $ec ? $qc / $ec : null, 'all' => ($ec + $ew) ? ($qc + $qw) / ($ec + $ew) : null, 'cwu_share' => ($qc + $qw) ? $qw / ($qc + $qw) : 0, 'heat' => $qc + $qw, 'el' => $ec + $ew];
        };
        $tab = [];
        foreach ([[-30, -7, 'poniżej −7 °C'], [-7, -3, '−7…−3 °C'], [-3, 1, '−3…+1 °C'], [1, 5, '+1…+5 °C'], [5, 9, '+5…+9 °C'], [9, 15, '+9…+15 °C']] as [$lo, $hi, $lab]) {
            $n = 0; $q = 0; $tq = 0; foreach ($T as $t) if ($t >= $lo && $t < $hi) { $n++; $qq = $H * max(0, 16 - $t); $q += $qq; $tq += $qq * $t; }
            $tm = $q ? $tq / $q : ($lo + $hi) / 2;
            $meas = false; foreach ($bins[0] as $b => $v) if ($v['e'] >= 2 && $b + 1.5 >= $lo - 1 && $b + 1.5 < $hi + 1) $meas = true;
            $tab[] = ['label' => $lab, 'days' => $n, 'q' => $q, 'cop' => $at(0, $tm), 'meas' => $meas];
        }
        $qt = array_sum(array_column($tab, 'q')); foreach ($tab as &$r) $r['share'] = $qt ? 100 * $r['q'] / $qt : 0; unset($r);
        return ['spf' => ($Q[0] + $Q[1]) / ($E[0] + $E[1]), 'spf_co' => $E[0] ? $Q[0] / $E[0] : null, 'spf_cwu' => $E[1] ? $Q[1] / $E[1] : null, 'spf_cwu_q' => $Q[1],
                'heat' => $Q[0] + $Q[1], 'el' => $E[0] + $E[1], 'tavg' => $tw / ($E[0] + $E[1]), 'from' => $cyc[0]['ts'], 'to' => end($cyc)['ts'],
                'est' => $run(0), 'cold' => $run(-2), 'miss' => $miss, 'tab' => $tab, 'H' => $H, 'W' => $W];
    }, 1800);
}

function sdl_interp($x, $xs, $ys) {
    $n = count($xs); if ($x <= $xs[0]) return $ys[0]; if ($x >= $xs[$n - 1]) return $ys[$n - 1];
    for ($i = 1; $i < $n; $i++) if ($x <= $xs[$i]) return $ys[$i - 1] + ($ys[$i] - $ys[$i - 1]) * ($x - $xs[$i - 1]) / ($xs[$i] - $xs[$i - 1]);
    return $ys[$n - 1];
}

/* odwrotna dystrybuanta rozkładu normalnego (Acklam) */
function sdl_norm_inv($p) {
    $a = [-39.69683028665376, 220.9460984245205, -275.9285104469687, 138.3577518672690, -30.66479806614716, 2.506628277459239];
    $b = [-54.47609879822406, 161.5858368580409, -155.6989798598866, 66.80131188771972, -13.28068155288572];
    $c = [-0.007784894002430293, -0.3223964580411365, -2.400758277161838, -2.549732539343734, 4.374664141464968, 2.938163982698783];
    $d = [0.007784695709041462, 0.3224671290700398, 2.445134137142996, 3.754408661907416];
    if ($p < 0.02425) { $q = sqrt(-2 * log($p)); return ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1); }
    if ($p > 1 - 0.02425) { $q = sqrt(-2 * log(1 - $p)); return -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1); }
    $q = $p - 0.5; $r = $q * $q;
    return ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1);
}

add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/cop', ['methods' => 'GET', 'callback' => function () { return sdl_cop_data(); }, 'permission_callback' => '__return_true']);
});

/* ---------- [sdl_cop_pomiar] – COP zmierzony z cykli bufora, porównany z katalogiem (wykład krok po kroku) ---------- */
add_shortcode('sdl_cop_pomiar', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl-cop', SDL_URL . 'assets/sdl-cop.js', ['chartjs'], SDL_VER, true);
    wp_localize_script('sdl-cop', 'SDLCOP', ['api' => esc_url_raw(rest_url('sdl/v1/cop'))]);
    $D = sdl_cop_data(); $tz = sdl_tz();
    $since = $D['first'] ? wp_date('j.m.Y', $D['first'], $tz) : '';
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-cop-m">
  <p class="sdl-bil-lead">W poprzedniej części wyjaśniliśmy, czym jest COP i dlaczego katalog to nie to samo co dom. Teraz sprawdzamy to na liczbach: policzyliśmy COP naszej pompy z prawdziwych cykli pracy – bez ciepłomierza – i porównaliśmy z tabelami producenta. Wynik: <b>przy około +6…+9 °C na zewnątrz Heiko już osiąga COP 4 i więcej</b>.</p>

  <h3 class="sdl-bil-h">1. Pytanie</h3>
  <p>Czy nasza pompa w prawdziwej instalacji – z buforem 625 l, wężownicą i ciepłą wodą – osiąga COP 4–5, którym chwalą się producenci? A jeśli nie zawsze, to w jakich warunkach tak, a w jakich nie?</p>

  <h3 class="sdl-bil-h">2. Metoda: bufor jako ciepłomierz</h3>
  <div class="sdl-card" id="pojemnosc-zbiornika" style="border-left:4px solid #3b82f6;padding:12px 16px;margin:12px 0"><p style="margin:0"><b>Ile naprawdę mieści nasz zbiornik?</b> Nazwa zasobnika to NOEL 700, bo tak nazywa się jego typoszereg w katalogu. Rzeczywista pojemność netto, czyli ilość wody, którą da się podgrzać, wynosi u nas <b>625 litrów</b>. Wszystkie obliczenia na tej stronie (bilans ciepła w zbiorniku, COP i SCOP z cykli, przykłady) liczymy z 625 l, czyli 0,73 kWh na każdy stopień. Staramy się liczyć jak najdokładniej, w granicach rozsądku: czujniki mają swoje błędy, a woda w zbiorniku nie ma wszędzie tej samej temperatury, więc wyniki traktujemy jako dobre oszacowania, nie pomiary laboratoryjne.</p></div>
  <p>Bufor NOEL (typoszereg 700 l) mieści 625 litrów wody netto. Podgrzanie litra wody o 1 °C wymaga 1,163 Wh, więc cały zbiornik magazynuje <b>ok. 0,73 kWh na każdy stopień</b>. Jeśli wiemy, o ile podniosła się temperatura w zbiorniku podczas pracy sprężarki, wiemy, ile ciepła do niego trafiło.</p>
  <ol>
    <li><b>Cykl pracy.</b> Bierzemy każdy pełny cykl sprężarki: od startu do zatrzymania.</li>
    <li><b>Energia w buforze.</b> Średnia z trzech czujników na zbiorniku (góra, środek, dół) przed cyklem i po nim – różnica razy 0,73 kWh/K.</li>
    <li><b>Ciepło zabrane przez maty.</b> W trakcie grzania dom nadal pobiera ciepło. Ile? Mierzymy, jak szybko bufor stygnie tuż przed cyklem i tuż po nim, i przyjmujemy średnie tempo dla czasu cyklu.</li>
    <li><b>Prąd.</b> Przyrost licznika energii pompy w tym samym czasie.</li>
    <li><b>COP cyklu</b> = (przyrost energii w buforze + ciepło oddane na maty) ÷ zużyty prąd.</li>
  </ol>
  <p class="sdl-bil-calc">Przykład: bufor nagrzał się z 35,0 do 40,3 °C (+5,3 K × 0,73 = 3,9 kWh), maty w tym czasie zabrały ok. 1,3 kWh, a pompa zużyła 1,5 kWh prądu. COP = (3,9 + 1,3) ÷ 1,5 ≈ <b>3,4</b> – przy +6,8 °C na zewnątrz.</p>
  <p>W wyniku są już straty na odszranianie, praca pompy obiegowej i automatyki – to COP rzeczywisty, a nie laboratoryjny. Dokładność oceniamy na <b>±10–15%</b>: czujniki Zigbee są włożone do tulei w zbiorniku i mierzą wodę, ale tylko w trzech punktach (góra, środek, dół), a ciepło zabrane przez maty szacujemy.</p>

  <h3 class="sdl-bil-h">3. Wyniki</h3>
  <p>Grzanie domu (bufor podgrzewany z ok. 35 do 41 °C), średni COP w przedziałach temperatury zewnętrznej. Tabela i wykres <b>liczą się same</b> z każdego nowego cyklu<?php echo $since ? ' – pomiary od ' . esc_html($since) : ''; ?>.</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Na zewnątrz</th><th scope="col">Średni COP</th><th scope="col">Najlepszy cykl</th><th scope="col">Cykli</th></tr></thead>
    <tbody data-cop="bins"><?php foreach ($D['bins'] as $bn) { echo '<tr><td>' . esc_html($bn['label']) . '</td><td><b>' . sdl_num($bn['avg'], 2) . '</b></td><td>' . sdl_num($bn['max'], 2) . '</td><td>' . (int) $bn['n'] . '</td></tr>'; } ?></tbody>
  </table></div>
  <div class="sdl-card"><div class="sdl-canvas sdl-chart-tall"><canvas data-cop="chart" role="img" aria-label="COP każdego cyklu pracy pompy w funkcji temperatury zewnętrznej, na tle wartości z katalogu Heiko dla wody 35 i 55 °C"></canvas></div>
    <p class="sdl-note">Każdy punkt to jeden cykl pracy sprężarki. Pomarańczowe – grzanie domu, niebieskie – podgrzewanie ciepłej wody do ok. 47 °C. Linie – katalog Heiko Thermal 15 (sprężarka 49 Hz) dla wody 35 °C i 55 °C.</p></div>
  <p>Grzanie ciepłej wody do ok. 47 °C daje wyraźnie mniej: zwykle 2,4–3,7, a krótkie wieczorne dogrzewanie z 42 do 47 °C tylko 1,6–2,8. To ten sam efekt wyższej temperatury wody, o którym mówiliśmy wyżej – widoczny w naszych własnych danych.</p>

  <h3 class="sdl-bil-h">4. Porównanie z katalogiem producenta</h3>
  <p>Instrukcja Heiko Thermal 15 podaje COP dla kilku punktów badania i kilku prędkości sprężarki. Zakresy poniżej obejmują wszystkie prędkości (36–76 Hz):</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Warunki</th><th scope="col">Katalog, woda 35 °C</th><th scope="col">Katalog, woda 55 °C</th><th scope="col">U nas (woda ok. 38–43 °C)</th></tr></thead>
    <tbody>
      <tr><td>A7 (+7 °C)</td><td>4,7–5,2</td><td>2,4–2,7</td><td><b>≈ 4,0</b></td></tr>
      <tr><td>A2 (+2 °C)</td><td>4,2–4,5</td><td>2,0–2,4</td><td><b>≈ 3,0–3,3</b></td></tr>
      <tr><td>A-7 (−7 °C)</td><td>3,0–3,4</td><td>1,5–1,8</td><td>prognoza ≈ 2,3–2,5</td></tr>
      <tr><td>A-15 (−15 °C)</td><td>2,3–2,7</td><td>1,0–1,5</td><td>–</td></tr>
    </tbody>
  </table></div>
  <p>W karcie katalogowej jest też COP 4,0 przy +2 °C (woda 30 → 35 °C) i sezonowa efektywność ogrzewania 196,8% przy wodzie 35 °C, co odpowiada SCOP ok. 5,0. Przy wodzie 55 °C sezonowa efektywność spada do 130,2%, czyli SCOP ok. 3,3.</p>

  <h3 class="sdl-bil-h">5. Wnioski</h3>
  <ul>
    <li><b>Przy +7 °C jesteśmy na ok. 85–90% katalogu</b> – jeśli przeliczyć katalog na naszą temperaturę wody (między 35 a 55 °C wychodzi ok. 4,4). To bardzo dobry wynik jak na prawdziwą instalację.</li>
    <li><b>Przy 0…+2 °C różnica jest większa.</b> W tym zakresie przy wilgotnym powietrzu pompa najczęściej się odszrania, a każde odszranianie zabiera ciepło z bufora.</li>
    <li><b>Temperatura wody waży najwięcej.</b> W katalogu, przy tej samej temperaturze powietrza, przejście z wody 35 °C na 55 °C obniża COP prawie o połowę. To potwierdza wszystko, co napisaliśmy o wężownicy i temperaturze bufora: każde 3 K mniej w zbiorniku to ok. 7–9% więcej COP.</li>
    <li><b>Ciepła woda kontra grzanie domu</b> – różnica między podgrzewaniem wody do 47 °C a grzaniem domu to ten sam efekt wyższej temperatury, widoczny w naszych danych.</li>
    <li><b>Wcześniejszy szacunek „ok. 3 przy 0 °C”</b> z filmu, po doliczeniu ciepła zabranego przez maty, wychodzi trochę niżej: ok. 2,65. Szacunek dla −7 °C (2,3–2,5) się trzyma.</li>
  </ul>

  <h3 class="sdl-bil-h">6. Co dalej</h3>
  <p>Wykres będzie się zapełniał przez całą zimę. W styczniu zobaczymy prawdziwe punkty przy −7 i −10 °C, a wiosną, przy +10 °C, prawdopodobnie COP powyżej 4,5. Gdy pojawi się ciepłomierz, porównamy tę metodę z dokładnym pomiarem – i sprawdzimy, jak dobrze bufor sprawdza się w roli ciepłomierza.</p>
  <h3 class="sdl-bil-h" id="scop">7. A jaki jest SCOP?</h3>
  <?php $SC = sdl_scop_est($D); ?>
  <p>SCOP to średnia sprawność z całego sezonu grzewczego: całe ciepło oddane przez pompę od jesieni do wiosny podzielone przez cały zużyty prąd. Jedna liczba, która mówi, ile kilowatogodzin ciepła dostajemy średnio z jednej kilowatogodziny prądu – w mrozie i w odwilży, razem z odszranianiem i ciepłą wodą.</p>
<?php if ($SC) : ?>
  <div class="sdl-kpis">
    <div class="sdl-kpi" style="border-top-color:#f59e0b"><div class="sdl-kpi-label">Zmierzone od <?php echo esc_html(wp_date('j.m', $SC['from'], $tz)); ?></div><div class="sdl-kpi-val"><?php echo sdl_num($SC['spf'], 2); ?></div><div class="sdl-kpi-sub"><?php echo sdl_num($SC['heat'], 0); ?> kWh ciepła za <?php echo sdl_num($SC['el'], 0); ?> kWh prądu · cykle grzania domu <?php echo sdl_num($SC['spf_co'], 2); ?>, cykle ciepłej wody <?php echo sdl_num($SC['spf_cwu'], 2); ?></div></div>
    <div class="sdl-kpi" style="border-top-color:#22c55e"><div class="sdl-kpi-label">Prognoza SCOP – cały sezon</div><div class="sdl-kpi-val">≈ <?php echo sdl_num($SC['est']['all'], 1); ?></div><div class="sdl-kpi-sub">razem z ciepłą wodą · samo ogrzewanie ≈ <?php echo sdl_num($SC['est']['co'], 1); ?></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Gdyby zima była o 2 K zimniejsza</div><div class="sdl-kpi-val">≈ <?php echo sdl_num($SC['cold']['all'], 1); ?></div><div class="sdl-kpi-sub">więcej dób w mrozie, gdzie COP jest najniższy</div></div>
  </div>
  <p><b>Zmierzone</b> to suma ciepła ze wszystkich cykli bufora (grzanie domu i ciepła wody) podzielona przez sumę prądu w tych cyklach – czyli prawdziwa sprawność za ostatnie tygodnie, przy średnio <?php echo sdl_num($SC['tavg'], 1); ?> °C na zewnątrz. Na sezon to jeszcze za mało: brakuje mrozów i ciepłych dni wiosny.</p>
  <p><b>Prognozę sezonu</b> liczymy metodą przedziałów temperatury – tak jak norma, ale na naszych liczbach. Bierzemy temperatury z każdej doby sezonu grzewczego (od września do maja; z ostatnich miesięcy i z poprzedniej zimy, a brakujące doby grudnia i początku stycznia – z typowego klimatu Poznania). Dla każdej doby liczymy, ile ciepła potrzebuje dom (tym więcej, im zimniej) i z jakim COP pompa je wyprodukuje – według naszych zmierzonych cykli. Ciepła woda to stała porcja ok. 10 kWh ciepła na dobę – tyle zużywała latem na grzałkach, gdzie kWh prądu to dokładnie kWh ciepła.</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Na zewnątrz</th><th scope="col">Dób w sezonie</th><th scope="col">Udział w cieple na dom</th><th scope="col">Nasz COP (dom)</th></tr></thead>
    <tbody><?php foreach ($SC['tab'] as $r) echo '<tr><td>' . esc_html($r['label']) . '</td><td>' . (int) $r['days'] . '</td><td>' . sdl_num($r['share'], 0) . '%</td><td><b>' . sdl_num($r['cop'], 1) . '</b>' . ($r['meas'] ? '' : ' *') . '</td></tr>'; ?></tbody>
  </table></div>
  <p class="sdl-note">* Poniżej najzimniejszych zmierzonych cykli COP bierzemy z katalogu Heiko (woda ok. 40 °C), przeskalowanego do naszego wyniku na skraju pomiarów i obniżonego o 2% na każdy stopień mrozu, bo krzywa grzewcza podnosi wtedy temperaturę wody. Tabela i prognoza liczą się same z każdego nowego cyklu – zimą prawdziwe pomiary zastąpią szacunek.</p>
  <h4 class="sdl-bil-h">Jak to wypada na tle katalogu?</h4>
  <p>Katalog Heiko podaje SCOP ok. 5,0 przy wodzie 35 °C i ok. 3,3 przy 55 °C. U nas wychodzi <b>ok. <?php echo sdl_num($SC['est']['all'], 1); ?></b> – mniej niż nawet wartość katalogowa dla wody 55 °C, choć dom grzejemy wodą ok. 38–43 °C. Uczciwie: to słabszy wynik, niż się spodziewaliśmy. Skąd różnica?</p>
  <ul>
    <li><b>Odszranianie w wilgotnej odwilży.</b> Przy −3…+1 °C nasz COP jest prawie taki sam jak przy −6 °C. W tym zakresie powietrze jest najbardziej wilgotne, pompa odszrania się mniej więcej raz na cykl, a ciepło na odszranianie bierze z bufora. A to właśnie odwilż daje u nas najwięcej ciepła w sezonie.</li>
    <li><b>Bufor z wężownicą.</b> Pompa nie grzeje mat bezpośrednio – grzeje zbiornik, z którego ciepło przechodzi przez wężownicę. Żeby za wężownicą była woda o temperaturze potrzebnej matom, zbiornik musi być cieplejszy, a każde 3 K więcej to ok. 7–9% mniej COP.</li>
    <li><b>Ciepła woda.</b> To ok. <?php echo sdl_num(100 * $SC['est']['cwu_share'], 0); ?>% ciepła w sezonie, ale grzana do 47–55 °C – cykle ciepłej wody mają COP ok. <?php echo sdl_num($SC['spf_cwu'], 1); ?>.</li>
    <li><b>Wszystko wliczone.</b> W wyniku jest praca pompy obiegowej, automatyki i czuwanie – katalog podaje samo urządzenie w warunkach badania.</li>
    <li><b>Dokładność metody bufora</b> to ±10–15%. Kontrolnie policzyliśmy COP dwóch cykli z 29.11 także inaczej – z różnicy temperatur na skraplaczu i przepływu wody. Pojedyncze cykle różniły się o 8–14%, ale średnio wyszło prawie to samo (2,2 z bufora wobec 2,3 ze skraplacza).</li>
  </ul>
  <p>Dlatego <a href="#plan-optymalizacyjny">plan optymalizacyjny</a> celuje w temperaturę wody: niższa krzywa, wymiennik płytowy zamiast wężownicy i ciepła woda raz dziennie, w najcieplejszej porze. Każdy z tych kroków zobaczymy w tej prognozie. <b>Ostateczny SCOP podamy po sezonie</b> – z prawdziwych cykli od jesieni do wiosny.</p>
<?php else : ?>
  <p>SCOP policzymy, gdy zbierzemy pierwsze cykle pracy.</p>
<?php endif; ?>

  <h3 class="sdl-bil-h">8. Ciepłomierz – dokładniejszy następca bufora</h3>
  <p>Metoda bufora działa, ale ma swoje ±10–15%. Najdokładniejszym rozwiązaniem jest <b>ciepłomierz</b>: mierzy przepływ wody i temperatury zasilania i powrotu, a z tego liczy energię cieplną w kWh – co do cyklu, bez szacowania ciepła zabranego przez maty.</p>
  <p class="sdl-bil-calc">moc cieplna = przepływ × ciepło właściwe wody × (temperatura zasilania − temperatura powrotu)</p>
  <p>U nas nie jest to jednak „wkręć i gotowe”:</p>
  <ul>
    <li><b>Rura 35 mm w systemie zaprasowywanym (steelpress).</b> Montaż oznacza rozcięcie instalacji i wpięcie przetwornika przepływu na złączkach zaprasowywanych.</li>
    <li><b>Nie wolno zdławić przepływu.</b> Przy 15 kW i różnicy temperatur 5 K przez pompę płynie ok. 2,6 m³/h. Za mały ciepłomierz stawia opór: spada przepływ, rośnie temperatura wody, a pompa traci sprawność – pomiar psułby to, co ma mierzyć. Szukamy więc modelu z zapasem (np. przepływ nominalny 6 m³/h) i z niskim spadkiem ciśnienia.</li>
    <li><b>Ultradźwiękowy, nie skrzydełkowy</b> – bez ruchomych części, z małym oporem i odporny na zanieczyszczenia.</li>
    <li><b>Czysta woda, bez glikolu</b> – wystarczy standardowy ciepłomierz do wody. Przy glikolu trzeba by modelu kalibrowanego na glikol, inaczej wynik byłby błędny.</li>
    <li><b>Montaż wg instrukcji:</b> proste odcinki rury przed przetwornikiem i za nim, położenie bez gromadzenia się powietrza (zwykle na powrocie), czujniki temperatury dobrane w parze.</li>
    <li><b>Komunikacja</b> przez M-Bus lub wyjście impulsowe – żeby dane trafiały do Home Assistant i na tę stronę automatycznie.</li>
  </ul>
  <p>Ciepłomierz zamontujemy przy przebudowie maszynowni opisanej w planie rozwojowym – i tak będziemy wtedy ciąć rury, więc nie zrobimy tego dwa razy. Docelowo rozważamy dwa: na obiegu ogrzewania i na obiegu CWU. Wtedy porównamy go z metodą bufora i sprawdzimy, jak dobrze zbiornik sprawdzał się w roli ciepłomierza.</p>
  <p class="sdl-note">COP z katalogu: instrukcja montażu Heiko Thermal (2023), tabele wydajności grzewczej modelu Thermal 15. Wartości katalogowe zaokrąglone do jednego miejsca po przecinku, liczone jako wydajność grzewcza ÷ moc wejściowa.</p>
</div>
<?php
    return ob_get_clean();
});

/* ---------- odszranianie: [sdl_odszranianie device="heiko_defrost"] ---------- */
/* ---------- [sdl_reqnet] – rekuperator reQ V 400 ERV: dane na żywo, bilans odzysku i strat, analizy ---------- */
function sdl_rq_calc($q, $tout, $tsup, $tex) {
    if (!is_numeric($q) || !is_numeric($tout) || !is_numeric($tsup) || !is_numeric($tex) || $q <= 0) return null;
    $den = $tex - $tout;
    return [
        'eta'  => abs($den) > 2 ? ($tsup - $tout) / $den * 100 : null,   /* sprawność temperaturowa po stronie nawiewu */
        'rec'  => 0.34 * $q * ($tsup - $tout),                           /* W: ciepło oddane świeżemu powietrzu przez wymiennik */
        'loss' => 0.34 * $q * max(0, $tex - $tsup),                      /* W: ciepło, które dom musi dogrzać */
    ];
}
add_shortcode('sdl_reqnet', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $R = sdl_now_latest('reqnet'); $v = $R['values'];
    $c = sdl_rq_calc($v['flow_in'] ?? null, $v['czerpnia'] ?? null, $v['nawiew'] ?? null, $v['wyciag'] ?? null);
    $days = [];
    foreach (['flow_in', 'czerpnia', 'nawiew', 'wyciag', 'power'] as $m) {
        foreach (sdl_now_daily('reqnet', $m, 31, 'avg') as $row) $days[$row[0]][$m] = $row[1];
    }
    krsort($days);
    $tz = sdl_tz();
    $cop = ($c && !empty($v['power']) && $v['power'] > 3) ? $c['rec'] / $v['power'] : null;
    $spi = (!empty($v['flow_in']) && isset($v['power'])) ? $v['power'] / $v['flow_in'] : null;
    /* sezon grzewczy: od 1 września do 31 sierpnia, doby ze średnią temperaturą zewnętrzną poniżej 12 °C */
    $nowD = new DateTime('now', $tz);
    $sy = (int) $nowD->format('Y') - ((int) $nowD->format('n') < 9 ? 1 : 0);
    $season_start = $sy . '-09-01';
    $season_name = $sy . '/' . substr((string) ($sy + 1), 2);
    $season = [];
    foreach (['flow_in', 'czerpnia', 'nawiew', 'wyciag', 'power'] as $m) {
        foreach (sdl_now_daily('reqnet', $m, 365, 'avg') as $row) $season[$row[0]][$m] = $row[1];
    }
    $s_rec = 0; $s_el = 0; $s_n = 0; $s_from = null;
    foreach ($season as $d => $x) {
        if ($d < $season_start || !isset($x['czerpnia'], $x['power']) || $x['czerpnia'] >= 12) continue;
        $k = sdl_rq_calc($x['flow_in'] ?? null, $x['czerpnia'], $x['nawiew'] ?? null, $x['wyciag'] ?? null);
        if (!$k || $x['power'] <= 3) continue;
        $s_rec += $k['rec'] * 24 / 1000; $s_el += $x['power'] * 24 / 1000; $s_n++;
        if ($s_from === null || $d < $s_from) $s_from = $d;
    }
    $scop = $s_el > 0 ? $s_rec / $s_el : null;
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-reqnet">
  <p class="sdl-bil-lead">Centrala <b>reQnet reQ V 400 ERV</b> wymienia powietrze w całym domu przez całą dobę. Wymiennik entalpiczny oddaje świeżemu powietrzu nie tylko ciepło, ale też część wilgoci z powietrza usuwanego. Poniżej liczymy, ile ciepła odzyskuje, ile kosztuje nas wentylacja i ile powietrza naprawdę potrzebujemy.</p>

  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Wymiana teraz</div><div class="sdl-kpi-val"><?php echo sdl_num($v['flow_in'] ?? null, 0); ?> <small>m³/h</small></div><div class="sdl-kpi-sub">nawiew / wyciąg: <?php echo sdl_num($v['flow_in'] ?? null, 0) . ' / ' . sdl_num($v['flow_out'] ?? null, 0); ?></div></div>
    <div class="sdl-kpi" title="Sprawność temperaturowa po stronie nawiewu: (nawiew − czerpnia) ÷ (wyciąg − czerpnia)."><div class="sdl-kpi-label">Sprawność odzysku</div><div class="sdl-kpi-val"><?php echo sdl_num($c['eta'] ?? null, 0); ?> <small>%</small></div><div class="sdl-kpi-sub">czerpnia <?php echo sdl_num($v['czerpnia'] ?? null); ?> °C → nawiew <?php echo sdl_num($v['nawiew'] ?? null); ?> °C</div></div>
    <div class="sdl-kpi" style="border-top-color:#22c55e"><div class="sdl-kpi-label">Ciepło odzyskane</div><div class="sdl-kpi-val"><?php echo sdl_num($c['rec'] ?? null, 0); ?> <small>W</small></div><div class="sdl-kpi-sub">tyle grzałby dom bez rekuperatora</div></div>
    <div class="sdl-kpi" style="border-top-color:#ef4444"><div class="sdl-kpi-label">Do dogrzania</div><div class="sdl-kpi-val"><?php echo sdl_num($c['loss'] ?? null, 0); ?> <small>W</small></div><div class="sdl-kpi-sub">nawiew → wyciąg <?php echo sdl_num($v['wyciag'] ?? null); ?> °C</div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Wentylatory</div><div class="sdl-kpi-val"><?php echo sdl_num($v['power'] ?? null, 0); ?> <small>W</small></div><div class="sdl-kpi-sub"><?php if (isset($v['co2'])) echo 'CO₂ ' . sdl_num($v['co2'], 0) . ' ppm'; ?><?php if (isset($v['rh'])) echo ' · wilgotność ' . sdl_num($v['rh'], 0) . '%'; ?></div></div>
  </div>
  <div class="sdl-kpis">
    <div class="sdl-kpi" style="border-top-color:#22c55e" title="Ciepło odzyskane przez wymiennik podzielone przez prąd wentylatorów – szczegóły w punkcie 6."><div class="sdl-kpi-label">COP rekuperatora teraz</div><div class="sdl-kpi-val"><?php echo sdl_num($cop, 0); ?></div><div class="sdl-kpi-sub">pompa ciepła: ok. 3</div></div>
    <div class="sdl-kpi" style="border-top-color:#22c55e" title="SCOP: suma ciepła odzyskanego ÷ suma prądu wentylatorów w sezonie grzewczym (od 1 września), doby ze średnią temperaturą zewnętrzną poniżej 12 °C."><div class="sdl-kpi-label">SCOP – sezon <?php echo esc_html($season_name); ?></div><div class="sdl-kpi-val"><?php echo sdl_num($scop, 1); ?></div><div class="sdl-kpi-sub"><?php echo $s_n ? (int) $s_n . ' dób' . ($s_from ? ' od ' . esc_html(wp_date('j.m.Y', strtotime($s_from . ' 12:00'), $tz)) : '') . ' · ' . sdl_num($s_rec, 0) . ' kWh ciepła za ' . sdl_num($s_el, 1) . ' kWh prądu' : 'zbieramy dane'; ?></div></div>
    <div class="sdl-kpi" title="SPI – moc wentylatorów na każdy m³/h przetłaczanego powietrza. Im mniej, tym oszczędniej."><div class="sdl-kpi-label">SPI teraz</div><div class="sdl-kpi-val"><?php echo sdl_num($spi, 2); ?> <small>W/(m³/h)</small></div><div class="sdl-kpi-sub">poniżej ok. 0,45 = oszczędnie</div></div>
  </div>
  <p class="sdl-note">Odczyt z <?php echo esc_html(sdl_when($R['ts'])); ?> (czas polski). Wartości liczone ze wzorów opisanych niżej.</p>

  <h3 class="sdl-bil-h">1. Jak liczymy</h3>
  <p>Podgrzanie 1 m³ powietrza o 1 °C wymaga ok. <b>0,34 Wh</b>. Mamy cztery czujniki temperatury w centrali: czerpnia (powietrze z zewnątrz), nawiew (po wymienniku, do pokoi), wyciąg (z pokoi) i wyrzutnia (na zewnątrz). Stąd:</p>
  <ul>
    <li><b>sprawność odzysku</b> = (nawiew − czerpnia) ÷ (wyciąg − czerpnia),</li>
    <li><b>ciepło odzyskane</b> = 0,34 × przepływ × (nawiew − czerpnia) – tyle musiałby dogrzać dom, gdyby powietrze wpadało prosto z zewnątrz,</li>
    <li><b>ciepło do dogrzania</b> = 0,34 × przepływ × (wyciąg − nawiew) – tę różnicę pokrywa pompa ciepła przez maty.</li>
  </ul>
  <p class="sdl-bil-calc">Przykład z 25.11.2026 (+1,6 °C na zewnątrz, 207 m³/h): nawiew 16,8 °C, wyciąg 21,0 °C. Sprawność = 15,2 ÷ 19,4 ≈ <b>78%</b>. Odzysk = 0,34 × 207 × 15,2 ≈ 1,07 kW, czyli ok. <b>26 kWh na dobę</b>. Do dogrzania = 0,34 × 207 × 4,2 ≈ 0,3 kW, czyli ok. <b>7 kWh ciepła na dobę</b>.</p>

  <h3 class="sdl-bil-h">2. Ostatnie doby</h3>
  <p>Średnie dobowe z odczytów co 5 minut. To przybliżenie: liczymy ze średnich temperatur i przepływu, nie z każdego odczytu osobno.</p>
  <details class="sdl-more">
  <summary><span class="sdl-more-open">Pokaż tabelę dób (do 30 dni)</span><span class="sdl-more-close">Zwiń tabelę</span></summary>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Doba</th><th scope="col">Przepływ</th><th scope="col">Na zewnątrz</th><th scope="col">Sprawność</th><th scope="col">Odzysk</th><th scope="col">Do dogrzania</th><th scope="col">Prąd wentylatorów</th><th scope="col">COP</th></tr></thead>
    <tbody><?php foreach (array_slice($days, 0, 30, true) as $d => $x) {
        $k = sdl_rq_calc($x['flow_in'] ?? null, $x['czerpnia'] ?? null, $x['nawiew'] ?? null, $x['wyciag'] ?? null);
        if (!$k) continue;
        echo '<tr><td>' . esc_html(wp_date('j.m', strtotime($d . ' 12:00'), $tz)) . '</td><td>' . sdl_num($x['flow_in'], 0) . ' m³/h</td><td>' . sdl_num($x['czerpnia']) . ' °C</td><td><b>' . sdl_num($k['eta'], 0) . '%</b></td><td>' . sdl_num($k['rec'] * 24 / 1000) . ' kWh</td><td>' . sdl_num($k['loss'] * 24 / 1000) . ' kWh</td><td>' . (isset($x['power']) ? sdl_num($x['power'] * 24 / 1000, 2) . ' kWh' : '–') . '</td><td><b>' . (!empty($x['power']) && $x['power'] > 3 ? sdl_num($k['rec'] / $x['power'], 0) : '–') . '</b></td></tr>';
    } ?></tbody>
  </table></div>
  </details>

  <h3 class="sdl-bil-h">3. Czy wentylacja to duża strata?</h3>
  <p>Ten sam dzień (25.11.2026, +1,6 °C), przeliczony na trzy wydajności – przy tej samej sprawności ok. 78%:</p>
  <details class="sdl-more">
  <summary><span class="sdl-more-open">Pokaż porównanie wydajności</span><span class="sdl-more-close">Zwiń porównanie</span></summary>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Wydajność</th><th scope="col">Odzysk / dobę</th><th scope="col">Do dogrzania / dobę</th><th scope="col">Wentylatory / dobę</th></tr></thead>
    <tbody>
      <tr><td>207 m³/h</td><td>ok. 26 kWh</td><td><b>ok. 7,1 kWh</b> ciepła</td><td>ok. 1,8 kWh (75 W)</td></tr>
      <tr><td>160 m³/h</td><td>ok. 20 kWh</td><td><b>ok. 5,5 kWh</b> ciepła</td><td>ok. 0,9 kWh (39 W)</td></tr>
      <tr><td>110 m³/h</td><td>ok. 14 kWh</td><td><b>ok. 3,8 kWh</b> ciepła</td><td>ok. 0,6 kWh (szacunek)</td></tr>
    </tbody>
  </table></div>
  </details>
  <p><b>Odpowiedź: nie, to nie jest duża strata.</b> Ciepło do dogrzania pompa pokrywa przy COP ok. 3, więc przy 207 m³/h wentylacja kosztuje ok. 2–2,5 kWh prądu na pompie i 1,8 kWh na wentylatorach na dobę – rząd 10% całego zużycia na ogrzewanie. Bez rekuperatora ta sama wymiana powietrza kosztowałaby ponad 30 kWh ciepła dziennie. Większy zysk niż ścinanie wydajności daje utrzymanie wysokiej sprawności wymiennika (czyste filtry, szczelne kanały).</p>

  <h3 class="sdl-bil-h">4. Ile powietrza naprawdę potrzebujemy?</h3>
  <p>Dom ma ok. 250 m³ kubatury, mieszkają w nim cztery osoby. Typowo przyjmuje się ok. 30 m³/h świeżego powietrza na osobę, czyli <b>ok. 120 m³/h</b> – i tyle mniej więcej wybiera centrala w trybie automatycznym: najczęściej ok. 110 m³/h. Nasze odczucie jest jednak takie, że przy 110 m³/h powietrze nie jest wystarczająco świeże.</p>
  <p>Jedna z przyczyn jest ciekawa: <b>automatyka „uczy się” wilgotności</b>. Gdy przez dłuższy czas w domu utrzymuje się ok. 60%, centrala zaczyna traktować tę wartość jako normalną i przestaje zwiększać wydajność. Dom jest wtedy wentylowany za słabo, choć według czujnika wszystko jest w porządku.</p>
  <p>Dlatego od 27.11.2026 testujemy stałe <b>160 m³/h</b> (ok. 0,6 wymiany na godzinę – przy 207 m³/h było to ok. 0,8). Porównamy CO₂, wilgotność, odczucie domowników i koszt z dniami na 110 i 207 m³/h – wyniki pojawią się w tabeli „Ostatnie doby”.</p>

  <h3 class="sdl-bil-h">5. Wymiennik entalpiczny zimą</h3>
  <p>Zwykły rekuperator przy dużej wymianie zimą mocno wysusza dom – mroźne powietrze z zewnątrz ma bardzo mało wody. Wymiennik entalpiczny (ERV) przekazuje część wilgoci z powietrza wyciąganego do nawiewanego, więc spadek wilgotności przy 160–200 m³/h jest wyraźnie mniejszy. To jeden z powodów, dla których przy tej centrali możemy sobie pozwolić na większą wymianę bez nawilżacza.</p>

  <h3 class="sdl-bil-h">6. COP i SCOP rekuperatora – czyli rekuperator jako pompa ciepła</h3>
  <p>Pompy ciepła oceniamy jednym, bardzo wygodnym wskaźnikiem: <b>COP</b> (ang. <i>coefficient of performance</i>) – ile kilowatogodzin ciepła dostajemy z każdej kilowatogodziny prądu. Okazuje się, że ten sam sposób myślenia świetnie pasuje do rekuperatora. On też „pompuje” ciepło: wentylatory zużywają prąd, a wymiennik przenosi ciepło z powietrza, które i tak wyrzucamy na zewnątrz, do powietrza świeżego. Bez rekuperatora to ciepło po prostu uciekłoby przez wyrzutnię.</p>
  <p class="sdl-bil-calc">COP rekuperatora = ciepło odzyskane ÷ prąd zużyty przez wentylatory</p>
  <p>Różnica jest jedna, ale zasadnicza. Pompa ciepła musi „podnieść” ciepło z zimnego powietrza do ciepłej wody – to wymaga sprężarki i dużo pracy, stąd COP ok. 3. Rekuperator nie podnosi niczego pod górę: ciepło samo płynie z cieplejszego powietrza wyciąganego do zimniejszego nawiewanego, przez cienkie ścianki wymiennika. Prąd jest potrzebny tylko do przepchnięcia powietrza przez kanały i filtry. Dlatego COP rekuperatora jest kilka razy wyższy niż pompy ciepła.</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Sytuacja</th><th scope="col">Ciepło odzyskane</th><th scope="col">Wentylatory</th><th scope="col">COP</th></tr></thead>
    <tbody>
      <tr><td>25.11.2026 · 207 m³/h · +1,6 °C</td><td>ok. 1070 W</td><td>75 W</td><td><b>ok. 14</b></td></tr>
      <tr><td>27.11.2026 · 160 m³/h · ok. 0 °C</td><td>ok. 860 W</td><td>40 W</td><td><b>ok. 21</b></td></tr>
      <tr><td>dla porównania: pompa ciepła przy 0 °C</td><td colspan="2">–</td><td>ok. 2,7–3</td></tr>
    </tbody>
  </table></div>
  <p>Każda kilowatogodzina prądu wydana na wentylatory oddaje więc do domu <b>14–21 kWh ciepła</b>. Ciekawostka: przy mniejszej wydajności COP rośnie. Wentylatory zużywają nieproporcjonalnie mniej prądu (opór kanałów rośnie z kwadratem prędkości powietrza), a wolniej płynące powietrze ma więcej czasu na oddanie ciepła w wymienniku.</p>

  <h4 class="sdl-bil-h">SCOP – wynik za cały sezon</h4>
  <p>Pojedynczy odczyt to zdjęcie chwili. Sprawiedliwą ocenę daje <b>SCOP</b> – sezonowy COP: suma ciepła odzyskanego od jesieni do wiosny podzielona przez sumę prądu wentylatorów. Liczymy go na bieżąco (kafelek wyżej) dla sezonu grzewczego od 1 września do 31 sierpnia – ze wszystkich dób, w których średnia temperatura na zewnątrz była niższa niż 12 °C. Każdy sezon zaczyna się od zera, więc zimy da się porównywać między sobą. Latem wskaźnik traci sens: przy ciepłym powietrzu odzysk jest znikomy albo centrala otwiera bypass, a wtedy „COP” spadłby do zera, choć urządzenie pracuje dokładnie tak, jak powinno.</p>

  <h4 class="sdl-bil-h">Dwa uczciwe zastrzeżenia</h4>
  <ul>
    <li><b>Wilgoć to też energia.</b> Wymiennik entalpiczny oddaje świeżemu powietrzu część pary wodnej z powietrza wyciąganego. Odparowanie wody pochłania energię, więc odzyskana wilgoć to odzyskane <i>ciepło utajone</i>. Nasze wzory liczą tylko ciepło jawne – z różnicy temperatur – więc prawdziwy COP centrali ERV jest jeszcze trochę wyższy. Świadomie raczej zaniżamy, niż zawyżamy.</li>
    <li><b>Ciepło z silników.</b> Część prądu wentylatora i tak zamienia się w ciepło w strumieniu powietrza. To drobna poprawka, nieistotna wobec setek watów z wymiennika.</li>
  </ul>

  <h4 class="sdl-bil-h">SPI – drugi wskaźnik, którym posługuje się branża</h4>
  <p>Producenci i normy (np. wymagania ekoprojektu UE dla central wentylacyjnych) opisują oszczędność wentylatorów wskaźnikiem <b>SPI</b> (ang. <i>specific power input</i>): ile watów potrzeba na przetłoczenie każdego metra sześciennego powietrza na godzinę.</p>
  <p class="sdl-bil-calc">SPI = moc wentylatorów [W] ÷ przepływ [m³/h]</p>
  <ul>
    <li>207 m³/h przy 75 W → SPI ≈ <b>0,36 W/(m³/h)</b>,</li>
    <li>160 m³/h przy 40 W → SPI ≈ <b>0,25 W/(m³/h)</b>.</li>
  </ul>
  <p>Wartości poniżej ok. 0,45 W/(m³/h) uchodzą za oszczędną centralę z dobrze zaprojektowanymi kanałami. Wysoki SPI zdradza za długie lub za wąskie kanały, zatkane filtry albo nieszczelności – dlatego warto go obserwować przez cały rok: powolny wzrost przy tym samym przepływie to sygnał, że czas wymienić filtry.</p>

  <h4 class="sdl-bil-h">A w portfelu?</h4>
  <p>Przy 160 m³/h wentylatory zużywają ok. 0,9 kWh prądu na dobę. W tym czasie wymiennik oddaje ok. 20 kWh ciepła – a to ciepło musiałaby inaczej wyprodukować pompa ciepła, zużywając przy COP ok. 3 jakieś 7 kWh prądu. <b>Na czysto zostaje ok. 6 kWh prądu oszczędności każdego zimowego dnia</b>, a do tego świeże powietrze o kontrolowanej wilgotności. To jeden z najlepszych „interesów” w całej instalacji domu.</p>

  <?php echo sdl_sr_block('<p>Rekuperator reQnet reQ V 400 ERV – odczyt z ' . esc_html(sdl_when($R['ts'])) . ' (czas polski): przepływ ' . sdl_num($v['flow_in'] ?? null, 0) . ' m³/h, czerpnia ' . sdl_num($v['czerpnia'] ?? null) . ' °C, nawiew ' . sdl_num($v['nawiew'] ?? null) . ' °C, wyciąg ' . sdl_num($v['wyciag'] ?? null) . ' °C, sprawność odzysku ' . sdl_num($c['eta'] ?? null, 0) . ' %, ciepło odzyskane ' . sdl_num($c['rec'] ?? null, 0) . ' W, do dogrzania ' . sdl_num($c['loss'] ?? null, 0) . ' W, moc wentylatorów ' . sdl_num($v['power'] ?? null, 0) . ' W, COP rekuperatora ' . sdl_num($cop, 0) . ', SCOP sezonu ' . sdl_num($scop, 1) . ', SPI ' . sdl_num($spi, 2) . ' W/(m³/h)' . (isset($v['co2']) ? ', CO₂ ' . sdl_num($v['co2'], 0) . ' ppm' : '') . (isset($v['rh']) ? ', wilgotność ' . sdl_num($v['rh'], 0) . ' %' : '') . '.</p>');
  echo sdl_dataset_ld('Rekuperator reQnet reQ V 400 ERV – dane na żywo', 'Przepływ powietrza, temperatury czerpni, nawiewu i wyciągu, moc wentylatorów, CO₂ i wilgotność centrali wentylacyjnej z odzyskiem ciepła w domu z kontenerów pod Poznaniem. Odczyty co 5 minut.', ['przepływ [m³/h]', 'temperatury powietrza [°C]', 'moc wentylatorów [W]', 'sprawność odzysku [%]', 'CO₂ [ppm]', 'wilgotność [%]']); ?>

  <h3 class="sdl-bil-h">7. Co dalej</h3>
  <ul>
    <li><b>Sterowanie według CO₂ z Home Assistant</b> zamiast wbudowanej automatyki wilgotności: niska wydajność, gdy CO₂ jest niskie, podbicie, gdy rośnie, i przy kąpieli.</li>
    <li><b>Stop przy pożarze:</b> planujemy wyłączanie centrali przez alarm dymu, żeby nie rozprowadzała dymu po kanałach.</li>
    <li><b>Wyniki testu 110 / 160 / 207 m³/h</b> – opiszemy je tutaj po kilku tygodniach.</li>
  </ul>
</div>
<?php
    return ob_get_clean();
});

/* ---------- [sdl_noel] – podstrona zbiornika NOEL (/zbiornik-noel/): budowa, przekrój, liczby z cykli pompy, wężownica kontra wymiennik ---------- */
add_shortcode('sdl_noel', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    wp_enqueue_script('sdl', SDL_URL . 'assets/sdl.js', ['chartjs'], SDL_VER, true);
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-noel">
  <p class="sdl-bil-lead">Serce naszej instalacji: higieniczny zasobnik 625 l, który przyjmuje ciepło z pompy, oddaje je matom kapilarnym przez wężownicę i grzeje ciepłą wodę – bez stania wody użytkowej w zbiorniku. Zebraliśmy tu wszystko, co o nim zmierzyliśmy i czego się nauczyliśmy.</p>
<div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Góra (teraz)</div><div class="sdl-kpi-val"><?php echo sdl_v('heiko', 'noel_top', '°C'); ?></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Środek (teraz)</div><div class="sdl-kpi-val"><?php echo sdl_v('heiko', 'noel_mid', '°C'); ?></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Dół (teraz)</div><div class="sdl-kpi-val"><?php echo sdl_v('heiko', 'noel_bot', '°C'); ?></div></div>
  </div>
  <div class="sdl-kpis">
<div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Pojemność netto</div><div class="sdl-kpi-val">625 <small>l</small></div><div class="sdl-kpi-sub">typoszereg „700 l” (brutto)</div></div>
<div class="sdl-kpi"><div class="sdl-kpi-label">Magazyn ciepła</div><div class="sdl-kpi-val">0,73 <small>kWh/K</small></div><div class="sdl-kpi-sub">625 l × 1,163 Wh/(l·K)</div></div>
<div class="sdl-kpi" style="border-top-color:#ef4444"><div class="sdl-kpi-label">Strata na wężownicach</div><div class="sdl-kpi-val">CO 4 K · CWU 3 K</div><div class="sdl-kpi-sub">CO: pomiar 8 dni 4–5 K (czujnik TC zawyża ok. 1 K)</div></div></div>

<h3 class="sdl-bil-h" id="co-to-za-zbiornik">1. Co to za zbiornik</h3>
<p>NOEL 700/2W/40 to zasobnik <b>wykonany na zamówienie</b>. W katalogu dolna wężownica jest przeznaczona do kolektorów słonecznych; nasza trafiła do dolnej części zbiornika i zasila <b>maty kapilarne na sufitach</b>. Górna wężownica grzeje <b>ciepłą wodę użytkową</b>.</p>
<p><b>Dlaczego „higieniczny”?</b> Woda pitna nie stoi w zbiorniku – płynie przez miedzianą wężownicę (3,4 m²) i jest podgrzewana na bieżąco. W zbiorniku jest tylko woda grzewcza. Dlatego nie potrzebujemy dezynfekcji termicznej i możemy trzymać ciepłą wodę na rozsądnych 45–48 °C.</p>
<p><b>Bez anody i bez korozji.</b> Woda grzewcza krąży w zamkniętym obiegu i nie dopływa do niej świeży tlen, więc stalowy płaszcz zbiornika nie koroduje. Nie ma też ogniwa galwanicznego, które trzeba chronić anodą (katodą protektorową) – nie ma co wymieniać ani serwisować.</p>
<p><b>625 czy 700 litrów?</b> Nazwa to typoszereg („NOEL 700”). Wodę mieści 625 l – tyle liczymy we wszystkich obliczeniach na stronie.</p>

<h3 class="sdl-bil-h" id="przekroj">2. Przekrój: gdzie co siedzi</h3>
<p>Wysokości zmierzyliśmy sami 29.11.2026. Wężownica mat zajmuje tylko pasmo 65–85 cm, więc nie cały zbiornik pracuje przy ogrzewaniu.</p>
<?php echo sdl_bufor_svg(); ?>

<h3 class="sdl-bil-h" id="ile-ciepla">3. Ile ciepła mieści</h3>
<p>Każdy stopień w całym zbiorniku to ok. <b>0,73 kWh</b>. Podgrzanie o 8 K to ok. 5,8 kWh – mniej więcej godzina pracy pompy. Na tym opiera się nasz „ciepłomierz”: z przyrostu temperatury w zbiorniku w czasie cyklu liczymy, ile ciepła pompa dostarczyła, i porównujemy z zużytym prądem (<a href="/heiko/#scop">COP zmierzony</a>). Dokładność tej metody oceniamy na ±10–15 %.</p>

<h3 class="sdl-bil-h" id="w-pracy">4. Zbiornik w pracy: liczby z 8 dni</h3>
<p>Z danych od 28.11 do 06.12.2026 (99 cykli pompy, w tym 78 grzania domu):</p>
<div class="sdl-kpis">
<div class="sdl-kpi"><div class="sdl-kpi-label">Cykl grzania domu</div><div class="sdl-kpi-val">43 <small>min</small></div><div class="sdl-kpi-sub">średnio, ok. 1,84 kWh prądu</div></div>
<div class="sdl-kpi"><div class="sdl-kpi-label">Dół zbiornika w cyklu</div><div class="sdl-kpi-val">34,9 → 40,4 <small>°C</small></div><div class="sdl-kpi-sub">czujnik pompy, ok. 5,6 K wahania</div></div>
<div class="sdl-kpi"><div class="sdl-kpi-label">Dół zbiornika vs. woda za wężownicą</div><div class="sdl-kpi-val">5,2 <small>K</small></div><div class="sdl-kpi-sub">38,5 vs. 33,3 °C, średnia godzinowa</div></div></div>
<p class="sdl-note">Czujnik pompy na dole pokazuje ok. 1 K więcej niż nasz czujnik Zigbee obok, więc rzeczywista strata wężownicy to raczej ok. 4 K. Czujniki skalibrujemy w kąpieli wodnej (lód 0 °C i woda 30/45 °C).</p>

<h3 class="sdl-bil-h" id="waskie-gardlo">5. Wężownica to wąskie gardło</h3>
<p>Żeby maty dostały wodę 31 °C, zbiornik musi mieć o kilka stopni więcej – a pompa im cieplej grzeje, tym niższy COP. Dlatego planujemy <b>wymiennik płytowy zamiast dolnej wężownicy</b>:</p>
<table class="sdl-table sdl-table-text"><tr><th></th><th>Dziś (wężownica)</th><th>Plan (wymiennik płytowy)</th></tr>
<tr><td>Strata temperatury</td><td>CO ok. 4 K, CWU ok. 3 K</td><td>cel 0,6–1 K</td></tr>
<tr><td>Pobór ze zbiornika</td><td>wężownica 65–85 cm</td><td>gniazdo 2" na 97 cm, powrót na 45 cm, własna pompka 0,5–0,6 m³/h</td></tr>
<tr><td>Strona mat</td><td colspan="2">bez zmian: zawór mieszający i regulacja Sinum</td></tr>
<tr><td>Spodziewany zysk</td><td colspan="2">6–10 % mniej prądu na ogrzewanie (szacunek, niepotwierdzony)</td></tr></table>
<p><b>Test 04.12.2026:</b> zadaną obniżyliśmy o 5 K, żeby zasymulować chłodniejszy zbiornik. Moc spadła o 8–9 %, ale sprężarka nie zeszła z ok. 52–55 Hz, a energia na cykl się nie zmieniła. Bez ciepłomierza nie potwierdzimy zysku z COP – dlatego ciepłomierz jest częścią planu.</p>

<h3 class="sdl-bil-h" id="co-dalej">6. Co dalej</h3>
<ol><li>Kalibracja czujników w całej instalacji (zbiornik, pompa, zawór, pokoje).</li><li>Wymiennik płytowy dla domu (ok. 150 kW katalogowo, przyłącza 1" – zapas, by strata była poniżej 1 K).</li><li>Ciepłomierz na obiegu ogrzewania i CWU.</li><li>Po ociepleniu garażu: osobny bufor 1000 l (ok. 2028).</li></ol>
<div class="sdl-card" style="border:2px dashed #4b5563;text-align:center"><b>Dane z automatyki zbiornika</b><br>Gdy dołożymy ciepłomierz, pokażemy tu ciepło dostarczone do domu i CWU miesiąc po miesiącu.</div>

  <?php echo sdl_sr_block('<p>Zbiornik NOEL 700/2W/40: 625 l netto, 0,73 kWh/K, higieniczny (woda użytkowa płynie przez wężownicę), wężownica CO 65–85 cm zasila maty kapilarne, wężownica CWU u góry. Temperatury teraz: góra ' . sdl_num(sdl_now_latest('heiko')['values']['noel_top'] ?? null) . ' °C, środek ' . sdl_num(sdl_now_latest('heiko')['values']['noel_mid'] ?? null) . ' °C, dół ' . sdl_num(sdl_now_latest('heiko')['values']['noel_bot'] ?? null) . ' °C. Strata temperatury na wężownicy: CO ok. 4 K, CWU ok. 3 K.</p>'); ?>
</div>
<?php return ob_get_clean();
});

/* ---------- [sdl_maty] – maty kapilarne: kafelki na żywo, wykład o ogrzewaniu promieniowaniem, termowizja (szkic 27.11.2026, treść do akceptacji właściciela) ---------- */
add_shortcode('sdl_maty', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $M = sdl_now_latest('maty'); $v = $M['values'];
    $sup = $v['zawor_temp'] ?? null; $ret = $v['zawor_powrot'] ?? null;
    $dt  = (is_numeric($sup) && is_numeric($ret)) ? $sup - $ret : null;
    $avg = (is_numeric($sup) && is_numeric($ret)) ? ($sup + $ret) / 2 : null;
    $pump = isset($v['zawor_pompa']) && is_numeric($v['zawor_pompa']) ? ((float) $v['zawor_pompa'] > 0.5) : null; // null = brak danych (starsze odczyty)
    $off  = ($pump === false) ? ' is-off' : '';
    $img = function ($f, $alt, $cap, $w = 720, $h = 960) {
        return '<figure class="sdl-fig"><img src="' . esc_url(SDL_URL . 'assets/img/' . $f) . '" width="' . $w . '" height="' . $h . '" loading="lazy" alt="' . esc_attr($alt) . '"><figcaption>' . $cap . '</figcaption></figure>';
    };
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-maty">
  <p class="sdl-bil-lead">W całym domu grzeją <b>maty kapilarne w sufitach</b>, a w łazienkach także w podłogach – ok. 88 m² mat na 102 m² domu. Nie ma grzejników ani nawiewu ciepłego powietrza. Sufit jest cieplejszy od pokoju tylko o 5–10 stopni, a mimo to wystarcza do ogrzania domu. Jak to możliwe? Bo <b>grzejemy światłem – podczerwonym, tak jak Słońce</b>.</p>

  <div class="sdl-kpis sdl-kpis-5">
    <div class="sdl-kpi<?php echo $off; ?>" style="border-top-color:#f97316"><div class="sdl-kpi-label">Zasilanie mat</div><div class="sdl-kpi-val"><?php echo sdl_num($sup); ?> <small>°C</small></div><div class="sdl-kpi-sub">zawór: zadana <?php echo sdl_num($v['zawor_zadana'] ?? null, 0); ?> °C</div></div>
    <div class="sdl-kpi<?php echo $off; ?>" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Powrót z mat</div><div class="sdl-kpi-val"><?php echo sdl_num($ret); ?> <small>°C</small></div><div class="sdl-kpi-sub">różnica <?php echo sdl_num($dt); ?> K · średnio <?php echo sdl_num($avg); ?> °C</div></div>
    <div class="sdl-kpi" id="pompa-obiegowa" title="Zawór mieszający domieszuje chłodniejszą wodę z powrotu do gorącej wody z wężownicy w buforze. Pompa obiegowa mat przetłacza wodę przez maty."><div class="sdl-kpi-label">Otwarcie zaworu</div><div class="sdl-kpi-val"><?php echo sdl_num($v['zawor_otwarcie'] ?? null, 0); ?> <small>%</small></div><div class="sdl-kpi-sub">bufor <?php echo sdl_num($v['zawor_co'] ?? null); ?> °C → z wężownicy <?php echo sdl_num($v['zawor_przed'] ?? null); ?> °C<?php if ($pump !== null) : ?><br>pompa obiegowa mat: <b class="sdl-pump <?php echo $pump ? 'is-on' : 'is-stop'; ?>"><?php echo $pump ? 'pracuje' : 'stoi'; ?></b><?php endif; ?></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">W pokojach</div><div class="sdl-kpi-val"><?php echo sdl_num($v['salon'] ?? null); ?> <small>°C</small></div><div class="sdl-kpi-sub">salon · sypialnia <?php echo sdl_num($v['sypialnia'] ?? null); ?> · łazienka <?php echo sdl_num($v['lazienka'] ?? null); ?> °C</div></div>
    <div class="sdl-kpi" style="border-top-color:#06b6d4" title="Punkt rosy powietrza w domu. Powierzchnia chłodniejsza od punktu rosy zaczyna się pocić – ważne przy chłodzeniu i przy zimnych ramach okien."><div class="sdl-kpi-label">Punkt rosy</div><div class="sdl-kpi-val"><?php echo sdl_num($v['rosa'] ?? null); ?> <small>°C</small></div><div class="sdl-kpi-sub">granica rosienia powierzchni</div></div>
  </div>
  <?php if ($pump === false) : ?><p class="sdl-note sdl-pump-note">Pompa obiegowa mat w tej chwili stoi – woda w matach nie płynie, więc temperatury zasilania i powrotu (wyszarzone) nie opisują teraz pracy mat.</p><?php endif; ?>
  <p class="sdl-note">Odczyt z <?php echo esc_html(sdl_when($M['ts'])); ?> (czas polski), z termostatów i zaworu mieszającego Sinum. Pełny zestaw danych domu: <a href="<?php echo esc_url(home_url('/live/')); ?>">Dom na żywo</a>.</p>

  <h3 class="sdl-bil-h">1. Grzejemy światłem – podczerwonym, jak Słońce</h3>
  <p>Każde ciało cieplejsze od zera bezwzględnego świeci. Nie zawsze widzimy to światło, ale ono jest – i niesie energię. Długość fali, przy której ciało świeci najmocniej, opisuje <b>prawo Wiena</b>:</p>
  <p class="sdl-bil-calc">λ<sub>max</sub> ≈ 2898 ÷ T [µm], gdzie T to temperatura w kelwinach</p>
  <ul>
    <li><b>Słońce</b> (ok. 5800 K): λ ≈ 0,5 µm – światło widzialne. Ale mniej więcej połowa energii słonecznej dociera do nas jako podczerwień – to ją czujemy na twarzy jako ciepło.</li>
    <li><b>Sufit z matami</b> (ok. 25 °C, czyli 298 K): λ ≈ <b>9,7 µm</b> – daleka podczerwień, dla oka niewidzialna, ale doskonale widoczna dla kamery termowizyjnej (zdjęcia niżej).</li>
  </ul>
  <p>Mechanizm jest ten sam. Promieniowanie przelatuje przez powietrze, prawie go nie ogrzewając, i oddaje energię dopiero wtedy, gdy trafi na ciało stałe: podłogę, ściany, meble i nas. Dlatego zimą na słońcu jest ciepło, choć powietrze ma kilka stopni – i dlatego pod ciepłym sufitem jest komfortowo, choć powietrze nie jest gorące.</p>

  <h3 class="sdl-bil-h">2. Ile ciepła daje sufit cieplejszy tylko o kilka stopni</h3>
  <p>Moc promieniowania między dwiema powierzchniami opisuje <b>prawo Stefana–Boltzmanna</b>:</p>
  <p class="sdl-bil-calc">q = ε · σ · (T<sub>sufitu</sub>⁴ − T<sub>otoczenia</sub>⁴), σ = 5,67 · 10⁻⁸ W/(m²·K⁴), ε ≈ 0,93 (tynk, farba)</p>
  <p class="sdl-bil-calc">Przykład: sufit 25 °C (298,15 K), ściany i podłoga 20 °C (293,15 K):<br>q = 0,93 · 5,67·10⁻⁸ · (298,15⁴ − 293,15⁴) ≈ <b>27 W/m²</b> samym promieniowaniem.</p>
  <p>Do tego dochodzi trochę konwekcji, ale niewiele: ciepłe powietrze zostaje pod sufitem, bo nie ma gdzie „uciec” wyżej. To ok. 3–5 W/m². Razem <b>ok. 30 W/m²</b>, z czego <b>85–90% to promieniowanie</b>. Grzejnik działa odwrotnie – większość ciepła oddaje przez ogrzewanie powietrza, które krąży po pokoju.</p>
  <p>To wynik dla jesiennego wieczoru, gdy sufit ma ok. 25 °C. Zimą podnosimy temperaturę wody i sufit robi się cieplejszy – projektowo do ok. <b>30 °C</b>, a w mrozy miejscami nawet więcej. A moc rośnie szybciej niż różnica temperatur, bo promieniowanie zależy od czwartej potęgi temperatury bezwzględnej:</p>
  <div class="sdl-table-wrap"><table class="sdl-table">
    <thead><tr><th scope="col">Sufit (pokój 20 °C)</th><th scope="col">Promieniowanie</th><th scope="col">Konwekcja</th><th scope="col">Razem</th><th scope="col">88 m² mat</th></tr></thead>
    <tbody>
      <tr><td>25 °C – jesień, zdjęcia niżej</td><td>27 W/m²</td><td>4 W/m²</td><td><b>ok. 31 W/m²</b></td><td>ok. 2,7 kW</td></tr>
      <tr><td>28 °C</td><td>44 W/m²</td><td>6 W/m²</td><td><b>ok. 51 W/m²</b></td><td>ok. 4,5 kW</td></tr>
      <tr><td>30 °C – zima, wartość projektowa</td><td>56 W/m²</td><td>8 W/m²</td><td><b>ok. 64 W/m²</b></td><td>ok. 5,6 kW</td></tr>
      <tr><td>32 °C</td><td>68 W/m²</td><td>10 W/m²</td><td><b>ok. 77 W/m²</b></td><td>ok. 6,8 kW</td></tr>
    </tbody>
  </table></div>
  <p>Konwekcję przyjęliśmy ostrożnie: ok. 0,8 W/m² na każdy stopień różnicy. Razem wychodzi <b>ok. 6,3–6,5 W/m² na każdy stopień</b>, o który sufit jest cieplejszy od pokoju – i tyle samo podają normy badań sufitów grzewczych (EN 14240). <b>Producent mat podaje nawet ok. 70 W/m²</b> – to nie przeczy rachunkowi, tylko odpowiada sufitowi o ok. 31 °C, czyli o ok. 11 stopni cieplejszemu od pokoju. Teoria, katalog i pomiar to jedna i ta sama krzywa, tylko w różnych punktach.</p>
  <p>Dwie uwagi praktyczne. Pierwsza: termowizja pokazuje najcieplejsze pasy nad rurkami, a w przerwach między matami sufit jest chłodniejszy – średnia temperatura całej powierzchni jest więc niższa niż szczytowe odczyty. Druga: nie cały sufit jest pokryty matami, więc moc liczymy dla 88 m² mat, a nie dla całego sufitu. Dla porównania nasz dom potrzebuje w mrozy ok. 3–3,5 kW (bilans na stronie <a href="<?php echo esc_url(home_url('/projekt/')); ?>">Projekt</a>) – zapas jest, choć w niektórych pokojach mat jest za mało (<a href="#co-inaczej">punkt 8</a>).</p>

  <h3 class="sdl-bil-h">3. Temperatura odczuwalna – dlaczego 20 °C może grzać jak 21 °C</h3>
  <p>Człowiek nie ma termometru powietrza. Odczuwamy bilans ciepła ciała: ile oddajemy powietrzu i ile promieniowaniem do otaczających powierzchni. Inżynierowie opisują to <b>temperaturą operacyjną</b> – w pokoju bez przeciągów to w przybliżeniu średnia z temperatury powietrza i średniej temperatury powierzchni dookoła:</p>
  <p class="sdl-bil-calc">t<sub>odczuwalna</sub> ≈ (t<sub>powietrza</sub> + t<sub>powierzchni</sub>) ÷ 2</p>
  <p>Ciepły sufit podnosi średnią temperaturę powierzchni, więc to samo poczucie komfortu osiągamy przy powietrzu chłodniejszym o ok. 1 °C. A każdy stopień mniej w powietrzu to – według popularnej reguły – ok. 6% mniej ciepła na ogrzewanie, bo mniej ucieka przez ściany i wentylację.</p>
  <p>Są też granice. Norma komfortu cieplnego (EN ISO 7730) ogranicza tzw. asymetrię promieniowania od ciepłego sufitu – zbyt gorący sufit nad głową jest odczuwany jako „grzanie w głowę”. Ile to stopni na powierzchni, zależy od wielkości pokoju i wysokości sufitu, dlatego sufity grzewcze w pomieszczeniach mieszkalnych projektuje się zwykle do ok. <b>30–32 °C</b>, a nie na 40 °C jak grzejnik. U nas jesienią sufit ma ok. 25 °C, zimą ok. 30 °C.</p>
  <p>Dodatkowe zalety, które czuć na co dzień: nie ma ruchu powietrza ani kurzu unoszonego przez grzejniki, nic nie szumi, a ściany i meble nie zabierają miejsca.</p>

  <h3 class="sdl-bil-h">4. Niska temperatura wody, czyli dobra praca pompy ciepła</h3>
  <p>Skoro sufit ma mieć 25–30 °C, woda w matach wystarczy ciepła o kilka stopni więcej – teraz zasilamy maty wodą o temperaturze <b><?php echo sdl_num($sup); ?> °C</b>, a wraca <b><?php echo sdl_num($ret); ?> °C</b>. Zimą, w mrozy, potrzebujemy wody ok. 35–38 °C. Grzejniki potrzebują zwykle 45–55 °C. Dla pompy ciepła to ogromna różnica: im niższa temperatura wody, tym mniej pracy musi wykonać sprężarka. Typowo każdy stopień mniej poprawia COP o ok. 2–3%.</p>
  <p>Mata kapilarna to siatka cienkich rurek z polipropylenu połączonych z grubszymi rurami zbiorczymi. W matach typu B (np. GB10, SB10, SB20) rurki mają średnicę <b>4,3 mm</b>, w wersjach bez „B” – 3,4 mm. Liczba w nazwie to rozstaw rurek: co 10 mm albo co 20 mm. W zdecydowanej większości instalacji, które wykonuję, wybieram najmocniejsze maty <b>GB10 i SB10</b>: montaż wymaga tyle samo pracy, cena jest prawie taka sama, a moc z metra kwadratowego – najwyższa. Rurki są gęsto, więc ciepło rozchodzi się równomiernie i z wody do powierzchni sufitu tracimy tylko kilka stopni. Na naszych zdjęciach: woda średnio ok. <?php echo sdl_num($avg, 0); ?> °C, sufit ok. 24–25 °C.</p>
  <p id="maty-u-klientow">Takie instalacje robię też u klientów: <a href="https://matykapilarne.com/">projekt i montaż mat kapilarnych</a>.</p>

  <h3 class="sdl-bil-h">5. Co widzi kamera termowizyjna</h3>
  <p>Zdjęcia zrobione 27.11.2026 wieczorem, w trakcie grzania. Kolory oznaczają temperaturę powierzchni: żółty – najcieplej, fiolet – najzimniej (skala z prawej strony każdego zdjęcia).</p>
  <div class="sdl-figs">
    <?php echo $img('termo-sufit-okno-1.webp', 'Termowizja: sufit z matami kapilarnymi ok. 25 °C, widoczne pasy mat, okno balkonowe z ramą 12,5 °C', 'Sufit ok. 25 °C. Widać pasy mat – jaśniejsze tam, gdzie biegną rurki, ciemniejsze w przerwach między matami.'); ?>
    <?php echo $img('termo-sufit-okno-2.webp', 'Termowizja: ciepły sufit z matami kapilarnymi 24,3 °C nad oknem, najzimniejszy punkt dolna rama okna 12,4 °C', 'Ten sam układ w drugim pokoju: sufit 24,3 °C, najzimniej przy dolnej ramie okna – 12,4 °C.'); ?>
    <?php echo $img('termo-okno-biurko.webp', 'Termowizja: ciepły sufit z matami kapilarnymi nad oknem, rama okna 14,3 °C, gorący punkt elektroniki na biurku 43,6 °C', 'Ciepły sufit u góry, okno z ramą 14,3 °C. Gorący punkt 43,6 °C na biurku to elektronika – świeci w podczerwieni najmocniej w kadrze.', 960, 720); ?>
    <?php echo $img('termo-okno-poziome.webp', 'Termowizja: drzwi wejściowe z przeszkleniem, krawędź 12,7 °C, nad nimi ciepły sufit z matami ok. 26 °C', 'Drzwi wejściowe: najzimniej na krawędzi – 12,7 °C. Nad nimi ciepły sufit, ok. 26 °C.', 960, 720); ?>
  </div>
  <p>Czego uczą te obrazy:</p>
  <ul>
    <li><b>Sufit jest najcieplejszą dużą powierzchnią w pokoju</b> – to on oddaje ciepło. Pasy widać, bo maty nie pokrywają sufitu w 100%: między nimi zostają wąskie przerwy (na profile, oprawy, rury zbiorcze).</li>
    <li><b>Okna i drzwi wejściowe są najzimniejsze.</b> Szyby, ramy i krawędzie drzwi mają 12–14 °C, podczas gdy ściany ok. 20 °C. Okno „zabiera” promieniowanie z pokoju – stojąc przy nim, czujemy chłód, choć powietrze ma tyle samo stopni.</li>
    <li><b>Punkt rosy ma znaczenie także zimą.</b> Teraz w domu wynosi <?php echo sdl_num($v['rosa'] ?? null); ?> °C, a najzimniejsza rama ma 12,4 °C – zapas jest, ale niewielki. Przy wyższej wilgotności dolna krawędź okna zaczęłaby się pocić. To jeden z powodów, dla których pilnujemy wymiany powietrza (<a href="<?php echo esc_url(home_url('/reqnet/')); ?>">rekuperator</a>).</li>
    <li><b>Uwaga na szkło:</b> szyba częściowo odbija podczerwień jak lustro, więc kamera pokazuje na niej mieszankę własnej temperatury szkła i odbić. Wiarygodniejsze są odczyty z ram i ścian.</li>
  </ul>

  <h3 class="sdl-bil-h">6. Łazienki – maty także w podłodze</h3>
  <p>W łazienkach maty leżą również w podłodze, pod mikrocementem – łazienki mają mikrocement na podłogach i ścianach, bez płytek; tylko sufit jest z płyt g-k, tak jak w pokojach. Cienka warstwa mikrocementu dobrze przewodzi ciepło, więc podłoga reaguje szybko. Ciepła podłoga to komfort bosych stóp i szybko schnąca posadzka. Norma ogrzewania płaszczyznowego (EN 1264) dopuszcza w łazienkach powierzchnię podłogi do 33 °C, w pokojach do 29 °C – my, przy niskiej temperaturze wody, jesteśmy wyraźnie poniżej.</p>
  <div class="sdl-figs sdl-figs-2">
    <?php echo $img('termo-lazienka-1.webp', 'Termowizja łazienki: podłoga z matami kapilarnymi pod mikrocementem ok. 24 °C, ściany ok. 17–19 °C', 'Podłoga ok. 24 °C – widać dokładnie prostokąt maty. Ściany z mikrocementu bez mat: ok. 17–19 °C.'); ?>
    <?php echo $img('termo-lazienka-2.webp', 'Termowizja drugiej łazienki: podłoga z matami ok. 28 °C, dywaniki chłodniejsze', 'Druga łazienka: podłoga do 28 °C. Dywaniki są chłodniejsze – izolują i zatrzymują ciepło pod sobą.'); ?>
  </div>
  <p>Na zdjęciach dobrze widać, gdzie leżą maty: ciepłe pole kończy się ostrą krawędzią, a poza nim podłoga ma temperaturę pokoju. To zaleta i ograniczenie jednocześnie – ciepło jest tam, gdzie je zaplanowano, więc matę trzeba rozłożyć na całej wolnej powierzchni podłogi.</p>

  <h3 class="sdl-bil-h">7. Te same maty latem chłodzą</h3>
  <p>Wystarczy puścić przez maty chłodną wodę, a sufit zacznie pochłaniać promieniowanie cieplne ludzi i przedmiotów – bez nawiewu zimnego powietrza i bez przeciągów. Granicą jest <b>punkt rosy</b>: jeśli sufit będzie chłodniejszy od punktu rosy powietrza, zacznie się na nim skraplać woda. Dlatego temperaturę wody chłodzącej ustawia się z zapasem 1,5–2 K powyżej punktu rosy, liczonego na bieżąco z temperatury i wilgotności w pokojach (kafelek „Punkt rosy” wyżej).</p>

  <?php echo sdl_sr_block('<p>Maty kapilarne – odczyt z ' . esc_html(sdl_when($M['ts'])) . ' (czas polski): zasilanie mat ' . sdl_num($sup) . ' °C, powrót z mat ' . sdl_num($ret) . ' °C (różnica ' . sdl_num($dt) . ' K), temperatura zadana na zaworze mieszającym ' . sdl_num($v['zawor_zadana'] ?? null, 0) . ' °C, otwarcie zaworu ' . sdl_num($v['zawor_otwarcie'] ?? null, 0) . ' %, woda w buforze przy wężownicy ' . sdl_num($v['zawor_co'] ?? null) . ' °C, woda z wężownicy przed zaworem ' . sdl_num($v['zawor_przed'] ?? null) . ' °C' . ($pump === null ? '' : ', pompa obiegowa mat ' . ($pump ? 'pracuje' : 'stoi')) . '. Temperatury pomieszczeń: salon ' . sdl_num($v['salon'] ?? null) . ' °C, sypialnia ' . sdl_num($v['sypialnia'] ?? null) . ' °C, łazienka ' . sdl_num($v['lazienka'] ?? null) . ' °C; punkt rosy ' . sdl_num($v['rosa'] ?? null) . ' °C. Ok. 88 m² mat na 102 m² domu; sufit grzewczy ok. 25 °C jesienią i ok. 30 °C zimą daje ok. 31–64 W/m².</p>');
  echo sdl_dataset_ld('Maty kapilarne – ogrzewanie sufitowe na żywo', 'Temperatury wody zasilającej i powrotnej mat kapilarnych, nastawa i otwarcie zaworu mieszającego, temperatury pomieszczeń i punkt rosy w domu z kontenerów pod Poznaniem. Odczyty co 5 minut.', ['zasilanie mat [°C]', 'powrót z mat [°C]', 'temperatura zadana zaworu [°C]', 'otwarcie zaworu [%]', 'temperatury pomieszczeń [°C]', 'punkt rosy [°C]']); ?>

  <h3 class="sdl-bil-h" id="co-inaczej">8. Co zrobilibyśmy dziś inaczej</h3>
  <div class="sdl-figs sdl-figs-1">
    <?php echo $img('termo-sypialnia.webp', 'Termowizja sypialni: sufit z matami tylko ok. 22,5 °C, okno 12,5–16,5 °C', 'Sypialnia: sufit ok. 22,5 °C, wyraźnie chłodniejszy niż w innych pokojach. Okno: rama 12,5 °C, szyba ok. 16,5 °C.'); ?>
  </div>
  <p>Maty w domu to SB20 i jest ich trochę za mało – dlatego w mrozy potrzebujemy cieplejszej wody, niż byłoby to konieczne. Najlepiej widać to w sypialni: sufit ma tam ok. 22,5 °C, a sypialnia bywa niedogrzana, choć ustawiamy w niej niższą temperaturę niż w reszcie domu. Dziś wybralibyśmy gęstsze maty SB10 (rozstaw kapilar 10 mm zamiast 20 mm) i dodali maty ścienne na ścianach zewnętrznych w kilku pokojach. Więcej o tym: <a href="<?php echo esc_url(home_url('/heiko/#czego-nauczyl-nas-dom')); ?>">czego nauczył nas ten dom</a>, a o planowanym osobnym buforze dla ogrzewania: <a href="<?php echo esc_url(home_url('/heiko/#plan-rozwojowy')); ?>">Pompa ciepła Heiko – plan rozwojowy</a>.</p>
</div>
<?php
    return ob_get_clean();
});

/* ---------- [sdl_heiko_demo] – demonstracja nowego układu strony Heiko (tylko na stronie roboczej) ---------- */
add_shortcode('sdl_heiko_demo', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    wp_enqueue_script('sdl-demo', SDL_URL . 'assets/sdl-demo.js', [], SDL_VER, true);
    $st = function ($n, $t, $s, $c, $anchor) { return '<button type="button" class="sdl-demo-step" data-go="r-laboratorium" data-anchor="' . esc_attr($anchor) . '"><small>Krok ' . $n . '</small><b>' . esc_html($t) . '</b><span class="sdl-demo-st ' . $c . '">' . esc_html($s) . '</span></button>'; };
    ob_start(); ?>
<div class="sdl-demo">
  <div class="sdl-demo-h">Najważniejsze wnioski</div>
  <div class="sdl-demo-find">
    <a href="#r-cop-pomiar" data-go="r-cop-pomiar"><b>ok. 2,65</b><span>COP przy 0 °C – zmierzony na naszej instalacji, a nie z katalogu</span></a>
    <a href="<?php echo esc_url(home_url('/projekt/')); ?>"><b>ok. −20%</b><span>ciepła na ogrzewanie dzięki murkowi pod kontenerami</span></a>
    <a href="#r-laboratorium" data-go="r-laboratorium"><b>ok. połowa</b><span>energii liczonej jako „CWU” to w rzeczywistości ogrzewanie domu</span></a>
  </div>
  <div class="sdl-demo-nav"><div class="sdl-demo-nav-in"></div></div>
  <div class="sdl-demo-h">Laboratorium – gdzie jesteśmy</div>
  <div class="sdl-demo-steps">
    <?php echo $st(0, 'Kalibracja czujników', 'w przygotowaniu', 'w', 'kalibracja');
          echo $st(1, 'Krzywa grzewcza', 'obserwujemy', 'w', 'plan-optymalizacyjny');
          echo $st(2, 'CWU w dzień', 'plan', 'p', 'plan-optymalizacyjny');
          echo $st(3, 'CWU 45 °C', 'plan', 'p', 'plan-optymalizacyjny');
          echo $st(4, 'Regulator w HA', 'plan', 'p', 'regulacja-kaskadowa'); ?>
  </div>
</div>
<?php
    return ob_get_clean();
});

/* ---------- [sdl_plan] – podział CO/CWU, zawory przeciwzamrożeniowe, plan rozwojowy (treść uzgodniona z właścicielem 27.11.2026) ---------- */
add_shortcode('sdl_plan', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl-zawor', SDL_URL . 'assets/sdl-zawor.js', ['chartjs'], SDL_VER, true);
    wp_localize_script('sdl-zawor', 'SDLZAW', ['maty' => rest_url('sdl/v1/series?device=maty&metrics=zawor_zadana,zawor_temp&range=48h'), 'heiko' => rest_url('sdl/v1/series?device=heiko&metrics=setpoint,outdoor&range=48h')]);
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-plan">
  <p class="sdl-bil-lead">Liczby na tej stronie pokazują nie tylko pompę, ale cały układ, w którym pracuje. Kilka jego cech zmienia sposób czytania danych – a część z nich chcemy w najbliższych latach poprawić.</p>

  <h3 class="sdl-bil-h">1. Zużycie „CWU” a ogrzewanie – jak czytać podział</h3>
  <p>Pompa grzeje jeden zasobnik NOEL (625 l). W górnej części ma wężownicę ciepłej wody (CWU), a w dolnej wężownicę miedzianą, która zasila kapilarne maty sufitowe. W praktyce <b>część energii zapisanej jako „CWU” to w rzeczywistości ogrzewanie domu</b>: gdy pompa grzeje zasobnik w trybie CWU, maty pobierają z niego ciepło.</p>
  <p>Widać to w danych. Dobowe zużycie na „CWU” rośnie razem z mrozem – z ok. 6,6 kWh przy +1,6 °C do ok. 10 kWh przy −1,5 °C (23–26.11.2026) – a przecież ilość ciepłej wody zużywanej przez domowników nie zależy od pogody. Do tego maty dostają ciepło z wody o temperaturze CWU, a nie z obiegu niskotemperaturowego, co obniża sprawność pompy.</p>
  <p>Dlatego <b>podział CO / CWU traktujemy orientacyjnie</b>. Miarodajne jest zużycie łączne, przeliczone na temperaturę zewnętrzną – stąd wykres kWh na stopień wyżej na stronie.</p>

  <h3 class="sdl-bil-h">2. Zawory przeciwzamrożeniowe – ochrona, która kosztuje</h3>
  <p>W obiegu nie ma glikolu – płynie czysta woda. Przed zamarznięciem chronią ją zawory przeciwzamrożeniowe przy jednostce zewnętrznej: gdy woda zbliży się do zera, zawory otwierają się i ją wypuszczają, zanim rozsadzi rury albo wymiennik. To skuteczne zabezpieczenie na wypadek awarii zasilania, gdy staje pompa obiegowa.</p>
  <p>Ma jednak swoją cenę. Zawory muszą „czuć” temperaturę otoczenia, więc są odkryte i nieizolowane – to miejsce, przez które instalacja traci ciepło przez cały sezon. Strata nie jest duża, ale stała.</p>
  <p>Gdy dom dostanie magazyn energii, pompa obiegowa będzie miała zasilanie także podczas przerw w dostawie prądu. Wtedy zawory będzie można usunąć albo solidnie zaizolować (co w praktyce wyłącza ich działanie) – a rolę zabezpieczenia przejmie zasilanie awaryjne i alarm w Home Assistant przy spadku temperatury wody w obiegu zewnętrznym.</p>

  <h3 class="sdl-bil-h" id="plan-rozwojowy">3. Plan rozwojowy (2027–2028)</h3>
  <ol>
    <li><b>Etap 2: garaż.</b> Cztery kontenery już stoją – teraz czeka nas ich ocieplenie i wykończenie.</li>
    <li><b>Rozbudowa instalacji po wykończeniu garażu:</b> osobny bufor dla ogrzewania, który oddzieli ciepłą wodę od obiegu mat. Maty będą zasilane bezpośrednio niską temperaturą, bez pośrednictwa zasobnika CWU. Przy tej przebudowie zamontujemy też ciepłomierz.</li>
    <li><b>Spodziewany efekt:</b> mniej kWh na stopień, wyższy COP i rzetelny podział energii na ogrzewanie i ciepłą wodę.</li>
  </ol>
  <p>Wszystkie zmiany zmierzymy tym samym wskaźnikiem kWh na stopień – żeby porównanie „przed i po” było uczciwe.</p>

  <h4 class="sdl-bil-h" id="wymiennik-plytowy">Plan na wymiennik płytowy</h4>
  <p>Osobny bufor to plan na czas po garażu. Jedną rzecz możemy jednak poprawić wcześniej – a dane z 29.11.2026 pokazały, że to najważniejsze wąskie gardło całej instalacji: <b>wężownica, przez którą ciepło z zasobnika płynie do mat</b>.</p>
  <p><b>Co zmierzyliśmy.</b> Zmierzyliśmy wysokości wszystkich czujników, króćców i gniazd zasobnika (rysunek niżej). Zasobnik NOEL ma 625 l i został wykonany na zamówienie – dolną wężownicę producent zrobił pod maty zamiast pod kolektory słoneczne. Okazało się, że wężownica ogrzewania zajmuje tylko 20 cm wysokości (65–85 cm nad podłogą). Przy ok. 2,5 kW ciepła traci ok. 4 K. Przykład z 29.11.2026, tuż przed startem pompy: woda w zasobniku przy wężownicy 33,1 °C, a za zaworem mieszającym otwartym na 100 % tylko 29,1 °C. Żeby maty dostały swoją temperaturę, zasobnik musi być o ok. 4 K cieplejszy niż woda do mat – a każdy stopień wyżej to 2–3 % gorszy COP. Pod koniec rozładowania zawór otwiera się na 100 % i przestaje dociągać, stąd chłodniejsze pokoje w części doby.</p>
  <?php echo sdl_bufor_svg(); ?>
  <p class="sdl-note">Wysokości w cm od podłogi (pomiary własne, 29.11.2026). Czujniki siedzą w tulejach po jednej stronie zbiornika, króćce i gniazda grzałek po innych stronach – rysunek pokazuje wysokości, nie rozmieszczenie na obwodzie.</p>
  <p><b>Co zmieniamy.</b> Wężownicę ogrzewania zastąpi wymiennik płytowy, dobrany na stratę 0,6–1 K zamiast ok. 4 K:</p>
  <ul>
    <li><b>Strona zasobnika:</b> pobór z wolnego gniazda 2" na 97 cm – nad wlotem ciepłej wody z pompy (76 cm), więc wymiennik dostaje najcieplejszą wodę strefy ogrzewania, a nie wodę z górnej strefy ciepłej wody użytkowej. Powrót do wolnego gniazda grzałki na 45 cm – nad wylotem do pompy (35 cm) i nad jej czujnikiem (31,5 cm), żeby zimna woda nie trafiała prosto na czujnik, który steruje pompą.</li>
    <li><b>Własna pompka obiegowa</b> po stronie zasobnika, ok. 0,5–0,6 m³/h, z regulacją obrotów – przepływ minimalnie większy niż po stronie mat. Wersji „na grawitację” nie będzie: przy 52 cm wysokości i 4 K różnicy siła wyporu to kilka paskali, a wymiennik potrzebuje setek.</li>
    <li><b>Strona mat bez zmian:</b> ten sam zawór mieszający i ta sama regulacja w Sinum. Wymiennik dalej oddziela wodę w matach (kapilary 4,3 mm) od wody w zasobniku – dlatego nie podłączamy mat do zasobnika bezpośrednio.</li>
    <li><b>Pomiary:</b> czujniki na wejściu i wyjściu wymiennika po obu stronach, a w studzience na 103,5 cm – tuż nad poborem – czujnik wody, która płynie do wymiennika. Wszystko trafi do Home Assistant: stratę na wymienniku zobaczymy na żywo, a przy znanym przepływie pompki dostaniemy prosty ciepłomierz.</li>
    <li><b>Montaż:</b> pionowo, na froncie zasobnika, między gniazdami 97 i 45 cm – odstęp 52 cm jest zbliżony do rozstawu króćców typowego wymiennika, więc podejścia będą krótkie. Starą wężownicę odetniemy i zostawimy jako rezerwę.</li>
  </ul>
  <p><b>Dom teraz, garaż osobno.</b> Na dom wystarczy wymiennik ok. 150 kW z przyłączami 1" (to wartość katalogowa – dobieramy go z dużym zapasem, żeby przy naszych 2–4 kW strata była poniżej 1 K). Wspólny wymiennik dla domu i garażu musiałby mieć ok. 300 kW i przyłącza 6/4" – na froncie zasobnika się nie zmieści, a czekanie na garaż oznaczałoby co najmniej dwa sezony bez poprawy. Dlatego garaż dostanie później <b>własny wymiennik</b> na swój obieg: każdy dobrany do swojego obciążenia, z małą pompką, a awaria jednego nie wyłącza drugiego. Docelowo oba wymienniki zasili nowy bufor ogrzewania (ok. 1000 l) w garażu – wymiennik domu przejdzie wtedy do nowego układu, więc kupiony teraz nie pójdzie na marne. Jak dokładnie poprowadzimy rury między garażem a domem, jeszcze rozważamy.</p>
  <p><b>Czego się spodziewamy.</b> Zysk z mniejszej straty można wydać na dwa sposoby: na COP (zasobnik ok. 3 K chłodniejszy przy tym samym komforcie – szacujemy 6–10 % mniej prądu na ogrzewanie) albo na dłuższe przerwy między cyklami (te same temperatury w zasobniku, ok. 3 K zapasu więcej za zaworem). Pewnie wybierzemy coś pośrodku. Przerwy między cyklami pokazują, że w ogrzewaniu pracuje ok. 250–500 l wody – więcej, niż wynikałoby z samego położenia króćców, bo woda schłodzona przy wężownicy opada, a cieplejsza z dołu podchodzi w górę. Efekt zmierzymy tym samym wskaźnikiem kWh na stopień, COP z cykli i czasem, w którym zawór stoi na 100 % i nie dociąga. Czy osobny bufor dla ogrzewania będzie potem jeszcze potrzebny, pokażą pomiary.</p>

  <h3 class="sdl-bil-h" id="czego-nauczyl-nas-dom">4. Czego nauczył nas ten dom</h3>
  <p>Układ mat zostaje bez zmian – jego przebudowa oznaczałaby zbyt duże zniszczenia wykończonych wnętrz. Gdybyśmy jednak budowali dziś, zrobilibyśmy to inaczej:</p>
  <ul>
    <li><b>gęstsze maty kapilarne SB10</b> zamiast SB20 (rozstaw kapilar 10 mm w SB10 i 20 mm w SB20),</li>
    <li><b>dodatkowe maty ścienne na ścianach zewnętrznych</b> w jednym z pokoi dzieci, w sypialni i w salonie.</li>
  </ul>
  <p>Dane z naszych termostatów pokazują dlaczego: w tych dwóch pokojach temperatura przez dużą część sezonu nie osiąga wartości zadanej (w ostatnich dwóch tygodniach przez 36–50% czasu była niższa o ponad 0,5 °C), a w salonie dodatkowe ok. 10 m² mat pozwoliłoby częściej zamykać obieg. To wiedza, którą stosujemy dziś w nowych projektach.</p>

  <h3 class="sdl-bil-h" id="plan-optymalizacyjny">5. Plan optymalizacyjny – nastawy sterownika krok po kroku</h3>
  <p>Przejrzeliśmy wszystkie ekrany sterownika hydroboksa i porównaliśmy nastawy z danymi z ostatnich tygodni. Wniosek: pompa pracuje poprawnie, ale część ustawień każe jej grzać wodę cieplej, niż dom potrzebuje. A każdy stopień niżej to ok. 2–3% lepszy COP.</p>
  <p>Zmiany wprowadzamy <b>po kolei, co kilka dni</b>, a nie wszystkie naraz. Inaczej nie dałoby się powiedzieć, która zmiana ile dała – ani która odpowiada za ewentualny chłodniejszy pokój czy więcej startów sprężarki. Każdy krok oceniamy na tych samych danych co resztę strony: COP z cykli bufora, liczba startów, czas pracy i temperatury w pokojach, przy podobnej pogodzie.</p>
  <h4 class="sdl-bil-h" id="kalibracja">Krok 0: kalibracja czujników – zanim cokolwiek policzymy</h4>
  <p>Już pierwsza noc z krzywą grzewczą pokazała, że czujniki w instalacji nie mówią tym samym językiem. W zbiorniku siedzą obok siebie czujniki pompy i nasze czujniki Zigbee (wszystkie w tulejach, czyli w wodzie). Czujnik pompy na dole zbiornika pokazuje o ok. 2 K więcej niż czujnik Zigbee 11 cm wyżej – a nawet więcej niż czujnik pompy w połowie zbiornika, co w zbiorniku z ciepłą wodą u góry jest fizycznie niemożliwe. Jeden z czujników zaworu mieszającego wskazuje z kolei temperaturę powietrza w maszynowni, zamiast wody.</p>
  <p id="tc-pomiar">Późniejsze pomiary złagodziły ten obraz. Czternaście godzin z 1.12.2026 (odczyty co minutę): czujnik pompy na dole pokazuje więcej niż czujnik Zigbee 11 cm wyżej średnio o ok. 1 K – w przerwach i tuż po wyłączeniu pompy o 0,5–1 K, w trakcie ładowania o 1,3–1,9 K. Nadwyżka w trakcie ładowania to głównie sposób odczytu: czujnik Zigbee wysyła nową wartość dopiero po zmianie o 0,5 K, więc przy szybkim wzroście temperatury zostaje w tyle. Czujnik pompy nie ma też opóźnienia – najlepsza zgodność obu przebiegów wychodzi bez przesunięcia w czasie. Zostaje stała różnica ok. 0,5–1 K i dopiero kąpiel wodna pokaże, który z czujników się myli.</p>
  <p>To nie drobiazg: pompa reguluje grzanie na swoim czujniku z dołu zbiornika. Jeśli zawyża on o 2 K, pompa rusza za późno, a maty przez część doby dostają chłodniejszą wodę, niż ustawiliśmy. Dlatego przed oceną kolejnych nastaw kalibrujemy wszystko, co się da wyjąć:</p>
  <ul>
    <li><b>Punkt 0,0 °C – lód z wodą.</b> Naczynie pełne pokruszonego lodu, zalane wodą tylko w szczelinach. To wzorzec praktycznie laboratoryjny: mieszanina lodu i wody ma zawsze 0 °C, niezależnie od tego, co pokazuje jakikolwiek termometr. Odchyłka każdego czujnika to jego poprawka.</li>
    <li><b>Punkt kontrolny ok. 30 °C – kąpiel w myjce ultradźwiękowej z podgrzewaną misą</b> (bez włączania ultradźwięków). Tu nie liczy się, ile pokażą czujniki, tylko czy po poprawce z 0 °C pokażą <b>dokładnie to samo</b>. Jeśli któryś odjedzie, ma błąd rosnący z temperaturą i dostanie poprawkę dwupunktową.</li>
    <li><b>Kolejność:</b> najpierw czujniki Zigbee z bufora i czujniki Sinum z rur, na końcu – przy wyłączonej pompie – czujniki pompy. Odczyty z tej samej minuty zapisuje Home Assistant, więc nikt nie przepisuje liczb z ekranów.</li>
    <li><b>Montaż po kalibracji:</b> czujniki rurowe wracają na miejsce z pastą termoprzewodzącą, opaską i otuliną – kalibracja usuwa błąd czujnika, ale nie błąd złego przylegania do rury.</li>
  </ul>
  <p>Wyniki – tabelę z poprawką dla każdego czujnika – opublikujemy tutaj. Od nich zależy też, gdzie dokładnie położyć krzywą grzewczą pompy: musi ona wypadać o kilka stopni powyżej krzywej pogodowej zaworu mieszającego (strata na wężownicy + histereza).</p>
  <ol>
    <li><b>Krzywa grzewcza zamiast stałej temperatury 37 °C i histereza 3 K zamiast 5 K</b> – <i>wdrożone w nocy z 27 na 28.11.2026, obserwujemy</i>. Dotąd zbiornik wahał się między ok. 32 a 42 °C niezależnie od pogody. Teraz temperatura wody zależy od pogody (−20 / −10 / −5 / +5 / +10 °C → 44 / 41 / 39 / 35 / 30 °C), a wahania są węższe. Lekcja z pierwszej godziny: w sterowniku było ustawione przesunięcie krzywej o +3 K („Curve 1 Parallel Move”) – niewidoczne przy stałej temperaturze, ale po włączeniu krzywej pompa zadała 39 °C zamiast ok. 36 °C. Po zmianie przesunięcia na 0 wszystko się zgadza. Uczciwie: przy ok. 0 °C zysk będzie niewielki – już przy 37 °C zawór mieszający przez znaczną część doby nie dobijał do zadanej, więc niżej zejść się nie da. Oszczędność przyjdzie w cieplejsze dni (+3…+10 °C), kiedy woda może być o kilka stopni chłodniejsza.</li>
    <li id="krok-1b"><b>Krok 1b: histereza asymetryczna i krzywa niżej o 1 K</b> – <i>wdrożone 28.11.2026 ok. 17:53, obserwujemy</i>. Pierwsze godziny kroku 1 pokazały, gdzie ucieka sprawność: pompa startuje, gdy dół zbiornika spadnie 3 K poniżej zadanej, ale staje dopiero 3 K <i>powyżej</i> niej. Przy −4 °C zbiornik wahał się więc między 35 a 41 °C, a pod koniec każdego cyklu woda z pompy miała ok. 45 °C. Maty potrzebowały w tym czasie 31 °C – zawór mieszający domieszywał chłodny powrót i przymykał się do kilku procent otwarcia. Czyli pompa grzała wodę wyżej, niż trzeba, a każdy zbędny stopień kosztuje 2–3 % COP. Zmiana: histereza zatrzymania 3 → 2 K (histereza uruchomienia bez zmian, 3 K) i całą krzywą w dół o 1 K. Przy −4 °C zbiornik ma się wahać między ok. 34 a 39 °C. Cel, który przyjęliśmy: <b>zawór mieszający jak najdłużej otwarty blisko 100 %</b> (w zakresie 80–100 %) – wtedy woda w zbiorniku ma tyle, ile potrzebują maty, i nic nie tracimy na mieszaniu. Sprawdzamy: czas z zaworem powyżej 80 %, minuty z zaworem na 100 % i niedoborem temperatury, temperatury pokoi, starty i COP z cykli. <b>Korekta 29.11.2026:</b> przesunięcie krzywej wróciło na 0 K. Przy wężownicy, która przekazuje do mat tylko 45–65 % różnicy temperatur między zbiornikiem a powrotem, −1 K okazało się za nisko – pod koniec rozładowania zawór mieszający stał na 100 % i nie dociągał. Histerezy 2 K (zatrzymanie) i 3 K (uruchomienie) zostały. <b>Aktualizacja 04.12.2026:</b> po teście niższej zadanej obowiązują histerezy 4 K (uruchomienie) i 1 K (zatrzymanie) oraz przesunięcie krzywej +1 K.</li>
    <li><b>Ciepła woda raz dziennie, w najcieplejszych godzinach</b> (ok. 13–16), a w nocy bez grzania CWU. Taryfa jest całodobowa, więc nie chodzi o cenę prądu, tylko o COP: po południu powietrze jest o kilka stopni cieplejsze, a grzanie wody do 48 °C to najcięższa praca pompy.</li>
    <li><b>Temperatura ciepłej wody 48 → 45 °C</b>, jeśli komfort domowników się utrzyma. Dezynfekcja termiczna nie jest potrzebna: zbiornik jest higieniczny – woda użytkowa płynie przez wężownicę i nie stoi w zbiorniku. Kilka procent oszczędności na CWU, praktycznie za darmo.</li>
  </ol>
  <h4 class="sdl-bil-h" id="zawor-a-krzywa">Wykres, który prowadzi nas dalej: zawór mieszający a krzywa pompy</h4>
  <p>W domu pracują dwie krzywe pogodowe. <b>Krzywa zaworu mieszającego</b> w Sinum ustala, jak ciepłą wodę dostają maty. <b>Krzywa pompy</b> ustala, jak ciepły jest zbiornik, z którego zawór tę wodę miesza. Zawór może tylko schłodzić wodę z wężownicy – nie podgrzeje jej. Jeśli zbiornik jest za chłodny, rzeczywista temperatura za zaworem spada poniżej nastawy, a pokoje z najmniejszą powierzchnią mat zaczynają marznąć.</p>
  <div class="sdl-card sdl-zawor"><div class="sdl-canvas sdl-chart-tall"><canvas data-zawor="chart" role="img" aria-label="Wykres z ostatnich 48 godzin: nastawa zaworu mieszającego, rzeczywista temperatura za zaworem, temperatura zadana pompy ciepła i temperatura zewnętrzna"></canvas></div>
  <p class="sdl-note">Ostatnie 48 godzin, odczyty co 5 minut. Gdy pompa grzeje ciepłą wodę, jej temperatura zadana na chwilę skacze do ok. 48 °C – to nie ogrzewanie, tylko CWU.</p></div>
  <p><b>Wniosek, którego będziemy się trzymać:</b> krzywej pompy nie szukamy „na oko”, tylko patrząc, jak <b>rzeczywista temperatura za zaworem</b> zależy od <b>temperatury zadanej przez krzywą pompy</b>. Dobra krzywa pompy to taka, przy której pomarańczowa linia (za zaworem) przez całą dobę leży na żółtej (nastawa zaworu) – i ani stopnia wyżej, bo każdy nadmiarowy stopień w zbiorniku to gorszy COP. Najpierw jednak kalibracja czujników (krok 0) – dopiero po niej różnica między liniami będzie mówić o instalacji, a nie o błędach termometrów. Potem dla każdej temperatury zewnętrznej odczytamy z danych, ile stopni zapasu ponad krzywą zaworu naprawdę potrzebuje pompa, i dopiero z tego ułożymy jej krzywą.</p>
  <h4 class="sdl-bil-h" id="regulacja-kaskadowa">Krok 4 (plan): Home Assistant jako nadrzędny regulator</h4>
  <p>Skoro najwięcej mówi zależność „zawór – pompa”, naturalny następny krok to nie ręczne przestawianie krzywych, tylko automat, który pilnuje obu urządzeń naraz. W automatyce nazywa się to <b>regulacją kaskadową</b>:</p>
  <ul>
    <li><b>Warstwa szybka zostaje na miejscu.</b> Sinum dalej trzyma temperaturę za zaworem z sekundy na sekundę, pompa dalej pilnuje sprężarki. Gdy Home Assistant przestanie działać, dom grzeje się na własnych krzywych urządzeń.</li>
    <li><b>Warstwa wolna w Home Assistant</b>, z korektą co 15–30 minut. Zadana zaworu = krzywa pogodowa + korekta z pokoi (stopniominuty niedogrzania, czyli różnica między temperaturą zadaną a rzeczywistą, sumowana w czasie – liczona z mediany pokoi, a nie z najsłabszego, żeby nie przegrzewać reszty domu). Zadana pompy = zadana zaworu + zapas na wężownicę i histerezę – a ten zapas <b>sam się dostraja</b>: rośnie, gdy zawór nie dobija do nastawy, maleje, gdy przez dobę ma nadmiar.</li>
    <li><b>Ograniczone uprawnienia.</b> Automat zmienia tylko przesunięcia krzywych – „korektę” zaworu w Sinum i przesunięcie krzywej pompy – w zakresie kilku stopni. Krzywe w urządzeniach zostają jako podstawa i zabezpieczenie.</li>
    <li><b>Od razu predykcyjnie – ale bez „sztucznej inteligencji”.</b> Dom z matami w suficie reaguje w ciągu godzin, więc regulator patrzący tylko wstecz zawsze byłby spóźniony. Wystarczy krótka prognoza pogody, która się sprawdza – 3 godziny w zupełności – i prosty model cieplny domu dopasowany do naszych danych. Na tej podstawie automat podnosi zapas pompy, zanim zrobi się zimniej, a nie wtedy, gdy pokoje już stygną. Do tego ograniczenie szybkości zmian i bezpieczne granice. Gdy dojdzie magazyn energii, ten sam algorytm rozszerzymy o decyzję, kiedy grzeć z sieci, a kiedy z magazynu.</li>
  </ul>
  <p>Kolejność: kalibracja czujników, obserwacja kroku 1, sprawdzenie, czy Home Assistant może zapisywać korektę zaworu i przesunięcie krzywej pompy, potem najpierw sam dostrajany zapas pompy (to on likwiduje „zawór nie dobija”), a na końcu korekta z pokoi.</p>
  <p id="tryb-cichy"><b>Sprawdzone: tryb cichy nie zmniejsza mocy (28.11.2026).</b> Liczyliśmy, że „tryb cichej pracy nocnej” obetnie obroty sprężarki – niższe obroty to zwykle wyższy COP i spokojniejsze ładowanie bufora. Test przy −4 °C pokazał coś innego. W trybie cichym sprężarka i tak rozpędziła się do 61 Hz, a pompa brała ok. 2,9 kW. Gdy wyłączyliśmy tryb cichy w trakcie cyklu, sprężarka pracowała dalej na tych samych obrotach, a przyspieszył tylko wentylator jednostki zewnętrznej – z ok. 575 do ponad 630 obr./min.</p>
  <p>Wniosek: w naszej pompie tryb cichy ogranicza wyłącznie wentylator. Pompa jest ciszej, ale nie oszczędniej – w mróz może być nawet gorzej, bo przez parownik przepływa mniej powietrza, więc jest zimniejszy, szybciej szronieje, a COP spada. Hałas nikomu u nas nie przeszkadza, więc tryb cichy zostaje wyłączony. Wyniki kolejnych kroków opiszemy tutaj.</p>
</div>
<?php
    return ob_get_clean();
});

/* Przekrój bufora NOEL z wysokościami (pomiary 29.11.2026) i planowanym wymiennikiem płytowym */
function sdl_bufor_svg() {
    $T = '#c9d3dd'; $M = '#8a9aa8';
    ob_start(); ?>
<div class="sdl-bufsvg"><svg viewBox="0 0 680 650" role="img" aria-labelledby="sdl-buf-t sdl-buf-d" font-family="inherit">
<title id="sdl-buf-t">Przekrój bufora NOEL z wysokościami czujników i króćców</title>
<desc id="sdl-buf-d">Zbiornik od 6 do 200 cm nad podłogą. Czujniki: TC 31,5 cm, NOEL dół 43, czujnik Sinum 58, NOEL środek 91,5, TW 101,5, studzienka 103,5, NOEL góra 171,5. Króćce: powrót do pompy 35, wężownica ogrzewania 65–85, zasilanie ogrzewania z pompy 76, wężownica CWU 109–185, zasilanie CWU z pompy 137. Gniazda grzałek 34 i 45 cm, gniazdo 97 cm. Planowany wymiennik płytowy: pobór z 97 cm, powrót na 45 cm.</desc>
<defs><marker id="sdlbuf-a" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse"><path d="M2 1L8 5L2 9" fill="none" stroke="context-stroke" stroke-width="1.5"/></marker></defs>
<rect x="230" y="79" width="120" height="198" fill="#F09595" opacity="0.16"/>
<rect x="230" y="339" width="120" height="52" fill="#EF9F27" opacity="0.28"/>
<rect x="230" y="40" width="120" height="504" rx="10" fill="none" stroke="<?php echo $M; ?>" stroke-width="1.2"/>
<line x1="190" y1="560" x2="400" y2="560" stroke="<?php echo $M; ?>"/>
<polyline points="335,391 270,382 335,373 270,365 335,356 270,348 335,339" fill="none" stroke="#EF9F27" stroke-width="2"/>
<polyline points="335,277 270,265 335,253 270,241 335,229 270,217 335,205 270,193 335,181 270,169 335,157 270,145 335,133 270,121 335,109 270,97 335,85 305,79" fill="none" stroke="#F0997B" stroke-width="1.5"/>
<rect x="231" y="466" width="10" height="11" fill="#888780"/><rect x="243" y="466" width="10" height="11" fill="#888780"/>
<rect x="231" y="437" width="10" height="11" fill="#888780"/><rect x="243" y="437" width="10" height="11" fill="none" stroke="#B4B2A9"/>
<rect x="231" y="302" width="10" height="11" fill="none" stroke="#B4B2A9"/>
<g stroke="<?php echo $M; ?>" stroke-width="1.2" fill="none">
<line x1="220" y1="478" x2="258" y2="478"/><line x1="220" y1="448" x2="262" y2="448"/><line x1="220" y1="409" x2="258" y2="409"/>
<line x1="220" y1="322" x2="258" y2="322"/><polyline points="220,300 230,296 258,296"/><polyline points="220,280 236,291 258,291"/><line x1="220" y1="114" x2="258" y2="114"/></g>
<circle cx="258" cy="478" r="3.5" fill="#F09595"/><circle cx="262" cy="448" r="3.5" fill="#85B7EB"/><circle cx="258" cy="409" r="3.5" fill="#85B7EB"/>
<circle cx="258" cy="322" r="3.5" fill="#85B7EB"/><circle cx="258" cy="296" r="3.5" fill="#F09595"/><circle cx="258" cy="291" r="3" fill="#5DCAA5"/><circle cx="258" cy="114" r="3.5" fill="#85B7EB"/>
<g fill="<?php echo $T; ?>" font-size="12" text-anchor="end">
<text x="214" y="482" font-weight="700" fill="#fff">TC 31,5</text><text x="214" y="452">NOEL dół 43</text><text x="214" y="413">czujnik Sinum 58</text>
<text x="214" y="326">NOEL środek 91,5</text><text x="214" y="304" font-weight="700" fill="#fff">TW 101,5</text><text x="214" y="284">studzienka 103,5</text><text x="214" y="118">NOEL góra 171,5</text></g>
<g stroke-width="2">
<line x1="350" y1="469" x2="372" y2="469" stroke="#85B7EB" marker-end="url(#sdlbuf-a)"/>
<line x1="372" y1="362" x2="352" y2="362" stroke="#F09595" marker-end="url(#sdlbuf-a)"/>
<line x1="372" y1="204" x2="352" y2="204" stroke="#F09595" marker-end="url(#sdlbuf-a)"/>
<line x1="372" y1="391" x2="352" y2="391" stroke="#EF9F27" marker-end="url(#sdlbuf-a)"/>
<line x1="350" y1="339" x2="372" y2="339" stroke="#EF9F27" marker-end="url(#sdlbuf-a)"/>
<line x1="372" y1="277" x2="352" y2="277" stroke="#F0997B" marker-end="url(#sdlbuf-a)"/>
<line x1="350" y1="79" x2="372" y2="79" stroke="#F0997B" marker-end="url(#sdlbuf-a)"/></g>
<g fill="<?php echo $T; ?>" font-size="12">
<text x="380" y="473">35 – powrót do pompy</text><text x="380" y="395">65 – wężownica CO: z mat</text>
<text x="380" y="366" font-weight="700" fill="#fff">76 – zasilanie CO z pompy</text><text x="380" y="343">85 – wężownica CO: na zawór</text>
<text x="380" y="281">109 – wężownica CWU: zimna</text><text x="380" y="208" font-weight="700" fill="#fff">137 – zasilanie CWU z pompy</text>
<text x="380" y="83">185 – wężownica CWU: ciepła</text>
<text x="400" y="31">dach 200</text><text x="372" y="548">dno 6</text><text x="408" y="575">podłoga 0</text>
<text x="618" y="292" text-anchor="middle">97</text><text x="618" y="470" text-anchor="middle">45</text></g>
<g stroke="#5DCAA5" stroke-width="1.5" fill="none">
<path d="M350 308 L596 308" stroke-dasharray="6 4" marker-end="url(#sdlbuf-a)"/><path d="M600 443 L354 443" stroke-dasharray="6 4" marker-end="url(#sdlbuf-a)"/>
<circle cx="560" cy="443" r="8"/><rect x="600" y="300" width="36" height="151" rx="4" stroke-dasharray="6 4"/>
<path d="M604 320H632M604 340H632M604 360H632M604 380H632M604 400H632M604 420H632" stroke-width="0.8"/></g>
<g fill="<?php echo $T; ?>" font-size="12">
<line x1="30" y1="600" x2="52" y2="600" stroke="#EF9F27" stroke-width="2"/><text x="58" y="604">wężownica CO</text>
<line x1="160" y1="600" x2="182" y2="600" stroke="#F0997B" stroke-width="1.5"/><text x="188" y="604">wężownica CWU</text>
<rect x="300" y="594" width="10" height="11" fill="#888780"/><text x="316" y="604">grzałka w gnieździe 2" (kontur: gniazdo wolne)</text>
<circle cx="35" cy="630" r="3.5" fill="#F09595"/><text x="45" y="634">czujnik pompy</text>
<circle cx="160" cy="630" r="3.5" fill="#85B7EB"/><text x="170" y="634">NOEL / Sinum</text>
<line x1="282" y1="630" x2="304" y2="630" stroke="#5DCAA5" stroke-width="1.5" stroke-dasharray="6 4"/><text x="310" y="634">wymiennik płytowy i pompka (plan)</text></g>
</svg></div>
<?php
    return ob_get_clean();
}

/* Aktualna krzywa grzewcza pompy (nastawy z hydroboksa) – punkty [temp. zewn., temp. wody], przesunięcie i histerezy */
function sdl_heiko_krzywa() {
    return ['pts' => [[-20, 44], [-10, 41], [-5, 39], [5, 35], [10, 30]], 'shift' => 1, 'start' => 4, 'stop' => 1, 'since' => '04.12.2026'];
}

/* [sdl_prowadzenie] – rozdział „Prowadzenie pompy i dobór mocy” (osobny od laboratorium) */
add_shortcode('sdl_prowadzenie', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl-prowadzenie', SDL_URL . 'assets/sdl-prowadzenie.js', ['chartjs'], SDL_VER, true);
    wp_localize_script('sdl-prowadzenie', 'SDLPROW', ['url' => rest_url('sdl/v1/series?device=heiko&metrics=power,hz&range=12h'), 'curveUrl' => rest_url('sdl/v1/series?device=heiko&metrics=setpoint,outdoor&range=48h'), 'curve' => sdl_heiko_krzywa()]);
    ob_start(); ?>
<div class="sdl-wrap sdl-bilans sdl-prow-ch">
  <h3 class="sdl-bil-h" id="prowadzenie-pompy">Jak diesel na powiatowej</h3>
  <p>Pompa z falownikiem przypomina samochód z silnikiem Diesla. Spod świateł rusza się na wyższych obrotach, a na powiatowej wrzuca wyższy bieg i jedzie spokojnie – wtedy pali najmniej. Najgorsza jest jazda miejska: ciągłe ruszanie i hamowanie. Dla pompy „miastem” są krótkie cykle, „powiatową” – długie cykle na niskich obrotach.</p>
  <p>Każda nastawa sterownika ma swój odpowiednik za kierownicą:</p>
  <ul>
    <li><b>Krzywa grzewcza</b> – jak szybko jedziemy: im zimniej na zewnątrz, tym cieplejszą wodę zadaje pompa.</li>
    <li><b>Histerezy</b> – długość odcinków między światłami: od jakiej temperatury zbiornika pompa rusza i przy jakiej staje.</li>
    <li><b>„Redukcja prędkości obrotowej sprężarki od różnicy temperatury na skraplaczu”</b> – mimo nazwy w naszych testach działa jak <b>wybór biegu na starcie</b>: im większa wartość, tym niższe obroty, od których sprężarka rusza i na których jedzie (szczegóły niżej, w teście 4 / 6 / 10 K).</li>
    <li><b>Regulator z prognozą pogody</b> (krok 4) – patrzenie daleko przed maskę zamiast hamowania w ostatniej chwili.</li>
  </ul>
  <p><b>Noc i przedpołudnie 29.11.2026 (−2…−6 °C na zewnątrz):</b> siedem cykli grzania po 44–56 minut, z przerwami 44–77 minut – ok. 0,6 startu na godzinę. Każdy cykl wygląda podobnie: start na 55 Hz, rozpędzenie do 61 Hz i ok. 2,7 kW, potem 50–55 Hz przez większość cyklu, a różnica temperatur na skraplaczu (woda wychodząca minus wracająca) ok. 6 K. Jeden cykl zużywa ok. 1,9–2,4 kWh prądu. Prawie w każdym cyklu przychodzi odszranianie: pompa na ok. minutę odwraca obieg i oddaje trochę ciepła ze zbiornika do parownika, żeby stopić szron. Z różnicy temperatur na wymienniku pompy wychodzi ok. 0,05–0,1 kWh na jedno odszronienie, czyli 1–2 % ciepła z cyklu – więcej kosztują kilka minut, w których pompa nie grzeje.</p>
  <p>Zmierzony COP (zbiornik jako ciepłomierz) wyszedł w tych cyklach ok. 2,0–2,35. To mniej niż w katalogu (tabela niżej) i wiemy dlaczego: woda w zbiorniku ma 36–42 °C, a nie 35 °C (wymaga tego wężownica mat), w naszym liczniku są też pompa obiegowa i automatyka, a tabela producenta nie uwzględnia rozruchów i odszraniania. Woda za zaworem mieszającym była poniżej zadanej o więcej niż 0,5 K przez 39 % czasu – przed zmianami nastaw przez 43–52 %, a średni niedobór spadł z ok. 2 K do 0,5 K.</p>
  <div class="sdl-card sdl-prow"><div class="sdl-canvas sdl-chart-tall"><canvas data-prow="chart" role="img" aria-label="Wykres z ostatnich 12 godzin: moc pobierana przez pompę ciepła w kilowatach i częstotliwość sprężarki w hercach"></canvas></div>
  <p class="sdl-note">Ostatnie 12 godzin, odczyty co 5 minut. Pomarańczowe pole to moc pobierana z sieci, niebieska linia – obroty sprężarki. Krótkie zapady mocy w trakcie cyklu to zwykle odszranianie.</p></div>
  <p id="test-redukcji"><b>Test 29.11.2026: czym naprawdę jest „redukcja obrotów od różnicy temperatur na skraplaczu”?</b> Wcześniej opisywaliśmy ją tutaj jako ogranicznik różnicy temperatur na skraplaczu. Sprawdziliśmy to trzema nastawami przy ok. −3 °C – i ta hipoteza upadła: różnica temperatur na skraplaczu wynosiła ok. 6 K przy każdej nastawie. Za to bardzo wyraźnie zmieniał się bieg, na którym sprężarka rusza:</p>
  <ul>
    <li><b>4 K:</b> start i szczyt 66 Hz (ok. 3 kW), potem schodzenie po progach 61 → 55 → 52 → 49 → 43 Hz; COP ok. 2,28.</li>
    <li><b>6 K</b> (nocne cykle): szczyt 61 Hz, potem 50–55 Hz; COP ok. 2,2–2,3.</li>
    <li><b>10 K:</b> szczyt tylko 55 Hz, potem 52 → 49 → 48 Hz; COP ok. 2,25.</li>
  </ul>
  <p>Sprężarka zmienia obroty stałymi progami, a nastawa decyduje, z którego progu startuje. Pasuje do tego wyjaśnienie, że sterownik zaczyna zwalniać, gdy temperatura w zbiorniku zbliży się do punktu zatrzymania na mniej niż ustawioną liczbę kelwinów – przy 10 K jest „blisko” już od startu. <b>Na rachunek nastawa prawie nie wpływa:</b> średnie obroty w cyklu wyszły podobne (ok. 52–53 Hz), a COP mieści się w granicach dokładności pomiaru. Zmienia się kształt cyklu – przy 10 K pompa pracuje równiej, bez szczytów mocy – więc tak zostawiamy. Spodziewamy się, że w mrozy dzięki temu cykle będą wyraźnie dłuższe. Dla porównania ładowanie ciepłej wody idzie zawsze pełną mocą (76 Hz, ok. 3,8 kW), niezależnie od tej nastawy – i ma COP ok. 2,0.</p>
  <p id="test-04-12"><b>Test 04.12.2026: co daje niższa zadana?</b> Żeby oszacować zysk z wymiennika płytowego, obniżyliśmy zadaną temperaturę zbiornika o 5 K i sprawdziliśmy, co zrobi pompa. Sprężarka nie zeszła z obrotów: nadal pracowała na ok. 52–55 Hz. Pobór mocy spadł o 8–9 % (ok. 35 W na każdy kelwin). Energia na jeden cykl nie zmalała (ok. 1,2 kWh), więc oszczędności z samego testu nie umiemy potwierdzić. Histerezy zmieniliśmy z 3 + 2 K na 4 + 1 K (suma nadal 5 K, więc pasmo pracy bez zmian). Bez ciepłomierza nie zmierzymy też COP w tych warunkach, więc traktujemy wynik jako wskazówkę, a nie dowód. Wniosek: niższa temperatura w zbiorniku obniża moc, ale pompa dalej pracuje cyklami – zysk trzeba będzie policzyć po montażu wymiennika.</p>
  <h4 class="sdl-bil-h" id="krzywa-grzewcza">Krzywa grzewcza pompy – teraz</h4>
  <p>Krzywa mówi pompie, do jakiej temperatury ma grzać zbiornik przy danej pogodzie. Pompa rusza, gdy czujnik na dole zbiornika spadnie o 4 K poniżej krzywej, i staje 1 K powyżej niej – stąd pasmo wokół linii (od testu 04.12.2026; wcześniej było to 3 K i 2 K, suma pasma nie zmieniła się). Kropki to temperatura zadana przez sterownik w ostatnich 48 godzinach: nie leżą idealnie na linii, bo sterownik liczy krzywą z uśrednionej temperatury zewnętrznej, a nie z bieżącego odczytu.</p>
  <div class="sdl-card sdl-prow"><div class="sdl-canvas sdl-chart-tall"><canvas data-prow="curve" role="img" aria-label="Wykres krzywej grzewczej pompy: temperatura wody zadana w zależności od temperatury zewnętrznej, z pasmem włączenia i wyłączenia oraz punktami z ostatnich 48 godzin"></canvas></div>
  <p class="sdl-note">Punkty krzywej (hydroboks, od <?php echo esc_html(sdl_heiko_krzywa()['since']); ?>): −20 / −10 / −5 / +5 / +10 °C → 44 / 41 / 39 / 35 / 30 °C, przesunięcie +1 K. Odczyty co 5 minut; chwile grzania ciepłej wody (zadana ok. 48 °C) pominięte.</p></div>
  <p><b>Lekcja z tej samej nocy:</b> po zmianie przesunięcia krzywej w aplikacji w chmurze sterownik po cichu wyłączył krzywą grzewczą. Przez 8 godzin pompa grzała ze stałą temperaturą 37 °C, a dom przy −5 °C nie dogrzewał się w pełni. Od tej pory po każdej zmianie w chmurze sprawdzamy pierwszy ekran ustawień ogrzewania w hydroboksie.</p>
  <p><b>Dlaczego nie zwężamy histerezy, żeby woda w zbiorniku była chłodniejsza?</b> Obniżenie temperatury zatrzymania o 1 K poprawiłoby COP tylko o ok. 1–1,5 %, a zbiornik mieściłby o ok. 20 % mniej ciepła na cykl – czyli o ok. 25 % więcej startów, a każdy start to znowu rozpędzanie sprężarki. Ciekawe, że według tabeli producenta (niżej) w mrozie COP prawie nie zależy od obrotów: przy −7 °C i wodzie 35 °C to ok. 3,0 przy 36 Hz i 3,4 przy 76 Hz. Najwięcej daje niższa temperatura wody – dlatego następne kroki dotyczą zbiornika i wężownicy, a nie samych obrotów.</p>
  <h3 class="sdl-bil-h" id="punkt-biwalentny">Punkt biwalentny – kiedy sama pompa przestaje wystarczać</h3>
  <p><b>Punkt biwalentny</b> to temperatura na zewnątrz, poniżej której pompa ciepła nie pokrywa już całego zapotrzebowania domu i musi jej pomóc drugie źródło – grzałka, kocioł albo kominek z płaszczem wodnym. To jedno z pierwszych pojęć przy doborze pompy i warto je rozumieć, zanim spojrzy się na tabelę mocy.</p>
  <h4 class="sdl-bil-h">Jak go wyznaczyć</h4>
  <p>Na jednym wykresie, z temperaturą zewnętrzną na osi poziomej, rysujemy dwie linie:</p>
  <ul>
    <li><b>Zapotrzebowanie domu</b> – w przybliżeniu prosta: pełna moc z obliczeń projektowych przy temperaturze projektowej (u nas 3,6 kW przy −18 °C) i zero przy granicy grzania, zwykle ok. +15 °C.</li>
    <li><b>Moc pompy</b> – krzywa z tabel producenta dla naszej temperatury wody. Moc pompy powietrznej spada razem z temperaturą powietrza. Do punktu biwalentnego bierzemy krzywą dla <b>najwyższych</b> obrotów sprężarki.</li>
  </ul>
  <p>Tam, gdzie linie się przecinają, jest punkt biwalentny. W Polsce dobór zwykle celuje w okolice −5…−8 °C: mniejsza pompa jest tańsza i dłużej pracuje bez przerw, a dni z większym mrozem jest w sezonie niewiele.</p>
  <h4 class="sdl-bil-h">Tryby pracy</h4>
  <div class="sdl-table-wrap"><table class="sdl-table sdl-table-text">
    <thead><tr><th scope="col">Tryb</th><th scope="col">Na czym polega</th></tr></thead>
    <tbody>
      <tr><td><b>Monowalentny</b></td><td>Pompa sama pokrywa 100% mocy także w najzimniejszy dzień. Najdroższa w zakupie i przez większą część sezonu przewymiarowana.</td></tr>
      <tr><td><b>Monoenergetyczny</b></td><td>Drugim źródłem jest grzałka elektryczna, która dokłada w mrozy. Najczęstszy wariant w domach jednorodzinnych.</td></tr>
      <tr><td><b>Biwalentny równoległy</b></td><td>Poniżej punktu biwalentnego pompa dalej pracuje, a drugie źródło tylko dokłada. Przy punkcie ok. −5 °C pompa daje orientacyjnie 95–98% ciepła w roku, bo godzin poniżej −5 °C jest mało.</td></tr>
      <tr><td><b>Biwalentny alternatywny</b></td><td>Poniżej punktu biwalentnego pompa się wyłącza i grzeje tylko drugie źródło (zwykle kocioł). Ma sens przy wysokiej temperaturze wody. Pompa daje wtedy mniejszą część ciepła, rzędu 85–90%.</td></tr>
      <tr><td><b>Częściowo równoległy</b></td><td>Połączenie dwóch poprzednich: od punktu biwalentnego pracują oba źródła, a poniżej dolnej granicy pracy pompy – już tylko drugie.</td></tr>
    </tbody>
  </table></div>
  <h4 class="sdl-bil-h">Pułapki</h4>
  <ul>
    <li><b>Moc w katalogu to zwykle moc bez odszraniania.</b> Przy −2…+5 °C i wilgotnym powietrzu realna moc jest o kilka do kilkunastu procent niższa.</li>
    <li><b>Pompa inwerterowa ma kilka krzywych</b> – dla najniższych, nominalnych i najwyższych obrotów. Do punktu biwalentnego bierze się najwyższe, do oceny pracy cyklami – najniższe.</li>
    <li><b>Punkt biwalentny z etykiety energetycznej to co innego.</b> Norma EN 14825, z której liczy się SCOP, przyjmuje go umownie (dla klimatu umiarkowanego nie niżej niż +2 °C, dla zimnego nie niżej niż −7 °C). Nie wynika z naszego domu.</li>
  </ul>
  <h4 class="sdl-bil-h" id="punkt-biwalentny-u-nas">A u nas?</h4>
  <p>Dom potrzebuje ok. 100 W na każdy stopień różnicy temperatur – przy −15 °C ok. 3,4 kW. Heiko Thermal 15 na najwyższych obrotach daje wtedy 8,0 kW przy wodzie 35 °C i 6,2 kW nawet przy wodzie 55 °C. Linie zbliżają się do siebie dopiero w okolicach −25 °C, a to już ekstrapolacja poza tabele producenta (dane kończą się na −15 °C) i temperatura, której przy domu praktycznie nie notujemy. <b>Punktu biwalentnego w praktyce nie mamy</b> – pracujemy monowalentnie, a grzałki w zbiorniku zostają tylko jako zabezpieczenie.</p>
  <p>U nas liczy się punkt odwrotny: temperatura, przy której <b>najniższe</b> obroty dają dokładnie tyle, ile dom potrzebuje. Przy wodzie 35 °C to ok. −15 °C (3,4 kW wobec 3,4 kW). Przy naszej wodzie ok. 40 °C najniższa moc jest mniejsza i ten punkt przesuwa się do ok. −13…−14 °C. <b>Powyżej tej temperatury – czyli praktycznie przez cały sezon – pompa musi pracować cyklami</b> i ładować zbiornik. Dokładnie to widać w pomiarach: cykle po 45–55 minut przy −2…−6 °C. Po dołączeniu garażu zapotrzebowanie mniej więcej się podwoi i ten punkt przesunie się do ok. −4 °C – w mrozy pompa zacznie pracować bez przerw. Ile kosztuje nas dzisiejszy nadmiar mocy, liczymy <a href="#przewymiarowanie">niżej</a>.</p>

  <h3 class="sdl-bil-h" id="jaka-pompa">Jaka pompa wystarczyłaby temu domowi?</h3>
  <p>Z pomiarów wychodzi, że dom traci ok. 97 W na każdy stopień różnicy między wnętrzem (20 °C) a temperaturą na zewnątrz – doba przy −1 °C to ok. 49 kWh ciepła. Przy −5,8 °C to ok. 2,5 kW, przy −17 °C ok. 3,6 kW, czyli tyle, ile pokazało obliczenie projektowe (OZC: 3,4–3,6 kW).</p>
  <?php echo sdl_heiko_moce_html(); ?>
  <p><b>Co z tej tabeli wynika:</b> nawet na najniższych obrotach (36 Hz) pompa daje przy +2 °C ok. 6,3 kW, a dom potrzebuje wtedy niecałe 2 kW – dlatego przez większość zimy musi pracować cyklami i ładować zbiornik. Dopiero przy ok. −15 °C najniższe obroty (3,4 kW) zrównują się z potrzebami domu i pompa mogłaby pracować bez przerwy. Druga rzecz: przy tej samej temperaturze powietrza woda 55 °C zamiast 35 °C obniża COP mniej więcej o połowę – stąd cała walka o niską temperaturę w zbiorniku.</p>
  <h4 class="sdl-bil-h" id="przewymiarowanie">Ile kosztuje nas przewymiarowanie?</h4>
  <p>Sprawdziliśmy to na pomiarach z nocy 29.11.2026, przy średnio −5 °C na zewnątrz. Sześć pełnych cykli grzania domu dało według bilansu bufora 27,7 kWh ciepła za 12,9 kWh prądu, czyli <b>COP ok. 2,15</b>. Dom potrzebował wtedy ok. 2,45 kW ciepła (ok. 100 W na każdy stopień różnicy, tyle samo co w obliczeniach projektowych), więc nasza pompa brała na ogrzewanie średnio <b>ok. 1,15 kW prądu</b>. Wcześniej podawaliśmy tu 1,3 kW – to był cały licznik w tym oknie, razem z czuwaniem i cyklem, który zaczął się przed początkiem pomiaru i nie trafił do bilansu.</p>
  <p>Wcześniej napisaliśmy też, że pompa dobrana idealnie zużyłaby o 35–40% mniej prądu. <b>To było za dużo.</b> Przyjęliśmy dla małej pompy COP 3–3,3 z katalogu, ale taki COP jest możliwy bez wężownicy i bez odszraniania w wilgotnym powietrzu – a te dwie rzeczy zostałyby także z mniejszą pompą. Uczciwy rachunek dla −5 °C, w tej samej instalacji:</p>
  <div class="sdl-table-wrap"><table class="sdl-table sdl-table-text sdl-table-lastnum">
    <thead><tr><th scope="col">Co by się zmieniło z pompą ok. 4–5 kW</th><th scope="col">Wpływ na COP</th></tr></thead>
    <tbody>
      <tr><td><b>Bez wahań temperatury w zbiorniku.</b> Dziś pompa ładuje zbiornik w oknie ok. 5 K (histereza uruchomienia 4 K, zatrzymania 1 K). Mała pompa pracowałaby bez przerwy i trzymała zbiornik blisko potrzebnej temperatury – średnio o 2–3 K niżej.</td><td>+5…8%</td></tr>
      <tr><td><b>Mniejsza różnica temperatur na skraplaczu.</b> Nasza pompa oddaje ok. 6 kW przy przepływie ok. 0,9 m³/h, więc woda w skraplaczu grzeje się o ok. 6 K. Pompa oddająca 2,5 kW przy tym samym przepływie podgrzewałaby ją o ok. 2,5 K – skraplacz pracowałby ok. 2 K chłodniej.</td><td>+3…5%</td></tr>
      <tr><td><b>Mniej rozruchów.</b> Dziś ok. 0,6 startu na godzinę; każdy rozruch to kilka minut pracy poniżej pełnej sprawności.</td><td>+2…4%</td></tr>
      <tr><td><b>Gorsze odszranianie.</b> Mała pompa na wysokich obrotach ma zimniejszy parownik niż nasza duża na częściowym obciążeniu – szronieje szybciej.</td><td>−3…5%</td></tr>
      <tr><td><b>Obroty sprężarki.</b> W katalogu Heiko przy −7 °C COP rośnie z obrotami (3,0 przy 36 Hz, 3,4 przy 76 Hz). Mała pompa pracowałaby wyżej w swoim zakresie, nasza średnio ok. 52 Hz – ten punkt prawie się znosi.</td><td>ok. 0</td></tr>
      <tr><td><b>Razem</b></td><td><b>ok. +10% (5–15%)</b></td></tr>
    </tbody>
  </table></div>
  <p>Pompa dobrana idealnie miałaby więc przy −5 °C COP ok. 2,35–2,45 i brała ok. 1,0 kW zamiast 1,15 kW – <b>ok. 10% mniej prądu</b>, a w całym sezonie SCOP ok. 3,0 zamiast ok. 2,7 (<a href="#scop">prognoza SCOP</a>). Przy łagodnej pogodzie przewymiarowanie waży trochę więcej (więcej cykli), w mrozie mniej. Większy zysk leży gdzie indziej – w temperaturze wody. Przy −5 °C maty potrzebują ok. 32 °C, a pompa grzeje zbiornik do ok. 40 °C i podaje wodę jeszcze o kilka stopni cieplejszą, bo ciepło musi przejść przez wężownicę. Gdyby pompa podawała wodę prosto do mat, pracowałaby średnio o 6–8 K chłodniej, a to ok. 15–20% COP – niezależnie od mocy pompy. Dlatego w <a href="#plan-optymalizacyjny">planie</a> jest wymiennik płytowy zamiast wężownicy (zabierze część tej różnicy) i niższa krzywa, a nie wymiana pompy.</p>
  <p>Ile mocy potrzeba w mrozie, pokazuje tabela poniżej.</p>
  <table class="sdl-table"><thead><tr><th>Na zewnątrz</th><th>Potrzeby domu</th><th>Pompa nominalnie 5 kW*</th><th>Pompa nominalnie 4 kW*</th></tr></thead><tbody>
    <tr><td>−5 °C</td><td>ok. 2,4 kW</td><td>ok. 4,5 kW – z zapasem</td><td>ok. 3,6 kW – z zapasem</td></tr>
    <tr><td>−10 °C</td><td>ok. 2,9 kW</td><td>ok. 4,2 kW</td><td>ok. 3,3 kW – na styk</td></tr>
    <tr><td>−15 °C</td><td>ok. 3,4 kW</td><td>ok. 3,8–4 kW</td><td>ok. 3 kW – za mało</td></tr>
    <tr><td>−17 °C</td><td>ok. 3,6 kW</td><td>ok. 3,6–3,8 kW – granica</td><td>za mało</td></tr>
  </tbody></table>
  <p class="sdl-note">* moc nominalna przy +7 °C i wodzie 35 °C; wartości w mrozie to typowe spadki wydajności – dla konkretnego modelu trzeba sprawdzić tabele producenta.</p>
  <p>Pompa 5 kW dałaby więc radę bez grzałek mniej więcej do −15…−17 °C, a 4 kW do ok. −10…−12 °C. Zapas zjadają jeszcze ciepła woda (ok. godziny dziennie, gdy pompa nie grzeje domu) i odszranianie (w wilgotny mróz 5–10 % czasu). Najzimniejsze godziny przetrzymuje zbiornik 625 l (ok. 0,73 kWh na każdy stopień jego temperatury) i dobra izolacja domu. Same maty w suficie mają małą bezwładność – kapilary pod cienką warstwą tynku reagują w kilkanaście minut, a nie godzinami jak podłogówka w wylewce – więc zapasu ciepła trzeba szukać w zbiorniku, nie w suficie.</p>
  <p>Skąd więc 15 kW? Z planu: do domu dojdzie garaż z kolejnych czterech kontenerów. Zapotrzebowanie mniej więcej się podwoi (przy −17 °C ok. 7 kW, mniej, jeśli garaż będzie chłodniejszy), a wtedy pompa trafi w swój zakres – w mróz będzie pracować długo na średnich obrotach. Razem z osobnym zbiornikiem do ogrzewania z planu rozwojowego zniknie też strata na wężownicy.</p>
</div>
<?php
    return ob_get_clean();
});

/* ---------- odszranianie w dłuższym okresie: doby z liczbą i czasem odszronień, temperaturą, wilgotnością i czasem pracy sprężarki ---------- */
function sdl_defrost_stats($days = 400) {
    $days = min(800, max(7, (int) $days));
    return sdl_cached("defrost_stats2|$days", function () use ($days) {
        global $wpdb;
        $t = sdl_table(); $off = sdl_offset();
        $first = $wpdb->get_var("SELECT MIN(DATE(DATE_ADD(ts, INTERVAL $off SECOND))) FROM $t WHERE device='heiko_defrost'");
        if (!$first) return ['since' => null, 'days' => []];
        $from = max($first, (new DateTime('now', sdl_tz()))->modify('-' . ($days - 1) . ' day')->format('Y-m-d'));
        $ev = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(DATE_ADD(ts, INTERVAL %d SECOND)) AS d, COUNT(*) AS n, SUM(value) AS m FROM $t
             WHERE device='heiko_defrost' AND metric='duration_min' AND ts >= %s - INTERVAL 1 DAY GROUP BY d", $off, $from));
        $E = [];
        foreach ($ev as $r) if ($r->d >= $from) $E[$r->d] = [(int) $r->n, (float) $r->m];
        $rh = $wpdb->get_results($wpdb->prepare(
            "SELECT DATE(DATE_ADD(ts, INTERVAL %d SECOND)) AS d, AVG(value) AS v FROM $t
             WHERE device='heiko' AND metric='rh_out' AND ts >= %s - INTERVAL 1 DAY GROUP BY d", $off, $from));
        $RH = [];
        foreach ($rh as $r) $RH[$r->d] = (float) $r->v;
        $H = sdl_heiko_days($from);
        $out = [];
        $today = (new DateTime('now', sdl_tz()))->format('Y-m-d');
        for ($d = new DateTime($from, sdl_tz()); $d->format('Y-m-d') <= $today; $d->modify('+1 day')) {
            $k = $d->format('Y-m-d');
            if (!isset($H[$k]['tout']) && !isset($E[$k])) continue;      /* brak danych z pompy w tej dobie */
            $out[] = [$k, $E[$k][0] ?? 0, isset($E[$k]) ? round($E[$k][1], 1) : 0,
                isset($H[$k]['tout']) ? round($H[$k]['tout'], 1) : null, isset($RH[$k]) ? round($RH[$k]) : null,
                isset($H[$k]['run']) ? round($H[$k]['run'], 2) : null, $k === $today];
        }
        return ['since' => $first, 'days' => $out];
    }, 600);
}
add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/defrost_stats', ['methods' => 'GET', 'callback' => function (WP_REST_Request $r) { return sdl_defrost_stats($r->get_param('days') ?: 400); }, 'permission_callback' => '__return_true']);
});

add_shortcode('sdl_odszranianie', function ($atts) {
    $a = shortcode_atts(['device' => 'heiko_defrost'], $atts);
    if (!sdl_key_ok($a['device'])) return '';
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    sdl_enqueue_chartjs();
    wp_enqueue_script('sdl-defrost', SDL_URL . 'assets/sdl-defrost.js', ['chartjs'], SDL_VER, true);
    wp_localize_script('sdl-defrost', 'SDL', ['api' => esc_url_raw(rest_url('sdl/v1/'))]);
    ob_start(); ?>
<div class="sdl-wrap sdl-defrost" data-sdl-defrost="<?php echo esc_attr($a['device']); ?>">
  <?php $H = sdl_now_latest('heiko'); $hv = $H['values']; $F = sdl_frost($hv['outdoor'] ?? null, $hv['rh_out'] ?? null, $hv['tp'] ?? null, ($hv['power'] ?? 0) > 300);
        $fv = function ($k, $d = 1) use ($F) { return $F ? sdl_num($F[$k], $d) : '–'; }; ?>
  <h3 class="sdl-sec">Warunki szronienia</h3>
  <div class="sdl-kpis" data-frost>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Wilgotność na zewnątrz</div><div class="sdl-kpi-val"><span data-fr="rh"><?php echo $fv('rh', 0); ?></span> <small>%</small></div><div class="sdl-kpi-sub">przy <span data-fr="t"><?php echo $fv('t'); ?></span> °C</div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Woda w powietrzu</div><div class="sdl-kpi-val"><span data-fr="ah"><?php echo $fv('ah'); ?></span> <small>g/m³</small></div><div class="sdl-kpi-sub">wilgotność bezwzględna</div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Punkt rosy / szronu</div><div class="sdl-kpi-val"><span data-fr="dew"><?php echo $fv('dew'); ?></span> / <span data-fr="frost"><?php echo $fv('frost'); ?></span> <small>°C</small></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Parownik</div><div class="sdl-kpi-val"><span data-fr="ts"><?php echo $fv('ts'); ?></span> <small>°C</small></div><div class="sdl-kpi-sub" data-fr="ts_note"><?php echo $F && $F['est'] ? 'szacunek przy pracy sprężarki' : 'odczyt z pompy'; ?></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Potencjał szronienia</div><div class="sdl-kpi-val"><span data-fr="pot"><?php echo $fv('pot'); ?></span> <small>g/m³</small></div><div class="sdl-kpi-sub" data-fr="lvl"><?php echo $F ? esc_html(sdl_frost_level($F['pot'])) : ''; ?></div></div>
  </div>
  <div class="sdl-card">
    <div class="sdl-head"><h3>Czy parownik teraz szronieje?</h3></div>
    <p class="sdl-defrost-text" data-fr="story"><?php echo esc_html(sdl_frost_story($F)); ?></p>
    <p class="sdl-note">Potencjał szronienia to ilość wody, która może osiąść jako lód z każdego m³ powietrza przechodzącego przez parownik: różnica między wodą w powietrzu a nasyceniem nad lodem przy temperaturze parownika. Wzory Magnusa; wilgotność z czujnika zewnętrznego.</p>
  </div>
  <h3 class="sdl-sec">Odszranianie</h3>
  <div class="sdl-kpis">
    <div class="sdl-kpi"><div class="sdl-kpi-label">Odszronień dziś</div><div class="sdl-kpi-val"><span data-f="today">–</span></div></div>
    <div class="sdl-kpi"><div class="sdl-kpi-label">Średni czas (ostatnie)</div><div class="sdl-kpi-val"><span data-f="avg">–</span> <small>min</small></div></div>
    <div class="sdl-kpi" style="border-top-color:#3b82f6"><div class="sdl-kpi-label">Ostatnie</div><div class="sdl-kpi-val" style="font-size:24px"><span data-f="last">–</span></div></div>
  </div>
  <div class="sdl-card">
    <div class="sdl-head"><h3>Ostatnie odszranianie – co się działo</h3></div>
    <p class="sdl-defrost-text" data-f="story">Czekam na pierwsze odszranianie zarejestrowane przez Home Assistant.</p>
  </div>
  <div class="sdl-card">
    <div class="sdl-head"><h3>Historia odszraniania – 7 dni</h3></div>
    <p class="sdl-defrost-text" data-f="week">Wczytuję historię…</p>
    <details class="sdl-more">
      <summary><span class="sdl-more-open">Pokaż wszystkie odszraniania</span><span class="sdl-more-close">Zwiń historię</span></summary>
      <div class="sdl-table-wrap"><table class="sdl-table">
        <thead><tr><th scope="col">Kiedy</th><th scope="col">Czas</th><th scope="col">Parownik</th><th scope="col">Woda z pompy</th><th scope="col">Na zewnątrz</th></tr></thead>
        <tbody data-f="rows"><tr><td colspan="5">–</td></tr></tbody>
      </table></div>
    </details>
    <p class="sdl-note">Odszranianie liczymy tylko wtedy, gdy sprężarka pracuje, a wentylator jednostki zewnętrznej stoi – sama flaga z pompy potrafi „wisieć” dłużej.</p>
  </div>
  <?php $DS = sdl_defrost_stats(400); $dsum = function ($n) use ($DS) {
          $L = array_slice($DS['days'], -$n); $c = 0; $m = 0; foreach ($L as $x) { $c += $x[1]; $m += $x[2]; }
          return [count($L), $c, $m]; };
        [$d7, $c7, $m7] = $dsum(7); [$da, $ca, $ma] = $dsum(100000); ?>
  <div class="sdl-card" id="odszranianie-historia" data-dl>
    <div class="sdl-head"><h3>Odszranianie w dłuższym okresie</h3>
      <div class="sdl-range" role="group" aria-label="Zakres czasu"><button type="button" data-dr="7" class="on">7 dni</button><button type="button" data-dr="30">30 dni</button><button type="button" data-dr="0">Cały sezon</button></div></div>
    <p class="sdl-defrost-text" data-dl="sum"><?php if ($DS['since']) echo esc_html('Od ' . date_i18n('j.m.Y', strtotime($DS['since'])) . ' (' . $da . ' dób) pompa odszraniała się ' . $ca . ' razy, łącznie przez ' . sdl_num($ma, 0) . ' min. W ostatnich 7 dobach: ' . $c7 . ' razy, ' . sdl_num($m7, 0) . ' min.'); ?></p>
    <div class="sdl-chart-box" style="position:relative;height:280px"><canvas data-dl="chart" role="img" aria-label="Wykres: liczba odszronień na dobę i średnia temperatura na zewnątrz"></canvas></div>
    <h4 class="sdl-sub-h">Odszranianie a temperatura na zewnątrz</h4>
    <div class="sdl-table-wrap"><table class="sdl-table">
      <thead><tr><th scope="col">Średnia doby</th><th scope="col">Doby</th><th scope="col">Odszronień na dobę</th><th scope="col">Minut na dobę</th><th scope="col">Średni czas</th><th scope="col">Na godzinę pracy sprężarki</th><th scope="col">Wilgotność</th></tr></thead>
      <tbody data-dl="rows"><tr><td colspan="7">Wczytuję…</td></tr></tbody>
    </table></div>
    <p class="sdl-note"><b>Jak porównać ze swoją pompą:</b> policz odszronienia w dobach o podobnej średniej temperaturze i podziel przez godziny pracy sprężarki. Liczba na dobę zależy od tego, jak długo pompa pracuje (dom, bufor, nastawy), a liczba na godzinę pracy – głównie od jednostki zewnętrznej, wilgotności i logiki odszraniania. Dane zbieramy od <?php echo $DS['since'] ? esc_html(date_i18n('j.m.Y', strtotime($DS['since']))) : '–'; ?>; tabela będzie się zapełniać z każdą zimową dobą. Bieżąca doba jest wliczona do wykresu, ale nie do tabeli.</p>
  </div>
</div>
<?php
    return ob_get_clean();
});

/* stopka bloku danych na żywo – wspólna dla wszystkich podstron */
function sdl_footer_note() {
    return '<div class="sdl-foot"><span class="sdl-foot-dot"></span><p>'
        . 'Dane na żywo z naszego domu z kontenerów, prosto z Home Assistant. '
        . 'Odczyty trafiają na stronę co 5 minut, a otwarta strona odświeża je sama, bez przeładowania. '
        . 'Wartości mogą być opóźnione o kilka minut; dobowe zużycie aktualizuje się co 10 minut. '
        . 'Doby liczymy według czasu polskiego.</p></div>';
}

/* ---------- wersja podstrony: [sdl_wersja v="1.0" data="21.11.2026"]1.0 – opis zmian (linia na wersję)[/sdl_wersja] ---------- */

/* ---------- diagnostyka poczty: POST /sdl/v1/mailtest (tylko administrator, wysyła na e-mail administratora) ---------- */

add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/mailtest', [
        'methods'             => 'POST',
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'callback'            => function (WP_REST_Request $r) {
            $err = null;
            $fail = function ($e) use (&$err) { $err = $e->get_error_message(); };
            add_action('wp_mail_failed', $fail);
            $info = [];
            $grab = function ($m) use (&$info) { $info = ['mailer' => $m->Mailer, 'from' => $m->From, 'sender' => $m->Sender, 'host' => $m->Host]; };
            add_action('phpmailer_init', $grab);
            $from = sanitize_email((string) $r->get_param('from'));
            $headers = $from ? ['From: StalowyDOM <' . $from . '>'] : [];
            $ok = wp_mail(get_option('admin_email'), 'StalowyDOM – test poczty ' . wp_date('H:i:s'), 'Wiadomość testowa z serwera strony.', $headers);
            remove_action('wp_mail_failed', $fail);
            remove_action('phpmailer_init', $grab);
            return ['ok' => $ok, 'error' => $err, 'info' => $info, 'mail_fn' => function_exists('mail'), 'sendmail_path' => ini_get('sendmail_path')];
        },
    ]);
});

/* ---------- język strony: treść jest po polsku ---------- */

add_filter('language_attributes', function ($out) { return is_admin() ? $out : preg_replace('/lang="[^"]*"/', 'lang="pl-PL"', $out); }, 20);
add_filter('rank_math/opengraph/facebook/og_locale', function () { return 'pl_PL'; });

/* Mapa witryny Rank Math bez pamięci podręcznej: zapisana kopia z 24.11.2026 nie odświeżała się po dodaniu
   i edycji stron. Przy kilkunastu stronach generowanie w locie jest tanie. */
add_filter('rank_math/sitemap/enable_caching', '__return_false');

/* ---------- kod QR: /qr lub /qr/<nazwa> → licznik skanów i przekierowanie na stronę główną ----------
   Kod wskazuje na naszą domenę, więc nie wygaśnie. Nie zapisujemy adresów IP: unikalność liczymy po skrócie
   (IP + przeglądarka + sól zmieniana codziennie), trzymanym tylko do końca doby. */
add_action('init', function () {
    $path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    if (!preg_match('~^/qr(?:/([a-z0-9-]{1,32}))?$~', $path, $m)) return;
    $code = $m[1] ?? 'strona';
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    if (!preg_match('/bot|crawl|spider|preview|facebookexternalhit|whatsapp|slurp|curl|wget|python/i', $ua)) {
        $day = wp_date('Y-m-d', null, sdl_tz());
        $all = get_option('sdl_qr', []);
        $c = $all[$code] ?? ['total' => 0, 'unique' => 0, 'today' => 0, 'day' => $day, 'last' => 0];
        if ($c['day'] !== $day) { $c['today'] = 0; $c['day'] = $day; }
        $hash = substr(hash('sha256', wp_salt('nonce') . $day . sdl_ip() . $ua), 0, 16);
        $seen = get_transient('sdl_qr_seen_' . $code) ?: [];
        if (($seen['day'] ?? '') !== $day) $seen = ['day' => $day, 'h' => []];
        if (!in_array($hash, $seen['h'], true)) {
            $seen['h'][] = $hash; $c['unique']++;
            set_transient('sdl_qr_seen_' . $code, $seen, DAY_IN_SECONDS);
        }
        $c['total']++; $c['today']++; $c['last'] = time();
        $all[$code] = $c;
        update_option('sdl_qr', $all, false);
    }
    nocache_headers();
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    wp_redirect(add_query_arg(['utm_source' => 'qr', 'utm_medium' => $code], home_url('/')), 302);
    exit;
}, 1);

/* /Heiko/, /HEIKO itp. -> /heiko/ (301). WordPress otwiera te adresy bez przekierowania,
   a Google Analytics liczy je jako osobne strony. Parametry po „?” zostają. */
function sdl_case_redirect($uri) {
    $path = (string) strtok($uri, '?');
    if (!preg_match('#^/heiko/?$#i', $path) || preg_match('#^/heiko/?$#', $path)) return '';
    $q = strstr($uri, '?');
    return '/heiko/' . ($q === false ? '' : $q);
}
add_action('template_redirect', function () {
    $to = sdl_case_redirect((string) ($_SERVER['REQUEST_URI'] ?? ''));
    if ($to !== '') { wp_safe_redirect(home_url($to), 301); exit; }
}, 0);

/* ---------- /llms.txt – przewodnik po stronie dla agentów AI (generowany na żywo) ---------- */

add_action('init', function () {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    if ($path !== '/llms.txt') return;
    $u = function ($p) { return home_url($p); };
    $api = rest_url('sdl/v1/');
    $L = sdl_now_latest('dom'); $H = sdl_now_latest('heiko');
    $txt = "# StalowyDOM\n\n"
        . "> Parterowy dom z czterech kontenerów morskich 40ft HC pod Poznaniem (budowa 5 lat, mieszkamy od połowy 2025). Dom jest też laboratorium: pompa ciepła, rekuperator, maty kapilarne i inne urządzenia pracują na co dzień, a ich dane są publikowane na żywo. Strona prywatna, uzupełnienie kanału YouTube; język: polski.\n\n"
        . "## Strony\n\n"
        . "- [Projekt domu](" . $u('/projekt/') . "): układ (prostokąt ok. 10 × 12 m, podział na strefę dzienną i odpoczynku), ocieplenie pianą PUR, instalacje.\n"
        . "- [Dom na żywo](" . $u('/live/') . "): zużycie energii całego domu i urządzeń, temperatury, wentylacja – dane co 5 minut.\n"
        . "- [Pompa ciepła Heiko Thermal 15 kW](" . $u('/heiko/') . "): moc, zużycie dobowe i miesięczne z podziałem CO/CWU, bufor NOEL 625 l, odszranianie, czuwanie.\n"
        . "- [Rekuperator reQnet reQ V 400 ERV](" . $u('/reqnet/') . "): wentylacja z odzyskiem ciepła i wilgoci – sprawność odzysku, ciepło odzyskane i do dogrzania, koszt wentylacji, test wydajności 110/160/207 m³/h.\n"
        . "- [Zbiornik NOEL – higieniczny zasobnik 625 l](" . $u('/zbiornik-noel/') . "): budowa, przekrój z wysokościami czujników i króćców, pojemność cieplna 0,73 kWh/K, liczby z cykli pompy, strata na wężownicy CO ok. 4 K i CWU ok. 3 K, plan wymiennika płytowego.\n"
        . "- [Maty kapilarne – grzejemy światłem podczerwonym](" . $u('/maty-kapilarne/') . "): ogrzewanie sufitowe (i podłogowe w łazienkach) matami kapilarnymi – dane na żywo z zaworu mieszającego, moc sufitu 25–32 °C z prawa Stefana–Boltzmanna, temperatura odczuwalna, zdjęcia termowizyjne.\n"
        . "- [Zastosowany sprzęt](" . $u('/sprzet/') . "): urządzenia pracujące w domu.\n"
        . "- [Aquilo WiFi](" . $u('/aquilo/') . "): bezprzewodowy czujnik poziomu szamba.\n"
        . "- [Kontakt](" . $u('/kontakt/') . "): formularz kontaktowy (współpraca, testy sprzętu).\n"
        . "- [Polityka prywatności](" . $u('/polityka-prywatnosci/') . ")\n\n"
        . "## Dane na żywo – API JSON (publiczne, bez klucza, tylko odczyt)\n\n"
        . "- `GET {$api}latest?device=DEVICE` – ostatnie odczyty (`values`), czas odczytu (`ts`, Unix), zużycie dziś (`today_kwh`; dla heiko także `today_co`, `today_cwu`, `today_standby`), liczba startów wczoraj (`starts_yday`).\n"
        . "- `GET {$api}daily?device=DEVICE&metric=energy_total&days=30` – zużycie dobowe [kWh] jako `[[\"RRRR-MM-DD\", kWh], …]`. `metric=outdoor&agg=stats` zwraca `[dzień, średnia, min, maks]` temperatury.\n"
        . "- `GET {$api}series?device=heiko&range=24h|7d|30d&metrics=power,noel_top` – przebieg w czasie.\n"
        . "- `GET {$api}events?device=heiko_defrost` – zdarzenia odszraniania.\n"
        . "- `GET {$api}defrost_stats` – odszranianie dobami: [data, liczba, minuty, śr. temp. zewn., wilgotność %, godziny pracy sprężarki, czy doba bieżąca].\n"
        . "- Łączność: " . $u('/starlink/') . " – internet satelitarny Starlink (plan W domu – Max od 8.12.2026, wcześniej 200 Mb/s; antena Mini, router Gen3, 2 routery Mini w sieci mesh): łącze na żywo (ping, utracone pakiety, pobór prądu), dostępność i przerwy, zużycie energii anteny, porównanie anten Mini i Standard oraz statystyki przesyłu danych z domu na stronę. Dane: /wp-json/sdl/v1/latest?device=starlink.\n"
        . "- Prąd z sieci: " . $u('/prad/') . " – pobór energii z sieci (prawie całe zużycie domu; duża PV 9,7 kWp jeszcze nie działa, mała instalacja 0,32 kW pokrywa tylko drobną część): kWh miesięcznie w 2026 i średnia cena za kWh, okresy 2023–2026 (budowa i rozruch, grzałki, pompa ciepła). Dane z faktur i odczytów licznika, wpisane ręcznie.\n"
        . "- `GET {$api}seasons` – dobowe zużycie prądu pompy i średnia temperatura zewnętrzna (od 01.2026), trendy dla sezonów grzewczych i porównanie przy tej samej temperaturze (efekt obmurowania podłogi). Obliczenia strat ciepła (OZC) są opisane na stronie projektu.\n\n"
        . "Urządzenia (DEVICE) i metryki:\n"
        . "- `dom` – cały dom: `power` [W], `l1` `l2` `l3` [W], `energy_total` [kWh, licznik narastający], `outdoor` [°C].\n"
        . "- `heiko` – pompa ciepła: `power` [W], `energy_total` `energy_co` `energy_cwu` `energy_standby` [kWh, narastająco], `noel_top` `noel_mid` `noel_bot` `supply` `outdoor` [°C], `starts`, `defrost_n`, `defrost_h` [h], `circ_starts` (dzisiejsze), `rh_out` (wilgotność na zewnątrz) [%], `tp` (temperatura parownika) [°C], `fan` (obroty wentylatora), `wind` (wiatr z prognozy met.no) [km/h], `run_h` (czas pracy sprężarki dziś) [h]. Odpowiedź `latest?device=heiko` zawiera też `starts_week_avg`, `starts_month_avg` (średnio startów na dobę), `year_kwh`, `year_starts`, `year_run_h`, `year_starts_avg` (od początku roku), `months` (zużycie i czas pracy sprężarki w 5 ostatnich miesiącach, [RRRR-MM, kWh, h]) i `year_since`.\n"
        . "- `reqnet` – rekuperator: `flow_in` `flow_out` [m³/h], `czerpnia` `nawiew` `wyciag` `wyrzutnia` [°C], `power` [W], `energy_total` [kWh], `co2` [ppm], `rh` [%].\n"
        . "- `maty` – temperatury pomieszczeń: `salon` `sypialnia` `lazienka` [°C], `rosa` (punkt rosy) [°C]; zawór mieszający: `zawor_zadana` (temperatura zadana), `zawor_temp` (zasilanie mat), `zawor_powrot` (powrót z mat), `zawor_co` (woda w buforze przy wężownicy) [°C], `zawor_przed` (woda z wężownicy w buforze przed zaworem) [°C], `zawor_otwarcie` [%], `zawor_pompa` (pompa obiegowa mat: 1 = pracuje, 0 = stoi).\n"
        . "- `pompa_cwu` – pompa cyrkulacyjna: `energy_total` [kWh], `starts` (dziś), `run_h` `run_h_yday` [h].\n"
        . "- `serwer` – serwer domowy: `power` [W], `energy_total` [kWh].\n\n"
        . "Odczyty co 5 minut; doby według czasu polskiego (Europe/Warsaw).\n\n"
        . "## Stan teraz\n\n"
        . "- Odczyt: " . sdl_when($L['ts'] ?: $H['ts']) . " (czas polski)\n"
        . "- Cały dom: " . sdl_num(isset($L['values']['power']) ? $L['values']['power'] / 1000 : null, 2) . " kW teraz, " . sdl_num($L['today_kwh'] ?? null) . " kWh dziś\n"
        . "- Pompa ciepła: " . sdl_num($H['values']['power'] ?? null, 0) . " W teraz, " . sdl_num($H['today_kwh'] ?? null) . " kWh dziś\n"
        . "- Na zewnątrz: " . sdl_num($L['values']['outdoor'] ?? ($H['values']['outdoor'] ?? null)) . " °C\n";
    status_header(200);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    header('X-Robots-Tag: noindex');
    echo $txt;
    exit;
}, 0);

/* ---------- opisy SEO i noindex: POST /sdl/v1/meta/<id> (tylko administrator) ---------- */

add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/meta/(?P<id>\d+)', [
        'methods'             => 'POST',
        'permission_callback' => function () { return current_user_can('edit_pages'); },
        'callback'            => function (WP_REST_Request $r) {
            $id = (int) $r['id'];
            if (!get_post($id)) return new WP_Error('sdl_nopost', 'Brak strony.', ['status' => 404]);
            $done = [];
            foreach (['rank_math_description', 'rank_math_title', 'rank_math_robots'] as $k) {
                $v = $r->get_param($k);
                if ($v === null) continue;
                update_post_meta($id, $k, is_array($v) ? array_map('sanitize_text_field', $v) : sanitize_text_field($v));
                $done[] = $k;
            }
            /* nowa strona tworzona przez REST: skopiuj ustawienia Divi (builder, układ bez paska bocznego) ze wzorcowej podstrony */
            $src = (int) $r->get_param('copy_divi_from');
            if ($src && get_post($src)) {
                foreach (get_post_meta($src) as $k => $vals) {
                    if (strpos($k, '_et_pb_') !== 0 || $k === '_et_pb_old_content') continue;
                    update_post_meta($id, $k, maybe_unserialize($vals[0]));
                    $done[] = $k;
                }
            }
            return ['id' => $id, 'updated' => $done];
        },
    ]);
});

/* ---------- adres e-mail ukryty przed robotami: [sdl_email u="nazwa" d="domena.pl"] ---------- */

add_shortcode('sdl_email', function ($atts) {
    $a = shortcode_atts(['u' => '', 'd' => ''], $atts);
    $u = preg_replace('/[^a-z0-9._+-]/i', '', $a['u']);
    $d = preg_replace('/[^a-z0-9.-]/i', '', $a['d']);
    if ($u === '' || $d === '') return '';
    $fallback = esc_html($u . ' [małpa] ' . str_replace('.', ' [kropka] ', $d));
    $id = 'sdl-mail-' . wp_unique_id();
    return '<a id="' . $id . '" class="sdl-mail" href="#" data-u="' . esc_attr(strrev($u)) . '" data-d="' . esc_attr(strrev($d)) . '">' . $fallback . '</a>'
        . '<script>(function(a){if(!a)return;var r=function(s){return s.split("").reverse().join("")},m=r(a.dataset.u)+String.fromCharCode(64)+r(a.dataset.d);a.href="mai"+"lto:"+m;a.textContent=m;})(document.getElementById("' . $id . '"));</script>';
});

add_shortcode('sdl_instrukcja', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    $f = SDL_URL . 'assets/doc/heiko-thermal-instrukcja-montazu-2023.pdf';
    ob_start(); ?>
<section class="sdl-instr" id="instrukcja">
  <h2>Instrukcja montażu pompy</h2>
  <p>Oficjalna instrukcja montażu pomp ciepła Heiko Thermal (modele 6, 9, 12, 15 i 19 kW) z 2023 roku – 116 stron: dane techniczne, tabele wydajności, schematy hydrauliczne i elektryczne, lista nastaw. Na niej opieram się w opisach na tej stronie (np. tabele mocy Thermal 15 na str. 26–27).</p>
  <p><a class="sdl-instr-btn" href="<?php echo esc_url($f); ?>" target="_blank" rel="noopener">Pobierz instrukcję (PDF, ok. 6 MB)</a></p>
  <p class="sdl-note">Dokument pochodzi od producenta (Heiko, dystrybutor Refsystem) i jest udostępniony w celach informacyjnych.</p>
</section>
<?php return ob_get_clean();
});

add_shortcode('sdl_wersja', function ($atts, $content = '') {
    $a = shortcode_atts(['v' => '1.0', 'data' => '', 'id' => ''], $atts);
    $id = $a['id'] !== '' ? $a['id'] : (string) get_the_ID();
    $data = $a['data'] !== '' ? $a['data'] : get_the_modified_date('d.m.Y');
    $lines = array_filter(array_map('trim', preg_split('/\r?\n|<br\s*\/?>/i', wp_strip_all_tags($content, false))));
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    wp_enqueue_script('sdl-ver', SDL_URL . 'assets/sdl-ver.js', [], SDL_VER, true);
    ob_start(); ?>
<div class="sdl-ver" data-sdl-ver="<?php echo esc_attr($a['v']); ?>" data-sdl-page="<?php echo esc_attr($id); ?>">
  <span class="sdl-ver-new" hidden>zmieniono od Twojej ostatniej wizyty ·</span>
  <button type="button" class="sdl-ver-btn" aria-expanded="false">wersja <?php echo esc_html($a['v']); ?> · <?php echo esc_html($data); ?></button>
  <?php if ($lines) : ?>
  <div class="sdl-ver-log" hidden>
    <div class="sdl-ver-log-title">Co nowego</div>
    <?php
    /* w okienku widać tylko najnowsze wpisy, starsze odsłania przycisk; przy jednym starszym nie chowamy nic */
    $show = count($lines) > 6 ? 5 : count($lines);
    ?>
    <ul><?php foreach (array_values($lines) as $i => $l) {
        $li = $i < $show ? '<li>' : '<li class="sdl-ver-old" hidden>';
        /* kotwice wpisane w środku linii nie są linkami – nie pokazujemy ich jako tekstu */
        $l = preg_replace('/\s#[a-z0-9]+(?:-[a-z0-9]+)+(?=[;,.:)])/', '', $l);
        /* linia może kończyć się kotwicą „ #id” – wtedy prowadzi do opisanego fragmentu strony */
        if (preg_match('/\s#([A-Za-z0-9][A-Za-z0-9_-]*)$/', $l, $m)) {
            $t = trim(substr($l, 0, -strlen($m[0])));
            echo $li . '<a class="sdl-ver-go" href="#' . esc_attr($m[1]) . '">' . esc_html($t) . ' <span aria-hidden="true">→</span></a></li>';
        } else echo $li . esc_html($l) . '</li>';
    } ?></ul>
    <?php if (count($lines) > $show) : ?>
    <button type="button" class="sdl-ver-more" aria-expanded="false">pełna historia (starsze wpisy: <?php echo count($lines) - $show; ?>)</button>
    <?php endif; ?>
  </div>
  <?php endif; ?>
</div>
<?php
    return ob_get_clean();
});

/* ---------- poprawki wyglądu całej witryny (motyw Divi) ---------- */
add_action('wp_head', function () {
    /* nowdoc: cudzysłowy w CSS nie przerywają łańcucha PHP */
    echo <<<'SDLCSS'
<style id="sdl-site-css">
.et_mobile_menu{background:#242f3a !important;border-top-color:#f97316 !important}
.et_mobile_menu li a{color:#ffffff !important;border-bottom-color:#334150 !important}
.et_mobile_menu li a:hover,.et_mobile_menu li.current-menu-item>a{background:#1a222a !important;color:#f97316 !important;opacity:1 !important}
.mobile_menu_bar:before{color:#f97316 !important}
img.wp-image-21{height:auto !important;object-fit:contain}
.et-l--footer .et_pb_text:has(a[href='/polityka-prywatnosci/']),.et-l--footer .et_pb_text:has(a[href='/polityka-prywatnosci/']) p{text-align:center;justify-content:center}
.et-l--footer .et_pb_image{text-align:center;justify-content:center}
.wpforms-container .wpforms-field-label,.wpforms-container .wpforms-field-sublabel{color:#e6edf3 !important}
.wpforms-container input[type=text],.wpforms-container input[type=email],.wpforms-container input[type=tel],.wpforms-container input[type=number],.wpforms-container textarea,.wpforms-container select{color:#ffffff !important;background:#242f3a !important;border-color:#4a5a6b !important}
.wpforms-container input:focus,.wpforms-container textarea:focus{border-color:#f97316 !important;box-shadow:0 0 0 1px #f97316 !important}
.wpforms-container ::placeholder{color:#9aa7b4 !important;opacity:1 !important}
.wpforms-container .wpforms-required-label{color:#f97316 !important}
.wpforms-container label.wpforms-error,.wpforms-container em.wpforms-error{color:#ff8a80 !important}
.wpforms-confirmation-container-full{background:#242f3a !important;border-color:#f97316 !important;color:#e6edf3 !important}
@media (min-width:768px){.et_pb_row:has(>.et_pb_column>.et_pb_blurb){align-items:stretch}.et_pb_column:has(>.et_pb_blurb){display:flex;flex-direction:column}.et_pb_column>.et_pb_blurb{flex:1 1 auto}.et_pb_column>.et_pb_image:empty{display:none}}
/* telefony i telefon w poziomie: treść na prawie całą szerokość (Divi zostawia po 10 % z każdej strony) */
/* nic (np. reklama po zgodzie) nie może poszerzyć strony – Chrome na telefonie oddala wtedy całą stronę */
html{overflow-x:clip}body{overflow-x:clip;position:relative}ins.adsbygoogle,.google-auto-placed{max-width:100%!important}
/* pływającą plakietkę zgody zastępuje link w stopce */
#cmplz-manage-consent{display:none!important}
.sdl-cookie-link{margin:0;padding:10px 12px 18px;text-align:center;background:#1a222a}.sdl-cookie-link button{background:none;border:0;padding:6px 8px;color:#9aa7b4;font:inherit;font-size:14px;text-decoration:underline;cursor:pointer}.sdl-cookie-link button:hover{color:#f97316}
@media (max-width:980px){.et_pb_row:has(.aq){width:100%!important}.et_pb_row{width:94%!important}.et_pb_section{padding-left:0!important;padding-right:0!important}}
/* strona główna: całość mieści się na ekranie 16:9 (1920×1080) */
@media (min-width:981px){body.home .et_pb_section_0 img{max-height:230px;width:auto;margin:0 auto;display:block}body.home .et_pb_section_1{padding-top:28px!important;padding-bottom:28px!important}body.home .et_pb_section_2{padding-top:32px!important;padding-bottom:36px!important}body.home .et_pb_section_0_tb_footer{padding-top:28px!important;padding-bottom:28px!important}}
</style>

SDLCSS;
}, 99);

/* link do zmiany zgody na cookies (Complianz otwiera ustawienia po kliknięciu przycisku .cmplz-manage-consent) */
add_action('wp_footer', function () {
    if (is_admin() || (function_exists('is_feed') && is_feed())) return;
    echo '<p class="sdl-cookie-link"><button type="button" class="cmplz-manage-consent">Ustawienia cookies</button></p>';
}, 5);

/* Chart.js + wtyczka dopasowująca wykresy do wąskich ekranów (bez tytułów osi, mniej podpisów, ciaśniejsza legenda) */
function sdl_enqueue_chartjs() {
    if (wp_script_is('chartjs', 'enqueued')) return;
    wp_enqueue_script('chartjs', plugin_dir_url(__FILE__) . 'assets/vendor/chart.umd.min.js', [], '4.4.1', true);
    wp_add_inline_script('chartjs', <<<'SDLJS'
Chart.register({id:'sdlMob',beforeInit:function(c){
  if(window.innerWidth>600)return;var o=c.config.options||{},s=o.scales||{};
  Object.keys(s).forEach(function(k){var a=s[k];if(!a)return;
    if(a.title)a.title.display=false;
    a.ticks=a.ticks||{};a.ticks.font={size:12};
    if(k==='x'){a.ticks.maxTicksLimit=Math.min(a.ticks.maxTicksLimit||4,4);a.ticks.maxRotation=0;a.ticks.autoSkip=true;}
  });
  var tt=o.plugins&&o.plugins.tooltip&&o.plugins.tooltip.callbacks;
  function wr(v){if(Array.isArray(v)){var r=[];v.forEach(function(x){r=r.concat(wr(x))});return r}if(typeof v!=='string'||v.length<=30)return v;var out=[],ln='';v.split(' ').forEach(function(w){if(ln&&(ln+' '+w).length>30){out.push(ln);ln=w}else ln=ln?ln+' '+w:w});if(ln)out.push(ln);return out}
  if(o.plugins&&o.plugins.tooltip){o.plugins.tooltip.bodyFont={size:12};o.plugins.tooltip.titleFont={size:12};}
  if(tt)['title','label','afterLabel','footer'].forEach(function(k){var f=tt[k];if(typeof f==='function')tt[k]=function(){return wr(f.apply(this,arguments))}});
  var l=o.plugins&&o.plugins.legend;if(l&&l.labels){l.labels.boxWidth=10;l.labels.boxHeight=10;l.labels.padding=8;l.labels.font={size:12};}
}});
SDLJS
    );
}

/* ---------- aktualizacje z GitHuba (Releases) ---------- */

define('SDL_REPO', 'stalowydom/livedata');

/* Najnowsza wersja = nagłówek "Version:" pliku wtyczki na gałęzi main (raw.githubusercontent.com, bez limitów API).
   Paczka = załącznik wydania vX.Y.Z budowany przez GitHub Actions. */
function sdl_remote_release($force = false) {
    $rel = $force ? false : get_site_transient('sdl_release');
    if ($rel === false) {
        $res = wp_remote_get('https://raw.githubusercontent.com/' . SDL_REPO . '/main/stalowydom-live/stalowydom-live.php?nocache=' . time(), [
            'timeout' => 10,
            'headers' => ['User-Agent' => 'stalowydom-live', 'Range' => 'bytes=0-2047', 'Cache-Control' => 'no-cache'],
        ]);
        $rel = ['version' => null, 'checked' => time()];
        if (is_wp_error($res)) {
            $rel['error'] = $res->get_error_message();
        } elseif (!in_array(wp_remote_retrieve_response_code($res), [200, 206], true)) {
            $rel['error'] = 'HTTP ' . wp_remote_retrieve_response_code($res);
        } elseif (preg_match('/^Version:\s*([0-9.]+)/m', wp_remote_retrieve_body($res), $m)) {
            $v = $m[1];
            $rel = [
                'version' => $v, 'checked' => time(),
                'zip'   => 'https://github.com/' . SDL_REPO . '/releases/download/v' . $v . '/stalowydom-live.zip',
                'url'   => 'https://github.com/' . SDL_REPO . '/releases/tag/v' . $v,
                'notes' => '',
            ];
        } else {
            $rel['error'] = 'Brak numeru wersji w pliku';
        }
        set_site_transient('sdl_release', $rel, empty($rel['version']) ? 30 * MINUTE_IN_SECONDS : 6 * HOUR_IN_SECONDS);
    }
    return $rel;
}

add_filter('pre_set_site_transient_update_plugins', function ($t) {
    if (!is_object($t) || empty($t->checked)) return $t;
    $file = plugin_basename(__FILE__);
    $rel  = sdl_remote_release();
    $item = (object) ['id' => SDL_REPO, 'slug' => 'stalowydom-live', 'plugin' => $file, 'new_version' => SDL_VER, 'url' => 'https://github.com/' . SDL_REPO, 'package' => ''];
    if (!empty($rel['version']) && version_compare($rel['version'], SDL_VER, '>')) {
        $item->new_version = $rel['version'];
        $item->package = $rel['zip'];
        $t->response[$file] = $item;
    } else {
        $t->no_update[$file] = $item;
    }
    return $t;
});

add_filter('plugins_api', function ($res, $action, $args) {
    if ($action !== 'plugin_information' || ($args->slug ?? '') !== 'stalowydom-live') return $res;
    $rel = sdl_remote_release();
    return (object) [
        'name' => 'StalowyDOM Live Data', 'slug' => 'stalowydom-live',
        'version' => $rel['version'] ?? SDL_VER, 'author' => 'StalowyDOM',
        'homepage' => 'https://github.com/' . SDL_REPO, 'download_link' => $rel['zip'] ?? '',
        'sections' => ['changelog' => nl2br(esc_html($rel['notes'] ?? ''))],
    ];
}, 10, 3);

/* "Sprawdź aktualizacje" w WP od razu pyta GitHuba */
add_action('load-update-core.php', function () { if (!empty($_GET['force-check'])) sdl_remote_release(true); });

/* Zaktualizuj teraz: POST /sdl/v1/self-update (administrator z uprawnieniem update_plugins, np. hasło aplikacji).
   Aktualizuje wyłącznie tę wtyczkę, wyłącznie do wydania z naszego repozytorium (SDL_REPO), nigdy z adresu podanego w żądaniu.
   Po aktualizacji ponownie włącza wtyczkę przez opcję active_plugins (bez ładowania nowego pliku w tym samym żądaniu –
   ładowanie dałoby błąd redeklaracji funkcji), bo WordPress wyłącza ją na czas aktualizacji. */
add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/self-update', [
        'methods'             => 'POST',
        'permission_callback' => function () { return current_user_can('update_plugins'); },
        'callback'            => function () {
            $file = plugin_basename(__FILE__);
            $rel  = sdl_remote_release(true);
            if (empty($rel['version']) || !preg_match('/^[0-9]+(\.[0-9]+)*$/', $rel['version'])) {
                return new WP_Error('sdl_no_release', 'Nie udało się ustalić najnowszej wersji: ' . ($rel['error'] ?? 'brak danych'), ['status' => 502]);
            }
            if (!version_compare($rel['version'], SDL_VER, '>')) {
                return ['updated' => false, 'version' => SDL_VER, 'latest' => $rel['version'], 'active' => is_plugin_active($file)];
            }
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            $was_active = is_plugin_active($file);
            $from = SDL_VER;
            delete_site_transient('update_plugins');
            wp_update_plugins();   /* przez nasz filtr wpisuje paczkę z wydania SDL_REPO */
            $upd = get_site_transient('update_plugins');
            $want = 'https://github.com/' . SDL_REPO . '/releases/download/v' . $rel['version'] . '/stalowydom-live.zip';
            if (empty($upd->response[$file]->package) || $upd->response[$file]->package !== $want) {
                return new WP_Error('sdl_no_package', 'WordPress nie widzi paczki aktualizacji.', ['status' => 502]);
            }
            $upgrader = new Plugin_Upgrader(new Automatic_Upgrader_Skin());
            $res = $upgrader->upgrade($file);
            if (is_wp_error($res)) return new WP_Error('sdl_upgrade', $res->get_error_message(), ['status' => 500]);
            if ($res !== true) return new WP_Error('sdl_upgrade', 'Aktualizacja nie powiodła się: ' . wp_json_encode($upgrader->skin->get_upgrade_messages()), ['status' => 500]);
            if ($was_active) {
                $act = (array) get_option('active_plugins', []);
                if (!in_array($file, $act, true)) { $act[] = $file; sort($act); update_option('active_plugins', $act); }
            }
            wp_clean_plugins_cache(true);
            return ['updated' => true, 'from' => $from, 'to' => $rel['version'], 'active' => in_array($file, (array) get_option('active_plugins', []), true)];
        },
    ]);
});

/* ---------- ustawienia ---------- */

add_action('admin_menu', function () {
    add_options_page('StalowyDOM Live', 'StalowyDOM Live', 'manage_options', 'sdl', 'sdl_settings_page');
});

function sdl_settings_page() {
    if (!current_user_can('manage_options')) return;
    if (isset($_POST['sdl_kwh_price']) && check_admin_referer('sdl_price')) {
        $p = (float) str_replace(',', '.', wp_unslash($_POST['sdl_kwh_price']));
        if ($p > 0 && $p < 10) { update_option('sdl_kwh_price', $p, false); echo '<div class="notice notice-success"><p>Zapisano cenę prądu.</p></div>'; }
    }
    if (isset($_POST['sdl_regen']) && check_admin_referer('sdl_regen')) {
        update_option('sdl_token', wp_generate_password(40, false), false);
        echo '<div class="notice notice-success"><p>Wygenerowano nowy token. Zaktualizuj go w Home Assistant.</p></div>';
    }
    global $wpdb;
    $t = sdl_table();
    $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM $t");
    $last  = $wpdb->get_var("SELECT MAX(ts) FROM $t");
    ?>
    <div class="wrap">
      <h1>StalowyDOM Live Data</h1>
      <table class="form-table">
        <tr><th>Adres dla Home Assistant</th><td><code><?php echo esc_html(rest_url('sdl/v1/push')); ?></code></td></tr>
        <tr><th>Token (nagłówek X-SDL-Token)</th><td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr(get_option('sdl_token')); ?>" onclick="this.select()"></td></tr>
        <tr><th>Zapisanych odczytów</th><td><?php echo number_format_i18n($count); ?></td></tr>
        <tr><th>Ostatni odczyt</th><td><?php echo $last ? esc_html(wp_date('Y-m-d H:i', strtotime($last . ' UTC'), sdl_tz())) . ' (czas polski)' : 'brak – HA jeszcze nic nie wysłał'; ?></td></tr>
        <tr><th>Shortcode</th><td><code>[sdl_heiko]</code></td></tr>
        <?php $rel = sdl_remote_release(isset($_GET['sdl_check'])); ?>
        <tr><th>Aktualizacje (GitHub)</th><td>
          Zainstalowana: <strong><?php echo esc_html(SDL_VER); ?></strong> ·
          Najnowsza: <strong><?php echo esc_html($rel['version'] ?? '?'); ?></strong>
          <?php if (!empty($rel['error'])) echo ' · <span style="color:#b32d2e">błąd: ' . esc_html($rel['error']) . '</span>'; ?>
          <?php if (!empty($rel['checked'])) echo ' · sprawdzono ' . esc_html(wp_date('Y-m-d H:i', $rel['checked'], sdl_tz())); ?>
          · <a href="<?php echo esc_url(add_query_arg('sdl_check', 1)); ?>">Sprawdź teraz</a>
        </td></tr>
      </table>
      <form method="post"><?php wp_nonce_field('sdl_price'); ?>
        <p><label>Cena prądu do kosztów na stronach (zł/kWh brutto): <input type="text" name="sdl_kwh_price" size="6" value="<?php echo esc_attr(sdl_num(sdl_kwh_price(), 2)); ?>"></label> <button class="button">Zapisz</button></p>
      </form>
      <form method="post"><?php wp_nonce_field('sdl_regen'); ?>
        <p><button class="button" name="sdl_regen" value="1" onclick="return confirm('Stary token przestanie działać. Kontynuować?')">Wygeneruj nowy token</button></p>
      </form>
    </div>
    <?php
}

/* ---------- odwiedziny z GA4: zapytania do raportów Site Kit w imieniu właściciela modułu (bez osobnego klucza Google) ---------- */
function sdl_ga_report($q) {
    $r = new WP_REST_Request('GET', '/google-site-kit/v1/modules/analytics-4/data/report');
    $r->set_query_params($q);
    $res = rest_do_request($r);
    if ($res->is_error()) { $GLOBALS['sdl_ga_err'] = $res->as_error()->get_error_message(); return null; }
    $d = $res->get_data();
    return is_array($d) ? $d : (is_object($d) ? json_decode(wp_json_encode($d), true) : null);
}
/* Site Kit ustala użytkownika raz, na starcie żądania (User_Options z get_current_user_id() w haku init). Przy zapytaniu bez sesji (HA) to użytkownik 0, więc samo wp_set_current_user() nie wystarcza – przełączamy też User_Options Site Kit (obiekt dostępny tylko w domknięciu haka wp_login). Wnętrze cudzej wtyczki: przy zmianie w Site Kit funkcja zwróci null i wrócimy do dawnego zachowania. */
function sdl_sitekit_user_options() {
    global $wp_filter;
    try {
        if (empty($wp_filter['wp_login']->callbacks[-999])) return null;
        foreach ($wp_filter['wp_login']->callbacks[-999] as $cb) {
            if (!($cb['function'] instanceof Closure)) continue;
            $vars = (new ReflectionFunction($cb['function']))->getStaticVariables();
            $o = $vars['user_options'] ?? null;
            if (is_object($o) && method_exists($o, 'switch_user')) return $o;
        }
    } catch (Throwable $e) {}
    return null;
}
function sdl_sitekit_as($uid) {   /* działa jako $uid (WordPress i Site Kit); zwraca funkcję przywracającą */
    $prev = get_current_user_id();
    wp_set_current_user($uid);
    $sk = sdl_sitekit_user_options();
    $sk_restore = null;
    try { $sk_restore = $sk ? $sk->switch_user($uid) : null; } catch (Throwable $e) {}
    return function () use ($prev, $sk_restore) {
        if (is_callable($sk_restore)) { try { $sk_restore(); } catch (Throwable $e) {} }
        wp_set_current_user($prev);
    };
}
function sdl_ga_run($owner) {
    $GLOBALS['sdl_ga_err'] = '';
    $restore = sdl_sitekit_as($owner);
    $tz = sdl_tz();
    $day = function ($n) use ($tz) { return (new DateTime('now', $tz))->modify("-$n day")->format('Y-m-d'); };
    $met = ['metrics' => [['name' => 'totalUsers'], ['name' => 'sessions'], ['name' => 'screenPageViews']]];
    $tot = function ($from, $to) use ($met) {
        $d = sdl_ga_report(['startDate' => $from, 'endDate' => $to] + $met);
        $v = $d['rows'][0]['metricValues'] ?? null;
        return $v ? ['users' => (int) $v[0]['value'], 'sessions' => (int) $v[1]['value'], 'views' => (int) $v[2]['value']] : ['users' => 0, 'sessions' => 0, 'views' => 0];
    };
    $out = ['today' => $tot($day(0), $day(0)), 'yesterday' => $tot($day(1), $day(1)), 'd7' => $tot($day(7), $day(1)), 'd28' => $tot($day(28), $day(1)), 'pages' => [], 'sources' => []];
    if (empty($GLOBALS['sdl_ga_err'])) {
        $pg = sdl_ga_report(['startDate' => $day(7), 'endDate' => $day(1), 'dimensions' => [['name' => 'pagePath']], 'metrics' => [['name' => 'screenPageViews']],
            'orderby' => [['metric' => ['metricName' => 'screenPageViews'], 'desc' => true]], 'limit' => 5]);
        foreach (($pg['rows'] ?? []) as $row) $out['pages'][] = [$row['dimensionValues'][0]['value'], (int) $row['metricValues'][0]['value']];
        $sr = sdl_ga_report(['startDate' => $day(28), 'endDate' => $day(1), 'dimensions' => [['name' => 'sessionDefaultChannelGroup']], 'metrics' => [['name' => 'sessions']],
            'orderby' => [['metric' => ['metricName' => 'sessions'], 'desc' => true]], 'limit' => 6]);
        foreach (($sr['rows'] ?? []) as $row) $out['sources'][] = [$row['dimensionValues'][0]['value'], (int) $row['metricValues'][0]['value']];
    }
    $restore();
    $out['updated'] = time();
    return $out;
}
/* ---------- pozycje w Google: Search Console przez Site Kit, 28 dni i poprzednie 28 dni ---------- */
function sdl_gsc_keywords() {
    return ['stalowydom', 'stalowy dom', 'dom z kontenerów', 'dom z kontenerów morskich', 'dom z kontenerów morskich pompa ciepła'];
}
function sdl_gsc_query($from, $to, $dim = null) {
    $r = new WP_REST_Request('GET', '/google-site-kit/v1/modules/search-console/data/searchanalytics');
    $q = ['startDate' => $from, 'endDate' => $to];
    if ($dim) $q += ['dimensions' => $dim, 'limit' => 1000];
    $r->set_query_params($q);
    $res = rest_do_request($r);
    if ($res->is_error()) { $GLOBALS['sdl_gsc_err'] = $res->as_error()->get_error_message(); return []; }
    $rows = json_decode(wp_json_encode($res->get_data()), true);   /* wiersze to obiekty Google – spłaszczamy do tablic */
    return is_array($rows) ? $rows : [];
}
/* wiersz Search Console -> liczby; brak wyświetleń = pozycja nieznana (null), nie zero */
function sdl_gsc_row($row) {
    $i = (int) ($row['impressions'] ?? 0);
    return ['clicks' => (int) ($row['clicks'] ?? 0), 'impressions' => $i, 'position' => $i ? round((float) $row['position'], 1) : null];
}
function sdl_gsc_build($from, $to, $pfrom, $pto) {
    $map = function ($rows) { $m = []; foreach ($rows as $r) if (isset($r['keys'][0])) $m[$r['keys'][0]] = $r; return $m; };
    $now = $map(sdl_gsc_query($from, $to, 'query'));
    $old = $map(sdl_gsc_query($pfrom, $pto, 'query'));
    $kw = [];
    foreach (sdl_gsc_keywords() as $q) {
        $a = sdl_gsc_row($now[$q] ?? []);
        $b = sdl_gsc_row($old[$q] ?? []);
        $kw[] = ['q' => $q, 'position' => $a['position'], 'prevPosition' => $b['position'], 'impressions' => $a['impressions'], 'clicks' => $a['clicks']];
    }
    return [
        'source' => 'gsc',
        'period' => ['from' => $from, 'to' => $to],
        'sites'  => ['stalowydom' => [
            'total'    => sdl_gsc_row(sdl_gsc_query($from, $to)[0] ?? []),
            'prev'     => sdl_gsc_row(sdl_gsc_query($pfrom, $pto)[0] ?? []),
            'keywords' => $kw,
        ]],
        'updated' => time(),
    ];
}
function sdl_gsc_stats() {
    $c = get_transient('sdl_gsc');
    if ($c !== false) return $c;
    $st = get_option('googlesitekit_search-console_settings');
    $cand = [];
    if (is_array($st) && !empty($st['ownerID'])) $cand[] = (int) $st['ownerID'];
    foreach (get_users(['role' => 'administrator', 'fields' => 'ID']) as $id) if (!in_array((int) $id, $cand, true)) $cand[] = (int) $id;
    $day = function ($n) { return (new DateTime('now', sdl_tz()))->modify("-$n day")->format('Y-m-d'); };
    $err = 'brak właściciela Site Kit';
    foreach ($cand as $uid) {
        $GLOBALS['sdl_gsc_err'] = '';
        $restore = sdl_sitekit_as($uid);
        /* Google podaje dane z ok. 2–3 dniami opóźnienia */
        $out = sdl_gsc_build($day(30), $day(3), $day(58), $day(31));
        $restore();
        $err = $GLOBALS['sdl_gsc_err'];
        if (!$err) {
            set_transient('sdl_gsc', $out, 6 * HOUR_IN_SECONDS);
            update_option('sdl_gsc_last', $out, false);
            return $out;
        }
    }
    $last = get_option('sdl_gsc_last');   /* przy błędzie oddajemy ostatnie dobre dane */
    if (is_array($last)) { $last['stale'] = true; return $last; }
    return new WP_Error('sdl_gsc', $err, ['status' => 503]);
}
function sdl_ga_stats() {
    $c = get_transient('sdl_ga2');
    if ($c !== false) { if (!get_option('sdl_ga_last')) update_option('sdl_ga_last', $c, false); return $c; }
    $st = get_option('googlesitekit_analytics-4_settings');
    $cand = [];
    if (is_array($st) && !empty($st['ownerID'])) $cand[] = (int) $st['ownerID'];
    /* po ponownym połączeniu Site Kit inne konto administratora może być zalogowane do Google niż zapisany właściciel modułu – próbujemy po kolei */
    foreach (get_users(['role' => 'administrator', 'fields' => 'ID']) as $id) if (!in_array((int) $id, $cand, true)) $cand[] = (int) $id;
    if (!$cand) return new WP_Error('sdl_ga', 'brak właściciela Site Kit', ['status' => 500]);
    $prev = get_current_user_id();
    $out = null; $err = ''; $tried = [];
    foreach ($cand as $uid) {
        $out = sdl_ga_run($uid);
        $err = $GLOBALS['sdl_ga_err'] ?? '';
        $tried[] = $uid;
        if (!$err) break;
    }
    if ($err) {   /* błędu nie zapamiętujemy; oddajemy ostatnie dobre dane, żeby licznik w HA nie spadał do zera */
        update_option('sdl_ga_err_log', ['t' => time(), 'msg' => $err, 'user' => $prev, 'tried' => $tried], false);
        $last = get_option('sdl_ga_last');
        if (is_array($last)) { $last['stale'] = true; $last['error'] = $err; return $last; }
        $out['error'] = $err; return $out;
    }
    set_transient('sdl_ga2', $out, HOUR_IN_SECONDS);
    update_option('sdl_ga_last', $out, false);
    return $out;
}
