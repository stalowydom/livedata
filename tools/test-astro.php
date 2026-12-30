<?php
/* php tools/test-astro.php – wpisywanie liczb i wgrywanie próbnych stron (bez WordPressa) */
$d = sys_get_temp_dir() . '/sdl-astro-' . getmypid() . '/'; mkdir($d); define('ABSPATH', $d);
class WP_Error { public $m; function __construct($c, $m, $x = []) { $this->m = $m; } }
$opcje = []; $strony = ['x' => 'publish', 'szkic' => 'draft', 'wp-admin' => 'publish'];
function get_option($k, $d = false) { global $opcje; return $opcje[$k] ?? $d; } function update_option($k, $v, $a = null) { global $opcje; $opcje[$k] = $v; }
function get_page_by_path($p) { global $strony; return isset($strony[$p]) ? (object) ['post_status' => $strony[$p]] : null; }
function add_action() {} function sdl_tz() { return new DateTimeZone('Europe/Warsaw'); } function wp_date($f, $t, $z) { return (new DateTime('@' . $t))->setTimezone($z)->format($f); } function sdl_table() { return 't'; } function wp_mkdir_p($p) { return is_dir($p) || mkdir($p, 0755, true); }
class Db { public $v = 44.44; function prepare($q, ...$a) { return $a[0]; } function get_results($dev) { return $dev === 'heiko' ? [(object) ['metric' => 'a', 'value' => $this->v, 'ts' => '2026-12-30 15:10:00']] : []; } }
$wpdb = new Db();
require __DIR__ . '/../stalowydom-live/inc/astro.php';
$s = fn($k, $dec, $t) => "<span data-v=\"$k\" data-dec=\"$dec\">$t</span>";
$n = 0; $t = function ($opis, $a, $b) use (&$n) { if ($a !== $b) { echo "BŁĄD: $opis\n  jest: " . var_export($a, true) . "\n  ma być: " . var_export($b, true) . "\n"; exit(1); } $n++; };
$t('przecinek', sdl_wpisz_liczby('x' . $s('heiko.a', 1, '–') . 'y', ['heiko' => ['a' => 44.44]]), 'x' . $s('heiko.a', 1, '44,4') . 'y');
$t('brak danych', sdl_wpisz_liczby($s('heiko.a', 1, '44,4'), []), $s('heiko.a', 1, '–'));
$t('nie liczba', sdl_wpisz_liczby($s('heiko.a', 1, '1'), ['heiko' => ['a' => '<b>']]), $s('heiko.a', 1, '–'));
$b = '<span data-v="heiko.a" data-dec="0" data-j="&nbsp;%" data-brak="brak świeżego odczytu">'; $c = '<span data-czas="heiko.a">';
$t('jednostka', sdl_wpisz_liczby($b . '–</span>', ['heiko' => ['a' => 98]]), $b . '98&nbsp;%</span>');
$t('tekst przy braku', sdl_wpisz_liczby($b . '98&nbsp;%</span>', []), $b . 'brak świeżego odczytu</span>');
$t('czas odczytu', sdl_wpisz_liczby($c . '</span>', sdl_astro_dane($c)), $c . 'odczyt z 30.12.2026, 16:10</span>');
$t('czas przy braku', sdl_wpisz_liczby($c . 'odczyt z x</span>', []), $c . '</span>');
$zip = function ($pliki, $zywo = false) use ($d) { $z = new ZipArchive(); $z->open($d . 'p.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE); foreach ($pliki as $k => $v) $z->addFromString($k, $v); $z->close(); return sdl_astro_wgraj($d . 'p.zip', $zywo); };
$no = '<meta name="robots" content="noindex, nofollow">';
foreach (['../x/index.html', 'x/index.php', '_www/a.php', '_www/../wp-config.js', '.htaccess', 'index.html', '_www/.htaccess'] as $zla)
    $t("odrzuca $zla", $zip(['x/index.html' => $no, $zla => 'z']) instanceof WP_Error, true);
$t('bez noindex', $zip(['x/index.html' => 'a']) instanceof WP_Error, true);
$t('nic nie zapisano po odrzuceniu', is_dir($d . 'astro-proba'), false);
$r = $zip(['x/index.html' => $no . $s('heiko.a', 1, '–'), '_www/a/s.css' => 'c']);
$t('wgranie', $r['strony'] ?? $r, ['/astro-proba/x/']);
$t('liczba po wgraniu', file_get_contents($d . 'astro-proba/x/index.html'), $no . $s('heiko.a', 1, '44,4'));
$wpdb->v = 50; sdl_astro_odswiez();
$t('liczba po paczce', file_get_contents($d . 'astro-proba/x/index.html'), $no . $s('heiko.a', 1, '50,0'));
$t('bez plików tymczasowych', glob($d . '{astro-proba/x,_www/a}/*.tmp', GLOB_BRACE), []);
/* na żywo */
mkdir($d . 'wp-admin');
$ok = $s('heiko.a', 1, '–');
foreach (['noindex' => ['x/index.html' => $no], 'brak strony w WP' => ['nowa/index.html' => $ok], 'szkic' => ['szkic/index.html' => $ok], 'obcy katalog' => ['wp-admin/index.html' => $ok]] as $co => $p)
    $t("na żywo odrzuca: $co", $zip($p, true) instanceof WP_Error, true);
$t('obcy katalog nietknięty', glob($d . 'wp-admin/*'), []);
$t('powrót nieprzełączonej', sdl_astro_wroc('wp-admin') instanceof WP_Error, true);
$r = $zip(['x/index.html' => $ok], true);
$t('na żywo', $r['strony'] ?? $r, ['/x/']);
$t('liczba na żywo', file_get_contents($d . 'x/index.html'), $s('heiko.a', 1, '50,0'));
$wpdb->v = 51; sdl_astro_odswiez();
$t('liczba na żywo po paczce', file_get_contents($d . 'x/index.html'), $s('heiko.a', 1, '51,0'));
$t('ponowne wgranie', ($zip(['x/index.html' => $ok . 'v2'], true)['ok'] ?? null), true);
$t('powrót do WordPressa', sdl_astro_wroc('x')['ok'] ?? null, true);
$t('katalog zniknął', file_exists($d . 'x'), false);
$t('lista pusta', sdl_astro_zywe(), []);
exec('rm -r ' . escapeshellarg($d));
echo "OK: $n testów\n";
