<?php
/* php tools/test-astro.php – wpisywanie liczb i wgrywanie próbnych stron (bez WordPressa) */
$d = sys_get_temp_dir() . '/sdl-astro-' . getmypid() . '/'; mkdir($d); define('ABSPATH', $d);
class WP_Error { public $m; function __construct($c, $m, $x = []) { $this->m = $m; } }
function add_action() {} function sdl_table() { return 't'; } function wp_mkdir_p($p) { return is_dir($p) || mkdir($p, 0755, true); }
class Db { public $v = 44.44; function prepare($q, ...$a) { return $a[0]; } function get_results($dev) { return $dev === 'heiko' ? [(object) ['metric' => 'a', 'value' => $this->v]] : []; } }
$wpdb = new Db();
require __DIR__ . '/../stalowydom-live/inc/astro.php';
$s = fn($k, $dec, $t) => "<span data-v=\"$k\" data-dec=\"$dec\">$t</span>";
$n = 0; $t = function ($opis, $a, $b) use (&$n) { if ($a !== $b) { echo "BŁĄD: $opis\n  jest: " . var_export($a, true) . "\n  ma być: " . var_export($b, true) . "\n"; exit(1); } $n++; };
$t('przecinek', sdl_wpisz_liczby('x' . $s('heiko.a', 1, '–') . 'y', ['heiko' => ['a' => 44.44]]), 'x' . $s('heiko.a', 1, '44,4') . 'y');
$t('brak danych', sdl_wpisz_liczby($s('heiko.a', 1, '44,4'), []), $s('heiko.a', 1, '–'));
$t('nie liczba', sdl_wpisz_liczby($s('heiko.a', 1, '1'), ['heiko' => ['a' => '<b>']]), $s('heiko.a', 1, '–'));
$zip = function ($pliki) use ($d) { $z = new ZipArchive(); $z->open($d . 'p.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE); foreach ($pliki as $k => $v) $z->addFromString($k, $v); $z->close(); return sdl_astro_wgraj($d . 'p.zip'); };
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
exec('rm -r ' . escapeshellarg($d));
echo "OK: $n testów\n";
