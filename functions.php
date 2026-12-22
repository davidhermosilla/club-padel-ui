<?php
/**
 * Inspiro functions and definitions
 *
 * @link https://developer.wordpress.org/themes/basics/theme-functions/
 *
 * @package Inspiro
 * @since Inspiro 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Define Constants
 */
define( 'INSPIRO_THEME_VERSION', '1.9.1' );
define( 'INSPIRO_THEME_DIR', trailingslashit( get_template_directory() ) );
define( 'INSPIRO_THEME_URI', trailingslashit( esc_url( get_template_directory_uri() ) ) );
define( 'INSPIRO_THEME_ASSETS_URI', INSPIRO_THEME_URI . 'dist' );

// This theme requires WordPress 5.3 or later.
if ( version_compare( $GLOBALS['wp_version'], '5.3', '<' ) ) {
	require INSPIRO_THEME_DIR . 'inc/back-compat.php';
}

/**
 * Recommended Plugins
 */
require INSPIRO_THEME_DIR . 'inc/classes/class-tgm-plugin-activation.php';

/**
 * Setup helper functions.
 */
require INSPIRO_THEME_DIR . 'inc/common-functions.php';

/**
 * Setup theme media.
 */
require INSPIRO_THEME_DIR . 'inc/theme-media.php';

/**
 * Enqueues scripts and styles
 */
require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-enqueue-scripts.php';

/**
 * Functions and definitions.
 */
require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-after-setup-theme.php';

/**
 * Handle SVG icons.
 */
require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-svg-icons.php';

/**
 * Implement the Custom Header feature.
 */
require INSPIRO_THEME_DIR . 'inc/custom-header.php';

/**
 * Custom template tags for this theme.
 */
require INSPIRO_THEME_DIR . 'inc/template-tags.php';

/**
 * Additional features to allow styling of the templates.
 */
require INSPIRO_THEME_DIR . 'inc/template-functions.php';

/**
 * Custom template shortcode tags for this theme
 */
//require INSPIRO_THEME_DIR . 'inc/shortcodes.php';

/**
 * Customizer additions.
 */
require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-font-family-manager.php';
require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-fonts-manager.php';
require INSPIRO_THEME_DIR . 'inc/customizer-functions.php';
require INSPIRO_THEME_DIR . 'inc/customizer/class-inspiro-customizer-control-base.php';
require INSPIRO_THEME_DIR . 'inc/customizer/class-inspiro-customizer.php';

/**
 * SVG icons functions and filters.
 */
require INSPIRO_THEME_DIR . 'inc/icon-functions.php';

/**
 * Theme admin notices and info page
 */
if ( is_admin() ) {
	require INSPIRO_THEME_DIR . 'inc/admin-notice.php';
	require INSPIRO_THEME_DIR . 'inc/theme-info-page.php';

	if ( current_user_can( 'manage_options' ) ) {
		require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-notices.php';
		require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-notice-review.php';
	}
}

/**
 * Theme Upgrader
 */
require INSPIRO_THEME_DIR . 'inc/classes/class-inspiro-theme-upgrader.php';

/**
 * Inline theme css generated dynamically
 */
require INSPIRO_THEME_DIR . 'inc/dynamic-css/body.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/logo.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/headings.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/hero-header-title.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/hero-header-desc.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/hero-header-button.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/main-menu.php';
require INSPIRO_THEME_DIR . 'inc/dynamic-css/mobile-menu.php';

function usernametojavascript() {
    // Asegúrate de que el script de JavaScript está registrado
    wp_enqueue_script('mi-script-js', get_template_directory_uri() . '/js/mi-script.js', array(), '1.0.0', true);

    // Obtén el usuario actual de WordPress
    $current_user = wp_get_current_user();

    // Pasa el username al script JS
    wp_localize_script('mi-script-js', 'wpData', array(
        'username' => $current_user->user_login,
    ));
}
add_action('wp_enqueue_scripts', 'usernametojavascript');

function encolar_inscripcion_torneo_script() {
    // Encola el archivo JavaScript personalizado.
    wp_enqueue_script(
        'inscripcion-torneo-script', // Identificador único.
        get_template_directory_uri() . '/js/inscripcion-torneo.js', // Ruta al archivo JavaScript.
        array( 'jquery' ), // Dependencias (asegúrate de incluir jQuery).
        null, // Versión del script (opcional).
        true // Carga el script en el footer.
    );

    // Proporciona la URL AJAX a JavaScript.
    wp_localize_script( 'inscripcion-torneo-script', 'ajaxurl', array('ajaxurl' => admin_url( 'admin-ajax.php' ),
    ));
}
add_action( 'wp_enqueue_scripts', 'encolar_inscripcion_torneo_script' );

