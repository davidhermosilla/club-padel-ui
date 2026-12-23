<?php
/**
 * Plugin Name: Club Pádel Plugin
 * Description: Pasarela segura entre WordPress y la API del Club Pádel Andújar.
 * Version: 0.8.1
 * Requires PHP: 7.4
 */
defined('ABSPATH') || exit;
final class Club_Padel_Plugin {
    const GLOBAL_NS = 'club-padel/v1';

    public static function boot() {
        add_action('rest_api_init', array(__CLASS__, 'global_routes'));
        add_action('rest_api_init', array(__CLASS__, 'admin_routes'));
        add_action('rest_api_init', array(__CLASS__, 'booking_routes'));
        add_action('rest_api_init', array(__CLASS__, 'class_routes'));
        add_action('rest_api_init', array(__CLASS__, 'league_routes'));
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

    private static function get($path, $expect_object = false, $allow_not_found = false) {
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
        if ($allow_not_found && !is_wp_error($res) && wp_remote_retrieve_response_code($res) === 404) return new WP_Error('cp_api_user_missing','Usuario no encontrado.',array('status'=>404));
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
        wp_enqueue_script('cp-global-api', plugins_url('club-api.js', __FILE__), array(), '0.8.1', false);
        $routes = array();
        foreach (array('ligas','divisiones','resultados','clasificacion','puntos-jugadores','puntos-parejas','mis-reservas','buscar-reserva','informe-fechas') as $route) {
            $routes[$route] = rest_url(self::GLOBAL_NS.'/'.$route);
        }
        wp_add_inline_script('cp-global-api','window.clubPadelApiConfig = '.wp_json_encode(array(
            'routes'=>$routes,'session'=>admin_url('admin-ajax.php'),'management'=>rest_url(self::GLOBAL_NS.'/gestion'),'booking'=>rest_url(self::GLOBAL_NS.'/booking'),'classes'=>rest_url(self::GLOBAL_NS.'/classes'),'league'=>rest_url(self::GLOBAL_NS.'/league')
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

    private static function booking_specs() {
        return array(
            'pistas'=>array('GET',true),'dias'=>array('GET',true),'agenda'=>array('GET',true),
            'contexto'=>array('GET',false),'pistas-admin'=>array('GET',false),'agenda-admin'=>array('GET',false),
            'usuarios'=>array('GET',false),'detalle'=>array('GET',false),
            'crear'=>array('POST',false),'cerrar'=>array('POST',false),
            'cancelar'=>array('DELETE',false),'liberar'=>array('DELETE',false),
            'pagos'=>array('GET',false),'gastos'=>array('GET',false),
            'pago-crear'=>array('PUT',false),'gasto-crear'=>array('PUT',false),
            'pago-eliminar'=>array('DELETE',false),'gasto-eliminar'=>array('DELETE',false)
        );
    }

    public static function booking_routes(){
        foreach(self::booking_specs() as $op=>$spec){
            register_rest_route(self::GLOBAL_NS,'/booking/'.$op,array(
                'methods'=>$spec[0],
                'permission_callback'=>$spec[1]?'__return_true':array(__CLASS__,'global_member_allowed'),
                'callback'=>function($request)use($op){return self::booking_dispatch($op,$request);}
            ));
        }
    }

    private static function booking_actor(){
        if(!self::global_member_allowed())return self::admin_invalid(403);
        $wp=wp_get_current_user();if(empty($wp->user_login))return self::admin_invalid(403);
        $actor=self::get('/usuarios/buscar?username='.rawurlencode($wp->user_login),true,true);
        // Existing API behavior creates a new deportista when a logged-in member first books.
        // Only a verified 404 permits this unprivileged self-booking fallback.
        if(is_wp_error($actor)){
            if($actor->get_error_code()!=='cp_api_user_missing')return $actor;
            return array('username'=>$wp->user_login,'userId'=>null,'rolName'=>'deportista',
                'canManageReservations'=>false,'canBulkReservations'=>false,'isTrainer'=>false);
        }
        if(!is_string($actor['username']??null)||strcasecmp($actor['username'],$wp->user_login)!==0)return self::admin_invalid(403);
        $roles=(array)($wp->roles??array());
        $sports=self::clean_name($actor['rolName']??null);
        $admin=in_array('administrator',$roles,true);
        $trainer=in_array('entrenador',$roles,true)&&strcasecmp(trim($sports),'entrenador')===0;
        return array('username'=>$actor['username'],'userId'=>self::id($actor['userId']??null)?:null,'rolName'=>$sports,
            'canManageReservations'=>$admin,'canBulkReservations'=>$admin||$trainer,'isTrainer'=>$trainer);
    }

    private static function booking_response($result){
        if(is_wp_error($result))return $result;
        $r=rest_ensure_response($result);$r->header('Cache-Control','private, no-store, max-age=0');return $r;
    }

    private static function phone_for($name){
        if(!is_string($name)||$name==='')return '';
        $user=get_user_by('login',$name);
        return $user?self::clean_name(get_user_meta($user->ID,'first_name',true)):'';
    }

    private static function booking_agenda($rows,$admin){
        $out=array();
        foreach($rows as $r){
            if(!is_array($r))return self::error();
            if(!$admin&&strcasecmp(self::clean_name($r['pistaNombre']??null),'BAR')===0)continue;
            $id=self::id($r['reservaId']??null);$pista=self::id($r['pistaId']??null);
            if($id===false||$pista===false)return self::error();
            $d=array('reservaId'=>$id,'pistaId'=>$pista);
            foreach(array('pistaNombre','userName','concepto','creadaPorRol','horaInicio','slotTime') as $k)$d[$k]=self::clean_name($r[$k]??null);
            if($admin)$d['telefono']=self::phone_for($d['userName']);
            $out[]=$d;
        }
        return $out;
    }

    private static function booking_reservation($id){
        $r=self::get('/reservas/'.$id,true);
        if(is_wp_error($r))return $r;
        if(self::id($r['id']??$r['reservaId']??null)!==$id||!is_string($r['usuario']['username']??null))return self::error();
        return $r;
    }

    private static function booking_detail_projection($r,$admin=false){
        $d=array('id'=>self::id($r['id']??$r['reservaId']??null)?:null,
            'userName'=>self::clean_name($r['usuario']['username']??null),
            'pistaNombre'=>self::clean_name($r['pista']['nombre']??null),
            'creadaPorRol'=>self::clean_name($r['usuario']['rol']['nombre']??null));
        foreach(array('fechaReserva','horaInicio','horaFin','concepto') as $k)$d[$k]=self::clean_name($r[$k]??null);
        if($admin)$d['telefono']=self::phone_for($d['userName']);
        return $d;
    }

    private static function booking_payment_projection($rows,$type){
        if(!is_array($rows[$type]??null)||array_values($rows[$type])!==$rows[$type])return self::error();
        $out=array();
        foreach($rows[$type] as $r){
            if(!is_array($r)||self::id($r['id']??null)===false||!is_numeric($r['cantidad']??null))return self::error();
            $method=$type==='pagos'?'metodoPago':'metodo';
            $out[]=array('id'=>self::id($r['id']),'cantidad'=>0+$r['cantidad'],'detalle'=>self::clean_name($r['detalle']??null),
                $method=>self::clean_name($r[$method]??null));
        }
        return array($type=>$out);
    }

    private static function booking_payload($body,$actor,$bulk){
        if(!is_array($body)||array_diff(array_keys($body),array('username','pistaId','fechaReserva','horaInicio','horaFin','concepto')))return self::admin_invalid();
        $pistaId=self::id($body['pistaId']??null);$date=self::date_arg($body['fechaReserva']??null);
        $hi=$body['horaInicio']??null;$hf=$body['horaFin']??null;
        $concepto=self::club_text($body['concepto']??'',500,false);
        if($pistaId===false||$date===false||!is_string($hi)||!is_string($hf)||$concepto===false)return self::admin_invalid();
        $admin=$actor['canManageReservations'];
        $username=$actor['username'];
        $requested=$body['username']??$username;
        if(!is_string($requested))return self::admin_invalid();
        if(strcasecmp($requested,$username)!==0){
            if(!$admin||$bulk)return self::admin_invalid(403);
            $requested=self::club_text($requested,100);
            if($requested===false)return self::admin_invalid();
            $target=self::get('/usuarios/buscar?username='.rawurlencode($requested),true);
            if(is_wp_error($target)||!is_string($target['username']??null)||strcasecmp($target['username'],$requested)!==0)return self::admin_invalid(403);
            $username=$target['username'];
        }
        $court=self::get('/pistas/'.$pistaId,true);
        if(is_wp_error($court)||self::id($court['id']??null)!==$pistaId)return self::admin_invalid(400);
        $name=self::clean_name($court['nombre']??null);
        if(strcasecmp($name,'BAR')===0&&(!$admin||$bulk))return self::admin_invalid(403);
        $zone=new DateTimeZone('Europe/Madrid');
        $dt=DateTimeImmutable::createFromFormat('!d/m/Y H:i',$date.' '.$hi,$zone);
        if(!$dt||$dt->format('d/m/Y H:i')!==$date.' '.$hi)return self::admin_invalid();
        $special=self::get('/dias-extraordinarios');if(is_wp_error($special))return $special;
        $weekend=in_array((int)$dt->format('N'),array(6,7),true);
        foreach($special as $day)if(is_array($day)&&($day['fecha']??null)===$date)$weekend=true;
        $slots=$weekend?array('09:00 - 10:30','10:30 - 12:00','12:00 - 13:30','16:30 - 18:00','18:00 - 19:30','19:30 - 21:00'):
            array('16:30 - 18:00','18:00 - 19:30','19:30 - 21:00','21:00 - 22:30');
        if(!in_array($hi.' - '.$hf,$slots,true)|| (strcasecmp($name,'BAR')===0&&$hi.' - '.$hf!==$slots[0]))return self::admin_invalid();
        if(!$admin&&$dt<=new DateTimeImmutable('now',$zone))return self::admin_invalid(412);
        if(!$admin&&!$bulk)$concepto=strcasecmp($actor['rolName'],'entrenador')===0?'Clase de Pádel':'';
        return array('username'=>$username,'pistaId'=>$pistaId,'fechaReserva'=>$date,'horaInicio'=>$hi,'horaFin'=>$hf,'concepto'=>$concepto);
    }

    private static function booking_write($path,$method,$body=null,$expect_object=false){
        $conf=self::config();if(is_wp_error($conf))return $conf;
        $key=self::cache_key($conf);$tokens=get_transient($key);
        if(!is_array($tokens)||empty($tokens['access'])){
            $tokens=self::login($conf);if(is_wp_error($tokens))return $tokens;
            set_transient($key,$tokens,DAY_IN_SECONDS);
        }
        $r=self::http($conf,$path,$method,$body,$tokens['access']);
        if(is_wp_error($r))return self::error();
        $status=wp_remote_retrieve_response_code($r);
        if($status===401)delete_transient($key);
        // No retries of writes. Only known validation failures can expose the short API message.
        if($status<200||$status>=300){
            $message='La operación no pudo confirmarse. Actualiza el calendario antes de volver a intentarlo.';
            if(in_array($status,array(400,406,409,412,422),true)){
                $json=json_decode(wp_remote_retrieve_body($r),true);
                $safe=self::club_text($json['message']??null,300);
                if($safe!==false)$message=$safe;
            }
            return new WP_Error('cp_booking_upstream',$message,array('status'=>$status>=400&&$status<500?$status:502));
        }
        if(!$expect_object)return array('ok'=>true);
        $json=json_decode(wp_remote_retrieve_body($r),true);
        if(!is_array($json)||array_values($json)===$json)return self::error();
        return $json;
    }

    private static function booking_notify($username,$pista,$date,$hi,$hf,$type){
        // Email is a side effect of a confirmed self-booking only; never let the browser supply recipient or email.
        $user=get_user_by('login',$username);
        if(!$user||!is_email($user->user_email)||!function_exists('club_padel_enviar_correo_reserva'))return false;
        $subject=$type==='cancelacion'?'Cancelación de tu reserva en Club Pádel Andújar':'Confirmación de tu reserva en Club Pádel Andújar';
        try{return (bool)club_padel_enviar_correo_reserva($user->user_email,$subject,$pista,$date,$hi.' - '.$hf,$type);}
        catch(Throwable $e){return false;}
    }

    public static function booking_dispatch($op,$request){
        $spec=self::booking_specs()[$op]??null;
        if(!$spec||$request->get_method()!==$spec[0])return self::admin_invalid(405);
        $actor=null;$admin=false;
        if(!$spec[1]){
            $actor=self::booking_actor();if(is_wp_error($actor))return $actor;
            $admin=$actor['canManageReservations'];
        }
        if(in_array($op,array('pistas-admin','agenda-admin','usuarios','pagos','gastos','pago-crear','gasto-crear','pago-eliminar','gasto-eliminar'),true)&&!$admin)return self::admin_invalid(403);
        if(in_array($op,array('cerrar','liberar'),true)&&!$actor['canBulkReservations'])return self::admin_invalid(403);
        if($op==='contexto')return self::booking_response($actor);
        if(in_array($op,array('pistas','pistas-admin','dias','usuarios'),true)){
            $path=$op==='dias'?'/dias-extraordinarios':($op==='usuarios'?'/usuarios':'/pistas');
            $rows=self::get($path);if(is_wp_error($rows))return $rows;
            if($op==='pistas')$rows=array_values(array_filter($rows,function($r){return is_array($r)&&strcasecmp(self::clean_name($r['nombre']??null),'BAR')!==0;}));
            $kind=$op==='dias'?'dias':($op==='usuarios'?'usuarios':'pistas');
            $projected=self::club_projection($kind,$rows);
            if(!is_wp_error($projected)&&$op==='usuarios'){
                $projected=array_map(function($u){return array('userId'=>$u['userId'],'username'=>$u['username']);},$projected);
            }
            return self::booking_response($projected);
        }
        if($op==='agenda'||$op==='agenda-admin'){
            $date=self::date_arg($request->get_param('fecha'));if($date===false)return self::admin_invalid();
            $rows=self::get('/reservas/buscar?fecha='.rawurlencode($date));if(is_wp_error($rows))return $rows;
            return self::booking_response(self::booking_agenda($rows,$admin));
        }
        if($op==='crear'||$op==='cerrar'){
            $payload=self::booking_payload($request->get_json_params(),$actor,$op==='cerrar');if(is_wp_error($payload))return $payload;
            $r=self::booking_write('/reservas','POST',$payload,true);if(is_wp_error($r))return $r;
            $d=self::booking_detail_projection($r,$admin);
            if(!$d['id']||strcasecmp($d['userName'],$payload['username'])!==0)return self::error();
            if(!$admin&&$op==='crear')$d['notification_sent']=self::booking_notify($actor['username'],$d['pistaNombre'],$payload['fechaReserva'],$payload['horaInicio'],$payload['horaFin'],'reserva');
            return self::booking_response($d);
        }
        $id=self::id($request->get_param('id'));if($id===false)return self::admin_invalid();
        $path='/reservas/'.$id;
        if(in_array($op,array('detalle','cancelar','liberar'),true)){
            $r=self::booking_reservation($id);if(is_wp_error($r))return $r;
            $own=strcasecmp($r['usuario']['username'],$actor['username'])===0;
            if(!$admin&&!$own)return self::admin_invalid(403);
            $d=self::booking_detail_projection($r,$admin);
            if($op==='detalle')return self::booking_response($d);
            // Trainers may release ONLY their own bookings through the bulk page. Ordinary cancellation keeps the API deadline.
            $skip=$admin||($op==='liberar'&&$own&&$actor['canBulkReservations']);
            $res=self::booking_write($path.'?skipValidation='.($skip?'true':'false'),'DELETE');if(is_wp_error($res))return $res;
            if(!$admin&&$op==='cancelar')$res['notification_sent']=self::booking_notify($actor['username'],$d['pistaNombre'],$d['fechaReserva'],$d['horaInicio'],$d['horaFin'],'cancelacion');
            return self::booking_response($res);
        }
        $type=substr($op,0,4)==='pago'?'pagos':'gastos';
        $path.='/'.$type;
        if($spec[0]==='GET'){
            $rows=self::get($path,true);if(is_wp_error($rows))return $rows;
            return self::booking_response(self::booking_payment_projection($rows,$type));
        }
        if($spec[0]==='PUT'){
            $body=$request->get_json_params();$method=$type==='pagos'?'metodoPago':'metodo';
            if(!is_array($body)||array_diff(array_keys($body),array('cantidad','detalle',$method)))return self::admin_invalid();
            $amount=self::club_amount($body['cantidad']??null);$detail=self::club_text($body['detalle']??'',500,false);
            if($amount===false||$detail===false||!in_array($body[$method]??null,array('CONTADO','TARJETA'),true))return self::admin_invalid();
            return self::booking_response(self::booking_write($path,'PUT',array('cantidad'=>$amount,'detalle'=>$detail,$method=>$body[$method])));
        }
        $paymentId=self::id($request->get_param('payment_id'));if($paymentId===false)return self::admin_invalid();
        $rows=self::get($path,true);if(is_wp_error($rows))return $rows;
        if(!is_array($rows[$type]??null))return self::error();
        $found=false;foreach($rows[$type] as $r)if(is_array($r)&&self::id($r['id']??null)===$paymentId){$found=true;break;}
        if(!$found)return self::admin_invalid(403);
        return self::booking_response(self::booking_write($path.'/'.$paymentId,'DELETE'));
    }

    private static function class_specs(){
        return array('lista'=>'GET','usuarios'=>'GET','crear'=>'POST','apuntar'=>'PUT','baja'=>'DELETE',
            'cancelar'=>'DELETE','pagos'=>'GET','pagar'=>'PUT','pendiente'=>'PUT');
    }

    public static function class_routes(){
        foreach(self::class_specs() as $op=>$verb){
            register_rest_route(self::GLOBAL_NS,'/classes/'.$op,array('methods'=>$verb,
                'permission_callback'=>array(__CLASS__,'global_member_allowed'),
                'callback'=>function($request)use($op){return self::class_dispatch($op,$request);}));
        }
    }

    private static function class_start($date,$time){
        if(!is_string($date)||!is_string($time)||!preg_match('~^\d{4}-\d{2}-\d{2}$~D',$date)||
            !preg_match('~^\d{2}:\d{2}(:\d{2})?$~D',$time))return false;
        $short=substr($time,0,5);
        $d=DateTimeImmutable::createFromFormat('!Y-m-d H:i',$date.' '.$short,new DateTimeZone('Europe/Madrid'));
        return $d&&$d->format('Y-m-d H:i')===$date.' '.$short?$d:false;
    }

    private static function class_manage($actor,$row){
        return $actor['canManageReservations']||($actor['isTrainer']&&is_string($row['entrenadorUsername']??null)&&
            strcasecmp($row['entrenadorUsername'],$actor['username'])===0);
    }

    private static function class_member($row,$userId){
        if(!$userId||!is_array($row['jugadores']??null))return false;
        foreach($row['jugadores'] as $j){
            if(is_array($j)&&self::id($j['jugadorId']??$j['id']??null)===$userId)return true;
        }
        return false;
    }

    private static function class_projection($row,$actor,$payments=false){
        if(!is_array($row)||self::id($row['id']??null)===false||!is_array($row['jugadores']??null))return self::error();
        $out=array('id'=>self::id($row['id']),'fecha'=>self::clean_name($row['fecha']??null),'horaInicio'=>self::clean_name($row['horaInicio']??null),
            'entrenadorUsername'=>self::clean_name($row['entrenadorUsername']??null),'jugadores'=>array());
        $manages=self::class_manage($actor,$row);
        if($payments&&!$manages)return self::admin_invalid(403);
        foreach($row['jugadores'] as $j){
            if(!is_array($j))return self::error();
            $id=self::id($j['jugadorId']??$j['id']??null);
            if($id===false)return self::error();
            $one=array('username'=>self::clean_name($j['username']??null));
            if($manages||$id===$actor['userId'])$one['jugadorId']=$id;
            if($payments)$one['pagoEstado']=self::clean_name($j['pagoEstado']??null);
            $out['jugadores'][]=$one;
        }
        return $out;
    }

    public static function class_dispatch($op,$request){
        $verb=self::class_specs()[$op]??null;
        if(!$verb||$request->get_method()!==$verb)return self::admin_invalid(405);
        $actor=self::booking_actor();if(is_wp_error($actor))return $actor;
        $admin=$actor['canManageReservations'];$trainer=$actor['isTrainer'];
        $now=new DateTimeImmutable('now',new DateTimeZone('Europe/Madrid'));
        if($op==='usuarios'){
            if(!$admin&&!$trainer)return self::admin_invalid(403);
            $rows=self::get('/usuarios');if(is_wp_error($rows))return $rows;
            $out=array();foreach($rows as $u){
                if(is_array($u)&&self::id($u['userId']??null)!==false&&is_string($u['username']??null))
                    $out[]=array('userId'=>self::id($u['userId']),'username'=>$u['username']);
            }
            return self::booking_response($out);
        }
        if($op==='lista'||$op==='pagos'){
            if($op==='pagos'&&!$trainer)return self::admin_invalid(403);
            $rows=self::get($op==='pagos'?'/clases?entrenador='.rawurlencode($actor['username']):'/clases');
            if(is_wp_error($rows))return $rows;$out=array();
            foreach($rows as $row){
                if(!is_array($row))return self::error();
                $start=self::class_start($row['fecha']??null,$row['horaInicio']??null);
                if(!$start)return self::error();
                $ownTrainer=is_string($row['entrenadorUsername']??null)&&strcasecmp($row['entrenadorUsername'],$actor['username'])===0;
                if($op==='pagos'&&!$ownTrainer)return self::admin_invalid(403);
                if($op==='lista'&&$start<$now){
                    if($trainer&&!$admin&&!$ownTrainer)continue;
                    if(!$trainer&&!self::class_member($row,$actor['userId']))continue;
                    if($admin&&!$ownTrainer&&!self::class_member($row,$actor['userId']))continue;
                }
                $one=self::class_projection($row,$actor,$op==='pagos');if(is_wp_error($one))return $one;
                $out[]=$one;
            }
            return self::booking_response($out);
        }
        if($op==='crear'){
            if(!$trainer||!$actor['userId'])return self::admin_invalid(403);
            $body=$request->get_json_params();
            if(!is_array($body)||array_diff(array_keys($body),array('fecha','horaInicio','entrenadorId')))return self::admin_invalid();
            if(array_key_exists('entrenadorId',$body)&&self::id($body['entrenadorId'])!==$actor['userId'])return self::admin_invalid(403);
            $start=self::class_start($body['fecha']??null,$body['horaInicio']??null);
            if(!$start||$start<=$now||!in_array($start->format('i'),array('00','30'),true)||$start->format('H:i')<'09:00'||$start->format('H:i')>'22:00')return self::admin_invalid();
            return self::booking_response(self::booking_write('/clases','POST',array('fecha'=>$start->format('Y-m-d'),
                'horaInicio'=>$start->format('H:i'),'entrenadorId'=>$actor['userId'])));
        }
        $id=self::id($request->get_param('id'));if($id===false)return self::admin_invalid();
        $path='/clases/'.$id;$row=self::get($path,true);if(is_wp_error($row))return $row;
        if(self::id($row['id']??null)!==$id||!is_array($row['jugadores']??null))return self::error();
        $start=self::class_start($row['fecha']??null,$row['horaInicio']??null);if(!$start)return self::error();
        $manages=self::class_manage($actor,$row);
        if($op==='cancelar'){
            if(!$manages||$start<=$now)return self::admin_invalid(403);
            return self::booking_response(self::booking_write($path,'DELETE'));
        }
        $player=self::id($request->get_param('jugador_id'));if($player===false)return self::admin_invalid();
        if($op==='pagar'||$op==='pendiente'){
            // The payment screen is restricted to the trainer of the class, including past classes.
            if(!$trainer||strcasecmp(self::clean_name($row['entrenadorUsername']??null),$actor['username'])!==0||
                !self::class_member($row,$player))return self::admin_invalid(403);
            $suffix='/jugadores/'.$player.'/pendiente';
            if($op==='pagar'){
                $method=$request->get_param('modalidad');
                if(!in_array($method,array('CONTADO','TARJETA'),true))return self::admin_invalid();
                $suffix='/jugadores/'.$player.'/pagado?modalidad='.rawurlencode($method);
            }
            return self::booking_response(self::booking_write($path.$suffix,'PUT'));
        }
        if($start<=$now)return self::admin_invalid(412);
        if(!$manages&&(!$actor['userId']||$player!==$actor['userId']))return self::admin_invalid(403);
        $enrolled=self::class_member($row,$player);
        if($op==='apuntar'){
            if($enrolled||count($row['jugadores'])>=4)return self::admin_invalid(409);
        }elseif($op==='baja'){
            if(!$enrolled)return self::admin_invalid(403);
            if(!$manages&&$start->getTimestamp()-$now->getTimestamp()<18*3600)return self::admin_invalid(412);
        }else return self::admin_invalid(405);
        return self::booking_response(self::booking_write($path.'/jugadores/'.$player,$verb));
    }

    private static function league_specs(){
        return array('contexto'=>array('GET',false),'sin-pareja'=>array('GET',true),'sin-pareja-admin'=>array('GET',false),
            'sin-pareja-crear'=>array('POST',true),'sin-pareja-editar'=>array('PUT',false),'sin-pareja-eliminar'=>array('DELETE',false),
            'master'=>array('GET',true),'master-admin'=>array('GET',false),'master-crear'=>array('POST',true),
            'master-editar'=>array('PUT',false),'master-eliminar'=>array('DELETE',false),
            'parejas-partido'=>array('GET',true),'resultado-crear'=>array('POST',true));
    }

    public static function league_routes(){
        foreach(self::league_specs() as $op=>$spec){
            register_rest_route(self::GLOBAL_NS,'/league/'.$op,array('methods'=>$spec[0],
                'permission_callback'=>$spec[1]?'__return_true':array(__CLASS__,'global_member_allowed'),
                'callback'=>function($request)use($op){return self::league_dispatch($op,$request);}));
        }
    }

    private static function league_public_limit($scope='signup'){
        // Bound repeated public writes without storing raw IPs; results and signups have independent counters.
        // Do not trust a caller-supplied forwarding header.
        $ip=$_SERVER['REMOTE_ADDR']??'';
        if(!is_string($ip)||!filter_var($ip,FILTER_VALIDATE_IP))return true;
        $key='cp_'.$scope.'_'.hash_hmac('sha256',$ip,wp_salt('nonce'));
        $count=(int)get_transient($key);
        if($count>=20)return false;
        set_transient($key,$count+1,300);
        return true;
    }

    private static function league_signup_body($type,$body){
        if(!is_array($body))return self::admin_invalid();
        $tournament=$type==='master'?'Master':'Liga';
        if(isset($body['torneo'])&&$body['torneo']!==$tournament)return self::admin_invalid();
        if($type==='master'){
            if(array_diff(array_keys($body),array('torneo','jugador1','jugador2','categoria')))return self::admin_invalid();
            $j1=self::club_text($body['jugador1']??null,255);$j2=self::club_text($body['jugador2']??null,255);
            $cat=$body['categoria']??null;
            if($j1===false||$j2===false||strcasecmp($j1,$j2)===0||!in_array($cat,array('Oro','Plata','Bronce','Cobre','Club'),true))return self::admin_invalid();
            return array('torneo'=>$tournament,'jugador1'=>$j1,'jugador2'=>$j2,'categoria'=>$cat);
        }
        if(array_diff(array_keys($body),array('torneo','jugador','telefono','categoria')))return self::admin_invalid();
        $name=self::club_text($body['jugador']??null,255);$phone=self::club_text($body['telefono']??null,50);
        if($name===false||$phone===false||!preg_match('~^[0-9+ .()/\-]+$~D',$phone)||strlen(preg_replace('/\D/','',$phone))<6)return self::admin_invalid();
        if(isset($body['categoria'])&&$body['categoria']!=='')return self::admin_invalid();
        return array('torneo'=>$tournament,'jugador'=>$name,'telefono'=>$phone,'categoria'=>'');
    }

    private static function league_signup_projection($type,$rows,$admin){
        $out=array();
        foreach($rows as $r){
            if(!is_array($r))return self::error();
            $tournament=$type==='master'?'Master':'Liga';
            if(isset($r['torneo'])&&strcasecmp(self::clean_name($r['torneo']),$tournament)!==0)continue;
            if($type==='master')$d=array('jugador1'=>self::clean_name($r['jugador1']??null),
                'jugador2'=>self::clean_name($r['jugador2']??null),'categoria'=>self::clean_name($r['categoria']??null));
            else $d=array('jugador'=>self::clean_name($r['jugador']??null));
            if($admin){
                $d['id']=self::id($r['id']??null)?:null;
                if($type!=='master')$d['telefono']=self::clean_name($r['telefono']??null);
            }
            $out[]=$d;
        }
        return $out;
    }

    private static function league_pairs($liga,$division){
        $classifications=self::get('/clasificaciones?ligaId='.$liga);
        if(is_wp_error($classifications))return $classifications;
        $ids=array();
        foreach($classifications as $r){
            if(!is_array($r))return self::error();
            $rowDivision=self::id($r['divisionId']??$r['division']['id']??null);
            $pair=self::id($r['parejaId']??$r['pareja']['id']??null);
            if($rowDivision===$division&&$pair!==false)$ids[$pair]=true;
        }
        $rows=self::get('/parejas?division='.$division);if(is_wp_error($rows))return $rows;
        $out=array();
        foreach($rows as $r){
            if(!is_array($r))return self::error();
            $pair=self::id($r['parejaId']??$r['id']??null);
            if($pair===false||!isset($ids[$pair]))continue;
            $out[]=array('parejaId'=>$pair,'jugador1'=>array('nombre'=>self::clean_name($r['jugador1']['nombre']??null)),
                'jugador2'=>array('nombre'=>self::clean_name($r['jugador2']['nombre']??null)));
        }
        return $out;
    }

    private static function league_result_body($body){
        $allowed=array('divisionId','ligaId','pareja1Id','pareja2Id','set1P1','set1P2','set2P1','set2P2','set3P1','set3P2','esNoJugado');
        if(!is_array($body)||array_diff(array_keys($body),$allowed))return self::admin_invalid();
        $out=array();
        foreach(array('divisionId','ligaId','pareja1Id','pareja2Id') as $key){
            $id=self::id($body[$key]??null);if($id===false)return self::admin_invalid();$out[$key]=$id;
        }
        if($out['pareja1Id']===$out['pareja2Id'])return self::admin_invalid();
        for($i=1;$i<=3;$i++){
            $a='set'.$i.'P1';$b='set'.$i.'P2';
            $j1=self::club_nonnegative_int($body[$a]??null);$j2=self::club_nonnegative_int($body[$b]??null);
            if($j1===false||$j2===false||$j1>7||$j2>7||($j1===6&&$j2===6))return self::admin_invalid();
            $out[$a]=$j1;$out[$b]=$j2;
        }
        $flag=$body['esNoJugado']??null;
        if(!is_bool($flag))return self::admin_invalid();
        if($flag){
            $s1=array($out['set1P1'],$out['set1P2']);$s2=array($out['set2P1'],$out['set2P2']);
            if($s1!==$s2||!in_array($s1,array(array(6,0),array(0,6)),true)||$out['set3P1']!==0||$out['set3P2']!==0)return self::admin_invalid();
        }
        $out['esNoJugado']=$flag;
        return $out;
    }

    public static function league_dispatch($op,$request){
        $spec=self::league_specs()[$op]??null;
        if(!$spec||$request->get_method()!==$spec[0])return self::admin_invalid(405);
        if(!$spec[1]&&!self::global_member_allowed())return self::admin_invalid(403);
        if($op==='contexto')return self::booking_response(array('canManageLeague'=>self::management_allowed('league'),'canRegisterResults'=>true));
        if($op==='parejas-partido'){
            $liga=self::id($request->get_param('liga_id'));$division=self::id($request->get_param('division_id'));
            if($liga===false||$division===false)return self::admin_invalid();
            return self::booking_response(self::league_pairs($liga,$division));
        }
        if($op==='resultado-crear'){
            // The club's public score form intentionally permits guests, without exposing API credentials.
            $body=self::league_result_body($request->get_json_params());if(is_wp_error($body))return $body;
            if(!self::league_public_limit('result'))return new WP_Error('cp_result_limit','Demasiados resultados enviados. Inténtalo más tarde.',array('status'=>429));
            $pairs=self::league_pairs($body['ligaId'],$body['divisionId']);if(is_wp_error($pairs))return $pairs;
            $ids=array_column($pairs,'parejaId');
            if(!in_array($body['pareja1Id'],$ids,true)||!in_array($body['pareja2Id'],$ids,true))return self::admin_invalid(400);
            return self::booking_response(self::booking_write('/resultados','POST',$body));
        }
        $type=strpos($op,'master')===0?'master':'sin-pareja';$tournament=$type==='master'?'Master':'Liga';
        $path=$type==='master'?'/inscripciones-torneo':'/jugadores-sin-pareja';
        $adminOp=in_array($op,array('master-admin','master-editar','master-eliminar','sin-pareja-admin','sin-pareja-editar','sin-pareja-eliminar'),true);
        if($adminOp&&!self::management_allowed('league'))return self::admin_invalid(403);
        if($spec[0]==='GET'){
            $rows=self::get($path.'?torneo='.rawurlencode($tournament));if(is_wp_error($rows))return $rows;
            return self::booking_response(self::league_signup_projection($type,$rows,$adminOp));
        }
        if($spec[0]==='POST'){
            $body=self::league_signup_body($type,$request->get_json_params());if(is_wp_error($body))return $body;
            if(!self::league_public_limit())return new WP_Error('cp_signup_limit','Demasiadas inscripciones. Inténtalo más tarde.',array('status'=>429));
            return self::booking_response(self::booking_write($path,'POST',$body));
        }
        $id=self::id($request->get_param('id'));if($id===false)return self::admin_invalid();
        $rows=self::get($path.'?torneo='.rawurlencode($tournament));if(is_wp_error($rows))return $rows;
        $found=false;
        foreach($rows as $current){
            if(is_array($current)&&self::id($current['id']??null)===$id&&
                strcasecmp(self::clean_name($current['torneo']??null),$tournament)===0){$found=true;break;}
        }
        if(!$found)return self::admin_invalid(403);
        if($spec[0]==='PUT'){
            $body=self::league_signup_body($type,$request->get_json_params());if(is_wp_error($body))return $body;
            return self::booking_response(self::booking_write($path.'/'.$id,'PUT',$body));
        }
        return self::booking_response(self::booking_write($path.'/'.$id,'DELETE'));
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
