<?php
/* Wirtualny dom: model 3D za logowaniem gości.
   - [sdl_wirtualny]           podstrona /wirtualny-dom/ (formularz logowania albo model)
   - [sdl_wirtualny_przycisk]  przycisk prowadzący na tę podstronę
   - panel „Wirtualny dom” w wp-admin: osoby z dostępem i wersje modelu
   Goście NIE są użytkownikami WordPressa (nie mają wstępu do panelu). Pliki modelu leżą poza
   wtyczką i repozytorium, w katalogu o losowej nazwie, i są wydawane tylko przez PHP po sprawdzeniu sesji. */
if (!defined('ABSPATH')) exit;

define('SDL_WD_SLUG', 'wirtualny-dom');
define('SDL_WD_PATH', 'wd-model');
define('SDL_WD_COOKIE', 'sdl_wd');
define('SDL_WD_SESSION', 43200); /* 12 godzin */

function sdl_wd_table() { global $wpdb; return $wpdb->prefix . 'sdl_guests'; }

/* tabela powstaje przy pierwszym użyciu – aktualizacja wtyczki nie wywołuje hooka aktywacji */
function sdl_wd_install() {
    if (get_option('sdl_wd_db') === '2') return;
    global $wpdb;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $t = sdl_wd_table();
    dbDelta("CREATE TABLE $t (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  login varchar(60) NOT NULL,
  note varchar(190) NOT NULL DEFAULT '',
  pass varchar(255) NOT NULL,
  skey char(32) NOT NULL,
  expires bigint(20) NOT NULL DEFAULT 0,
  revoked tinyint(1) NOT NULL DEFAULT 0,
  created bigint(20) NOT NULL DEFAULT 0,
  last_login bigint(20) NOT NULL DEFAULT 0,
  logins int(11) NOT NULL DEFAULT 0,
  odczyty tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (id),
  UNIQUE KEY login (login)
) " . $wpdb->get_charset_collate() . ";");
    if ($wpdb->get_var("SHOW COLUMNS FROM $t LIKE 'odczyty'")) update_option('sdl_wd_db', '2', false);
}
add_action('init', 'sdl_wd_install');

function sdl_wd_guest($id) {
    global $wpdb;
    return $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sdl_wd_table() . ' WHERE id = %d', $id));
}

function sdl_wd_active($g) { return $g && !$g->revoked && (!$g->expires || $g->expires > time()); }

/* ---------- sesja gościa: podpisane ciasteczko, sprawdzane w bazie przy każdym żądaniu ---------- */

function sdl_wd_sign($id, $exp, $skey) { return hash_hmac('sha256', $id . '|' . $exp . '|' . $skey, wp_salt('auth')); }

function sdl_wd_cookie($value, $expires) {
    setcookie(SDL_WD_COOKIE, $value, ['expires' => $expires, 'path' => '/', 'secure' => is_ssl(), 'httponly' => true, 'samesite' => 'Lax']);
}

/* zalogowany gość albo null; „Odbierz” w panelu działa natychmiast, bo czytamy bazę za każdym razem */
function sdl_wd_current() {
    $p = explode('.', (string) ($_COOKIE[SDL_WD_COOKIE] ?? ''));
    if (count($p) !== 3 || !ctype_digit($p[0]) || !ctype_digit($p[1]) || (int) $p[1] < time()) return null;
    $g = sdl_wd_guest((int) $p[0]);
    if (!sdl_wd_active($g)) return null;
    return hash_equals(sdl_wd_sign($g->id, $p[1], $g->skey), $p[2]) ? $g : null;
}

/* ograniczenie zgadywania haseł: 8 błędów z jednego adresu lub 20 na jeden login w 15 minut.
   Adres IP trzymamy tylko jako skrót i tylko przez te 15 minut. */
function sdl_wd_limit_keys($login) {
    return [
        'sdl_wd_i_' . md5(wp_salt('nonce') . ($_SERVER['REMOTE_ADDR'] ?? '')) => 8,
        'sdl_wd_l_' . md5(strtolower($login)) => 20,
    ];
}

/* zwraca '' po udanym logowaniu albo kod błędu */
function sdl_wd_login($login, $pass) {
    global $wpdb;
    $keys = sdl_wd_limit_keys($login);
    foreach ($keys as $k => $max) if ((int) get_transient($k) >= $max) return 'limit';
    sdl_wd_install();
    $g = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . sdl_wd_table() . ' WHERE login = %s', $login));
    if (!$g || !wp_check_password($pass, $g->pass) || !sdl_wd_active($g)) {
        foreach ($keys as $k => $max) set_transient($k, (int) get_transient($k) + 1, 15 * MINUTE_IN_SECONDS);
        return 'zle';
    }
    $wpdb->query($wpdb->prepare('UPDATE ' . sdl_wd_table() . ' SET last_login = %d, logins = logins + 1 WHERE id = %d', time(), $g->id));
    $exp = time() + SDL_WD_SESSION;
    if ($g->expires) $exp = min($exp, (int) $g->expires);
    sdl_wd_cookie($g->id . '.' . $exp . '.' . sdl_wd_sign($g->id, $exp, $g->skey), $exp);
    return '';
}