function encolar_apuntar_resultados_liga_script() {
    // Encola el archivo JavaScript personalizado.
    wp_enqueue_script(
        'apuntar-resultados', // Identificador único.
        get_template_directory_uri() . '/js/apuntar-resultados-api.js', // Ruta al archivo JavaScript.
        array( 'jquery' ), // Dependencias (asegúrate de incluir jQuery).
        filemtime(get_template_directory() . '/js/apuntar-resultados-api.js'), // Versión del script (opcional).
        true // Carga el script en el footer.
    );

    // Proporciona la URL AJAX a JavaScript.
    wp_localize_script( 'apuntar-resultados', 'ajaxurl', array('ajaxurl' => admin_url( 'admin-ajax.php' ),
    ));
}
add_action( 'wp_enqueue_scripts', 'encolar_apuntar_resultados_liga_script' );

add_action('wp_head', function () {
    ?>
    <script type="text/javascript">
        const club_ajaxurl = "<?php echo admin_url('admin-ajax.php'); ?>";
    </script>
    <?php
});

// Internal booking notification helper. Only the server-side booking gateway calls this
// after a confirmed operation. The temporary, authenticated legacy handlers below support rollback.
function club_padel_enviar_correo_reserva($para, $asunto, $pista, $fecha, $hora, $tipo) {
    $para = sanitize_email($para);
    $asunto = sanitize_text_field($asunto);
    $pista = sanitize_text_field($pista);
    $fecha = sanitize_text_field($fecha);
    $hora = sanitize_text_field($hora);
    $tipo = sanitize_text_field($tipo);
    if (!is_email($para) || !in_array($tipo, array('reserva','cancelacion'), true)) return false;
    $titulo = $tipo === 'cancelacion' ? 'Reserva Cancelada' : 'Reserva Confirmada';
    $mensaje_principal = $tipo === 'cancelacion'
        ? "Lamentamos informarte que tu reserva ha sido cancelada:"
        : "Tu reserva ha sido confirmada con los siguientes detalles:";
    $color_fondo = $tipo === 'cancelacion' ? '#b30000' : '#003f7f';

    // Separar hora de inicio y fin
    $horas = array_map('trim', explode('-', $hora));
    if (count($horas) !== 2) return false;
    list($hora_inicio, $hora_fin) = $horas;
    $inicio = DateTime::createFromFormat('!d/m/Y H:i', "$fecha $hora_inicio");
    $fin = DateTime::createFromFormat('!d/m/Y H:i', "$fecha $hora_fin");
    if (!$inicio || !$fin || $fin <= $inicio) return false;
	
	$inicio_str = $inicio->format('Ymd\THis'); // sin la Z
	$fin_str = $fin->format('Ymd\THis');       // sin la Z

    $calendar_url = '';
    $ics_file = '';
    $attachments = [];

    if ($tipo !== 'cancelacion' && $inicio && $fin) {
        // Generar enlace Google Calendar
		$inicio_str = $inicio->format('Ymd\THis'); // sin la Z
		$fin_str = $fin->format('Ymd\THis');       // sin la 
        $calendar_url = 'https://www.google.com/calendar/render?action=TEMPLATE'
            . '&text=' . rawurlencode("Reserva en Club Pádel Andújar")
            . '&dates=' . $inicio_str . '/' . $fin_str
            . '&details=' . rawurlencode("Reserva de pista $pista el $fecha a las $hora")
            . '&location=' . rawurlencode("Club Pádel Andújar, Andújar");

        // Crear archivo ICS y adjuntar
        $ics_content = "BEGIN:VCALENDAR
VERSION:2.0
PRODID:-//Club Padel Andújar//Reservas//ES
BEGIN:VEVENT
UID:" . uniqid() . "
DTSTAMP:" . gmdate("Ymd\THis\Z") . "
DTSTART:" . $inicio_str . "
DTEND:" . $fin_str . "
SUMMARY:Reserva en Club Pádel Andújar
DESCRIPTION:Reserva pista $pista el $fecha de $hora
LOCATION:Club Pádel Andújar
STATUS:CONFIRMED
SEQUENCE:0
BEGIN:VALARM
TRIGGER:-PT15M
DESCRIPTION:Recordatorio de pista
ACTION:DISPLAY
END:VALARM
END:VEVENT
END:VCALENDAR";

        $tmp = tempnam(sys_get_temp_dir(), 'club-reserva-');
        if ($tmp !== false) {
            $ics_file = $tmp . '.ics';
            if (rename($tmp, $ics_file) && file_put_contents($ics_file, $ics_content) !== false) {
                $attachments[] = $ics_file;
            } elseif (file_exists($tmp)) {
                unlink($tmp);
            }
        }
    }

    $pista_html = esc_html($pista);
    $fecha_html = esc_html($fecha);
    $hora_html = esc_html($hora);
    $calendar_url = esc_url($calendar_url);
    // Construir HTML del mensaje
    $mensaje_html = "
    <html>
    <head>
      <style>
        .reserva-container {
            font-family: Arial, sans-serif;
            color: #333;
            max-width: 600px;
            margin: 0 auto;
            border: 1px solid #ddd;
            border-radius: 10px;
            overflow: hidden;
        }
        .reserva-header {
            background-color: $color_fondo;
            padding: 20px;
            text-align: center;
            color: white;
        }
        .reserva-header img {
            max-height: 80px;
            border-radius: 8px;
            margin-bottom: 10px;
        }
        .reserva-body {
            padding: 20px;
            background-color: #f9f9f9;
        }
        .reserva-body p {
            font-size: 16px;
        }
        .reserva-table {
            width: 100%;
            margin-top: 15px;
            border-collapse: collapse;
        }
        .reserva-table th, .reserva-table td {
            text-align: left;
            padding: 10px;
            border-bottom: 1px solid #ddd;
        }
        .reserva-footer {
            padding: 15px;
            background-color: #eee;
            text-align: center;
            font-size: 13px;
            color: #666;
        }
      </style>
    </head>
    <body>
      <div class='reserva-container'>
        <div class='reserva-header'>
          <img src='$logo_url' alt='Club Pádel Andújar'>
          <h2>$titulo</h2>
        </div>
        <div class='reserva-body'>
          <p>Hola,</p>
          <p>$mensaje_principal</p>
          <table class='reserva-table'>
            <tr><th>Pista</th><td>$pista_html</td></tr>
            <tr><th>Fecha</th><td>$fecha_html</td></tr>
            <tr><th>Hora</th><td>$hora_html</td></tr>
          </table>";

    if ($calendar_url) {
        $mensaje_html .= "<p><a href='$calendar_url' target='_blank' style='padding:10px 15px; background-color:#007BFF; color:white; text-decoration:none; border-radius:5px;'>Añadir al Google Calendar</a></p>";
    }

    $mensaje_html .= "
        </div>
        <div class='reserva-footer'>
          Club Pádel Andújar – <a href='https://clubpadelandujar.com'>clubpadelandujar.com</a>
        </div>
      </div>
    </body>
    </html>
    ";

    $headers = [
        'Content-Type: text/html; charset=UTF-8',
        'From: Club Padel Andújar <contacto@clubpadelandujar.com>',
        'Reply-To: contacto@clubpadelandujar.com'
    ];

    try {
        return wp_mail($para, $asunto, $mensaje_html, $headers, $attachments);
    } finally {
        if (!empty($ics_file) && file_exists($ics_file)) {
            unlink($ics_file);
        }
    }
}


