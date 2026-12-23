<?php
// Self-contained contract tests. No network or WordPress production state is used.
define('ABSPATH', __DIR__);
define('CP_RESULTS_API_BASE', 'https://api.example.invalid');
define('CP_RESULTS_API_USER', 'fixture-read-user');
define('CP_RESULTS_API_PASSWORD', 'fixture-password');
define('DAY_IN_SECONDS', 86400);
class WP_Error {
    public $code, $message, $data;
    public function __construct($code, $message, $data) { $this->code=$code; $this->message=$message; $this->data=$data; }
    public function get_error_code(){return $this->code;}
}
class WP_REST_Server { const READABLE = 'GET'; }
class FakeResponse {
    public $data, $headers = array();
    public function __construct($data) { $this->data=$data; }
    public function header($name,$value) { $this->headers[$name]=$value; }
}
class FakeRequest {
    private $params,$method,$body;
    public function __construct($params = array(),$method='GET',$body=null) { $this->params=$params; $this->method=$method; $this->body=$body; }
    public function get_param($k) { return $this->params[$k] ?? null; }
    public function get_method(){return $this->method;}
    public function get_json_params(){return $this->body;}
}
$allowed=false; $loggedIn=false; $wpRoles=array('socio_propietario'); $requests=array(); $queue=array(); $transients=array(); $routes=array();
$hookCount = 0;
function add_action(...$a) { global $hookCount; ++$hookCount; }
function get_option($key,$fallback) { return getenv('CP_TEST_LEGACY_ACTIVE')==='yes' ? array('club-padel-resultados/club-padel-resultados.php') : $fallback; }
function is_multisite() { return false; }
function add_shortcode(...$a) { throw new RuntimeException("Unexpected legacy shortcode"); }
function register_rest_route($ns,$path,$args) { global $routes; check($ns==='club-padel/v1','Only global REST namespace'); $routes[$path]=$args; }
function is_user_logged_in() { global $loggedIn; return $loggedIn; }
function current_user_can($cap,$id=null) { global $allowed,$loggedIn; return $cap==='read' ? $loggedIn : $allowed && ($cap==='manage_options'||($cap==='read_post'&&in_array($id,array(3732,2012),true))); }
function get_post_type($id){return 'page';}
function get_post_status($id){return 'private';}
function wp_get_current_user() { global $loggedIn,$wpRoles; return (object) array('user_login'=>$loggedIn?'socio-fixture':'','roles'=>$wpRoles); }
function is_wp_error($v) { return $v instanceof WP_Error; }
function wp_parse_url($u) { return parse_url($u); }
function wp_salt($k) { return 'fixture-salt'; }
function wp_json_encode($v,$flags=0) { return json_encode($v,$flags); }
function get_transient($k) { global $transients; return $transients[$k] ?? false; }
function set_transient($k,$v,$ttl) { global $transients; $transients[$k]=$v; }
function delete_transient($k) { global $transients; unset($transients[$k]); }
function wp_remote_retrieve_response_code($res) { return $res['response']['code']; }
function wp_remote_retrieve_body($res) { return $res['body']; }
function rest_ensure_response($data) { return new FakeResponse($data); }
function wp_safe_remote_request($url,$args) {
    global $requests,$queue;
    $requests[]=array($url,$args);
    check(count($queue)>0,'Unexpected upstream call');
    return array_shift($queue);
}
function response($status,$data) { return array('response'=>array('code'=>$status),'body'=>json_encode($data)); }
function actor($role='administrador',$name='socio-fixture'){return response(200,array('username'=>$name,'rolName'=>$role,'email'=>'hidden@example.invalid'));}
$count=0;
function check($ok,$msg) {
    global $count;
    if (!$ok) { fwrite(STDERR,"FAIL: $msg\n"); exit(1); }
    ++$count;
}
require __DIR__.'/../club-padel-plugin.php';
check($hookCount === (getenv('CP_TEST_LEGACY_ACTIVE')==='yes' ? 0 : 8), 'Only active replacement registers global hooks');
Club_Padel_Plugin::global_routes();
check(count($routes)===9,'Global gateway exposes exactly 9 named GET routes');
foreach($routes as $route) check($route['methods']==='GET','Read only');
check(!method_exists('Club_Padel_Plugin','shortcode')&&!method_exists('Club_Padel_Plugin','routes')&&!method_exists('Club_Padel_Plugin','read'),'Private pilot implementation removed');
check($routes['/ligas']['permission_callback']==='__return_true','Existing public reads explicitly allowed');
check(!$routes['/resultados']['args']['liga_id']['validate_callback']('../auth/login'),'Invalid ID rejected by REST validator');
$v=Club_Padel_Plugin::global_read('resultados',new FakeRequest(array('liga_id'=>'../../auth/login')));
check(is_wp_error($v) && $v->data['status']===400 && count($requests)===0,'Invalid ID never calls upstream');
$v=Club_Padel_Plugin::global_read('admin',new FakeRequest());
check(is_wp_error($v) && $v->data['status']===404 && count($requests)===0,'Unknown route rejected');
$queue[]=response(200,array('accessToken'=>'access-fixture-one','refreshToken'=>'refresh-fixture'));
$queue[]=response(200,array(array('id'=>1,'nombre'=>'Liga ficticia','current'=>true,'secret'=>'private fixture')));
$v=Club_Padel_Plugin::global_read('ligas',new FakeRequest());
check($v->data===array(array('id'=>1,'nombre'=>'Liga ficticia','current'=>true)),'League fields explicitly allowed');
check($v->headers['Cache-Control']==='private, no-store, max-age=0','No shared caching');
check($requests[0][0]==='https://api.example.invalid/auth/login' && $requests[0][1]['method']==='POST','Server logs in once');
check(json_decode($requests[0][1]['body'],true)===array('username'=>'fixture-read-user','password'=>'fixture-password'),'Auth request correct');
check($requests[1][1]['headers']['Authorization']==='Bearer access-fixture-one' && $requests[1][1]['redirection']===0,'JWT transmitted to upstream only; redirects disabled');
$queue[]=response(200,array(array('id'=>2,'nombre'=>'Tercera','extra'=>'private')));
$v=Club_Padel_Plugin::global_read('divisiones',new FakeRequest());
check(count($requests)===3 && $v->data===array(array('id'=>2,'nombre'=>'Tercera')),'Token reused on next page; division fields filtered');
$fixture=array('division'=>array('id'=>2,'private'=>true),'pareja1'=>array('jugador1'=>array('nombre'=>'A','email'=>'hidden@example.invalid'),'jugador2'=>array('nombre'=>'B')),'pareja2'=>array('jugador1'=>array('nombre'=>'C'),'jugador2'=>array('nombre'=>'D')),'set1P1'=>6,'set1P2'=>4,'set2P1'=>6,'set2P2'=>2,'set3P1'=>null,'private'=>true);
$queue[]=response(401,array('secret'=>'private error'));
$queue[]=response(200,array('accessToken'=>'access-fixture-two','refreshToken'=>'refresh-fixture-two'));
$queue[]=response(200,array($fixture));
$v=Club_Padel_Plugin::global_read('resultados',new FakeRequest(array('liga_id'=>'1')));
check($requests[4][0]==='https://api.example.invalid/auth/refresh','401 uses refresh');
check(json_decode($requests[4][1]['body'],true)===array('refreshToken'=>'refresh-fixture'),'Refresh token sent from server');
check($requests[5][1]['headers']['Authorization']==='Bearer access-fixture-two','New token reused for retry');
check($v->data[0]['set3P1']===null && $v->data[0]['set3P2']===null,'Missing third set preserved');
check($v->data[0]['pareja1']['jugador1']===array('nombre'=>'A') && !isset($v->data[0]['private']),'Nested private data not returned');
$queue[]=response(401,array());
$queue[]=response(401,array());
$queue[]=response(200,array('accessToken'=>'access-fixture-three','refreshToken'=>'refresh-fixture-three'));
$queue[]=response(200,array());
$v=Club_Padel_Plugin::global_read('divisiones',new FakeRequest());
check($requests[8][0]==='https://api.example.invalid/auth/login' && $v->data===array(),'Expired refresh triggers one login');
$queue[]=new WP_Error('timeout','server internals',array());
$v=Club_Padel_Plugin::global_read('ligas',new FakeRequest());
check(is_wp_error($v) && $v->data['status']===502 && strpos($v->message,'server internals')===false,'Upstream failure is generic, not empty array');
$queue[]=response(200,array(array('id'=>'x','nombre'=>'Bad')));
$v=Club_Padel_Plugin::global_read('ligas',new FakeRequest());
check(is_wp_error($v),'Malformed response not presented as empty results');
$queue[]=response(401,array());
$queue[]=response(200,array('accessToken'=>'access-fixture-four','refreshToken'=>'refresh-fixture-four'));
$queue[]=response(401,array());
$n=count($requests);
$v=Club_Padel_Plugin::global_read('ligas',new FakeRequest());
check(is_wp_error($v) && count($requests)===$n+3,'Only one retry on repeated 401');
check(count($queue)===0,'No unused mock responses');
fwrite(STDOUT,"PASS: $count assertions (PHP; simulated WordPress HTTP/session).\n");

