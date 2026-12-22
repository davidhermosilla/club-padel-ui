# Club Pádel Plugin — pasarela WordPress → Spring Boot

El tema y los shortcodes `[incluir_html file="..."]` se conservan. Se amplía el plugin ya instalado en el piloto, de manera que `club-api.js` se cargue desde WordPress y las páginas HTML/JS del repositorio lo puedan reutilizar. El JWT de la API y su renovación siguen en el servidor con las constantes `CP_RESULTS_API_*` existentes. No se envían credenciales ni JWT de Spring al navegador.

## Ficheros migrados en esta primera fase

- `public/resultadosSuperLigaApi.html`: ligas, divisiones y resultados.
- `public/clasificacionSuperLigaApi.html`: clasificación por liga.
- `public/puntos-jugadores.html`: puntos por jugador.
- `public/parejas.html`: pareja, división y puntos.
- `public/mis-reservas.html`: reservas **del usuario autenticado**; WordPress obtiene el usuario de la cookie, no acepta un nombre enviado desde JavaScript.

Las cuatro primeras son consultas públicas de información que ya aparece en esas páginas. Se devuelven únicamente los campos necesarios para mostrarlas. Mis Reservas requiere sesión WordPress y nonce REST, comprueba el usuario del resultado y elimina los datos que la tabla no necesita. El código común obtiene el nonce desde WordPress cuando hace falta, no lo conserva en HTML cacheado. La vista privada de la fase anterior sigue funcionando con su namespace original.

No existe un endpoint genérico de proxy. El servidor define operación, método, parámetros, permisos y campos permitidos. Las rutas que crean, modifican o borran datos quedan sin implementar en esta fase: necesitan autorización y comprobaciones de propiedad/rol específicas antes de habilitarlas.

## Orden de instalación y despliegue (producción)

1. Verificar la copia de seguridad. Instalar la versión 0.3 del ZIP sobre el plugin 0.2 del piloto (misma carpeta y nombre), manteniendo las constantes privadas existentes.
2. Verificar que la página privada del piloto sigue cargando y que las nuevas consultas devuelven solo los campos de visualización. Confirmar que el listado original sigue funcionando mientras aún no se han desplegado los HTML.
3. Probar los HTML de esta rama. **No mergear antes del paso 1**: el workflow actual publicará `public/**` y `js/**` automáticamente cuando lleguen a main. Si la pasarela no está instalada, fallarán las consultas nuevas.
4. Si todo funciona, aprobar el merge de estas cinco páginas. No cambiar los shortcodes de WordPress. Comprobar usuario invitado para páginas públicas y socio autenticado/otro usuario para Mis Reservas.
5. Extender por grupos a las restantes páginas y, tras retirar todas las referencias, revocar o rotar la credencial antigua en la API. No volver a introducir Basic Auth en JavaScript como mecanismo de rollback.

Pruebas reproducibles: `php tests/global-contract.php` (contrato PHP, HTTP y sesión simulados) y `node tests/global-client.cjs` (cliente JS simulado). Los HTML se han comprobado por sintaxis. Debe completarse la validación real de cada página antes de incorporarla a main.

Nota: el código fuente del plugin se encuentra bajo `plugins/club-padel-plugin/` y no se despliega por el workflow FTP actual. El ZIP de instalación contiene solo los archivos de ejecución, no los tests. La cuenta de servicio debe estar limitada a lectura en Spring Boot antes de ampliar su uso. No se han tocado los permisos de las páginas de WordPress.

## Fase 2 (v0.4.0–0.4.1; política histórica, sustituida en v0.4.2)

Se añaden las dos consultas privadas «Buscar Reserva» e «Informe por Fechas», conservando el acceso a la página privada de WordPress (IDs 3732 y 2012) y verificando también el rol administrador de la API. Se migran los cinco HTML de gestión de liga, divisiones, jugadores, parejas y resultados.

La autorización de gestión es **el rol en la API**, no el rol de WordPress. Cada operación obtiene el usuario desde la sesión WordPress, consulta `/usuarios/buscar?username=...`, verifica que el `username` coincida y exige `rolName=administrador`. No se guarda el rol entre peticiones. Los roles WordPress `administrator` y `gestor_liga` se conservan según el mapeo existente, pero la comprobación definitiva es la API. Un socio autenticado sin rol administrador no puede operar. La escritura solo acepta operaciones, verbos, IDs y campos previamente definidos. No se repiten automáticamente POST, PUT o DELETE tras un fallo de autenticación o transporte.

