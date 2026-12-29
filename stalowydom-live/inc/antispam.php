<?php
/* Spam z formularza kontaktowego (WPForms, /kontakt/): punkty za treść i „[SPAM?]” w temacie maila.
   Nic nie jest kasowane ani blokowane, nadawca widzi zwykłe potwierdzenie, bez captchy.
   Zabezpieczenia WPForms (ukryte pole, token) działają jak dotąd. */

if (!defined('ABSPATH')) exit;

define('SDL_SPAM_PROG', 3);

/* $fields: surowe pola WPForms (1 = imię i nazwisko, 2 = e-mail, 3 = treść, 4 = telefon; 5 to ukryte pole-pułapka).
   $sekundy: czas wypełniania, null = brak. */
function sdl_spam_score(array $fields, $sekundy) {
    $flat = function ($v) { return trim(implode(' ', array_filter((array) $v, 'is_scalar'))); };
    $name  = $flat($fields[1] ?? '');
    $body  = $flat($fields[3] ?? '');
    $phone = $flat($fields[4] ?? '');
    $all   = $name . ' ' . $body . ' ' . $phone;

    $link     = '~(https?://|www\.)\S|(?<![@\w.-])[a-z0-9-]+(\.[a-z0-9-]+)*\.(com|net|org|info|biz|ru|xyz|top|site|online|ph|me|ly|io)/~i';
    $skracacz = '~(?<![@\w.-])(telegra\.ph|t\.me|bit\.ly|tinyurl\.com|cutt\.ly|goo\.su|is\.gd|rb\.gy|clck\.ru|t\.co)/~i';
    $frazy    = '~earn(ing)?\s+\$|\$\s?\d[\d,. ]*\s*(per|a|every)\s+(day|week|month)|per month\b|make money|passive income|crypto|bitcoin|forex|casino|viagra|backlinks?|seo (services?|agency)|first page of google|rank your (web)?site|click here|kasyno|kryptowalut|zarabia(j|ć) (online|w domu)|szybk(a|ą) pożyczk~iu';

    $pkt = 0;
    if (preg_match($link, $all))     $pkt += $phone === '' ? 2 : 1;
    if (preg_match($skracacz, $all)) $pkt += 3;
    if (preg_match($link, $name))    $pkt += 3;
    if (preg_match($frazy, $all))    $pkt += 2;
    if ($sekundy === null || $sekundy < 8) $pkt += 1;
    return $pkt;
}

/* Ocena przed wysłaniem maili; e-mail nadawcy zapamiętujemy, żeby nie oznaczać wiadomości do niego. */
add_action('wpforms_process_before', function ($entry, $form_data = []) {
    $czas = isset($entry['time_token']) ? (int) $entry['time_token'] : 0;
    $fields = (array) ($entry['fields'] ?? []);
    $GLOBALS['sdl_spam'] = null;
    if (sdl_spam_score($fields, $czas > 0 ? time() - $czas : null) >= SDL_SPAM_PROG) {
        $email = $fields[2] ?? '';
        $GLOBALS['sdl_spam'] = is_string($email) ? strtolower(trim($email)) : '';
    }
}, 10, 2);

function sdl_spam_temat($mail, $to_key) {
    if (!isset($GLOBALS['sdl_spam']) || !is_array($mail)) return $mail;
    $to = strtolower(implode(',', (array) ($mail[$to_key] ?? '')));
    if ($GLOBALS['sdl_spam'] !== '' && strpos($to, $GLOBALS['sdl_spam']) !== false) return $mail;
    $temat = (string) ($mail['subject'] ?? '');
    if (strpos($temat, '[SPAM?]') !== 0) $mail['subject'] = '[SPAM?] ' . $temat;
    return $mail;
}

add_filter('wpforms_entry_email_atts', function ($email) { return sdl_spam_temat($email, 'address'); }, 20);
add_filter('wp_mail', function ($args) { return sdl_spam_temat($args, 'to'); }, 20);