/* ---------- podstrona: bez pamięci podręcznej, poza wyszukiwarkami, mapą witryny i listami stron ---------- */

function sdl_wd_page_id() {
    static $id = null;
    if ($id === null) { $p = get_page_by_path(SDL_WD_SLUG); $id = $p ? (int) $p->ID : 0; }
    return $id;
}
function sdl_wd_is_page() { return sdl_wd_page_id() && is_page(sdl_wd_page_id()); }

add_action('template_redirect', function () {
    if (!sdl_wd_is_page()) return;
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    nocache_headers();
    header('X-Robots-Tag: noindex, nofollow');
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;
    $url = get_permalink(sdl_wd_page_id());
    if (isset($_POST['sdl_wd_logout'])) {
        sdl_wd_cookie('', time() - DAY_IN_SECONDS);
        wp_safe_redirect($url, 303); exit;
    }
    if (isset($_POST['sdl_wd_login'])) {
        $err = sdl_wd_login(trim(sanitize_text_field(wp_unslash($_POST['sdl_wd_login']))), trim((string) wp_unslash($_POST['sdl_wd_pass'] ?? '')));
        wp_safe_redirect($err ? add_query_arg('blad', $err, $url) : $url, 303); exit;
    }
}, 1);

function sdl_wd_noindex($robots) {
    if (!sdl_wd_is_page()) return $robots;
    unset($robots['index'], $robots['follow']);
    $robots['noindex'] = 'noindex';
    $robots['nofollow'] = 'nofollow';
    return $robots;
}
add_filter('wp_robots', function ($r) { if (sdl_wd_is_page()) { $r['noindex'] = true; $r['nofollow'] = true; } return $r; }, 99);
add_filter('rank_math/frontend/robots', 'sdl_wd_noindex', 99);
add_filter('rank_math/sitemap/entry', function ($url, $type, $obj) {
    return ($type === 'post' && isset($obj->ID) && (int) $obj->ID === sdl_wd_page_id()) ? false : $url;
}, 10, 3);
add_filter('wp_sitemaps_posts_query_args', function ($args, $type) {
    if ($type === 'page' && sdl_wd_page_id()) $args['post__not_in'] = array_merge($args['post__not_in'] ?? [], [sdl_wd_page_id()]);
    return $args;
}, 10, 2);
add_filter('wp_list_pages_excludes', function ($ex) { if (sdl_wd_page_id()) $ex[] = sdl_wd_page_id(); return $ex; });
add_action('pre_get_posts', function ($q) {
    if (is_admin() || !$q->is_main_query() || !$q->is_search()) return;
    $p = get_page_by_path(SDL_WD_SLUG);
    if ($p) $q->set('post__not_in', array_merge((array) $q->get('post__not_in'), [$p->ID]));
});

/* ---------- shortcode'y ---------- */

add_shortcode('sdl_wirtualny_przycisk', function () {
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    return '<div class="sdl-wd-cta"><a class="sdl-wd-btn" rel="nofollow" href="' . esc_url(home_url('/' . SDL_WD_SLUG . '/')) . '">Zobacz wirtualny stalowydom.com →</a><div>dostęp za logowaniem</div></div>';
});

add_shortcode('sdl_wirtualny', function ($atts) {
    $a = shortcode_atts(['obraz' => home_url('/wp-content/uploads/2026/11/rzut-domu-stalowydom.webp')], $atts);
    wp_enqueue_style('sdl', SDL_URL . 'assets/sdl.css', [], SDL_VER);
    if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
    $g = sdl_wd_current();
    $admin = current_user_can('manage_options');
    ob_start();
    if ($g || $admin) {
        $ver = (string) get_option('sdl_wd_ver');
        $src = home_url('/' . SDL_WD_PATH . '/' . $ver . '/index.html'); ?>
<div class="sdl-wd">
  <div class="sdl-wd-bar">
    <span><?php if ($g) : ?>Zalogowano jako <b><?php echo esc_html($g->login); ?></b><?php echo $g->expires ? ' · dostęp ważny do ' . esc_html(wp_date('d.m.Y', $g->expires)) : ''; ?><?php else : ?>Podgląd administratora<?php endif; ?></span>
    <?php if ($g) : ?><form method="post"><button class="sdl-wd-link" name="sdl_wd_logout" value="1">Wyloguj</button></form><?php endif; ?>
  </div>
  <?php if ($ver !== '') : ?>
  <iframe class="sdl-wd-view" src="<?php echo esc_url($src); ?>" title="Wirtualny dom – model 3D" allow="fullscreen" allowfullscreen></iframe>
  <p class="sdl-wd-note"><a href="<?php echo esc_url($src); ?>" rel="nofollow">Otwórz na całym ekranie →</a> · wersja modelu z <?php echo esc_html(wp_date('d.m.Y', (int) substr($ver, 1))); ?>. Model jest przeznaczony dla osób, którym go udostępniliśmy.</p>
  <?php else : ?><p>Model nie został jeszcze wgrany.</p><?php endif; ?>
</div>
    <?php } else {
        $err = sanitize_key($_GET['blad'] ?? ''); ?>
<div class="sdl-wd">
  <p>Interaktywny model 3D naszego domu z kontenerów: można go obracać, zajrzeć do środka i przejść się po pomieszczeniach. Dostęp dostajesz od nas, z własnym loginem i hasłem.</p>
  <div class="sdl-wd-split">
    <div class="sdl-wd-teaser"><img src="<?php echo esc_url($a['obraz']); ?>" alt="Rozmyty rzut domu – model widoczny po zalogowaniu"><div>Model widoczny po zalogowaniu</div></div>
    <form class="sdl-wd-card" method="post">
      <?php if ($err === 'zle') : ?><p class="sdl-wd-err">Zły login lub hasło albo dostęp wygasł.</p><?php endif; ?>
      <?php if ($err === 'limit') : ?><p class="sdl-wd-err">Za dużo prób. Spróbuj ponownie za 15 minut.</p><?php endif; ?>
      <label for="sdl-wd-login">Login</label>
      <input id="sdl-wd-login" name="sdl_wd_login" autocomplete="username" autocapitalize="none" required>
      <label for="sdl-wd-pass">Hasło</label>
      <input id="sdl-wd-pass" name="sdl_wd_pass" type="password" autocomplete="current-password" autocapitalize="none" required>
      <button type="submit" class="sdl-wd-btn">Zaloguj i zobacz</button>
      <p class="sdl-wd-note">Nie masz dostępu? <a href="<?php echo esc_url(home_url('/kontakt/')); ?>">Napisz do nas</a>. Po zalogowaniu zapisujemy niezbędne ciasteczko oraz datę logowania – szczegóły w <a href="<?php echo esc_url(home_url('/polityka-prywatnosci/')); ?>">polityce prywatności</a>.</p>
    </form>
  </div>
</div>
    <?php }
    return ob_get_clean();
});

