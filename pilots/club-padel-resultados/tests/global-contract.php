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
}
class WP_REST_Server { const READABLE = 'GET'; }
class FakeResponse {
    public $data, $headers = array();
    public function __construct($data) { $this->data=$data; }
    public function header($name,$value) { $this->headers[$name]=$value; }
}
class FakeRequest {
    private $params;
    public function __construct($params = array()) { $this->params=$params; }
    public function get_param($k) { return $this->params[$k] ?? null; }
}
$allowed=false; $loggedIn=false; $requests=array(); $queue=array(); $transients=array(); $routes=array();
function add_action(...$a) {}
function add_shortcode(...$a) {}
function register_rest_route($ns,$path,$args) { global $routes; $routes[$path]=$args; }
function is_user_logged_in() { global $loggedIn; return $loggedIn; }
function current_user_can($cap) { global $allowed,$loggedIn; return $cap==='read' ? $loggedIn : $allowed && $cap==='manage_options'; }
function wp_get_current_user() { global $loggedIn; return (object) array('user_login'=>$loggedIn?'socio-fixture':''); }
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
$count=0;
function check($ok,$msg) {
    global $count;
    if (!$ok) { fwrite(STDERR,"FAIL: $msg\n"); exit(1); }
    ++$count;
}
require __DIR__.'/../club-padel-resultados.php';
Club_Padel_Resultados_Pilot::routes();
check(count($routes)===3,'Only three routes');
check(array_keys($routes)===array('/ligas','/divisiones','/resultados'),'Fixed route allowlist');
foreach($routes as $route) check($route['methods']==='GET','Read only');
check(!Club_Padel_Resultados_Pilot::allowed(),'Guest rejected');
$v=Club_Padel_Resultados_Pilot::read('ligas',new FakeRequest());
check(is_wp_error($v) && $v->data['status']===403 && count($requests)===0,'Guest never calls upstream');
$loggedIn=true;
check(!Club_Padel_Resultados_Pilot::allowed(),'Logged-in non-admin rejected by default');
$allowed=true;
check(Club_Padel_Resultados_Pilot::allowed(),'Authorized admin accepted');
check(!$routes['/resultados']['args']['liga_id']['validate_callback']('../auth/login'),'Invalid ID rejected by REST validator');
$v=Club_Padel_Resultados_Pilot::read('resultados',new FakeRequest(array('liga_id'=>'../../auth/login')));
check(is_wp_error($v) && $v->data['status']===400 && count($requests)===0,'Invalid ID never calls upstream');
$v=Club_Padel_Resultados_Pilot::read('admin',new FakeRequest());
check(is_wp_error($v) && $v->data['status']===404 && count($requests)===0,'Unknown route rejected');
$queue[]=response(200,array('accessToken'=>'access-fixture-one','refreshToken'=>'refresh-fixture'));
$queue[]=response(200,array(array('id'=>1,'nombre'=>'Liga ficticia','current'=>true,'secret'=>'private fixture')));
$v=Club_Padel_Resultados_Pilot::read('ligas',new FakeRequest());
check($v->data===array(array('id'=>1,'nombre'=>'Liga ficticia','current'=>true)),'League fields explicitly allowed');
check($v->headers['Cache-Control']==='private, no-store, max-age=0','No shared caching');
check($requests[0][0]==='https://api.example.invalid/auth/login' && $requests[0][1]['method']==='POST','Server logs in once');
check(json_decode($requests[0][1]['body'],true)===array('username'=>'fixture-read-user','password'=>'fixture-password'),'Auth request correct');
check($requests[1][1]['headers']['Authorization']==='Bearer access-fixture-one' && $requests[1][1]['redirection']===0,'JWT transmitted to upstream only; redirects disabled');
$queue[]=response(200,array(array('id'=>2,'nombre'=>'Tercera','extra'=>'private')));
$v=Club_Padel_Resultados_Pilot::read('divisiones',new FakeRequest());
check(count($requests)===3 && $v->data===array(array('id'=>2,'nombre'=>'Tercera')),'Token reused on next page; division fields filtered');
$fixture=array('division'=>array('id'=>2,'private'=>true),'pareja1'=>array('jugador1'=>array('nombre'=>'A','email'=>'hidden@example.invalid'),'jugador2'=>array('nombre'=>'B')),'pareja2'=>array('jugador1'=>array('nombre'=>'C'),'jugador2'=>array('nombre'=>'D')),'set1P1'=>6,'set1P2'=>4,'set2P1'=>6,'set2P2'=>2,'set3P1'=>null,'private'=>true);
$queue[]=response(401,array('secret'=>'private error'));
$queue[]=response(200,array('accessToken'=>'access-fixture-two','refreshToken'=>'refresh-fixture-two'));
$queue[]=response(200,array($fixture));
$v=Club_Padel_Resultados_Pilot::read('resultados',new FakeRequest(array('liga_id'=>'1')));
check($requests[4][0]==='https://api.example.invalid/auth/refresh','401 uses refresh');
check(json_decode($requests[4][1]['body'],true)===array('refreshToken'=>'refresh-fixture'),'Refresh token sent from server');
check($requests[5][1]['headers']['Authorization']==='Bearer access-fixture-two','New token reused for retry');
check($v->data[0]['set3P1']===null && $v->data[0]['set3P2']===null,'Missing third set preserved');
check($v->data[0]['pareja1']['jugador1']===array('nombre'=>'A') && !isset($v->data[0]['private']),'Nested private data not returned');
$queue[]=response(401,array());
$queue[]=response(401,array());
$queue[]=response(200,array('accessToken'=>'access-fixture-three','refreshToken'=>'refresh-fixture-three'));
$queue[]=response(200,array());
$v=Club_Padel_Resultados_Pilot::read('divisiones',new FakeRequest());
check($requests[8][0]==='https://api.example.invalid/auth/login' && $v->data===array(),'Expired refresh triggers one login');
$queue[]=new WP_Error('timeout','server internals',array());
$v=Club_Padel_Resultados_Pilot::read('ligas',new FakeRequest());
check(is_wp_error($v) && $v->data['status']===502 && strpos($v->message,'server internals')===false,'Upstream failure is generic, not empty array');
$queue[]=response(200,array(array('id'=>'x','nombre'=>'Bad')));
$v=Club_Padel_Resultados_Pilot::read('ligas',new FakeRequest());
check(is_wp_error($v),'Malformed response not presented as empty results');
$queue[]=response(401,array());
$queue[]=response(200,array('accessToken'=>'access-fixture-four','refreshToken'=>'refresh-fixture-four'));
$queue[]=response(401,array());
$n=count($requests);
$v=Club_Padel_Resultados_Pilot::read('ligas',new FakeRequest());
check(is_wp_error($v) && count($requests)===$n+3,'Only one retry on repeated 401');
check(count($queue)===0,'No unused mock responses');
fwrite(STDOUT,"PASS: $count assertions (PHP; simulated WordPress HTTP/session).\n");

