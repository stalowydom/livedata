<?php
/* php tools/test-antispam.php – punktacja spamu z formularza kontaktowego. */
define('ABSPATH', '/');
function add_action() {} function add_filter() {}
include __DIR__ . '/../stalowydom-live/inc/antispam.php';

$f = function ($msg, $tel = '', $name = 'Jan Kowalski') { return [1 => $name, 2 => 'a@example.com', 3 => $msg, 4 => $tel]; };
$cases = [
    'spam z telegra.ph'        => [$f('Earn $50,000,000 per month https://telegra.ph/abc-12'), 30, true],
    'sam skracacz'             => [$f('zobacz bit.ly/xyz'), 30, true],
    'link w imieniu'           => [$f('hello', '', 'www.spam.example Kowalski'), 30, true],
    'link + fraza, z telefonem' => [$f('best backlinks http://spam.example', '600000000'), 30, true],
    'szybki bot z linkiem'     => [$f('http://spam.example'), 2, true],
    'zwykłe pytanie'           => [$f('Ile kosztowała pompa ciepła i maty kapilarne?'), 60, false],
    'pytanie z linkiem'        => [$f('Mój projekt: https://example.com/dom – co Pan sądzi?'), 90, false],
    'link i telefon, szybko'   => [$f('Zdjęcia: www.example.pl/foto', '600000000'), 3, false],
    'adres e-mail w treści'    => [$f('piszcie na biuro@firma.com'), 40, false],
];
$bad = 0;
foreach ($cases as $n => [$fields, $s, $want]) {
    $p = sdl_spam_score($fields, $s);
    $ok = ($p >= SDL_SPAM_PROG) === $want;
    $bad += !$ok;
    echo ($ok ? 'OK  ' : 'ŹLE '), "$p pkt  $n\n";
}

$GLOBALS['sdl_spam'] = 'a@example.com';
$m = sdl_spam_temat(sdl_spam_temat(['to' => 'owner@example.org', 'subject' => 'Nowy wpis'], 'to'), 'to');
$n = sdl_spam_temat(['to' => 'a@example.com', 'subject' => 'Dziękujemy'], 'to');
$ok = $m['subject'] === '[SPAM?] Nowy wpis' && $n['subject'] === 'Dziękujemy';
$bad += !$ok;
echo ($ok ? 'OK  ' : 'ŹLE '), "temat tylko do właściciela, bez dubla\n";
exit($bad ? 1 : 0);