/* ---------- odczyty z domu dla modelu (czujniki na ścianach, wentylatory pompy) ----------
   Widzi je administrator oraz gość, któremu właściciel włączył „Dane na żywo”. NIE trafiają do tabeli odczytów ani do
   publicznego REST; trzymamy tylko ostatni stan. */

define('SDL_WD_ODCZYTY_TTL', 1800); /* po 30 minutach bez wysyłki czujniki pokazują kreski */

function sdl_wd_pokoje() { return ['salon', 'korytarz-1', 'lazienka-1', 'lazienka-2', 'sypialnia', 'pokoj-2', 'pokoj-3', 'maszynownia']; }

function sdl_wd_widzi_odczyty() {
    if (current_user_can('manage_options')) return true;
    $g = sdl_wd_current();
    return $g && !empty($g->odczyty);
}

/* przyjmujemy tylko znane pokoje i sensowne liczby */
function sdl_wd_czysc_odczyty($in) {
    $num = function ($v, $min, $max) { return (is_numeric($v) && $v >= $min && $v <= $max) ? round((float) $v, 1) : null; };
    $out = ['temperatury' => []];
    foreach (sdl_wd_pokoje() as $k) {
        $r = $in['temperatury'][$k] ?? null;
        if (!is_array($r)) continue;
        $t = $num($r['temperatura'] ?? null, -40, 70);
        if ($t === null) continue;
        $w = $num($r['wilgotnosc'] ?? null, 0, 100);
        $out['temperatury'][$k] = $w === null ? ['temperatura' => $t] : ['temperatura' => $t, 'wilgotnosc' => $w];
    }
    if (isset($in['pompa'])) $out['pompa'] = filter_var($in['pompa'], FILTER_VALIDATE_BOOLEAN);
    return $out;
}

function sdl_wd_zapisz_odczyty($in) {
    $d = sdl_wd_czysc_odczyty($in);
    update_option('sdl_wd_odczyty', $d + ['at' => time()], false);
    return ['ok' => true, 'pokoje' => count($d['temperatury'])];
}

/* płaskie wartości z istniejącej wysyłki /push (device „wirtualny”): salon_t, salon_w, lazienka_1_t, …, pompa */
function sdl_wd_z_push($values) {
    $in = ['temperatury' => []];
    foreach (sdl_wd_pokoje() as $k) {
        $m = str_replace('-', '_', $k);
        $in['temperatury'][$k] = ['temperatura' => $values[$m . '_t'] ?? null, 'wilgotnosc' => $values[$m . '_w'] ?? null];
    }
    if (isset($values['pompa'])) $in['pompa'] = $values['pompa'];
    return $in;
}

/* ---------- światła: ten sam dostęp co czujniki; osobny schowek, bo HA wysyła je przy każdej zmianie ---------- */

/* klucze grup jak w modelu (noc.js); lampy dopisuje się w Home Assistant, nie tutaj */
function sdl_wd_grupy() {
    return ['salon', 'salon-stojaca', 'kuchnia', 'kuchnia-zabudowa', 'korytarz-1', 'korytarz-2', 'lazienka-1', 'lazienka-2', 'sypialnia',
        'pokoj-2', 'pokoj-3', 'garderoba', 'maszynownia', 'komputer', 'lampa-rgb', 'garaz', 'zewnatrz'];
}

