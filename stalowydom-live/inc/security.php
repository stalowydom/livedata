<?php
/* Bezpieczeństwo logowania: xmlrpc.php wyłączony, nazwa konta nie jest pokazywana na stronie.
   REST z hasłem aplikacji i /sdl/v1/push działają bez zmian.
   Lista użytkowników przez REST jest już chroniona przez wtyczkę zabezpieczającą. */
if (!defined('ABSPATH')) exit;

/* publiczna nazwa autora zamiast nazwy konta */
define('SDL_AUTHOR', 'StalowyDOM');

/* xmlrpc.php: nic na stronie z niego nie korzysta (Home Assistant i publikacja idą przez REST) */
if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('XML-RPC wyłączone.');
}
add_filter('wp_headers', function ($h) { unset($h['X-Pingback']); return $h; });

/* archiwum autora (/author/nazwa/, ?author=1) – przed redirect_canonical, który zdradza nazwę w adresie */
add_action('template_redirect', function () {
    if (is_author()) { wp_safe_redirect(home_url('/'), 301); exit; }
}, 0);

/* autor w treści, kanale RSS i danych strukturalnych (poza panelem) */
function sdl_author_name($v) { return is_admin() ? $v : SDL_AUTHOR; }
add_filter('the_author', 'sdl_author_name', 99);
add_filter('get_the_author_display_name', 'sdl_author_name', 99);
add_filter('author_link', function ($url) { return is_admin() ? $url : home_url('/'); }, 99);

/* podgląd osadzania (oEmbed) podaje nazwę i adres autora */
add_filter('oembed_response_data', function ($data) {
    unset($data['author_name'], $data['author_url']);
    return $data;
}, 99);

/* Rank Math: osoba-autor w JSON-LD (nazwa konta i skrót adresu e-mail w awatarze) */
function sdl_scrub_person($node) {
    if (!is_array($node)) return $node;
    if (($node['@type'] ?? '') === 'Person') {
        return ['@type' => 'Person', '@id' => $node['@id'] ?? home_url('/#autor'), 'name' => SDL_AUTHOR];
    }
    if (isset($node['author']['name'])) $node['author']['name'] = SDL_AUTHOR;
    return array_map('sdl_scrub_person', $node);
}
add_filter('rank_math/json_ld', 'sdl_scrub_person', 999);

/* sitemapa użytkowników WordPressa */
add_filter('wp_sitemaps_add_provider', function ($p, $name) { return $name === 'users' ? false : $p; }, 10, 2);