// Compatibility for already-loaded reservation pages and emergency HTML rollback.
// No anonymous email and no arbitrary recipients. Retire after the new page is verified.
function mi_funcion_enviar_correo() {
    $actor = wp_get_current_user();
    $para = sanitize_email($_POST['para'] ?? '');
    if (!is_user_logged_in() || !$para || strcasecmp($para, $actor->user_email) !== 0) {
        wp_send_json_error(array('message'=>'Operación no permitida'),403);
    }
    $tipo=sanitize_text_field($_POST['tipo']??'reserva');
    $asunto=$tipo==='cancelacion'?'Cancelación de tu reserva en Club Pádel Andújar':'Confirmación de tu reserva en Club Pádel Andújar';
    $enviado=club_padel_enviar_correo_reserva($para,$asunto,$_POST['pista']??'',$_POST['fecha']??'',$_POST['hora']??'',$tipo);
    wp_send_json_success(array('enviado'=>$enviado));
}
add_action('wp_ajax_enviar_correo_custom','mi_funcion_enviar_correo');

function obtener_email_usuario() {
    $actor=wp_get_current_user();
    $username=sanitize_text_field($_POST['username']??'');
    if(!is_user_logged_in()||$username===''||
        (strcasecmp($username,$actor->user_login)!==0&&!in_array('administrator',(array)$actor->roles,true))){
        wp_send_json_error(array('message'=>'Operación no permitida'),403);
    }
    $user=get_user_by('login',$username);
    if(!$user)wp_send_json_error('Usuario no encontrado',404);
    wp_send_json_success(array('email'=>$user->user_email,'nombre'=>$user->display_name,'telefono'=>get_user_meta($user->ID,'first_name',true)));
}
add_action('wp_ajax_obtener_email_usuario','obtener_email_usuario');

// functions.php de tu tema hijo
function incluir_html_desde_fichero($atts) {
    $atts = shortcode_atts(
        array('file' => ''), 
        $atts
    );

    $ruta = get_stylesheet_directory() . '/' . $atts['file']; // dentro del tema hijo
    if (file_exists($ruta)) {
        return file_get_contents($ruta);
    }
    return '<!-- No se encontró el archivo HTML -->';
}
add_shortcode('incluir_html', 'incluir_html_desde_fichero');