/* jedna żarówka: ['wlaczone', 'jasnosc' 0–100, 'rgb' albo 'kelwin']; null = nie wiadomo */
function sdl_wd_zarowka($z) {
    if (!is_array($z) || !isset($z['wlaczone'])) return null;
    $out = ['wlaczone' => filter_var($z['wlaczone'], FILTER_VALIDATE_BOOLEAN)];
    if (isset($z['jasnosc']) && is_numeric($z['jasnosc'])) $out['jasnosc'] = (int) round(min(100, max(0, $z['jasnosc'])));
    $rgb = $z['rgb'] ?? null;
    if (is_array($rgb) && count($rgb) === 3 && count(array_filter($rgb, 'is_numeric')) === 3) {
        $out['rgb'] = array_map(function ($c) { return (int) min(255, max(0, $c)); }, array_values($rgb));
    } elseif (isset($z['kelwin']) && is_numeric($z['kelwin']) && $z['kelwin'] > 0) {
        $out['kelwin'] = (int) min(10000, max(1000, $z['kelwin']));
    }
    return $out;
}

/* wejście: grupa => lista żarówek w kolejności z modelu. Pola główne grupy liczymy z listy:
   świeci, gdy świeci którakolwiek; jasność = średnia świecących; barwa z pierwszej świecącej. */
function sdl_wd_czysc_swiatla($in) {
    $out = [];
    foreach (sdl_wd_grupy() as $k) {
        if (!is_array($in[$k] ?? null)) continue;
        $lista = array_map('sdl_wd_zarowka', array_slice(array_values($in[$k]), 0, 12));
        $znane = array_values(array_filter($lista));
        if (!$znane) continue;
        $on = array_values(array_filter($znane, function ($z) { return $z['wlaczone']; }));
        $g = ['wlaczone' => (bool) $on];
        if ($on) {
            $j = array_column($on, 'jasnosc');
            if ($j) $g['jasnosc'] = (int) round(array_sum($j) / count($j));
            foreach (['rgb', 'kelwin'] as $f) if (isset($on[0][$f])) $g[$f] = $on[0][$f];
        }
        if (count($lista) > 1) $g['zarowki'] = $lista;
        $out[$k] = $g;
    }
    return $out;
}

/* stan dla modelu: pokój bez świeżego odczytu = null (kreski na czujniku) */
function sdl_wd_stan() {
    $s = get_option('sdl_wd_odczyty');
    $fresh = is_array($s) && time() - (int) $s['at'] < SDL_WD_ODCZYTY_TTL;
    $t = [];
    foreach (sdl_wd_pokoje() as $k) $t[$k] = $fresh ? ($s['temperatury'][$k] ?? null) : null;
    $l = get_option('sdl_wd_swiatla');
    $jasne = is_array($l) && time() - (int) $l['at'] < SDL_WD_ODCZYTY_TTL;
    $sw = [];
    foreach (sdl_wd_grupy() as $k) $sw[$k] = $jasne ? ($l['grupy'][$k] ?? null) : null; /* null = działa przycisk „Światło” */
    return ['temperatury' => $t, 'pompa' => $fresh && !empty($s['pompa']), 'swiatla' => $sw];
}

/* Home Assistant wysyła stan tym samym tokenem co pozostałe odczyty */
add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/wirtualny/odczyty', [
        'methods'             => 'POST',
        'permission_callback' => function (WP_REST_Request $r) {
            $token = (string) get_option('sdl_token');
            $given = (string) $r->get_header('x-sdl-token');
            return $token !== '' && $given !== '' && hash_equals($token, $given);
        },
        'callback'            => function (WP_REST_Request $r) { return sdl_wd_zapisz_odczyty((array) $r->get_json_params()); },
    ]);
});

/* skrypt dopisywany do modelu tylko osobom uprawnionym: czeka, aż model się zbuduje, potem odświeża co minutę */
function sdl_wd_odczyty_js() {
    return <<<'JS'
<script>
(function () {
  var url = '__BASE__odczyty.json';
  function pobierz() {
    fetch(url, {credentials: 'same-origin', cache: 'no-store'}).then(function (r) { return r.ok ? r.json() : null; }).then(function (d) {
      if (!d || !window.stalowydom || !window.stalowydom.temperatury) return;
      window.stalowydom.temperatury(d.temperatury);
      window.stalowydom.pompa(d.pompa);
      if (window.stalowydom.swiatla) window.stalowydom.swiatla(d.swiatla);
    }).catch(function () {});
  }
  var czekaj = setInterval(function () {
    if (!window.stalowydom) return;
    clearInterval(czekaj);
    pobierz();
    setInterval(function () { if (!document.hidden) pobierz(); }, 10000); /* światła mają reagować szybko; tylko dla uprawnionych */
  }, 500);
})();
</script>
JS;
}

/* ---------- pliki modelu ---------- */

function sdl_wd_types() {
    return ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript; charset=utf-8', 'mjs' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8', 'json' => 'application/json', 'woff2' => 'font/woff2', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'webp' => 'image/webp', 'svg' => 'image/svg+xml',
        'glb' => 'model/gltf-binary', 'wasm' => 'application/wasm', 'txt' => 'text/plain; charset=utf-8'];
}

