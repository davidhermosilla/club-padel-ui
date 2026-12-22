<?php
/**
 * Plugin Name: Club Pádel Plugin
 * Description: Pasarela segura entre WordPress y la API del Club Pádel Andújar.
 * Version: 0.5.0
 * Requires PHP: 7.4
 */
defined('ABSPATH') || exit;
final class Club_Padel_Plugin {
    const GLOBAL_NS = 'club-padel/v1';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'global_routes'));
        add_action('rest_api_init', array(__CLASS__, 'admin_routes'));
        add_action('wp_enqueue_scripts', array(__CLASS__, 'global_client'));
        add_action('wp_ajax_cp_api_session', array(__CLASS__, 'global_session'));
        add_action('wp_ajax_nopriv_cp_api_session', array(__CLASS__, 'global_session'));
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

    private static function get($path, $expect_object = false) {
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
        if (!is_array($rows) || ($expect_object ? array_values($rows) === $rows : array_values($rows) !== $rows)) return self::error();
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

    // Global gateway: named read operations only. No path, verb or identity supplied by the browser.
    public static function global_routes() {
        $public = array('ligas','divisiones','resultados','clasificacion','puntos-jugadores','puntos-parejas');
        foreach (array_merge($public, array('mis-reservas','buscar-reserva','informe-fechas')) as $route) {
            $args = array(
                'methods' => WP_REST_Server::READABLE,
                'permission_callback' => $route === 'mis-reservas' ? array(__CLASS__, 'global_member_allowed') : (in_array($route,array('buscar-reserva','informe-fechas'),true) ? function () use ($route) { return self::global_private_allowed($route); } : '__return_true'),
                'callback' => function ($request) use ($route) { return self::global_read($route, $request); }
            );
            if (in_array($route, array('resultados','clasificacion'), true)) {
                $args['args'] = array('liga_id' => array('required'=>true,
                    'validate_callback'=>function ($v) { return self::id($v)!==false; }));
            }
            if (in_array($route,array('buscar-reserva','informe-fechas'),true)) $args['args']=array(
                'fecha'=>array('required'=>true,'validate_callback'=>function($d){return self::date_arg($d)!==false;})
            );
            register_rest_route(self::GLOBAL_NS,'/'.$route,$args);
        }
    }

    public static function global_member_allowed() {
        return is_user_logged_in() && current_user_can('read');
    }

    private static function global_private_allowed($route) {
        // IDs verified on the existing WordPress private pages; fail closed if privacy changes.
        $id = $route==='buscar-reserva' ? 3732 : ($route==='informe-fechas' ? 2012 : 0);
        return $id && self::global_member_allowed() && get_post_type($id)==='page' &&
            get_post_status($id)==='private' && current_user_can('read_post',$id) && self::management_allowed('club');
    }

    private static function date_arg($value) {
        if(!is_string($value)||!preg_match('~^(\\d{2})/(\\d{2})/(\\d{4})$~D',$value,$m))return false;
        return checkdate((int)$m[2],(int)$m[1],(int)$m[3])?$value:false;
    }

    public static function global_session() {
        nocache_headers();
        if (!is_user_logged_in()) {
            wp_send_json_error(array('message'=>'Inicia sesión en WordPress.'),401);
        }
        wp_send_json_success(array('nonce'=>wp_create_nonce('wp_rest')));
    }

    public static function global_client() {
        // This is static, cache-safe configuration. The user-specific nonce is retrieved only when a protected action is invoked.
        wp_enqueue_script('cp-global-api', plugins_url('club-api.js', __FILE__), array(), '0.5.0', false);
        $routes = array();
        foreach (array('ligas','divisiones','resultados','clasificacion','puntos-jugadores','puntos-parejas','mis-reservas','buscar-reserva','informe-fechas') as $route) {
            $routes[$route] = rest_url(self::GLOBAL_NS.'/'.$route);
        }
        wp_add_inline_script('cp-global-api','window.clubPadelApiConfig = '.wp_json_encode(array(
            'routes'=>$routes,'session'=>admin_url('admin-ajax.php'),'management'=>rest_url(self::GLOBAL_NS.'/gestion')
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
        if($route==='informe-fechas') {
            $out=array();
            foreach(array('totalPagosContado','totalPagosTarjeta','totalGastos','totalPistasPagosContado','totalPistasPagosTarjeta',
                'totalTiendaPagosContado','totalTiendaPagosTarjeta','totalBarPagosContado','totalBarPagosTarjeta') as $key) {
                if(!is_numeric($rows[$key]??null))return self::error();
                $out[$key]=0+$rows[$key];
            }
            foreach(array('pagos','gastos') as $type){
                if(!is_array($rows[$type]??null)||array_values($rows[$type])!==$rows[$type])return self::error();
                $out[$type]=array();
                foreach($rows[$type] as $entry) {
                    if(!is_array($entry)||!is_numeric($entry['cantidad']??null))return self::error();
                    $n=array('id'=>self::id($entry['id']??null)?:null,'detalle'=>self::clean_name($entry['detalle']??null),'cantidad'=>0+$entry['cantidad']);
                    foreach($type==='pagos'?array('metodoPago','fechaPago'):array('metodo','fechaGasto') as $key)$n[$key]=self::clean_name($entry[$key]??null);
                    $out[$type][]=$n;
                }
            }
            return $out;
        }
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
            } elseif($route==='buscar-reserva') {
                $d=array();
                foreach(array('fechaHoraCreacion','fechaReserva','horaInicio','horaFin','pistaNombre','concepto') as $k)$d[$k]=self::clean_name($r[$k]??null);
                $d['pista']=is_array($r['pista']??null)?array('nombre'=>self::clean_name($r['pista']['nombre']??null)):self::clean_name($r['pista']??null);
                $d['usuario']=array('username'=>self::clean_name($r['usuario']['username']??$r['userName']??null));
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
        } elseif(in_array($route,array('buscar-reserva','informe-fechas'),true)) {
            $date=self::date_arg($request->get_param('fecha'));
            if($date===false)return self::error('cp_results_invalid_date',400);
            if(!self::global_private_allowed($route))return self::error('cp_results_forbidden',403);
            $path=($route==='buscar-reserva'?'/reservas/buscar':'/informes/buscar').'?fecha='.rawurlencode($date);
        } else return self::error('cp_results_invalid_route',404);
        $rows=self::get($path,$route==='informe-fechas');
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

    // WordPress roles authorize web management; the API role independently defines the member's sporting privileges.
    private static function management_allowed($scope) {
        if (!self::global_member_allowed() || !in_array($scope, array('league','club'), true)) return false;
        $wp = wp_get_current_user();
        if (empty($wp->user_login)) return false;
        $roles = (array) ($wp->roles ?? array());
        $approved = in_array('administrator', $roles, true)
            || ($scope === 'league' && in_array('gestor_liga', $roles, true));
        if (!$approved) return false;
        // Preserve the synchronized identity requirement without promoting or inspecting the sporting role.
        $actor = self::get('/usuarios/buscar?username=' . rawurlencode($wp->user_login), true);
        return !is_wp_error($actor) && is_string($actor['username'] ?? null)
            && strcasecmp($actor['username'], $wp->user_login) === 0;
    }

    // One fixed spec per named operation. The browser never supplies an upstream path or method.
    private static function admin_specs() {
        return array(
            'ligas-listar'=>array('GET','/ligas','ligas'),
            'divisiones-listar'=>array('GET','/divisiones','divisiones'),
            'jugadores-listar'=>array('GET','/jugadores','jugadores'),
            'parejas-listar'=>array('GET','/parejas','parejas'),
            'clasificacion-listar'=>array('GET','/clasificaciones','clasificaciones','liga_id'),
            'resultados-listar'=>array('GET','/resultados/liga','resultados','liga_id'),
            'liga-crear'=>array('POST','/ligas','liga'),
            'liga-editar'=>array('PUT','/ligas','liga','id'),
            'liga-eliminar'=>array('DELETE','/ligas',null,'id'),
            'division-crear'=>array('POST','/divisiones','nombre'),
            'division-editar'=>array('PUT','/divisiones','nombre','id'),
            'division-eliminar'=>array('DELETE','/divisiones',null,'id'),
            'jugador-crear'=>array('POST','/jugadores','nombre'),
            'jugador-editar'=>array('PUT','/jugadores','nombre','id'),
            'jugador-eliminar'=>array('DELETE','/jugadores',null,'id'),
            'pareja-crear'=>array('POST','/parejas','pareja'),
            'pareja-editar'=>array('PUT','/parejas','pareja','id'),
            'pareja-eliminar'=>array('DELETE','/parejas',null,'id'),
            'clasificacion-editar'=>array('PUT','/clasificaciones','clasificacion','id'),
            'liga-pareja-eliminar'=>array('DELETE','/ligas',null,'liga_pareja'),
            'resultado-eliminar'=>array('DELETE','/resultados',null,'id'),
            'pistas-listar'=>array('GET','/pistas','pistas',null,'club'),
            'pista-crear'=>array('POST','/pistas','pista',null,'club'),
            'pista-editar'=>array('PUT','/pistas','pista','id','club'),
            'pista-eliminar'=>array('DELETE','/pistas',null,'id','club'),
            'dias-listar'=>array('GET','/dias-extraordinarios','dias',null,'club'),
            'dia-crear'=>array('POST','/dias-extraordinarios','dia',null,'club'),
            'dia-editar'=>array('PUT','/dias-extraordinarios','dia','id','club'),
            'dia-eliminar'=>array('DELETE','/dias-extraordinarios',null,'id','club'),
            'usuarios-listar'=>array('GET','/usuarios','usuarios',null,'club'),
            'usuario-crear'=>array('POST','/usuarios','usuario',null,'club'),
            'usuario-editar'=>array('PUT','/usuarios','usuario','id','club'),
            'usuario-eliminar'=>array('DELETE','/usuarios',null,'id','club'),
            'roles-listar'=>array('GET','/roles','roles',null,'club'),
            'rol-crear'=>array('POST','/roles','rol',null,'club'),
            'rol-eliminar'=>array('DELETE','/roles',null,'id','club'),
            'cuotas-listar'=>array('GET','/usuarios/buscar-por-roles','cuotas-usuarios','roles','club'),
            'cuota-pagar'=>array('PUT','/usuarios','cuota','user_cuota','club'),
            'cuota-eliminar'=>array('DELETE','/usuarios',null,'user_cuota','club')
        );
    }

    public static function admin_routes() {
        foreach(self::admin_specs() as $op=>$spec) {
            register_rest_route(self::GLOBAL_NS,'/gestion/'.$op,array(
                'methods'=>$spec[0],
                // Run the WordPress role and synchronized identity check before any read or mutation.
                'permission_callback'=>function(){return is_user_logged_in();},
                'callback'=>function($request)use($op){return self::admin_dispatch($op,$request);}
            ));
        }
    }

    private static function admin_invalid($status=400) {
        return new WP_Error('cp_admin_invalid','Operación de gestión no permitida o parámetros no válidos.',array('status'=>$status));
    }

    private static function club_text($value,$limit=200,$required=true) {
        if(!is_string($value)||strlen($value)>$limit||preg_match('/[\x00-\x1F\x7F]/',$value))return false;
        $value=trim($value);
        return $required&&$value===''?false:$value;
    }

    private static function club_nonnegative_int($value) {
        if(!is_string($value)&&!is_int($value))return false;
        return filter_var($value,FILTER_VALIDATE_INT,array('options'=>array('min_range'=>0,'max_range'=>2147483647)));
    }

    private static function club_amount($value) {
        if(!is_numeric($value)||!is_finite((float)$value)||(float)$value<0||(float)$value>1000000)return false;
        return round((float)$value,2);
    }

    private static function club_body($kind,$body) {
        if(!is_array($body))return self::admin_invalid();
        $out=array();
        if($kind==='pista'){
            $allowed=array('nombre','ubicacion','orden');
            $nombre=self::club_text($body['nombre']??null);
            $orden=self::club_nonnegative_int($body['orden']??null);
            $ubicacion=$body['ubicacion']??null;
            if($nombre===false||$orden===false||!in_array($ubicacion,array('INTERNA','EXTERNA'),true))return self::admin_invalid();
            $out=array('nombre'=>$nombre,'ubicacion'=>$ubicacion,'orden'=>$orden);
        }elseif($kind==='dia'){
            $allowed=array('fecha','descripcion');
            $fecha=self::date_arg($body['fecha']??null);
            $descripcion=self::club_text($body['descripcion']??'',500,false);
            if($fecha===false||$descripcion===false)return self::admin_invalid();
            $out=array('fecha'=>$fecha,'descripcion'=>$descripcion);
        }elseif($kind==='usuario'){
            $allowed=array('username','rolId');
            $username=self::club_text($body['username']??null,100);
            $rolId=self::id($body['rolId']??null);
            if($username===false||$rolId===false)return self::admin_invalid();
            $out=array('username'=>$username,'rolId'=>$rolId);
        }elseif($kind==='rol'){
            $allowed=array('nombre','diasAntelacion','cuotaMensual');
            $nombre=self::club_text($body['nombre']??null,100);
            $dias=self::club_nonnegative_int($body['diasAntelacion']??null);
            $cuota=self::club_nonnegative_int($body['cuotaMensual']??null);
            if($nombre===false||$dias===false||$cuota===false||strpos($nombre,',')!==false)return self::admin_invalid();
            $out=array('nombre'=>$nombre,'diasAntelacion'=>$dias,'cuotaMensual'=>$cuota);
        }elseif($kind==='cuota'){
            $allowed=array('cantidad','detalle','metodoPago','fechaPago','mesPagoCuota');
            $cantidad=self::club_amount($body['cantidad']??null);
            $detalle=self::club_text($body['detalle']??'',500,false);
            $metodo=$body['metodoPago']??null;
            $fecha=self::date_arg($body['fechaPago']??null);
            $mes=$body['mesPagoCuota']??null;
            if($cantidad===false||$detalle===false||$fecha===false||!in_array($metodo,array('CONTADO','TARJETA'),true)||
                !is_string($mes)||!preg_match('~^(0[1-9]|1[0-2])/\d{4}$~D',$mes))return self::admin_invalid();
            $out=array('cantidad'=>$cantidad,'detalle'=>$detalle,'metodoPago'=>$metodo,'fechaPago'=>$fecha,'mesPagoCuota'=>$mes);
        }else return self::admin_invalid();
        if(array_diff(array_keys($body),$allowed))return self::admin_invalid();
        return $out;
    }

    private static function club_projection($kind,$rows) {
        $out=array();
        foreach($rows as $r){
            if(!is_array($r))return self::error();
            if($kind==='pistas') {
                $d=array('id'=>self::id($r['id']??null)?:null,'nombre'=>self::clean_name($r['nombre']??null),
                    'ubicacion'=>self::clean_name($r['ubicacion']??null),'orden'=>self::numeric($r['orden']??null));
            }elseif($kind==='dias'){
                $d=array('id'=>self::id($r['id']??null)?:null,'fecha'=>self::clean_name($r['fecha']??null),
                    'descripcion'=>self::clean_name($r['descripcion']??null));
            }elseif($kind==='roles'){
                $d=array('id'=>self::id($r['id']??null)?:null,'nombre'=>self::clean_name($r['nombre']??null),
                    'diasAntelacion'=>self::numeric($r['diasAntelacion']??null),'cuotaMensual'=>self::numeric($r['cuotaMensual']??null));
            }elseif($kind==='usuarios'||$kind==='cuotas-usuarios'){
                $d=array('userId'=>self::id($r['userId']??$r['id']??null)?:null,'username'=>self::clean_name($r['username']??null),
                    'rolId'=>self::id($r['rolId']??null)?:null,'rolName'=>self::clean_name($r['rolName']??null),
                    'cuotaMensual'=>self::numeric($r['cuotaMensual']??null));
                if($kind==='cuotas-usuarios'){
                    if(!is_array($r['cuotas']??null)||array_values($r['cuotas'])!==$r['cuotas'])return self::error();
                    $d['cuotas']=array();
                    foreach($r['cuotas'] as $c){
                        if(!is_array($c)||self::id($c['id']??null)===false)return self::error();
                        $d['cuotas'][]=array('id'=>self::id($c['id']),'metodoPago'=>self::clean_name($c['metodoPago']??null),
                            'fechaPago'=>self::clean_name($c['fechaPago']??null),'mesPagoCuota'=>self::clean_name($c['mesPagoCuota']??null));
                    }
                }
            }else return self::error();
            $out[]=$d;
        }
        return $out;
    }

    private static function club_roles_path($value){
        if(!is_string($value)||$value===''||strlen($value)>1000)return self::admin_invalid();
        $roles=explode(',',$value);
        if(count($roles)>50||count($roles)!==count(array_unique($roles)))return self::admin_invalid();
        $existing=self::get('/roles');if(is_wp_error($existing))return $existing;
        $valid=array();
        foreach($existing as $r)if(is_array($r)&&is_string($r['nombre']??null))$valid[]=$r['nombre'];
        foreach($roles as $role)if($role===''||!in_array($role,$valid,true))return self::admin_invalid();
        return '/usuarios/buscar-por-roles?roles='.implode(',',array_map('rawurlencode',$roles));
    }

    // The upstream delete service accepts a user id and a payment id independently.
    // Verify current ownership/fee/month before forwarding either mutation.
    private static function club_quota_check($userId,$body=null,$cuotaId=null){
        $user=self::get('/usuarios/'.$userId,true);
        if(is_wp_error($user)||self::id($user['userId']??null)!==$userId||!is_string($user['rolName']??null)||
            $user['rolName']===''||strpos($user['rolName'],',')!==false)return self::admin_invalid(403);
        $list=self::get('/usuarios/buscar-por-roles?roles='.rawurlencode($user['rolName']));
        if(is_wp_error($list))return $list;
        $current=null;foreach($list as $r)if(is_array($r)&&self::id($r['userId']??null)===$userId){$current=$r;break;}
        if(!is_array($current)||!is_array($current['cuotas']??null))return self::admin_invalid(403);
        if($cuotaId!==null){
            foreach($current['cuotas'] as $c)if(is_array($c)&&self::id($c['id']??null)===$cuotaId)return true;
            return self::admin_invalid(403);
        }
        $amount=self::club_amount($current['cuotaMensual']??null);
        if($amount===false||abs($amount-$body['cantidad'])>0.001)return self::admin_invalid(409);
        foreach($current['cuotas'] as $c)if(is_array($c)&&($c['mesPagoCuota']??null)===$body['mesPagoCuota'])return self::admin_invalid(409);
        return true;
    }

    private static function admin_body($kind,$body) {
        if(in_array($kind,array('pista','dia','usuario','rol','cuota'),true))return self::club_body($kind,$body);
        if(!is_array($body))return self::admin_invalid();
        $allowed=array();$out=array();
        if($kind==='nombre'||$kind==='liga'){
            $allowed=array('nombre');
            if(!is_string($body['nombre']??null)||trim($body['nombre'])===''||strlen($body['nombre'])>200)return self::admin_invalid();
            $out['nombre']=trim($body['nombre']);
            if($kind==='liga'){
                foreach(array('fechaInicio','fechaFin') as $f){
                    $allowed[]=$f;$v=$body[$f]??null;
                    if(!is_string($v)||!preg_match('~^(\\d{4})-(\\d{2})-(\\d{2})$~D',$v,$m)||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return self::admin_invalid();
                    $out[$f]=$v;
                }
                if($out['fechaInicio']>$out['fechaFin']||!is_bool($body['current']??null))return self::admin_invalid();
                $allowed[]='current';$out['current']=$body['current'];
            }
        } elseif($kind==='pareja'||$kind==='clasificacion'){
            $required=$kind==='pareja'?array('divisionId','jugador1Id','jugador2Id'):array('parejaId','divisionId','ligaId');
            foreach($required as $k){$allowed[]=$k;$id=self::id($body[$k]??null);if($id===false)return self::admin_invalid();$out[$k]=$id;}
            if($kind==='pareja'){
                if($out['jugador1Id']===$out['jugador2Id'])return self::admin_invalid();
                foreach(array('puntosJugador1','puntosJugador2') as $k){$allowed[]=$k;if(array_key_exists($k,$body)){
                    if(!is_numeric($body[$k])||!is_finite((float)$body[$k]))return self::admin_invalid();$out[$k]=0+$body[$k];
                }}
            } else {
                foreach(array('partidosJugados','partidosGanados','partidosPerdidos','noJugados','diferenciaSets','diferenciaJuegos','puntos','posicion') as $k){
                    $allowed[]=$k;$v=filter_var($body[$k]??null,FILTER_VALIDATE_INT);
                    if($v===false||(!in_array($k,array('diferenciaSets','diferenciaJuegos','puntos'),true)&&$v<0))return self::admin_invalid();
                    $out[$k]=$v;
                }
            }
        } else return self::admin_invalid();
        if(array_diff(array_keys($body),$allowed))return self::admin_invalid();
        return $out;
    }

    private static function admin_projection($kind,$rows) {
        if(in_array($kind,array('pistas','dias','roles','usuarios','cuotas-usuarios'),true))return self::club_projection($kind,$rows);
        $out=array();
        foreach($rows as $r){
            if(!is_array($r))return self::error();
            if($kind==='divisiones') {
                $d=array('id'=>self::id($r['id']??null)?:null,'nombre'=>self::clean_name($r['nombre']??null));
            } elseif($kind==='ligas') {
                $d=array('id'=>self::id($r['id']??null)?:null,'nombre'=>self::clean_name($r['nombre']??null),
                    'fechaInicio'=>self::clean_name($r['fechaInicio']??null),'fechaFin'=>self::clean_name($r['fechaFin']??null),
                    'current'=>filter_var($r['current']??false,FILTER_VALIDATE_BOOLEAN));
            } elseif($kind==='jugadores') {
                $d=array('jugadorId'=>self::id($r['jugadorId']??$r['id']??null)?:null,'nombre'=>self::clean_name($r['nombre']??null));
            } elseif($kind==='parejas') {
                $d=self::display_pair($r);
                $d['parejaId']=self::id($r['parejaId']??$r['id']??null)?:null;
                $d['divisionId']=self::id($r['divisionId']??null)?:null;
                foreach(array('jugador1','jugador2') as $j)$d[$j]['id']=self::id($r[$j]['id']??$r[$j]['jugadorId']??null)?:null;
                foreach(array('puntosJugador1','puntosJugador2') as $k)$d[$k]=self::numeric($r[$k]??null);
            } elseif($kind==='clasificaciones'){
                $one=self::global_project('clasificacion',array($r));if(is_wp_error($one))return $one;$d=$one[0];
                $d['id']=self::id($r['id']??null)?:null;
                $d['liga']=array('id'=>self::id($r['liga']['id']??$r['ligaId']??null)?:null);
                $d['division']['id']=self::id($r['division']['id']??$r['divisionId']??null)?:null;
                $d['pareja']['id']=self::id($r['pareja']['id']??$r['parejaId']??null)?:null;
            } elseif($kind==='resultados'){
                $one=self::project('resultados',array($r));if(is_wp_error($one))return $one;$d=$one[0];
                $d['id']=self::id($r['id']??null)?:null;
            } else return self::error();
            $out[]=$d;
        }
        return $out;
    }

    private static function admin_write($path,$method,$body) {
        // The authorized role lookup has already made a successful read. Reuse its server token.
        $conf=self::config();if(is_wp_error($conf))return $conf;
        $key=self::cache_key($conf);$tokens=get_transient($key);
        if(!is_array($tokens)||empty($tokens['access'])){
            $tokens=self::login($conf);if(is_wp_error($tokens))return $tokens;
            set_transient($key,$tokens,DAY_IN_SECONDS);
        }
        $r=self::http($conf,$path,$method,$body,$tokens['access']);
        if(is_wp_error($r))return self::error();
        $status=wp_remote_retrieve_response_code($r);
        // Never automatically replay a mutation after an uncertain API response.
        if($status===401)delete_transient($key);
        if($status<200||$status>=300)return new WP_Error('cp_admin_upstream','La API rechazó la operación o no pudo confirmar el resultado.',array('status'=>$status>=400&&$status<500?$status:502));
        return array('ok'=>true);
    }

    public static function admin_dispatch($op,$request) {
        $specs=self::admin_specs();$spec=$specs[$op]??null;
        if(!$spec||$request->get_method()!==$spec[0])return self::admin_invalid(405);
        if(!self::management_allowed($spec[4]??'league'))return self::admin_invalid(403);
        $path=$spec[1];$key=$spec[3]??null;
        if($key==='id'||$key==='liga_id'){
            $id=self::id($request->get_param($key));if($id===false)return self::admin_invalid();
            $path.=$op==='clasificacion-listar'?'?ligaId='.$id:'/'.$id;
        } elseif($key==='liga_pareja'){
            $liga=self::id($request->get_param('liga_id'));$pareja=self::id($request->get_param('pareja_id'));
            if($liga===false||$pareja===false)return self::admin_invalid();
            $path.='/'.$liga.'/parejas/'.$pareja;
        } elseif($key==='roles'){
            $path=self::club_roles_path($request->get_param('roles'));if(is_wp_error($path))return $path;
        } elseif($key==='user_cuota'){
            $userId=self::id($request->get_param('user_id'));if($userId===false)return self::admin_invalid();
            $path.='/'.$userId.'/cuotas';
            if($op==='cuota-eliminar'){
                $cuotaId=self::id($request->get_param('cuota_id'));if($cuotaId===false)return self::admin_invalid();
                $path.='/'.$cuotaId;
            }
        }
        if($spec[0]==='GET'){
            $rows=self::get($path);if(is_wp_error($rows))return $rows;
            $result=self::admin_projection($spec[2],$rows);
        } else {
            $body=null;
            if($spec[2]!==null){$body=self::admin_body($spec[2],$request->get_json_params());if(is_wp_error($body))return $body;}
            if($key==='user_cuota'){
                $checked=self::club_quota_check($userId,$body,$cuotaId??null);
                if(is_wp_error($checked))return $checked;
            }
            $result=self::admin_write($path,$spec[0],$body);
        }
        if(is_wp_error($result))return $result;
        $response=rest_ensure_response($result);
        $response->header('Cache-Control','private, no-store, max-age=0');
        return $response;
    }


}
// During the slug migration the replacement can be activated before the
// legacy plugin is deactivated. Exactly one plugin registers the hooks.
$cp_legacy_plugin = 'club-padel-resultados/club-padel-resultados.php';
$cp_legacy_active = in_array($cp_legacy_plugin, (array) get_option('active_plugins', array()), true)
    || (is_multisite() && isset(get_site_option('active_sitewide_plugins', array())[$cp_legacy_plugin]));
if (!$cp_legacy_active && !class_exists('Club_Padel_Resultados_Pilot', false)) {
    Club_Padel_Plugin::boot();
}
unset($cp_legacy_plugin, $cp_legacy_active);
