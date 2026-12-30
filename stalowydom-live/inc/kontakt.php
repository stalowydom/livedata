<?php
/* Formularz z podstrony /kontakt/ zbudowanej w Astro (od 1.92.0), bez WPForms.
   GET  /sdl/v1/kontakt  jednorazowy znacznik czasu (podpisany) – formularz pobiera go przy pierwszym dotknięciu pola
   POST /sdl/v1/kontakt  {imie, nazwisko, email, tresc, telefon, strona_www (pułapka), znacznik} → mail do właściciela
   Odbiorca, nadawca i potwierdzenie pochodzą z ustawień formularza 281 w WPForms, więc adresów nie ma w repozytorium.
   Ocena spamu jak dotąd (inc/antispam.php): od 3 punktów „[SPAM?]” w temacie. Treści wiadomości nie zapisujemy. */
if (!defined('ABSPATH')) exit;

/* sieci Cloudflare (https://www.cloudflare.com/ips/) */
const SDL_CF_SIECI = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18', '108.162.192.0/18',
    '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14',
    '172.64.0.0/13', '131.0.72.0/22', '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
    '2a06:98c0::/29', '2c0f:f248::/32'];

function sdl_w_sieci(string $ip, string $siec): bool {
    [$adres, $bity] = explode('/', $siec);
    $a = @inet_pton($ip); $b = inet_pton($adres);
    if ($a === false || strlen($a) !== strlen($b)) return false;
    $pelne = intdiv((int) $bity, 8); $reszta = (int) $bity % 8;
    if (substr($a, 0, $pelne) !== substr($b, 0, $pelne)) return false;
    return $reszta === 0 || (ord($a[$pelne]) >> (8 - $reszta)) === (ord($b[$pelne]) >> (8 - $reszta));
}

/* Adres gościa. Nagłówkowi CF-Connecting-IP wierzymy tylko wtedy, gdy zapytanie naprawdę przyszło z Cloudflare. */
function sdl_ip(): string {
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $cf = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cf === '' || filter_var($cf, FILTER_VALIDATE_IP) === false) return $ip;
    foreach (SDL_CF_SIECI as $s) if (sdl_w_sieci($ip, $s)) return $cf;
    return $ip;
}

function sdl_kontakt_znacznik(int $t): string {
    return $t . '.' . substr(hash_hmac('sha256', 'kontakt|' . $t, wp_salt('nonce')), 0, 32);
}

/* sekundy od pobrania znacznika albo null, gdy znacznik jest zły lub starszy niż doba */
function sdl_kontakt_sekundy(string $z): ?int {
    $t = (int) $z;
    if ($t <= 0 || !hash_equals(sdl_kontakt_znacznik($t), $z)) return null;
    $s = time() - $t;
    return $s >= 0 && $s <= DAY_IN_SECONDS ? $s : null;
}

/* ustawienia powiadomienia z formularza WPForms; gdy go nie ma – adres administratora */
function sdl_kontakt_ustawienia(): array {
    $f = get_post(281);
    $u = $f && $f->post_type === 'wpforms' ? json_decode((string) $f->post_content, true) : null;
    $n = is_array($u) ? (array) (((array) ($u['settings']['notifications'] ?? []))[1] ?? []) : [];
    $c = is_array($u) ? (array) ($u['settings']['confirmations'] ?? []) : [];
    $c = $c ? (array) reset($c) : [];
    $do = array_values(array_filter(array_map('trim', explode(',', str_replace('{admin_email}', (string) get_option('admin_email'), (string) ($n['email'] ?? '')))), 'is_email'));
    $od = html_entity_decode(trim((string) ($n['sender_address'] ?? '')), ENT_QUOTES);
    return [
        'do' => $do ?: [(string) get_option('admin_email')],
        'od' => is_email($od) ? $od : '',
        'potwierdzenie' => trim(wp_strip_all_tags((string) ($c['message'] ?? ''))) ?: 'Dziękuję za wiadomość! Odezwę się jak najszybciej...',
    ];
}