/* katalog o losowej nazwie w uploads; .htaccess blokuje wejście bezpośrednie */
function sdl_wd_dir() {
    $name = (string) get_option('sdl_wd_dir');
    if ($name === '') {
        $name = 'sdl-wd-' . bin2hex(random_bytes(12));
        update_option('sdl_wd_dir', $name, false);
    }
    $dir = wp_upload_dir()['basedir'] . '/' . $name;
    if (!is_dir($dir)) wp_mkdir_p($dir);
    if (is_dir($dir) && !file_exists($dir . '/.htaccess')) {
        file_put_contents($dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        file_put_contents($dir . '/index.html', '');
    }
    return $dir;
}

add_action('init', function () {
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/') . '/' . SDL_WD_PATH . '/';
    if (strpos($path, $base) !== 0) return;
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    if (!sdl_wd_current() && !current_user_can('manage_options')) {
        nocache_headers();
        status_header(403);
        header('Content-Type: text/html; charset=utf-8');
        exit('<!DOCTYPE html><meta charset="utf-8"><p>Brak dostępu. <a href="' . esc_url(home_url('/' . SDL_WD_SLUG . '/')) . '" target="_top">Zaloguj się</a>.</p>');
    }
    $rel = rawurldecode(substr($path, strlen($base)));
    if ($rel === 'odczyty.json') {
        nocache_headers();
        $ok = sdl_wd_widzi_odczyty();
        status_header($ok ? 200 : 403);
        header('Content-Type: application/json');
        exit(wp_json_encode($ok ? sdl_wd_stan() : ['blad' => 'brak dostępu']));
    }
    /* stary adres modelu (zakładka, otwarta karta) prowadzi do aktualnej wersji, nie do poprzedniej trzymanej do cofnięcia */
    $cur = (string) get_option('sdl_wd_ver');
    if ($cur !== '' && preg_match('~^(v\d+)/index\.html$~', $rel, $m) && $m[1] !== $cur) {
        nocache_headers();
        wp_safe_redirect(home_url('/' . SDL_WD_PATH . '/' . $cur . '/index.html'), 302);
        exit;
    }
    $root = realpath(sdl_wd_dir());
    $file = ($root && strpos($rel, "\0") === false) ? realpath($root . '/' . $rel) : false;
    $types = sdl_wd_types();
    $ext = strtolower(pathinfo((string) $file, PATHINFO_EXTENSION));
    if (!$file || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file) || !isset($types[$ext])) {
        status_header(404); exit('Nie ma takiego pliku.');
    }
    /* przeglądarka może trzymać kopię, ale za każdym razem pyta serwer – a ten sprawdza sesję */
    $live = $ext === 'html' && sdl_wd_widzi_odczyty();
    $etag = '"' . md5($file . filemtime($file) . filesize($file) . SDL_VER . ($live ? 'o' : '')) . '"';
    header('Cache-Control: private, no-cache');
    header('ETag: ' . $etag);
    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { status_header(304); exit; }
    status_header(200);
    header('Content-Type: ' . $types[$ext]);
    /* BEZ Content-Length: hosting kompresuje odpowiedź i zostawia zapowiedziany rozmiar sprzed kompresji,
       więc przeglądarka czekała na brakujące bajty i odrzucała plik (NS_ERROR_NET_PARTIAL_TRANSFER) */
    @ini_set('zlib.output_compression', '0');
    header_remove('Content-Length');
    /* model nie może łączyć się z żadnym obcym serwerem ani być osadzony na cudzej stronie */
    if ($ext === 'html') header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self' data: blob:; worker-src 'self' blob:; frame-ancestors 'self'; form-action 'none'");
    while (ob_get_level()) ob_end_clean();
    readfile($file);
    if ($live) echo str_replace('__BASE__', $base, sdl_wd_odczyty_js());
    exit;
}, 20);