$routes=array();
Club_Padel_Resultados_Pilot::global_routes();
check(count($routes)===7,'Global gateway exposes exactly 7 named GET routes');
foreach($routes as $route) check($route['methods']==='GET','No global writes');
$loggedIn=false;$allowed=false;
$n=count($requests);
$v=Club_Padel_Resultados_Pilot::global_read('mis-reservas',new FakeRequest(array('username'=>'other')));
check(is_wp_error($v)&&$v->data['status']===403&&count($requests)===$n,'Guest cannot access reservations');
check($routes['/ligas']['permission_callback']==='__return_true','Existing public reads explicitly allowed');
$queue[]=response(200,array(array('nombre'=>'Player fixture','puntos'=>1.25,'divisionId'=>2,'email'=>'hidden@example.invalid')));
$v=Club_Padel_Resultados_Pilot::global_read('puntos-jugadores',new FakeRequest());
check($v->data===array(array('nombre'=>'Player fixture','puntos'=>1.25,'divisionId'=>2)),'Public player points project only display fields');
$queue[]=response(200,array(array('jugador1'=>array('nombre'=>'A','email'=>'hidden'),'jugador2'=>array('nombre'=>'B'),'puntosJugador1'=>3,'puntosJugador2'=>2,'divisionId'=>2,'private'=>1)));
$v=Club_Padel_Resultados_Pilot::global_read('puntos-parejas',new FakeRequest());
check($v->data[0]['jugador1']===array('nombre'=>'A')&&!isset($v->data[0]['private']),'Pair projection drops private fields');
$queue[]=response(200,array(array('division'=>array('nombre'=>'Tercera','id'=>2),'pareja'=>array('jugador1'=>array('nombre'=>'A'),'jugador2'=>array('nombre'=>'B'),'secret'=>'hidden'),'puntos'=>-8,'partidosJugados'=>0,'private'=>1)));
$v=Club_Padel_Resultados_Pilot::global_read('clasificacion',new FakeRequest(array('liga_id'=>'7')));
check($v->data[0]['puntos']===-8&&!isset($v->data[0]['pareja']['secret'])&&!isset($v->data[0]['private']),'Classification negative points and minimal fields');
check($requests[count($requests)-1][0]==='https://api.example.invalid/clasificaciones?ligaId=7','Fixed classification query');
$n=count($requests);$v=Club_Padel_Resultados_Pilot::global_read('clasificacion',new FakeRequest(array('liga_id'=>'7&admin=true')));
check(is_wp_error($v)&&count($requests)===$n,'Invalid classification query rejected');
$loggedIn=true;
$queue[]=response(200,array(array('usuario'=>array('username'=>'socio-fixture','email'=>'private','rol'=>array('nombre'=>'socio')),'pista'=>array('nombre'=>'Pista 1','id'=>9),'fechaReserva'=>'01/01/2027','clase'=>array('jugadores'=>array(array('nombre'=>'other'),array('nombre'=>'third'))),'concepto'=>'personal')));
$v=Club_Padel_Resultados_Pilot::global_read('mis-reservas',new FakeRequest(array('username'=>'other')));
check(!is_wp_error($v)&&$requests[count($requests)-1][0]==='https://api.example.invalid/reservas/usuario/socio-fixture','Server derives identity and ignores browser username');
check($v->data[0]['clase']['jugadores']===array(null,null)&&!isset($v->data[0]['usuario']['email'])&&!isset($v->data[0]['pista']['id']),'No participant identities or private fields');
$queue[]=response(200,array(array('usuario'=>array('username'=>'other'))));
$v=Club_Padel_Resultados_Pilot::global_read('mis-reservas',new FakeRequest());
check(is_wp_error($v),'Cross-account response fails closed');
$n=count($requests);$v=Club_Padel_Resultados_Pilot::global_read('admin',new FakeRequest());
check(is_wp_error($v)&&count($requests)===$n,'No generic proxy');
check(count($queue)===0,'All global fixtures used');
fwrite(STDOUT,"PASS: $count combined assertions (pilot and global PHP).\\n");
