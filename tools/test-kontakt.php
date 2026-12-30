<?php
/* php tools/test-kontakt.php – formularz kontaktowy ze strony w Astro (bez WordPressa i bez wysyłania maili) */
define('ABSPATH', '/'); define('DAY_IN_SECONDS', 86400); define('HOUR_IN_SECONDS', 3600);
class WP_Error { public $m, $s; function __construct($c, $m, $x = []) { $this->m = $m; $this->s = $x['status']; } }
$maile = []; $tr = []; $dziala = true; $form = null;
function add_action() {} function add_filter() {} function wp_salt() { return 'sól'; }
function get_transient($k) { global $tr; return $tr[$k] ?? false; } function set_transient($k, $v, $t) { global $tr; $tr[$k] = $v; }
function get_option($k) { return 'admin@example.com'; } function get_post($id) { global $form; return $form; }
function is_email($e) { return filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }
function sanitize_textarea_field($s) { return strip_tags($s); } function wp_strip_all_tags($s) { return strip_tags($s); }
function sanitize_text_field($s) { return trim(preg_replace('/\s+/', ' ', strip_tags($s))); }
function wp_mail($do, $temat, $tekst, $n) { global $maile, $dziala; if ($dziala) $maile[] = [$do, $temat, $tekst, $n]; return $dziala; }
require __DIR__ . '/../stalowydom-live/inc/antispam.php';
require __DIR__ . '/../stalowydom-live/inc/kontakt.php';
$n = 0; $t = function ($opis, $a, $b) use (&$n) { if ($a !== $b) { echo "BŁĄD: $opis\n  jest: " . var_export($a, true) . "\n  ma być: " . var_export($b, true) . "\n"; exit(1); } $n++; };
$w = function ($zm = [], $sek = 60) { return sdl_kontakt_wyslij($zm + ['imie' => 'Jan', 'nazwisko' => 'Test', 'email' => 'jan@example.com', 'tresc' => "Pytanie\no pompę", 'znacznik' => sdl_kontakt_znacznik(time() - $sek)]); };
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$form = (object) ['post_type' => 'wpforms', 'post_content' => json_encode(['settings' => ['notifications' => ['1' => ['email' => '{admin_email}', 'sender_address' => 'strona@example.com']], 'confirmations' => ['1' => ['message' => '<p>Dzięki!</p>']]]])];
$t('wysłane', $w(), ['ok' => true, 'komunikat' => 'Dzięki!']);
$t('odbiorca', $maile[0][0], ['admin@example.com']);
$t('temat', $maile[0][1], 'StalowyDOM – wiadomość z formularza od Jan Test');
$t('nagłówki', array_slice($maile[0][3], 1), ['Reply-To: jan@example.com', 'From: StalowyDOM <strona@example.com>']);
$t('treść', strpos($maile[0][2], "Pytanie\no pompę") !== false, true);
$w(['tresc' => 'Earn $500 per month https://telegra.ph/abc']);
$t('oznaczony spam', strpos($maile[1][1], '[SPAM?] '), 0);
$w(['imie' => "Jan\r\nBcc: x@example.com"]);
$t('bez wstrzyknięcia nagłówka', preg_match('/[\r\n]/', $maile[2][1] . implode('', $maile[2][3])), 0);
$ile = count($maile);
foreach (['pułapka' => [['strona_www' => 'x'], 60, 400], 'za szybko' => [[], 0, 400], 'stary znacznik' => [[], 90000, 409], 'podrobiony' => [['znacznik' => (time() - 60) . '.abc'], 60, 409],
    'bez znacznika' => [['znacznik' => null], 60, 409], 'zły e-mail' => [['email' => "a@b.pl\nBcc: c@d.pl"], 60, 422], 'pusta treść' => [['tresc' => ' '], 60, 422], 'bez nazwiska' => [['nazwisko' => ''], 60, 422], 'tablica' => [['tresc' => ['x']], 60, 422]] as $co => [$zm, $s, $kod])
    $t($co, ($w($zm, $s))->s ?? null, $kod);
$t('odrzucone nie wychodzą', count($maile), $ile);
$w(); $w();
$t('szósta z jednego adresu', $w()->s ?? null, 429);
$_SERVER['REMOTE_ADDR'] = '203.0.113.6';
$t('inny gość może pisać', $w()['ok'] ?? null, true);
$dziala = false; $t('awaria poczty', $w()->s ?? null, 500); $dziala = true;
$form = null; $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
$w(); $t('bez WPForms do administratora', end($maile)[0], ['admin@example.com']);
$_SERVER['HTTP_CF_CONNECTING_IP'] = '198.51.100.9';
$t('podrobiony nagłówek spoza Cloudflare', sdl_ip(), '203.0.113.7');
foreach (['172.64.0.1', '172.71.255.255', '104.27.255.255', '2a06:98c7:ffff::1'] as $cf) { $_SERVER['REMOTE_ADDR'] = $cf; $t("przez Cloudflare $cf", sdl_ip(), '198.51.100.9'); }
foreach (['172.72.0.1', '104.28.0.1', '2a06:98c8::1'] as $cf) { $_SERVER['REMOTE_ADDR'] = $cf; $t("obok Cloudflare $cf", sdl_ip(), $cf); }
echo "OK: $n testów\n";