function sdl_wd_rmdir($dir) {
    if (!is_dir($dir)) return;
    foreach (scandir($dir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $dir . '/' . $f;
        is_dir($p) ? sdl_wd_rmdir($p) : unlink($p);
    }
    rmdir($dir);
}

/* nowa wersja modelu z pliku zip (index.html w katalogu głównym); poprzednia zostaje do cofnięcia */
function sdl_wd_install_zip($zipfile) {
    if (!class_exists('ZipArchive')) return new WP_Error('sdl_zip', 'Serwer nie obsługuje plików zip.', ['status' => 500]);
    $zip = new ZipArchive();
    if ($zip->open($zipfile) !== true) return new WP_Error('sdl_zip', 'To nie jest poprawny plik zip.', ['status' => 400]);
    $types = sdl_wd_types(); $files = []; $total = 0; $err = '';
    for ($i = 0; $i < $zip->numFiles && !$err; $i++) {
        $s = $zip->statIndex($i);
        $n = $s['name'];
        if (substr($n, -1) === '/') continue;
        $total += $s['size'];
        if (!preg_match('~^(?:[A-Za-z0-9_@-][A-Za-z0-9_.@-]*/)*[A-Za-z0-9_@-][A-Za-z0-9_.@-]*$~', $n)) $err = 'Niedozwolona nazwa pliku w paczce: ' . $n;
        elseif (!isset($types[strtolower(pathinfo($n, PATHINFO_EXTENSION))])) $err = 'Niedozwolony rodzaj pliku w paczce: ' . $n;
        elseif ($total > 80 * MB_IN_BYTES || count($files) > 300) $err = 'Paczka jest za duża (limit 80 MB i 300 plików).';
        else $files[$i] = $n;
    }
    if (!$err && !in_array('index.html', $files, true)) $err = 'W paczce brakuje pliku index.html w katalogu głównym.';
    if ($err) { $zip->close(); return new WP_Error('sdl_zip', $err, ['status' => 400]); }
    $root = sdl_wd_dir();
    $ver = 'v' . time();
    foreach ($files as $i => $n) {
        $to = $root . '/' . $ver . '/' . $n;
        if (!wp_mkdir_p(dirname($to)) || file_put_contents($to, $zip->getFromIndex($i)) === false) {
            $zip->close(); sdl_wd_rmdir($root . '/' . $ver);
            return new WP_Error('sdl_zip', 'Nie udało się zapisać plików na serwerze.', ['status' => 500]);
        }
    }
    $zip->close();
    $old = (string) get_option('sdl_wd_ver');
    update_option('sdl_wd_prev', $old, false);
    update_option('sdl_wd_ver', $ver, false);
    foreach (glob($root . '/v*', GLOB_ONLYDIR) ?: [] as $d) if (!in_array(basename($d), [$ver, $old], true)) sdl_wd_rmdir($d);
    return ['version' => $ver, 'files' => count($files), 'bytes' => $total];
}

/* wgranie modelu bez klikania (hasło aplikacji administratora), jak self-update */
add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/wirtualny/model', [
        'methods'             => 'POST',
        'permission_callback' => function () { return current_user_can('manage_options'); },
        'callback'            => function (WP_REST_Request $r) {
            $f = $r->get_file_params()['paczka'] ?? null;
            if (!$f || !empty($f['error']) || !is_uploaded_file($f['tmp_name'])) return new WP_Error('sdl_zip', 'Brak pliku w polu „paczka”.', ['status' => 400]);
            return sdl_wd_install_zip($f['tmp_name']);
        },
    ]);
});

/* ---------- panel „Wirtualny dom” w wp-admin ---------- */

function sdl_wd_password() {
    $w = ['Lipa', 'Dab', 'Klon', 'Buk', 'Sosna', 'Jodla', 'Brzoza', 'Wierzba', 'Jesion', 'Grab', 'Modrzew', 'Kasztan', 'Orzech', 'Jarzab', 'Olcha', 'Topola',
        'Rzeka', 'Potok', 'Jezioro', 'Staw', 'Morze', 'Wydma', 'Skala', 'Gora', 'Dolina', 'Polana', 'Las', 'Ogrod', 'Sad', 'Laka', 'Pole', 'Miedza',
        'Wiatr', 'Chmura', 'Deszcz', 'Snieg', 'Mroz', 'Rosa', 'Mgla', 'Burza', 'Tecza', 'Slonce', 'Gwiazda', 'Kometa', 'Zorza', 'Swit', 'Zmrok', 'Lato',
        'Zima', 'Jesien', 'Wiosna', 'Sowa', 'Bocian', 'Zuraw', 'Czapla', 'Kos', 'Szpak', 'Sikora', 'Jez', 'Borsuk', 'Wydra', 'Bobr', 'Sarna', 'Jelen'];
    return $w[random_int(0, count($w) - 1)] . '-' . $w[random_int(0, count($w) - 1)] . '-' . random_int(1000, 9999);
}

add_action('admin_menu', function () {
    add_menu_page('Wirtualny dom', 'Wirtualny dom', 'manage_options', 'sdl-wirtualny', 'sdl_wd_admin_page', 'dashicons-admin-home', 58);
});

function sdl_wd_admin_done($msg, $secret = null) {
    set_transient('sdl_wd_msg_' . get_current_user_id(), [$msg, $secret], 5 * MINUTE_IN_SECONDS);
    wp_safe_redirect(admin_url('admin.php?page=sdl-wirtualny'));
    exit;
}