$loggedIn=false;$allowed=false;
$n=count($requests);
$v=Club_Padel_Plugin::global_read('mis-reservas',new FakeRequest(array('username'=>'other')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Guest cannot access reservations');
check($routes['/ligas']['permission_callback']==='__return_true','Existing public reads explicitly allowed');
$queue[]=response(200,array(array('nombre'=>'Player fixture','puntos'=>1.25,'divisionId'=>2,'email'=>'hidden@example.invalid')));
$v=Club_Padel_Plugin::global_read('puntos-jugadores',new FakeRequest());
check($v->data===array(array('nombre'=>'Player fixture','puntos'=>1.25,'divisionId'=>2)),'Public player points project only display fields');
$queue[]=response(200,array(array('jugador1'=>array('nombre'=>'A','email'=>'hidden'),'jugador2'=>array('nombre'=>'B'),'puntosJugador1'=>3,'puntosJugador2'=>2,'divisionId'=>2,'private'=>1)));
$v=Club_Padel_Plugin::global_read('puntos-parejas',new FakeRequest());
check($v->data[0]['jugador1']===array('nombre'=>'A')&&!isset($v->data[0]['private']),'Pair projection drops private fields');
$queue[]=response(200,array(array('division'=>array('nombre'=>'Tercera','id'=>2),'pareja'=>array('jugador1'=>array('nombre'=>'A'),'jugador2'=>array('nombre'=>'B'),'secret'=>'hidden'),'puntos'=>-8,'partidosJugados'=>0,'private'=>1)));
$v=Club_Padel_Plugin::global_read('clasificacion',new FakeRequest(array('liga_id'=>'7')));
check($v->data[0]['puntos']===-8&&!isset($v->data[0]['pareja']['secret'])&&!isset($v->data[0]['private']),'Classification negative points and minimal fields');
check($requests[count($requests)-1][0]==='https://api.example.invalid/clasificaciones?ligaId=7','Fixed classification query');
$n=count($requests);$v=Club_Padel_Plugin::global_read('clasificacion',new FakeRequest(array('liga_id'=>'7&admin=true')));
check(is_wp_error($v)&&count($requests)===$n,'Invalid classification query rejected');
$loggedIn=true;
$queue[]=response(200,array(array('usuario'=>array('username'=>'socio-fixture','email'=>'private','rol'=>array('nombre'=>'socio')),'pista'=>array('nombre'=>'Pista 1','id'=>9),'fechaReserva'=>'01/01/2027','clase'=>array('jugadores'=>array(array('nombre'=>'other'),array('nombre'=>'third'))),'concepto'=>'personal')));
$v=Club_Padel_Plugin::global_read('mis-reservas',new FakeRequest(array('username'=>'other')));
check(!is_wp_error($v)&&$requests[count($requests)-1][0]==='https://api.example.invalid/reservas/usuario/socio-fixture','Server derives identity and ignores browser username');
check($v->data[0]['clase']['jugadores']===array(null,null)&&!isset($v->data[0]['usuario']['email'])&&!isset($v->data[0]['pista']['id']),'No participant identities or private fields');
$queue[]=response(200,array(array('usuario'=>array('username'=>'other'))));
$v=Club_Padel_Plugin::global_read('mis-reservas',new FakeRequest());
check(is_wp_error($v),'Cross-account response fails closed');
$n=count($requests);$v=Club_Padel_Plugin::global_read('admin',new FakeRequest());
check(is_wp_error($v)&&count($requests)===$n,'No generic proxy');
check(count($queue)===0,'All global fixtures used');
fwrite(STDOUT,"PASS: $count combined assertions (global PHP).\\n");

$loggedIn=false;$allowed=false;$n=count($requests);
$v=Club_Padel_Plugin::global_read('buscar-reserva',new FakeRequest(array('fecha'=>'22/12/2026')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Guest denied private reservation search');
$loggedIn=true;
$v=Club_Padel_Plugin::global_read('informe-fechas',new FakeRequest(array('fecha'=>'22/12/2026')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Ordinary member denied private financial report');
$allowed=true; $wpRoles=array('administrator');
$v=Club_Padel_Plugin::global_read('buscar-reserva',new FakeRequest(array('fecha'=>'31/02/2026')));
check(is_wp_error($v)&&$v->data['status']===400&&count($requests)===$n,'Invalid calendar date fails');
$queue[]=actor();
$queue[]=response(200,array(array('usuario'=>array('username'=>'fixture','email'=>'hidden@example.invalid'),'pista'=>array('id'=>1,'nombre'=>'Pista 1'),'fechaReserva'=>'22/12/2026','concepto'=>'fixture','secret'=>'hidden')));
$v=Club_Padel_Plugin::global_read('buscar-reserva',new FakeRequest(array('fecha'=>'22/12/2026')));
check(!is_wp_error($v)&&$requests[count($requests)-1][0]==='https://api.example.invalid/reservas/buscar?fecha=22%2F12%2F2026','Authorized date query, fixed upstream path');
check($v->data[0]['usuario']===array('username'=>'fixture')&&!isset($v->data[0]['secret']),'Private search display fields only');
$report=array('totalPagosContado'=>2,'totalPagosTarjeta'=>3,'totalGastos'=>1,'totalPistasPagosContado'=>2,'totalPistasPagosTarjeta'=>3,'totalTiendaPagosContado'=>0,'totalTiendaPagosTarjeta'=>0,'totalBarPagosContado'=>0,'totalBarPagosTarjeta'=>0,'pagos'=>array(array('id'=>1,'detalle'=>'fixture','cantidad'=>2,'metodoPago'=>'Contado','fechaPago'=>'22/12/2026','account'=>'hidden')),'gastos'=>array(),'secret'=>'hidden');
$queue[]=actor('socio propietario');$queue[]=response(200,$report);
$v=Club_Padel_Plugin::global_read('informe-fechas',new FakeRequest(array('fecha'=>'22/12/2026')));
check(!is_wp_error($v)&&$v->data['totalPagosContado']===2&&!isset($v->data['secret'])&&!isset($v->data['pagos'][0]['account']),'WP administrator with API owner role can read financial display fields, no extra private data');
unset($report['totalGastos']);$queue[]=actor('socio propietario');$queue[]=response(200,$report);
$v=Club_Padel_Plugin::global_read('informe-fechas',new FakeRequest(array('fecha'=>'22/12/2026')));
check(is_wp_error($v),'Incomplete financial data fails safely, never substitutes zero');
$wpRoles=array('gestor_liga'); $n=count($requests);
$v=Club_Padel_Plugin::global_read('informe-fechas',new FakeRequest(array('fecha'=>'22/12/2026')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'League manager cannot read financial report even with read_post capability');
$v=Club_Padel_Plugin::global_read('buscar-reserva',new FakeRequest(array('fecha'=>'22/12/2026')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'League manager cannot read club-wide private reservations');
check(count($queue)===0,'All phase 2 fixtures used');
fwrite(STDOUT,"PASS $count combined assertions (including private read pages).\n");

$routes=array();Club_Padel_Plugin::admin_routes();
check(count($routes)===39,'39 exact administrative operations');
check($routes['/gestion/liga-eliminar']['methods']==='DELETE','Delete verb fixed');
$loggedIn=false;$allowed=false;$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('liga-eliminar',new FakeRequest(array('id'=>1),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Guest denied before API call');
$loggedIn=true;$wpRoles=array('socio_propietario');
$v=Club_Padel_Plugin::admin_dispatch('liga-eliminar',new FakeRequest(array('id'=>1),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Ordinary WP member denied before lookup regardless of API role');
$wpRoles=array('administrator');$queue[]=actor('administrador','other-user');
$v=Club_Padel_Plugin::admin_dispatch('ligas-listar',new FakeRequest());
check(is_wp_error($v)&&$v->data['status']===403,'Mismatched API identity denied');
$queue[]=actor('socio propietario');$queue[]=response(200,array(array('id'=>3,'nombre'=>'Fixture league','fechaInicio'=>'2026-01-01','fechaFin'=>'2026-01-02','current'=>false,'private'=>'hidden')));
$v=Club_Padel_Plugin::admin_dispatch('ligas-listar',new FakeRequest());
check(!is_wp_error($v)&&$v->data[0]['id']===3&&!isset($v->data[0]['private']),'WP administrator can read management while retaining API owner role');
$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('liga-eliminar',new FakeRequest(array('id'=>1),'GET'));
check(is_wp_error($v)&&$v->data['status']===405&&count($requests)===$n,'Wrong verb denied before lookup');
$queue[]=actor();$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('division-crear',new FakeRequest(array(),'POST',array('nombre'=>'Fixture','rolId'=>1)));
check(is_wp_error($v)&&$v->data['status']===400&&count($requests)===$n+1,'Unexpected request field rejected before mutation');
$wpRoles=array('gestor_liga');$queue[]=actor('socio propietario');$queue[]=response(201,array('id'=>10,'private'=>'hidden'));
$v=Club_Padel_Plugin::admin_dispatch('division-crear',new FakeRequest(array(),'POST',array('nombre'=>'Fixture division')));
check($v->data===array('ok'=>true),'WP league manager with API owner role executes mock league mutation without sensitive data');
$last=$requests[count($requests)-1];check($last[0]==='https://api.example.invalid/divisiones'&&$last[1]['method']==='POST'&&json_decode($last[1]['body'],true)===array('nombre'=>'Fixture division'),'Fixed path and validated body');
$queue[]=actor();$queue[]=response(401,array());$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('resultado-eliminar',new FakeRequest(array('id'=>10),'DELETE'));
check(is_wp_error($v)&&count($requests)===$n+2,'Mutation 401 is not replayed');
check(count($queue)===0,'All admin fixtures used');
fwrite(STDOUT,"PASS $count combined assertions (including separate WordPress management roles and mocked mutations).\n");
$loggedIn=true;$wpRoles=array('gestor_liga');$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('pistas-listar',new FakeRequest());
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'League manager cannot administer courts');
$v=Club_Padel_Plugin::admin_dispatch('cuotas-listar',new FakeRequest(array('roles'=>'socio propietario')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'League manager cannot read financial dues');
$wpRoles=array('administrator');
$queue[]=response(200,array('accessToken'=>'access-fixture-five','refreshToken'=>'refresh-fixture-five'));
$queue[]=actor('socio propietario');$queue[]=response(200,array(array('id'=>1,'nombre'=>'Pista 1','ubicacion'=>'EXTERNA','orden'=>0,'secret'=>'private')));
$v=Club_Padel_Plugin::admin_dispatch('pistas-listar',new FakeRequest());
check($v->data===array(array('id'=>1,'nombre'=>'Pista 1','ubicacion'=>'EXTERNA','orden'=>0)),'Court list projects displayed fields');
$queue[]=actor('socio propietario');$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('pista-crear',new FakeRequest(array(),'POST',array('nombre'=>'Pista','ubicacion'=>'INVALID','orden'=>0)));
check(is_wp_error($v)&&count($requests)===$n+1,'Invalid court location never mutates upstream');
$queue[]=actor('socio propietario');$queue[]=response(201,array('id'=>10,'secret'=>'hidden'));
$v=Club_Padel_Plugin::admin_dispatch('pista-crear',new FakeRequest(array(),'POST',array('nombre'=>'Pista','ubicacion'=>'INTERNA','orden'=>0)));
check($v->data===array('ok'=>true)&&json_decode($requests[count($requests)-1][1]['body'],true)===array('nombre'=>'Pista','ubicacion'=>'INTERNA','orden'=>0),'Mock court mutation uses validated payload');
$queue[]=actor();$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('dia-crear',new FakeRequest(array(),'POST',array('fecha'=>'31/02/2027','descripcion'=>'fixture')));
check(is_wp_error($v)&&count($requests)===$n+1,'Invalid special day never writes');
$queue[]=actor();$queue[]=response(200,array(array('userId'=>7,'username'=>'socio-fixture','rolId'=>2,'rolName'=>'socio propietario','cuotaMensual'=>30,'email'=>'hidden@example.invalid','password'=>'hidden')));
$v=Club_Padel_Plugin::admin_dispatch('usuarios-listar',new FakeRequest());
check(!isset($v->data[0]['email'])&&!isset($v->data[0]['password']),'User list filters credentials and email');
$queue[]=actor();$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('usuario-crear',new FakeRequest(array(),'POST',array('username'=>'fixture','rolId'=>4,'password'=>'unexpected')));
check(is_wp_error($v)&&count($requests)===$n+1,'Unexpected password field never forwarded');
$queue[]=actor();$queue[]=response(200,array(array('id'=>2,'nombre'=>'socio propietario')));
$queue[]=response(200,array(array('userId'=>7,'username'=>'socio-fixture','rolId'=>2,'rolName'=>'socio propietario','cuotaMensual'=>30,
    'cuotas'=>array(array('id'=>21,'fechaPago'=>'22/12/2026','mesPagoCuota'=>'12/2026','metodoPago'=>'CONTADO','usuario'=>array('email'=>'hidden'))))));
$v=Club_Padel_Plugin::admin_dispatch('cuotas-listar',new FakeRequest(array('roles'=>'socio propietario')));
check(!is_wp_error($v)&&$v->data[0]['cuotas'][0]['id']===21&&!isset($v->data[0]['cuotas'][0]['usuario']),'Dues listing only displays authorized fields');
check($requests[count($requests)-1][0]==='https://api.example.invalid/usuarios/buscar-por-roles?roles=socio%20propietario','Role query is encoded and fixed');
function quota_fixture($paid=true){
    return array('userId'=>7,'username'=>'socio-fixture','rolId'=>2,'rolName'=>'socio propietario','cuotaMensual'=>30,
        'cuotas'=>$paid?array(array('id'=>21,'mesPagoCuota'=>'12/2026','fechaPago'=>'22/12/2026','metodoPago'=>'CONTADO')):array());
}
function queue_quota($paid=true){
    global $queue;$queue[]=actor();$queue[]=response(200,quota_fixture($paid));$queue[]=response(200,array(quota_fixture($paid)));
}
queue_quota(true);$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('cuota-eliminar',new FakeRequest(array('user_id'=>7,'cuota_id'=>99),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+3,'Cross-user payment id denied before delete');
queue_quota(true);$queue[]=response(204,array());
$v=Club_Padel_Plugin::admin_dispatch('cuota-eliminar',new FakeRequest(array('user_id'=>7,'cuota_id'=>21),'DELETE'));
check($v->data===array('ok'=>true)&&$requests[count($requests)-1][0]==='https://api.example.invalid/usuarios/7/cuotas/21','Mock delete verifies payment ownership');
$pay=array('cantidad'=>30,'detalle'=>'fixture','metodoPago'=>'CONTADO','fechaPago'=>'22/12/2026','mesPagoCuota'=>'12/2026');
queue_quota(true);$n=count($requests);
$v=Club_Padel_Plugin::admin_dispatch('cuota-pagar',new FakeRequest(array('user_id'=>7),'PUT',$pay));
check(is_wp_error($v)&&$v->data['status']===409&&count($requests)===$n+3,'Already paid month never writes');
queue_quota(false);$n=count($requests);$bad=$pay;$bad['cantidad']=0;
$v=Club_Padel_Plugin::admin_dispatch('cuota-pagar',new FakeRequest(array('user_id'=>7),'PUT',$bad));
check(is_wp_error($v)&&$v->data['status']===409&&count($requests)===$n+3,'Browser cannot forge a different monthly fee');
queue_quota(false);$queue[]=response(201,array('id'=>22));
$v=Club_Padel_Plugin::admin_dispatch('cuota-pagar',new FakeRequest(array('user_id'=>7),'PUT',$pay));
check($v->data===array('ok'=>true)&&$requests[count($requests)-1][0]==='https://api.example.invalid/usuarios/7/cuotas','Mock quota write uses checked account and amount');
check(count($queue)===0,'All club administration fixtures used');
fwrite(STDOUT,"PASS $count combined assertions (including court, users, roles and dues administration).\n");

$bookingMails=array();
function get_user_by($field,$name){return $name==='socio-fixture'?(object)array('ID'=>1,'user_email'=>'fixture@example.invalid'):false;}
function get_user_meta(...$args){return 'fixture-phone';}
function is_email($mail){return strpos($mail,'@')!==false;}
function club_padel_enviar_correo_reserva(...$args){global $bookingMails;$bookingMails[]=$args;return true;}
$routes=array();Club_Padel_Plugin::booking_routes();
check(count($routes)===18,'18 closed calendar and reservation operations');
check($routes['/booking/agenda']['permission_callback']==='__return_true','Guest may display schedule');
$loggedIn=false;$wpRoles=array('subscriber');$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('crear',new FakeRequest(array(),'POST',array()));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Guest cannot book');
$queue[]=response(200,array(array('reservaId'=>1,'pistaId'=>3,'pistaNombre'=>'Pista 3','userName'=>'fixture','slotTime'=>'16:30 - 18:00','clase'=>array('secret'=>'private')),
    array('reservaId'=>2,'pistaId'=>4,'pistaNombre'=>'BAR','userName'=>'private','slotTime'=>'16:30 - 18:00')));
$v=Club_Padel_Plugin::booking_dispatch('agenda',new FakeRequest(array('fecha'=>'22/12/2026')));
check(count($v->data)===1&&!isset($v->data[0]['clase'])&&!isset($v->data[0]['telefono']),'Guest schedule excludes BAR, class details and phone numbers');
$loggedIn=true;$wpRoles=array('subscriber');$queue[]=actor('socio propietario');
$v=Club_Padel_Plugin::booking_dispatch('contexto',new FakeRequest());
check($v->data['username']==='socio-fixture'&&$v->data['rolName']==='socio propietario'&&!$v->data['canManageReservations'],'Context is derived from session and sporting role');
$queue[]=response(404,array());
$v=Club_Padel_Plugin::booking_dispatch('contexto',new FakeRequest());
check($v->data['username']==='socio-fixture'&&$v->data['rolName']==='deportista'&&!$v->data['canManageReservations'],'Verified missing API user gets only existing unprivileged first-booking behavior');
$future=(new DateTimeImmutable('tomorrow',new DateTimeZone('Europe/Madrid')));$date=$future->format('d/m/Y');
$body=array('username'=>'socio-fixture','pistaId'=>3,'fechaReserva'=>$date,'horaInicio'=>'16:30','horaFin'=>'18:00','concepto'=>'Injected');
function res_fixture($owner='socio-fixture',$role='socio propietario',$id=33){
    global $date;return array('id'=>$id,'usuario'=>array('username'=>$owner,'rol'=>array('nombre'=>$role),'password'=>'hidden'),
        'pista'=>array('id'=>3,'nombre'=>'Pista 3'),'fechaReserva'=>$date,'horaInicio'=>'16:30','horaFin'=>'18:00','concepto'=>'');
}
$forged=$body;$forged['username']='other';$queue[]=actor('socio propietario');$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('crear',new FakeRequest(array(),'POST',$forged));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+1,'Ordinary member cannot book for somebody else');
$queue[]=actor('socio propietario');$queue[]=response(200,array('id'=>3,'nombre'=>'Pista 3','ubicacion'=>'INTERNA'));$queue[]=response(200,array());$queue[]=response(200,res_fixture());
$v=Club_Padel_Plugin::booking_dispatch('crear',new FakeRequest(array(),'POST',$body));
$sent=json_decode($requests[count($requests)-1][1]['body'],true);
check($v->data['id']===33&&$v->data['userName']==='socio-fixture'&&$sent['username']==='socio-fixture'&&$sent['concepto']==='','Self booking uses session identity and rejects hidden concept privilege');
check(count($bookingMails)===1&&$bookingMails[0][0]==='fixture@example.invalid','Only successful self booking notifies the verified session user');
$queue[]=actor('socio propietario');$queue[]=response(200,res_fixture('other'));$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('cancelar',new FakeRequest(array('id'=>33,'skipValidation'=>true),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Member cannot cancel an unrelated reservation');
$queue[]=actor('socio propietario');$queue[]=response(200,res_fixture());$queue[]=response(200,array());
$v=Club_Padel_Plugin::booking_dispatch('cancelar',new FakeRequest(array('id'=>33,'skipValidation'=>true),'DELETE'));
check($v->data['ok']===true&&substr($requests[count($requests)-1][0],-20)==='skipValidation=false','Member cannot forge cancellation bypass');
check(count($bookingMails)===2&&$bookingMails[1][5]==='cancelacion','Own confirmed cancellation sends notice');
$wpRoles=array('entrenador');$queue[]=actor('entrenador');$queue[]=response(200,res_fixture('other','entrenador'));$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('liberar',new FakeRequest(array('id'=>33),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Trainer cannot release any other member reservation');
$queue[]=actor('entrenador');$queue[]=response(200,res_fixture('socio-fixture','entrenador'));$queue[]=response(200,array());
$v=Club_Padel_Plugin::booking_dispatch('liberar',new FakeRequest(array('id'=>33),'DELETE'));
check($v->data['ok']===true&&substr($requests[count($requests)-1][0],-19)==='skipValidation=true','Trainer keeps bulk release of their own reservation');
$queue[]=actor('entrenador');$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('pagos',new FakeRequest(array('id'=>33)));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+1,'Trainer cannot view club payments');
$wpRoles=array('administrator');$queue[]=actor('socio propietario');$queue[]=response(200,res_fixture('other'));$queue[]=response(200,array());
$v=Club_Padel_Plugin::booking_dispatch('cancelar',new FakeRequest(array('id'=>33),'DELETE'));
check($v->data['ok']===true&&substr($requests[count($requests)-1][0],-19)==='skipValidation=true','WP administrator may cancel another account reservation without changing their API sporting role');
$queue[]=actor('socio propietario');$queue[]=response(200,array('pagos'=>array(array('id'=>7,'cantidad'=>3,'detalle'=>'fixture','metodoPago'=>'CONTADO','usuario'=>'private'))));
$v=Club_Padel_Plugin::booking_dispatch('pagos',new FakeRequest(array('id'=>33)));
check($v->data['pagos'][0]['id']===7&&!isset($v->data['pagos'][0]['usuario']),'Only fields needed for booking payment UI');
$queue[]=actor('socio propietario');$queue[]=response(200,array('pagos'=>array(array('id'=>7,'cantidad'=>3,'detalle'=>'fixture','metodoPago'=>'CONTADO'))));$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('pago-eliminar',new FakeRequest(array('id'=>33,'payment_id'=>8),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Delete payment cannot target a payment of another reservation');
$wpRoles=array('subscriber');$queue[]=actor('administrador');$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('liberar',new FakeRequest(array('id'=>33),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+1,'Sporting administrator role does not grant WordPress management');
$wpRoles=array('entrenador');$queue[]=actor('entrenador');$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('cerrar',new FakeRequest(array(),'POST',$forged));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+1,'Trainer cannot close a court on another account');
$wpRoles=array('administrator');
$queue[]=actor('socio propietario');$queue[]=actor('deportista','other');
$queue[]=response(200,array('id'=>3,'nombre'=>'Pista 3','ubicacion'=>'INTERNA'));$queue[]=response(200,array());$queue[]=response(200,res_fixture('other','deportista'));
$v=Club_Padel_Plugin::booking_dispatch('crear',new FakeRequest(array(),'POST',$forged));
$sent=json_decode($requests[count($requests)-1][1]['body'],true);
check($v->data['userName']==='other'&&$sent['username']==='other'&&count($bookingMails)===2,'Only explicit WP admin booking on behalf of an existing member can use a different username');
$wpRoles=array('subscriber');$queue[]=actor('socio propietario');$queue[]=response(200,array('id'=>3,'nombre'=>'BAR','ubicacion'=>'INTERNA'));$n=count($requests);
$v=Club_Padel_Plugin::booking_dispatch('crear',new FakeRequest(array(),'POST',$body));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Only WordPress administrator can book BAR');
check(count($queue)===0,'All booking fixtures used');
fwrite(STDOUT,"PASS $count combined assertions (including booking ownership and notifications).\n");
$routes=array();Club_Padel_Plugin::class_routes();
check(count($routes)===9,'Nine named class routes');
function class_actor_fixture($role='socio propietario',$id=7){
    return response(200,array('username'=>'socio-fixture','rolName'=>$role,'userId'=>$id));
}
$zone=new DateTimeZone('Europe/Madrid');$future=(new DateTimeImmutable('now',$zone))->modify('+3 days');
$past=(new DateTimeImmutable('now',$zone))->modify('-3 days');$soon=(new DateTimeImmutable('now',$zone))->modify('+2 hours');
function class_fixture($trainer='socio-fixture',$players=array(),$date=null,$time='16:00',$id=5){
    global $future;
    return array('id'=>$id,'fecha'=>$date??$future->format('Y-m-d'),'horaInicio'=>$time,'entrenadorUsername'=>$trainer,'jugadores'=>$players);
}
$player=array('jugadorId'=>7,'username'=>'socio-fixture','pagoEstado'=>'CONTADO','email'=>'hidden@example.invalid');
$other=array('jugadorId'=>8,'username'=>'other','pagoEstado'=>'TARJETA');
$loggedIn=false;$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('lista',new FakeRequest());
check(is_wp_error($v)&&count($requests)===$n,'Classes require authenticated session');
$loggedIn=true;$wpRoles=array('subscriber');
$queue[]=class_actor_fixture();$queue[]=response(200,array(class_fixture('trainer',array($player,$other)),
    class_fixture('trainer',array($other),$past->format('Y-m-d'),'16:00',6),
    class_fixture('trainer',array($player),$past->format('Y-m-d'),'16:00',7)));
$v=Club_Padel_Plugin::class_dispatch('lista',new FakeRequest());
check(count($v->data)===2&&$v->data[0]['jugadores'][0]['jugadorId']===7&&!isset($v->data[0]['jugadores'][1]['jugadorId'])&&
    !isset($v->data[0]['jugadores'][0]['pagoEstado'])&&!isset($v->data[0]['jugadores'][0]['email']),'Member class list retains only own past history and hides unrelated ids, payment states and email');
$queue[]=class_actor_fixture();$queue[]=response(200,class_fixture('trainer'));$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('apuntar',new FakeRequest(array('id'=>5,'jugador_id'=>8),'PUT'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Member cannot enrol another user');
$queue[]=class_actor_fixture();$queue[]=response(200,class_fixture('trainer'));$queue[]=response(200,class_fixture('trainer',array($player)));
$v=Club_Padel_Plugin::class_dispatch('apuntar',new FakeRequest(array('id'=>5,'jugador_id'=>7),'PUT'));
check($v->data===array('ok'=>true)&&$requests[count($requests)-1][0]==='https://api.example.invalid/clases/5/jugadores/7','Member mock enrolment uses matched identity');
$queue[]=class_actor_fixture();$queue[]=response(200,class_fixture('trainer',array($player),$soon->format('Y-m-d'),$soon->format('H:i')));$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('baja',new FakeRequest(array('id'=>5,'jugador_id'=>7),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===412&&count($requests)===$n+2,'Member departure blocked within 18 hours before class');
$queue[]=class_actor_fixture();$queue[]=response(200,class_fixture('trainer',array($player)));$queue[]=response(200,array());
$v=Club_Padel_Plugin::class_dispatch('baja',new FakeRequest(array('id'=>5,'jugador_id'=>7),'DELETE'));
check($v->data===array('ok'=>true),'Member may leave their own class outside the deadline');
$wpRoles=array('entrenador');$queue[]=class_actor_fixture('entrenador');$queue[]=response(200,class_fixture('other-trainer',array($player)));$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('cancelar',new FakeRequest(array('id'=>5),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Trainer cannot cancel another trainer class');
$queue[]=class_actor_fixture('entrenador');$queue[]=response(200,class_fixture('socio-fixture',array($player)));$queue[]=response(204,array());
$v=Club_Padel_Plugin::class_dispatch('cancelar',new FakeRequest(array('id'=>5),'DELETE'));
check($v->data===array('ok'=>true),'Trainer may cancel own future class');
$queue[]=class_actor_fixture('entrenador');$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('crear',new FakeRequest(array(),'POST',array('fecha'=>$future->format('Y-m-d'),'horaInicio'=>'16:30','entrenadorId'=>88)));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+1,'Trainer may not forge trainer id');
$queue[]=class_actor_fixture('entrenador');$queue[]=response(201,class_fixture());
$v=Club_Padel_Plugin::class_dispatch('crear',new FakeRequest(array(),'POST',array('fecha'=>$future->format('Y-m-d'),'horaInicio'=>'16:30','entrenadorId'=>7)));
check($v->data===array('ok'=>true)&&json_decode($requests[count($requests)-1][1]['body'],true)['entrenadorId']===7,'Class creation uses authenticated trainer id');
$queue[]=class_actor_fixture('entrenador');$queue[]=response(200,array(class_fixture('socio-fixture',array($other),$past->format('Y-m-d'))));
$v=Club_Padel_Plugin::class_dispatch('pagos',new FakeRequest());
check($v->data[0]['jugadores'][0]['pagoEstado']==='TARJETA'&&$requests[count($requests)-1][0]==='https://api.example.invalid/clases?entrenador=socio-fixture','Trainer sees own class payments only');
$queue[]=class_actor_fixture('entrenador');$queue[]=response(200,class_fixture('other-trainer',array($other)));$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('pagar',new FakeRequest(array('id'=>5,'jugador_id'=>8,'modalidad'=>'CONTADO'),'PUT'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Trainer cannot modify other trainer payments');
$queue[]=class_actor_fixture('entrenador');$queue[]=response(200,class_fixture('socio-fixture',array($other)));$n=count($requests);
$v=Club_Padel_Plugin::class_dispatch('pagar',new FakeRequest(array('id'=>5,'jugador_id'=>9,'modalidad'=>'CONTADO'),'PUT'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Only enrolled pupil payment can be modified');
$queue[]=class_actor_fixture('entrenador');$queue[]=response(200,class_fixture('socio-fixture',array($other)));$queue[]=response(200,array());
$v=Club_Padel_Plugin::class_dispatch('pagar',new FakeRequest(array('id'=>5,'jugador_id'=>8,'modalidad'=>'CONTADO'),'PUT'));
check($v->data===array('ok'=>true)&&$requests[count($requests)-1][0]==='https://api.example.invalid/clases/5/jugadores/8/pagado?modalidad=CONTADO','Mock own class payment with fixed modality');
check(count($queue)===0,'All class fixtures used');
fwrite(STDOUT,"PASS $count combined assertions (including class ownership, enrolment and payment authorization).\n");
$routes=array();Club_Padel_Plugin::league_routes();
check(count($routes)===13,'Thirteen explicit league routes');
check($routes['/league/sin-pareja-crear']['permission_callback']==='__return_true'&&$routes['/league/master-crear']['permission_callback']==='__return_true','Guest signup intentionally remains public');
check($routes['/league/parejas-partido']['permission_callback']==='__return_true'&&$routes['/league/resultado-crear']['permission_callback']==='__return_true','Guest score form routes intentionally public');
$loggedIn=false;$wpRoles=array('subscriber');$_SERVER['REMOTE_ADDR']='192.0.2.1';
$record=array('id'=>14,'jugador'=>'Fixture','telefono'=>'600000000','torneo'=>'Liga','categoria'=>'');
$queue[]=response(200,array($record));
$v=Club_Padel_Plugin::league_dispatch('sin-pareja',new FakeRequest());
check($v->data===array(array('jugador'=>'Fixture')),'Public list exposes player names only');
$master=array('id'=>15,'torneo'=>'Master','jugador1'=>'Fixture A','jugador2'=>'Fixture B','categoria'=>'Oro');
$queue[]=response(200,array($master));
$v=Club_Padel_Plugin::league_dispatch('master',new FakeRequest());
check($v->data===array(array('jugador1'=>'Fixture A','jugador2'=>'Fixture B','categoria'=>'Oro')),'Public Master list restricted to names and category');
$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('sin-pareja-eliminar',new FakeRequest(array('id'=>14),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Guest cannot delete a signup');
$v=Club_Padel_Plugin::league_dispatch('resultado-crear',new FakeRequest(array(),'POST',array()));
check(is_wp_error($v)&&count($requests)===$n,'Malformed guest result rejected before upstream');
$signup=$record;unset($signup['id']);
$queue[]=response(201,$record);
$v=Club_Padel_Plugin::league_dispatch('sin-pareja-crear',new FakeRequest(array(),'POST',$signup));
check($v->data===array('ok'=>true)&&json_decode($requests[count($requests)-1][1]['body'],true)==$signup,'Public signup uses fixed Liga fields');
$m=$master;unset($m['id']);
$queue[]=response(201,$master);
$v=Club_Padel_Plugin::league_dispatch('master-crear',new FakeRequest(array(),'POST',$m));
check($v->data===array('ok'=>true),'Guest can enter Master');
$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('master-crear',new FakeRequest(array(),'POST',array_merge($m,array('categoria'=>'INVALID'))));
check(is_wp_error($v)&&count($requests)===$n,'Invalid category never touches upstream');
$loggedIn=true;$wpRoles=array('subscriber');$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('sin-pareja-admin',new FakeRequest());
check(is_wp_error($v)&&count($requests)===$n,'Subscriber cannot see signup phone');
$wpRoles=array('administrator');
$queue[]=actor('socio propietario');$queue[]=response(200,array($record));
$v=Club_Padel_Plugin::league_dispatch('sin-pareja-admin',new FakeRequest());
check($v->data[0]['telefono']==='600000000'&&$v->data[0]['id']===14,'WP administrator can manage signup');
$queue[]=actor('socio propietario');$queue[]=response(200,array(array_merge($record,array('torneo'=>'Other'))));$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('sin-pareja-eliminar',new FakeRequest(array('id'=>14),'DELETE'));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n+2,'Cannot delete records in another tournament');
$queue[]=actor('socio propietario');$queue[]=response(200,array($record));$queue[]=response(204,array());
$v=Club_Padel_Plugin::league_dispatch('sin-pareja-eliminar',new FakeRequest(array('id'=>14),'DELETE'));
check($v->data===array('ok'=>true),'Authorized signup deletion constrained to selected tournament');
$loggedIn=false;$wpRoles=array('subscriber');
$cls=array(array('pareja'=>array('id'=>10),'division'=>array('id'=>3)),array('parejaId'=>11,'divisionId'=>3),array('parejaId'=>12,'divisionId'=>4));
$pairs=array(array('parejaId'=>10,'jugador1'=>array('nombre'=>'A'),'jugador2'=>array('nombre'=>'B')),
    array('parejaId'=>11,'jugador1'=>array('nombre'=>'C'),'jugador2'=>array('nombre'=>'D')),array('parejaId'=>12));
$score=array('divisionId'=>3,'ligaId'=>1,'pareja1Id'=>10,'pareja2Id'=>11,
  'set1P1'=>6,'set1P2'=>4,'set2P1'=>6,'set2P2'=>2,'set3P1'=>0,'set3P2'=>0,'esNoJugado'=>false);
$queue[]=response(200,$cls);$queue[]=response(200,$pairs);
$v=Club_Padel_Plugin::league_dispatch('parejas-partido',new FakeRequest(array('liga_id'=>1,'division_id'=>3)));
check(array_column($v->data,'parejaId')===array(10,11),'Pairs restricted to league classification and division');
$queue[]=response(200,$cls);$queue[]=response(200,$pairs);$queue[]=response(201,array('id'=>22));
$v=Club_Padel_Plugin::league_dispatch('resultado-crear',new FakeRequest(array(),'POST',$score));
check($v->data===array('ok'=>true)&&json_decode($requests[count($requests)-1][1]['body'],true)===$score,'Guest may register a valid result without WordPress login');
$queue[]=response(200,$cls);$queue[]=response(200,$pairs);$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('resultado-crear',new FakeRequest(array(),'POST',array_merge($score,array('pareja2Id'=>12))));
check(is_wp_error($v)&&count($requests)===$n+2,'Pair outside division cannot be recorded');
$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('resultado-crear',new FakeRequest(array(),'POST',array_merge($score,array('set1P1'=>8))));
check(is_wp_error($v)&&count($requests)===$n,'Invalid score rejected before API calls');
$resultKey='cp_result_'.hash_hmac('sha256',$_SERVER['REMOTE_ADDR'],wp_salt('nonce'));
$signupKey='cp_signup_'.hash_hmac('sha256',$_SERVER['REMOTE_ADDR'],wp_salt('nonce'));
check(isset($transients[$resultKey])&&isset($transients[$signupKey]),'Independent rate counters for scores and signups');
set_transient($resultKey,20,300);$n=count($requests);
$v=Club_Padel_Plugin::league_dispatch('resultado-crear',new FakeRequest(array(),'POST',$score));
check(is_wp_error($v)&&$v->data['status']===429&&count($requests)===$n,'Rate-limited public result never reaches upstream');
check(count($queue)===0,'All league fixtures used');
fwrite(STDOUT,"PASS $count combined assertions (including public registration and public results).\n");