/* Sprawdza pola. Zwraca oczyszczone pola albo komunikat dla gościa. */
function sdl_kontakt_pola(array $p) {
    $linia = function ($k, $max) use ($p) { return mb_substr(sanitize_text_field(is_scalar($p[$k] ?? null) ? (string) $p[$k] : ''), 0, $max); };
    $w = ['imie' => $linia('imie', 100), 'nazwisko' => $linia('nazwisko', 100), 'email' => $linia('email', 200), 'telefon' => $linia('telefon', 60)];
    $w['tresc'] = trim(mb_substr(sanitize_textarea_field(is_scalar($p['tresc'] ?? null) ? (string) $p['tresc'] : ''), 0, 10000));
    if ($w['imie'] === '' || $w['nazwisko'] === '') return 'Podaj imię i nazwisko.';
    if (!is_email($w['email'])) return 'Podaj poprawny adres e-mail, żebym mógł odpowiedzieć.';
    if ($w['tresc'] === '') return 'Napisz treść wiadomości.';
    return $w;
}

function sdl_kontakt_wyslij(array $p) {
    $blad = function ($txt, $kod) { return new WP_Error('sdl_kontakt', $txt, ['status' => $kod]); };
    $nieudane = 'Nie udało się wysłać wiadomości. Spróbuj ponownie za chwilę albo zadzwoń.';
    if (trim((string) (is_scalar($p['strona_www'] ?? '') ? $p['strona_www'] ?? '' : 'x')) !== '') return $blad($nieudane, 400);
    $sek = sdl_kontakt_sekundy((string) (is_scalar($p['znacznik'] ?? '') ? $p['znacznik'] ?? '' : ''));
    if ($sek === null) return $blad('Formularz stracił ważność. Kliknij „Wyślij” jeszcze raz.', 409);
    if ($sek < 2) return $blad($nieudane, 400);
    $w = sdl_kontakt_pola($p);
    if (is_string($w)) return $blad($w, 422);

    /* 5 wiadomości na godzinę z jednego adresu (skrót, tylko przez godzinę) i 30 łącznie, żeby nikt nie zasypał skrzynki */
    $limity = ['sdl_ko_i_' . md5(wp_salt('nonce') . sdl_ip()) => 5, 'sdl_ko_wszystkie' => 30];
    foreach ($limity as $k => $max) if ((int) get_transient($k) >= $max) return $blad('Za dużo wiadomości w krótkim czasie. Spróbuj za godzinę albo zadzwoń.', 429);

    $u = sdl_kontakt_ustawienia();
    $kto = $w['imie'] . ' ' . $w['nazwisko'];
    $spam = sdl_spam_score([1 => $kto, 2 => $w['email'], 3 => $w['tresc'], 4 => $w['telefon']], $sek) >= SDL_SPAM_PROG;
    $temat = ($spam ? '[SPAM?] ' : '') . 'StalowyDOM – wiadomość z formularza od ' . $kto;
    $tekst = "Przedstaw się:\n$kto\n\nEmail:\n{$w['email']}\n\nTreść wiadomości:\n{$w['tresc']}\n\nNr telefonu:\n" . ($w['telefon'] !== '' ? $w['telefon'] : '(nie podano)') . "\n";
    $nagl = ['Content-Type: text/plain; charset=UTF-8', 'Reply-To: ' . $w['email']];
    if ($u['od'] !== '') $nagl[] = 'From: StalowyDOM <' . $u['od'] . '>';
    if (!wp_mail($u['do'], $temat, $tekst, $nagl)) { error_log('sdl kontakt: wp_mail nie wysłał wiadomości'); return $blad($nieudane, 500); }
    foreach ($limity as $k => $max) set_transient($k, (int) get_transient($k) + 1, HOUR_IN_SECONDS);
    return ['ok' => true, 'komunikat' => $u['potwierdzenie']];
}

add_action('rest_api_init', function () {
    register_rest_route('sdl/v1', '/kontakt', [
        ['methods' => 'GET', 'permission_callback' => '__return_true', 'callback' => function () {
            $o = new WP_REST_Response(['znacznik' => sdl_kontakt_znacznik(time())]);
            $o->header('Cache-Control', 'no-store');
            return $o;
        }],
        ['methods' => 'POST', 'permission_callback' => '__return_true', 'callback' => function (WP_REST_Request $r) {
            return sdl_kontakt_wyslij((array) ($r->get_json_params() ?: $r->get_body_params()));
        }],
    ]);
});
