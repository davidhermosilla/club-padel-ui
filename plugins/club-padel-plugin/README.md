# Club Pádel Plugin

Pasarela de WordPress a la API del Club Pádel Andújar. Los HTML incluidos mediante shortcodes del tema no cambian de manera de integrarse.

## Archivos de ejecución

- `club-padel-plugin.php`: rutas REST, validación de sesión, autorización, consultas y operaciones permitidas, autenticación de la cuenta técnica y renovación JWT en servidor.
- `club-api.js`: cliente común de las páginas HTML/JS. Solo llama a WordPress, adjunta el nonce REST cuando corresponde y no recibe credenciales ni tokens de la API.

## Configuración privada

El servidor mantiene `CP_RESULTS_API_BASE`, `CP_RESULTS_API_USER` y `CP_RESULTS_API_PASSWORD` en su propio `wp-config.php`. Aunque los nombres provienen de la fase piloto, son las constantes vigentes; no renombrarlas ni publicar sus valores. Véase [guía de despliegue](../../docs/deploy-wordpress.md).

## Rutas y autorización

El namespace activo es `club-padel/v1`. Resultados, clasificación y puntos son consultas públicas de los campos ya publicados. Mis Reservas requiere la sesión WordPress y obtiene su identidad del usuario de esa sesión, no del navegador. La gestión requiere el rol correspondiente en WordPress y una identidad sincronizada con la API. El rol deportivo de la API sigue siendo independiente de los permisos de gestión.

- `administrator`: operaciones de liga y consultas privadas del club, además de la comprobación de permisos de lectura de la página privada.
- `gestor_liga`: únicamente las operaciones de gestión de liga definidas.
- Los demás roles no pueden ejecutar estas operaciones aunque el rol deportivo de la API sea administrador.

No se permite un proxy genérico. Cada operación define método, ruta, parámetros y campos permitidos. Las mutaciones no se reintentan automáticamente. Hasta migrar todos los clientes directos y rotar la credencial antigua, se mantiene ese camino heredado fuera del plugin.

## Retirada del piloto (v0.4.3)

Se retiran el HTML, el JS, el shortcode y el namespace exclusivo del piloto. Las páginas reales usan únicamente la pasarela global. Se conserva temporalmente la protección ante activación simultánea del antiguo plugin mientras esté instalado en producción.

## Pruebas y despliegue

```sh
php tests/global-contract.php
node tests/global-client.cjs
```

Las pruebas PHP simulan WordPress y la API: autenticación, reutilización y renovación de tokens, proyección de campos, identidad, permisos de gestión y mutaciones ficticias. El workflow valida estos contratos y despliega únicamente los dos archivos de ejecución cuando cambian.

## Gestión del club (v0.5.0)

Pistas, días extraordinarios, usuarios, roles y cuotas utilizan las operaciones de gestión nominales. Solo `administrator` de WordPress con cuenta sincronizada puede consultar o modificar esos datos; un gestor de liga no recibe esos permisos. La respuesta no incluye contraseñas ni emails de socios. El pago de cuotas valida importe vigente, mes no pagado y, al eliminar, la pertenencia del pago al usuario. Las operaciones de escritura no se repiten automáticamente. No se modifican las páginas WordPress.

## Reservas (v0.6.0)

Reservas y Cerrar/Liberar Pistas utilizan exclusivamente las operaciones `booking/*`. La agenda pública expone los datos que la tabla ya mostraba, sin BAR ni teléfonos ni datos internos de clases; la agenda de administración requiere administrador WordPress. Una reserva normal toma el usuario del contexto de sesión verificado, no del formulario. Si la API confirma que el usuario aún no existe, se conserva su creación como deportista en la primera reserva, sin privilegios de gestión. Solo un administrador WordPress puede seleccionar explícitamente otro usuario existente para una reserva administrativa; por defecto se selecciona el propio usuario.

La liberación masiva permite al entrenador actuar únicamente sobre sus propias reservas. Se exige el rol WordPress entrenador y el rol deportivo entrenador de la API. El bypass de plazo se mantiene solo para la liberación masiva de una reserva propia del entrenador y para el administrador. Una cancelación normal de un socio sigue sometida a las reglas de la API. Los cobros, gastos y cancelaciones de terceros requieren administrador WordPress; al borrar un pago/gasto se verifica su pertenencia a la reserva.

Los avisos de confirmación/cancelación se envían desde el servidor tras la operación confirmada a la cuenta WordPress del socio autenticado. `functions.php` conserva el diseño de correo y calendario, pero mantiene temporalmente los AJAX heredados solo para compatibilidad con pestañas anteriores: requiere sesión, limita los correos al propio destinatario y la consulta de contactos al propio usuario o administrador. Ya no hay envío anónimo. Se retirarán tras validar la migración. Los teléfonos solo se devuelven a administradores desde el contexto de la reserva. No se envían notificaciones de prueba ni se mutan datos reales.

## Clases (v0.7.0)

Mis Clases y Pagos de Clases usan `classes/*`, siempre con sesión WordPress y nonce. El socio se apunta o se da de baja solo a sí mismo; no se permite la baja ordinaria si faltan menos de 18 horas. Un entrenador WordPress con rol deportivo entrenador de la API crea clases a su propio nombre y gestiona alumnos únicamente de sus clases. El administrador WordPress puede gestionar las clases futuras. La pantalla de pagos conserva el acceso de entrenadores a sus propias clases, incluso pasadas, y valida la inscripción del alumno antes de modificar el estado y la modalidad de pago.

La lista de clases futuras conserva los nombres visibles; el histórico se limita a la participación propia o a las clases del entrenador, y los estados de pago no se devuelven en la lista general. No se modifican cuentas ni datos reales.

### Liga e inscripciones públicas (0.8.1)

- El visitante puede consultar las inscripciones y apuntarse sin iniciar sesión, como antes. El servidor fija Liga/Master, limita intentos repetidos y no publica teléfonos ni IDs de inscripción. La edición y borrado requieren gestión de liga de WordPress (administrador o gestor de liga).
- Cualquier visitante puede consultar las parejas y registrar partidos sin iniciar sesión, tal como funcionaba antes. La API sigue autenticada mediante el JWT del servidor; se limitan envíos repetidos por IP con un contador independiente del de inscripciones. Se comprueba que las parejas sean distintas y pertenezcan a la liga y división, y que los marcadores sean válidos. El servidor no reenvía automáticamente una escritura cuyo resultado sea incierto.
- Las pruebas de contrato usan datos ficticios y no llaman a producción.