add_action('admin_post_sdl_wd', function () {
    if (!current_user_can('manage_options')) wp_die('Brak uprawnień.');
    check_admin_referer('sdl_wd');
    sdl_wd_install();
    global $wpdb;
    $t = sdl_wd_table();
    $do = sanitize_key($_POST['do'] ?? '');
    $key = bin2hex(random_bytes(16));
    if ($do === 'add') {
        $login = strtolower(trim(sanitize_text_field(wp_unslash($_POST['login'] ?? ''))));
        if (!preg_match('/^[a-z0-9][a-z0-9._-]{1,59}$/', $login)) sdl_wd_admin_done('Login: 2–60 znaków, tylko litery bez polskich znaków, cyfry, kropka, myślnik.');
        if ($wpdb->get_var($wpdb->prepare("SELECT id FROM $t WHERE login = %s", $login))) sdl_wd_admin_done('Taki login już istnieje.');
        $days = max(0, (int) ($_POST['dni'] ?? 30));
        $pass = sdl_wd_password();
        $ok = $wpdb->insert($t, ['login' => $login, 'note' => mb_substr(sanitize_text_field(wp_unslash($_POST['note'] ?? '')), 0, 190),
            'pass' => wp_hash_password($pass), 'skey' => $key, 'expires' => $days ? time() + $days * DAY_IN_SECONDS : 0, 'created' => time(), 'odczyty' => empty($_POST['odczyty']) ? 0 : 1]);
        $ok ? sdl_wd_admin_done('Dostęp utworzony.', [$login, $pass]) : sdl_wd_admin_done('Nie udało się zapisać w bazie.');
    }
    if ($do === 'upload') {
        $f = $_FILES['paczka'] ?? null;
        if (!$f || !empty($f['error']) || !is_uploaded_file($f['tmp_name'])) sdl_wd_admin_done('Nie wybrano pliku albo jest za duży dla serwera.');
        $res = sdl_wd_install_zip($f['tmp_name']);
        sdl_wd_admin_done(is_wp_error($res) ? $res->get_error_message() : 'Wgrana nowa wersja modelu (' . $res['files'] . ' plików).');
    }
    if ($do === 'rollback') {
        $prev = (string) get_option('sdl_wd_prev');
        if ($prev === '' || !is_dir(sdl_wd_dir() . '/' . $prev)) sdl_wd_admin_done('Nie ma poprzedniej wersji.');
        update_option('sdl_wd_prev', (string) get_option('sdl_wd_ver'), false);
        update_option('sdl_wd_ver', $prev, false);
        sdl_wd_admin_done('Przywrócona poprzednia wersja modelu.');
    }
    $g = sdl_wd_guest((int) ($_POST['id'] ?? 0));
    if (!$g) sdl_wd_admin_done('Nie ma takiej osoby.');
    if ($do === 'password') {
        $pass = sdl_wd_password();
        $wpdb->update($t, ['pass' => wp_hash_password($pass), 'skey' => $key], ['id' => $g->id]);
        sdl_wd_admin_done('Nowe hasło ustawione, stare sesje wylogowane.', [$g->login, $pass]);
    }
    if ($do === 'revoke') { $wpdb->update($t, ['revoked' => 1, 'skey' => $key], ['id' => $g->id]); sdl_wd_admin_done('Dostęp odebrany: ' . $g->login); }
    if ($do === 'restore') {
        $exp = ($g->expires && $g->expires < time()) ? time() + 30 * DAY_IN_SECONDS : (int) $g->expires;
        $wpdb->update($t, ['revoked' => 0, 'expires' => $exp], ['id' => $g->id]);
        sdl_wd_admin_done('Dostęp przywrócony: ' . $g->login);
    }
    if ($do === 'extend') {
        $wpdb->update($t, ['expires' => max(time(), (int) $g->expires) + 30 * DAY_IN_SECONDS], ['id' => $g->id]);
        sdl_wd_admin_done('Przedłużone o 30 dni: ' . $g->login);
    }
    if ($do === 'odczyty') {
        $on = empty($g->odczyty) ? 1 : 0;
        $wpdb->update($t, ['odczyty' => $on], ['id' => $g->id]);
        sdl_wd_admin_done(($on ? 'Dane na żywo włączone dla: ' : 'Dane na żywo wyłączone dla: ') . $g->login . '. Działa po odświeżeniu modelu' . ($on ? '.' : ' (otwarta karta przestaje dostawać dane od razu).'));
    }
    if ($do === 'delete') { $wpdb->delete($t, ['id' => $g->id]); sdl_wd_admin_done('Usunięte: ' . $g->login); }
    sdl_wd_admin_done('Nieznana czynność.');
});

/* jeden przycisk = jeden formularz z nonce */
function sdl_wd_form($do, $label, $id = 0, $class = 'button', $confirm = '') {
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:0 6px 6px 0"' . ($confirm ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ')"' : '') . '>';
    wp_nonce_field('sdl_wd');
    echo '<input type="hidden" name="action" value="sdl_wd"><input type="hidden" name="do" value="' . esc_attr($do) . '"><input type="hidden" name="id" value="' . (int) $id . '">';
    echo '<button class="' . esc_attr($class) . '">' . esc_html($label) . '</button></form>';
}

