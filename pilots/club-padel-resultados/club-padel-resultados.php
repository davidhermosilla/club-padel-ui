<?php
/**
 * Plugin Name: Club Pádel - Piloto resultados
 * Description: Consulta aislada de resultados con la sesión de WordPress y JWT solo en el servidor.
 * Version: 0.3.0
 * Requires PHP: 7.4
 */
defined('ABSPATH') || exit;
final class Club_Padel_Resultados_Pilot {
    const NS = 'club-padel-pilot/v1';
    const GLOBAL_NS = 'club-padel/v1';
    const SHORTCODE = 'club_padel_resultados_pilot';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'routes'));
        add_action('template_redirect', array(__CLASS__, 'no_page_cache'));
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'shortcode'));
        add_action('rest_api_init', array(__CLASS__, 'global_routes'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'global_client'));
        add_action('wp_ajax_cp_api_session', array(__CLASS__, 'global_session'));
        add_action('wp_ajax_nopriv_cp_api_session', array(__CLASS__, 'global_session'));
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

    // Global gateway: named read operations only. No path, verb or identity supplied by the browser.
    public static function global_routes() {
        $public = array('ligas','divisiones','resultados','clasificacion','puntos-jugadores','puntos-parejas');
        foreach (array_merge($public, array('mis-reservas')) as $route) {
            $args = array(
                'methods' => WP_REST_Server::READABLE,
                'permission_callback' => $route === 'mis-reservas' ? array(__CLASS__, 'global_member_allowed') : '__return_true',
                'callback' => function ($request) use ($route) { return self::global_read($route, $request); }
            );
            if (in_array($route, array('resultados','clasificacion'), true)) {
                $args['args'] = array('liga_id' => array('required'=>true,
                    'validate_callback'=>function ($v) { return self::id($v)!==false; }));
            }
            register_rest_route(self::GLOBAL_NS,'/'.$route,$args);
        }
    }

    public static function global_member_allowed() {
        return is_user_logged_in() && current_user_can('read');
    }

    public static function global_session() {
        nocache_headers();
        if (!self::global_member_allowed()) {
            wp_send_json_error(array('message'=>'Inicia sesión en WordPress.'),401);
        }
        wp_send_json_success(array('nonce'=>wp_create_nonce('wp_rest')));
    }

    public static function global_client() {
        // This is static, cache-safe configuration. The user-specific nonce is retrieved only when a protected action is invoked.
        wp_enqueue_script('cp-global-api', plugins_url('club-api.js', __FILE__), array(), '0.3.0', false);
        $routes = array();
        foreach (array('ligas','divisiones','resultados','clasificacion','puntos-jugadores','puntos-parejas','mis-reservas') as $route) {
            $routes[$route] = rest_url(self::GLOBAL_NS.'/'.$route);
        }
        wp_add_inline_script('cp-global-api','window.clubPadelApiConfig = '.wp_json_encode(array(
            'routes'=>$routes,'session'=>admin_url('admin-ajax.php')
        ), JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).';','before');
    }

    private static function clean_name($v) {
        return is_string($v) ? $v : '';
    }
    private static function numeric($v, $default = null) {
        return is_numeric($v) ? 0 + $v : $default;
    }
    private static function display_pair($v) {
        return array('jugador1'=>array('nombre'=>self::clean_name($v['jugador1']['nombre']??null)),
                     'jugador2'=>array('nombre'=>self::clean_name($v['jugador2']['nombre']??null)));
    }
    private static function global_project($route,$rows) {
        if (in_array($route,array('ligas','divisiones','resultados'),true)) return self::project($route,$rows);
        $out=array();
        foreach($rows as $r) {
            if(!is_array($r)) return self::error();
            if($route==='clasificacion') {
                $d=array('division'=>array('nombre'=>self::clean_name($r['division']['nombre']??null)),
                    'divisionId'=>self::id($r['divisionId']??$r['division']['id']??null)?:null,
                    'pareja'=>self::display_pair(is_array($r['pareja']??null)?$r['pareja']:array()));
                foreach(array('posicion','partidosJugados','partidosGanados','partidosPerdidos','noJugados','diferenciaSets','diferenciaJuegos','puntos') as $k)
                    $d[$k]=self::numeric($r[$k]??null);
            } elseif($route==='puntos-jugadores') {
                $d=array('nombre'=>self::clean_name($r['nombre']??null),'puntos'=>self::numeric($r['puntos']??null),
                    'divisionId'=>self::id($r['divisionId']??null)?:null);
            } elseif($route==='puntos-parejas') {
                $d=self::display_pair($r);
                $d['puntosJugador1']=self::numeric($r['puntosJugador1']??null);
                $d['puntosJugador2']=self::numeric($r['puntosJugador2']??null);
                $d['divisionId']=self::id($r['divisionId']??null)?:null;
            } elseif($route==='mis-reservas') {
                // Return only data displayed for the authenticated requester; never class participant identities.
                $d=array();
                foreach(array('fechaHoraCreacion','fechaReserva','horaInicio','horaFin','pistaNombre','concepto') as $k)
                    $d[$k]=self::clean_name($r[$k]??null);
                $d['pista']=is_array($r['pista']??null)?array('nombre'=>self::clean_name($r['pista']['nombre']??null)):
                    self::clean_name($r['pista']??null);
                $d['usuario']=array('username'=>self::clean_name($r['usuario']['username']??$r['username']??null),
                    'rol'=>array('nombre'=>self::clean_name($r['usuario']['rol']['nombre']??$r['user']['rol']['nombre']??$r['rol']['nombre']??$r['rolName']??$r['userRol']??$r['usuarioRol']??null)));
                $d['claseId']=self::id($r['claseId']??null)?:null;
                $d['clase']=isset($r['clase'])?array('jugadores'=>is_array($r['clase']['jugadores']??null)?
                    array_fill(0,min(4,count($r['clase']['jugadores'])),null):array()):null;
            } else return self::error('cp_results_invalid_route',404);
            $out[]=$d;
        }
        return $out;
    }

    public static function global_read($route,$request) {
        if ($route==='ligas'||$route==='divisiones') $path='/'.$route;
        elseif($route==='resultados'||$route==='clasificacion') {
            $id=self::id($request->get_param('liga_id'));
            if($id===false)return self::error('cp_results_invalid_league',400);
            $path=$route==='resultados'?'/resultados/liga/'.$id:'/clasificaciones?ligaId='.$id;
        } elseif($route==='puntos-jugadores') $path='/jugadores';
        elseif($route==='puntos-parejas') $path='/parejas';
        elseif($route==='mis-reservas') {
            if(!self::global_member_allowed())return self::error('cp_results_forbidden',403);
            $user=wp_get_current_user();
            if(empty($user->user_login))return self::error('cp_results_forbidden',403);
            $path='/reservas/usuario/'.rawurlencode($user->user_login);
        } else return self::error('cp_results_invalid_route',404);
        $rows=self::get($path);
        if(is_wp_error($rows))return $rows;
        if($route==='mis-reservas') {
            // Fail closed on any inconsistent upstream owner: do not disclose reservations of a different account.
            foreach($rows as $record) {
                $owner=$record['usuario']['username']??$record['username']??null;
                if(!is_string($owner)||strcasecmp($owner,$user->user_login)!==0)return self::error();
            }
        }
        $data=self::global_project($route,$rows);
        if(is_wp_error($data))return $data;
        $response=rest_ensure_response($data);
        $response->header('Cache-Control','private, no-store, max-age=0');
        return $response;
    }

    public static function shortcode() {
        if (!self::allowed()) {
            return '<p>Esta página de pruebas requiere una sesión de WordPress con permiso.</p>';
        }
        if (!defined('DONOTCACHEPAGE')) define('DONOTCACHEPAGE', true);
        // Self-contained table: no jQuery/DataTables dependency, no collisions with the theme.
        wp_enqueue_script('cp-results-pilot', plugins_url('resultados.js', __FILE__), array(), '0.2.0', true);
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
