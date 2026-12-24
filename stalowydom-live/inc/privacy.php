<?php
/* Prywatność: przed zgodą przeglądarka gościa nie łączy się z YouTube, Google Fonts ani Google Analytics.
   Filmy → miniatura z naszego serwera, odtwarzacz (youtube-nocookie.com) dopiero po kliknięciu.
   Czcionki → kopia w uploads/sdl-cache. gtag.js → dopiero po zgodzie „statystyczne” w Complianz.
   Do tego klauzula informacyjna pod formularzem kontaktowym. */
if (!defined('ABSPATH')) exit;

/* katalog na kopie czcionek i miniatur: [ścieżka, adres] */
function sdl_cache_dir() {
    $u = wp_upload_dir(null, false);
    $dir = $u['basedir'] . '/sdl-cache';
    if (!is_dir($dir)) wp_mkdir_p($dir);
    return [$dir, set_url_scheme($u['baseurl'], 'https') . '/sdl-cache'];
}

/* pobiera plik raz, po stronie serwera; po błędzie ponawia najwcześniej za 10 minut */
function sdl_cache_fetch($url, $name, $ua = '') {
    [$dir, $base] = sdl_cache_dir();
    $file = "$dir/$name";
    if (is_file($file)) return "$base/$name";
    $fail = 'sdl_cache_fail_' . md5($url);
    if (get_transient($fail)) return '';
    $res = wp_remote_get($url, ['timeout' => 5, 'user-agent' => $ua ?: 'WordPress']);
    $body = is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200 ? '' : wp_remote_retrieve_body($res);
    if ($body === '' || file_put_contents("$file.tmp", $body) === false || !rename("$file.tmp", $file)) {
        set_transient($fail, 1, 10 * MINUTE_IN_SECONDS);
        return '';
    }
    return "$base/$name";
}

/* arkusz Google Fonts → nasz arkusz z plikami woff2 u nas (tylko alfabet łaciński); '' gdy się nie udało */
function sdl_local_font_css($url) {
    [$dir, $base] = sdl_cache_dir();
    $name = 'font-' . md5($url) . '.css';
    if (is_file("$dir/$name")) return "$base/$name";
    $ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36';
    $raw = sdl_cache_fetch($url, 'src-' . md5($url) . '.css', $ua);
    if ($raw === '') return '';
    $css = file_get_contents("$dir/src-" . md5($url) . '.css');
    if (!preg_match_all('~/\*\s*([a-z0-9-]+)\s*\*/\s*(@font-face\s*\{[^}]*\})~', $css, $m, PREG_SET_ORDER)) return '';
    $out = '';
    foreach ($m as $b) {
        if ($b[1] !== 'latin' && $b[1] !== 'latin-ext') continue;
        if (!preg_match('~url\((https://fonts\.gstatic\.com/[^)\s]+\.woff2)\)~', $b[2], $f)) return '';
        $font = md5($f[1]) . '.woff2';
        if (sdl_cache_fetch($f[1], $font) === '') return '';
        $out .= str_replace($f[1], $font, $b[2]) . "\n";
    }
    if ($out === '' || file_put_contents("$dir/$name", $out) === false) return '';
    return "$base/$name";
}

/* miniatura filmu z naszego serwera */
function sdl_yt_thumb($id) {
    foreach (['maxresdefault', 'hqdefault'] as $size) {
        $url = sdl_cache_fetch("https://i.ytimg.com/vi/$id/$size.jpg", "yt-$id-$size.jpg");
        if ($url !== '') return $url;
    }
    return '';
}

/* <iframe> z YouTube → miniatura z przyciskiem; bez JavaScriptu to zwykły link do filmu */
function sdl_yt_facade($m) {
    $tag = $m[0];
    $id = $m[1];
    $title = preg_match('~\btitle="([^"]*)"~', $tag, $t) ? $t[1] : 'Film na YouTube';
    $img = sdl_yt_thumb($id);
    return '<a class="sdl-yt-box" href="https://youtu.be/' . $id . '" data-yt="' . $id . '" target="_blank" rel="noopener">'
        . ($img ? '<img src="' . esc_url($img) . '" alt="' . $title . '" loading="lazy">' : '')
        . '<span class="sdl-yt-play" aria-hidden="true"></span>'
        . '<span class="sdl-yt-note">▶ ' . $title . '<small>Kliknięcie łączy z YouTube (Google)</small></span></a>';
}

