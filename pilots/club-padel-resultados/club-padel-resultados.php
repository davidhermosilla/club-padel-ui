<?php
/**
 * Plugin Name: Club Pádel - Piloto resultados
 * Description: Consulta aislada de resultados con la sesión de WordPress y JWT solo en el servidor.
 * Version: 0.1.0
 * Requires PHP: 7.4
 */
defined('ABSPATH') || exit;
final class Club_Padel_Resultados_Pilot {
    const NS = 'club-padel-pilot/v1';
    const SHORTCODE = 'club_padel_resultados_pilot';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('template_redirect', array(__CLASS__, 'no_page_cache'));
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'shortcode'));
    }

    public static function no_page_cache() {
        $post = get_queried_object();
        if (is_singular() && $post instanceof WP_Post && has_shortcode($post->post_content, self::SHORTCODE)) {
            if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
            nocache_headers();
        }
    }

    // For staging the default is administrators only. Set the capability to the approved member policy.
    public static function allowed() {
        $cap = defined('CP_RESULTS_WP_CAPABILITY') ? CP_RESULTS_WP_CAPABILITY : 'manage_options';
        return is_user_logged_in() && !empty($cap) && current_user_can($cap);
    }

    public static function routes() {
        foreach (array('ligas', 'divisiones', 'resultados') as $route) {
            $args = array(
                'methods' => WP_REST_Server::READABLE,
                'permission_callback' => array(__CLASS__, 'allowed'),
                'callback' => function ($request) use ($route) { return self::read($route, $request); }
            );
            if ($route === 'resultados') {
                $args['args'] = array('liga_id' => array(
                    'required' => true,
                    'validate_callback' => function ($v) { return self::id($v) !== false; }
                ));
            }
            register_rest_route(self::NS, '/' . $route, $args);
        }
    }

    private static function error($code = 'cp_results_upstream', $status = 502) {
        return new WP_Error($code, 'No se pudieron cargar los resultados. Inténtalo de nuevo.', array('status' => $status));
    }

    private static function config() {
        foreach (array('CP_RESULTS_API_BASE','CP_RESULTS_API_USER','CP_RESULTS_API_PASSWORD') as $key) {
            if (!defined($key) || !is_string(constant($key)) || constant($key) === '') return self::error('cp_results_not_configured', 503);
        }
        $base = rtrim(CP_RESULTS_API_BASE, '/');
        $url = wp_parse_url($base);
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host']) ||
            isset($url['user']) || isset($url['pass']) || isset($url['query']) || isset($url['fragment'])) {
            return self::error('cp_results_not_configured', 503);
        }
        return array('base' => $base, 'user' => CP_RESULTS_API_USER, 'password' => CP_RESULTS_API_PASSWORD);
    }

    private static function cache_key($conf) {
        return 'cp_res_jwt_' . hash_hmac('sha256', $conf['base'] . "\0" . $conf['user'] . "\0" . $conf['password'], wp_salt('auth'));
    }

    private static function http($conf, $path, $method, $body = null, $access = null) {
        $args = array('method' => $method, 'timeout' => 10, 'redirection' => 0,
            'headers' => array('Accept' => 'application/json'), 'sslverify' => true);
        if ($body !== null) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($body);
        }
        if ($access !== null) $args['headers']['Authorization'] = 'Bearer ' . $access;
        return wp_safe_remote_request($conf['base'] . $path, $args);
    }

    private static function parse_tokens($res, $previous = '') {
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) return self::error();
        $json = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($json)) return self::error();
        $access = $json['accessToken'] ?? $json['access_token'] ?? null;
        $refresh = $json['refreshToken'] ?? $json['refresh_token'] ?? $previous;
        if (!is_string($access) || $access === '' || !is_string($refresh) || preg_match('/[\r\n]/', $access . $refresh)) return self::error();
        return array('access' => $access, 'refresh' => $refresh);
    }

    private static function login($conf) {
        return self::parse_tokens(self::http($conf, '/auth/login', 'POST',
            array('username' => $conf['user'], 'password' => $conf['password'])));
    }

    private static function renew($conf, $tokens) {
        if (empty($tokens['refresh'])) return self::login($conf);
        $res = self::http($conf, '/auth/refresh', 'POST', array('refreshToken' => $tokens['refresh']));
        if (!is_wp_error($res) && in_array(wp_remote_retrieve_response_code($res), array(400, 401, 403), true)) {
            return self::login($conf);
        }
        return self::parse_tokens($res, $tokens['refresh']);
    }

    private static function get($path) {
        $conf = self::config();
        if (is_wp_error($conf)) return $conf;
        $key = self::cache_key($conf);
        $tokens = get_transient($key);
        if (!is_array($tokens) || empty($tokens['access'])) {
            $tokens = self::login($conf);
            if (is_wp_error($tokens)) return $tokens;
            set_transient($key, $tokens, DAY_IN_SECONDS);
        }
        $res = self::http($conf, $path, 'GET', null, $tokens['access']);
        if (!is_wp_error($res) && wp_remote_retrieve_response_code($res) === 401) {
            $tokens = self::renew($conf, $tokens);
            if (is_wp_error($tokens)) { delete_transient($key); return $tokens; }
            set_transient($key, $tokens, DAY_IN_SECONDS);
            $res = self::http($conf, $path, 'GET', null, $tokens['access']);
        }
        if (is_wp_error($res) || wp_remote_retrieve_response_code($res) !== 200) return self::error();
        $rows = json_decode(wp_remote_retrieve_body($res), true);
        if (!is_array($rows) || array_values($rows) !== $rows) return self::error();
        return $rows;
    }

    private static function id($value) {
        if (!is_string($value) && !is_int($value)) return false;
        return filter_var($value, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
    }

    // Only the fields already displayed by the HTML may cross the WordPress boundary.
    private static function project($route, $rows) {
        $out = array();
        foreach ($rows as $row) {
            if (!is_array($row)) return self::error();
            if ($route !== 'resultados') {
                $id = self::id($row['id'] ?? null);
                if ($id === false || !is_string($row['nombre'] ?? null)) return self::error();
                $item = array('id' => $id, 'nombre' => $row['nombre']);
                if ($route === 'ligas') $item['current'] = filter_var($row['current'] ?? false, FILTER_VALIDATE_BOOLEAN);
            } else {
                $id = self::id($row['division']['id'] ?? null);
                if ($id === false) return self::error();
                $item = array('division' => array('id' => $id));
                foreach (array('pareja1', 'pareja2') as $p) {
                    foreach (array('jugador1', 'jugador2') as $j) {
                        $name = $row[$p][$j]['nombre'] ?? null;
                        if (!is_string($name)) return self::error();
                        $item[$p][$j] = array('nombre' => $name);
                    }
                }
                foreach (array('set1P1','set1P2','set2P1','set2P2','set3P1','set3P2') as $score) {
                    $v = $row[$score] ?? null;
                    if ($v === null) {
                        if (strpos($score, 'set3') !== 0) return self::error();
                        $item[$score] = null;
                    } else {
                        $n = filter_var($v, FILTER_VALIDATE_INT, array('options' => array('min_range' => 0)));
                        if ($n === false) return self::error();
                        $item[$score] = $n;
                    }
                }
            }
            $out[] = $item;
        }
        return $out;
    }

    public static function read($route, $request) {
        if (!self::allowed()) return self::error('cp_results_forbidden', 403);
        if ($route === 'ligas' || $route === 'divisiones') {
            $path = '/' . $route;
        } elseif ($route === 'resultados') {
            $id = self::id($request->get_param('liga_id'));
            if ($id === false) return self::error('cp_results_invalid_league', 400);
            $path = '/resultados/liga/' . $id;
        } else {
            return self::error('cp_results_invalid_route', 404);
        }
        $rows = self::get($path);
        if (is_wp_error($rows)) return $rows;
        $data = self::project($route, $rows);
        if (is_wp_error($data)) return $data;
        $response = rest_ensure_response($data);
        $response->header('Cache-Control', 'private, no-store, max-age=0');
        return $response;
    }

    public static function shortcode() {
        if (!self::allowed()) {
            return '<p>Esta página de pruebas requiere una sesión de WordPress con permiso.</p>';
        }
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        // Same DataTables versions as the existing results page; use the WordPress jQuery instance.
        wp_enqueue_style('cp-results-dt', 'https://cdn.datatables.net/1.13.8/css/jquery.dataTables.min.css', array(), '1.13.8');
        wp_enqueue_style('cp-results-dtr', 'https://cdn.datatables.net/responsive/2.5.0/css/responsive.dataTables.min.css', array('cp-results-dt'), '2.5.0');
        wp_enqueue_script('cp-results-dt', 'https://cdn.datatables.net/1.13.8/js/jquery.dataTables.min.js', array('jquery'), '1.13.8', true);
        wp_enqueue_script('cp-results-dtr', 'https://cdn.datatables.net/responsive/2.5.0/js/dataTables.responsive.min.js', array('cp-results-dt'), '2.5.0', true);
        wp_enqueue_script('cp-results-pilot', plugins_url('resultados.js', __FILE__), array('cp-results-dtr'), '0.1.0', true);
        wp_add_inline_script('cp-results-pilot', 'window.clubPadelResultsPilot = ' . wp_json_encode(array(
            'ligas' => rest_url(self::NS . '/ligas'),
            'divisiones' => rest_url(self::NS . '/divisiones'),
            'resultados' => rest_url(self::NS . '/resultados'),
            'nonce' => wp_create_nonce('wp_rest')
        ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';', 'before');
        return file_get_contents(__DIR__ . '/resultados.html');
    }
}
Club_Padel_Resultados_Pilot::boot();