function sdl_wd_admin_page() {
    if (!current_user_can('manage_options')) return;
    sdl_wd_install();
    global $wpdb;
    $rows = $wpdb->get_results('SELECT * FROM ' . sdl_wd_table() . ' ORDER BY revoked, created DESC');
    $msg = get_transient('sdl_wd_msg_' . get_current_user_id());
    delete_transient('sdl_wd_msg_' . get_current_user_id());
    $ver = (string) get_option('sdl_wd_ver');
    $page = home_url('/' . SDL_WD_SLUG . '/');
    ?>
<div class="wrap sdl-wd-admin">
<style>.sdl-wd-admin{font-size:15px}.sdl-wd-admin .card{max-width:1100px;padding:18px 20px}.sdl-wd-admin td,.sdl-wd-admin th{font-size:15px;vertical-align:middle}.sdl-wd-admin .button{min-height:36px;font-size:14px}.sdl-wd-admin code{font-size:17px}.sdl-wd-admin label{display:inline-block;margin:0 12px 8px 0;font-weight:600}.sdl-wd-admin label input,.sdl-wd-admin label select{display:block;min-height:36px;font-weight:400}.sdl-wd-admin label.sdl-wd-check input{display:inline-block;min-height:0;margin-right:6px}</style>
<h1>Wirtualny dom – dostępy</h1>
<p>Podstrona dla gości: <a href="<?php echo esc_url($page); ?>"><?php echo esc_html($page); ?></a></p>
<?php if ($msg) : ?>
<div class="notice notice-info"><p><?php echo esc_html($msg[0]); ?></p>
<?php if (!empty($msg[1])) : $invite = "Wirtualny stalowydom.com: $page\nLogin: {$msg[1][0]}\nHasło: {$msg[1][1]}"; ?>
  <p>Hasło pokazujemy tylko raz: login <code><?php echo esc_html($msg[1][0]); ?></code> · hasło <code><?php echo esc_html($msg[1][1]); ?></code></p>
  <p><textarea id="sdl-wd-invite" rows="3" cols="60" readonly><?php echo esc_textarea($invite); ?></textarea><br>
  <button type="button" class="button button-primary" onclick="var t=document.getElementById('sdl-wd-invite');t.select();navigator.clipboard?navigator.clipboard.writeText(t.value):document.execCommand('copy');this.textContent='Skopiowane'">Kopiuj zaproszenie</button></p>
<?php endif; ?>
</div>
<?php endif; ?>
<div class="card"><h2>Dodaj osobę</h2>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
  <?php wp_nonce_field('sdl_wd'); ?><input type="hidden" name="action" value="sdl_wd"><input type="hidden" name="do" value="add">
  <label>Kto to (notatka dla Ciebie)<input name="note" maxlength="190"></label>
  <label>Login<input name="login" required pattern="[A-Za-z0-9][A-Za-z0-9._\-]{1,59}" autocomplete="off"></label>
  <label>Ważny przez<select name="dni"><option value="7">7 dni</option><option value="30" selected>30 dni</option><option value="90">90 dni</option><option value="365">rok</option><option value="0">bezterminowo</option></select></label>
  <p><label class="sdl-wd-check"><input type="checkbox" name="odczyty" value="1"> Dane na żywo z domu</label></p>
  <p><button class="button button-primary">Utwórz dostęp</button></p>
</form></div>
<div class="card"><h2>Osoby z dostępem</h2>
<p><b>Dane na żywo</b> to temperatura i wilgotność w pokojach, praca pompy ciepła i prawdziwy stan świateł w modelu. Światła zdradzają, czy ktoś jest w domu, więc włączaj tylko bliskim. Ty jako administrator widzisz je zawsze. Bez tej opcji gość ogląda sam model.</p>
<?php if (!$rows) : ?><p>Jeszcze nikogo nie ma.</p><?php else : ?>
<table class="widefat striped"><thead><tr><th>Kto</th><th>Login</th><th>Stan</th><th>Ważny do</th><th>Ostatnie logowanie</th><th>Wejść</th><th>Dane na żywo</th><th></th></tr></thead><tbody>
<?php foreach ($rows as $g) : $expired = $g->expires && $g->expires < time(); ?>
<tr><td><?php echo esc_html($g->note); ?></td><td><?php echo esc_html($g->login); ?></td>
<td><?php echo $g->revoked ? '<b style="color:#9b1c1c">✕ odebrany</b>' : ($expired ? '<b style="color:#9b1c1c">✕ wygasł</b>' : '<b style="color:#14622e">● aktywny</b>'); ?></td>
<td><?php echo $g->expires ? esc_html(wp_date('d.m.Y', $g->expires)) : 'bezterminowo'; ?></td>
<td><?php echo $g->last_login ? esc_html(wp_date('d.m.Y H:i', $g->last_login)) : '–'; ?></td>
<td><?php echo (int) $g->logins; ?></td>
<td><?php echo empty($g->odczyty) ? '<span style="color:#50575e">○ wyłączone</span><br>' : '<b style="color:#14622e">● włączone</b><br>';
    sdl_wd_form('odczyty', empty($g->odczyty) ? 'Włącz' : 'Wyłącz', $g->id); ?></td>
<td><?php
    if ($g->revoked) sdl_wd_form('restore', 'Przywróć', $g->id);
    else {
        sdl_wd_form('password', 'Nowe hasło', $g->id);
        if ($g->expires) sdl_wd_form('extend', '+30 dni', $g->id);
        sdl_wd_form('revoke', 'Odbierz', $g->id, 'button button-link-delete');
    }
    sdl_wd_form('delete', 'Usuń', $g->id, 'button button-link-delete', 'Usunąć tę osobę i jej historię logowań?');
?></td></tr>
<?php endforeach; ?>
</tbody></table><?php endif; ?></div>
<div class="card"><h2>Model 3D</h2>
<p><?php echo $ver !== '' ? 'Na stronie jest wersja wgrana <b>' . esc_html(wp_date('d.m.Y H:i', (int) substr($ver, 1))) . '</b>. Zmienia się tylko wtedy, gdy wgrasz nową.' : 'Model nie został jeszcze wgrany.'; ?></p>
<form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
  <?php wp_nonce_field('sdl_wd'); ?><input type="hidden" name="action" value="sdl_wd"><input type="hidden" name="do" value="upload">
  <input type="file" name="paczka" accept=".zip" required> <button class="button button-primary">Wgraj nową wersję (.zip)</button>
</form>
<?php if (get_option('sdl_wd_prev')) { echo '<p>'; sdl_wd_form('rollback', 'Wróć do poprzedniej'); echo '</p>'; } ?>
</div>
</div>
    <?php
}