/* cała strona przed wysłaniem do przeglądarki */
function sdl_privacy_html($html) {
    if (stripos($html, '</body>') === false) return $html;

    $html = preg_replace_callback(
        '~<iframe\b[^>]*?\s(?:data-src|src)=["\']https://(?:www\.)?youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{11})[^>]*>\s*</iframe>~i',
        'sdl_yt_facade', $html);

    $html = preg_replace('~<link\b[^>]*rel=["\'](?:dns-prefetch|preconnect)["\'][^>]*(?:fonts\.googleapis|fonts\.gstatic|googletagmanager)\.com[^>]*>\s*~i', '', $html);
    $html = preg_replace_callback('~<link\b[^>]*\bhref=(["\'])((?:https:)?//fonts\.googleapis\.com/css[^"\']*)\1[^>]*>~i', function ($m) {
        $url = html_entity_decode($m[2], ENT_QUOTES);
        if (strpos($url, '//') === 0) $url = "https:$url";
        $local = sdl_local_font_css($url);
        return $local === '' ? '' : str_replace($m[2], esc_url($local), $m[0]);
    }, $html);

    $ga = 0;
    $html = preg_replace_callback('~<script\b[^>]*\bsrc=(["\'])(https://www\.googletagmanager\.com/gtag/js[^"\']*)\1[^>]*>\s*</script>~i', function ($m) use (&$ga) {
        $ga++;
        return '<script type="text/plain" data-sdl-ga="' . esc_url($m[2]) . '"></script>';
    }, $html);

    $tail = '';
    if ($ga) {
        /* Complianz zapisuje zgodę w cookie cmplz_statistics=allow; sprawdzamy je teraz i po każdej zmianie */
        $tail .= '<script>(function(){function go(){if(!/(^|;\s*)cmplz_statistics=allow(;|$)/.test(document.cookie))return;'
            . 'document.querySelectorAll("script[data-sdl-ga]").forEach(function(o){var s=document.createElement("script");s.async=true;s.src=o.getAttribute("data-sdl-ga");o.replaceWith(s)})}'
            . '["cmplz_enable_category","cmplz_fire_categories","cmplz_status_change"].forEach(function(e){document.addEventListener(e,function(){setTimeout(go,50)})});go()})();</script>';
    }
    if (strpos($html, 'class="sdl-yt-box"') !== false) {
        $tail .= '<style>.sdl-yt-box{display:block;position:relative;width:100%;aspect-ratio:16/9;overflow:hidden;background:#1b232c;color:#fff}'
            . '.sdl-yt-box img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}'
            . '.sdl-yt-box iframe{position:absolute;inset:0;width:100%!important;height:100%!important;border:0}'
            . '.sdl-yt-play{position:absolute;left:50%;top:50%;width:68px;height:48px;margin:-24px 0 0 -34px;border-radius:12px;background:rgba(204,0,0,.92)}'
            . '.sdl-yt-play:after{content:"";position:absolute;left:27px;top:14px;border-style:solid;border-width:10px 0 10px 18px;border-color:transparent transparent transparent #fff}'
            . '.sdl-yt-note{position:absolute;left:0;right:0;bottom:0;padding:8px 12px;background:rgba(0,0,0,.72);font-size:14px;line-height:1.35}'
            . '.sdl-yt-note small{display:block;opacity:.85;font-size:12px}</style>'
            . '<script>document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("a.sdl-yt-box");if(!a)return;e.preventDefault();'
            . 'var d=document.createElement("div");d.className="sdl-yt-box";var f=document.createElement("iframe");'
            . 'f.src="https://www.youtube-nocookie.com/embed/"+a.getAttribute("data-yt")+"?autoplay=1&rel=0";'
            . 'f.allow="autoplay; encrypted-media; picture-in-picture; fullscreen";f.allowFullscreen=true;f.title="Film na YouTube";'
            . 'f.referrerPolicy="strict-origin-when-cross-origin";d.appendChild(f);a.replaceWith(d)});</script>';
    }
    if ($tail !== '') {
        $p = strripos($html, '</body>');
        $html = substr_replace($html, $tail, $p, 0);
    }
    return $html;
}

add_action('template_redirect', function () {
    if (is_admin() || is_feed() || isset($_GET['et_fb'])) return;
    ob_start(function ($html) {
        $out = sdl_privacy_html($html);
        return is_string($out) && $out !== '' ? $out : $html;
    });
}, 0);

/* klauzula informacyjna pod formularzem kontaktowym */
add_action('wpforms_display_submit_after', function () {
    echo '<p class="sdl-rodo" style="margin:10px 0 0;font-size:14px;line-height:1.5;color:#c9d1d9">Administratorem danych jest Krzysztof Skibicki. Dane z formularza służą do odpowiedzi na Twoją wiadomość. '
        . 'Szczegóły i Twoje prawa: <a href="/polityka-prywatnosci/">Polityka prywatności</a>.</p>';
});