Los HTML conservan su diseño, sus callbacks jQuery y sus shortcodes. Solo cambian la conexión y el tratamiento de textos interpolados. Los endpoints de gestión son servidores WordPress, no URLs directas de la API. La cuenta de servicio debe estar expresamente autorizada para las operaciones que se prueben; no se utiliza una contraseña compartida desde el navegador.

Pruebas: contrato PHP con 105 comprobaciones, incluidas denegación de invitados/deportistas, usuario de API diferente, verbos/IDs indebidos, lectura de informes sin campos adicionales, escritura ficticia y no reintento de mutaciones; cliente JS con operaciones cerradas, origen y nonce. Comprobar los cinco listados de gestión y dos privados con cuentas autorizadas antes de cualquier prueba de escritura. No crear/borrar datos reales para verificar. Las autorizaciones del proxy no sustituyen el control de acceso de Spring Boot: mientras existan clientes directos y la credencial antigua, continúan los riesgos de esos caminos. Quedan fuera de esta fase las restantes páginas y la rotación.

**Orden del despliegue:** instalar primero la versión 0.4 del plugin, validar el piloto y las rutas nuevas (sin mutar datos), y solo después autorizar el merge de los siete HTML a main. La actualización del plugin no debe cambiar páginas ni shortcodes. El workflow FTP actual se ejecutará al mergear HTML; no se debe modificar ese workflow.

## Cambio de nombre (v0.4.1)

El plugin pasa a llamarse `Club Pádel Plugin` y su carpeta canónica es `club-padel-plugin/`, con fichero principal `club-padel-plugin.php`. Se mantienen la configuración `CP_RESULTS_API_*`, los namespaces, el shortcode piloto y el cliente común.

Para evitar una interrupción: instalar y activar el ZIP nuevo mientras está activo el anterior; el nuevo no registra hooks mientras el anterior esté activo. Desactivar después el plugin anterior; el nuevo registra los mismos hooks en las peticiones siguientes. Verificar los resultados y consultas ya migrados y conservar temporalmente la carpeta anterior, inactiva, para clientes con HTML cacheado. En la página piloto privada se indica si el usuario de la sesión acredita la autorización de gestión vigente, sin revelar su token. No modificar páginas, datos ni credenciales.

Pruebas del traspaso: ejecutar `php tests/global-contract.php` también con `CP_TEST_LEGACY_ACTIVE=yes` para comprobar que la nueva instalación, mientras la anterior siga activa, no registra hooks.

## Separación de roles (v0.4.2, política vigente)

La política de autorización de v0.4.0–0.4.1 queda sustituida:
- `administrator` de WordPress: gestión de liga y consultas privadas del club (buscar reserva e informe por fechas). Estas consultas mantienen además la comprobación de privacidad y capacidad de lectura de la página correspondiente.
- `gestor_liga` de WordPress: solo las operaciones de gestión de liga permitidas.
- Los demás roles de WordPress no pueden ejecutar estas operaciones aunque el rol de la API sea administrador.

Se mantiene la comprobación de identidad sincronizada por `user_login` contra la API. El rol deportivo de la API (p. ej. socio propietario o socio deportista) no se utiliza para autorizar la gestión de la web ni se modifica. Los permisos deportivos y la identidad de reservas seguirán correspondiendo al usuario real de la sesión, no a la cuenta técnica. No se toca ninguna cuenta, página ni credencial. Se mantienen los endpoints y las validaciones anteriores.

## Automatización del despliegue

A partir de la actualización del workflow, los cambios en los cuatro archivos de ejecución de `plugins/club-padel-plugin/` se validan y publican automáticamente en la carpeta activa de WordPress antes de los HTML/JS modificados. Los ZIP siguen siendo útiles como respaldo. Véase [guía de despliegue](../../docs/deploy-wordpress.md), que sustituye las instrucciones de despliegue manual de las fases anteriores.
