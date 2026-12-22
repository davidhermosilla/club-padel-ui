# Piloto: resultados Super Liga vía WordPress

**Sin desplegar.** Es un plugin aislado para validar la alternativa 1, con una cuenta de servicio de la API. No modifica `public/resultadosSuperLigaApi.html`, `functions.php`, reservas, inscripciones ni la página de introducir resultados. El directorio `pilots/` no coincide con los patrones `public/**` y `js/**` del workflow FTP actual. No fusionar a main ni instalarlo en producción durante la prueba.

## Qué hace

- El socio usa la cookie de WordPress (con nonce REST). El PHP comprueba una capacidad de WordPress; por defecto, únicamente administradores (`manage_options`).
- WordPress hace `POST /auth/login` una vez por cuenta de servicio, conserva el access/refresh token en un transient **del servidor**, reutiliza el token entre consultas y, tras un 401, hace `POST /auth/refresh` y reintenta una sola vez. Si el refresh está rechazado, vuelve a iniciar sesión una vez. No se envían credenciales ni JWT al navegador.
- Solo tres rutas GET del mismo origen, con destino fijo: `/ligas`, `/divisiones`, `/resultados?liga_id=...`. Se valida el ID y se exponen solo los campos que muestra el listado, no el objeto completo devuelto por la API.
- Se conserva la tabla, liga actual, filtros, expansión de sets en móvil, tercer set opcional, búsqueda, ordenación y paginación. En el piloto 0.2 la tabla emplea JavaScript nativo, sin cargar jQuery/DataTables ni interferir con las otras páginas. Se diferencia un fallo de la API de un resultado vacío.

## Cómo probarlo

1. Empaquetar únicamente los tres archivos de ejecución (`club-padel-resultados.php`, `resultados.html`, `resultados.js`) en una carpeta ZIP `club-padel-resultados` e instalar en un WordPress **de pruebas**. Alternativamente, copiar la carpeta al `wp-content/plugins` de pruebas. No subir los fixtures ni `tests/` como parte del plugin.
2. En la configuración privada del WordPress de pruebas (`wp-config.php` fuera del repositorio o variables de entorno), definir:

   ```php
   define('CP_RESULTS_API_BASE', 'https://API-DE-PRUEBAS');
   define('CP_RESULTS_API_USER', getenv('CP_RESULTS_API_USER') ?: '');
   define('CP_RESULTS_API_PASSWORD', getenv('CP_RESULTS_API_PASSWORD') ?: '');
   // Opcional, solo si corresponde a la política del club:
   // define('CP_RESULTS_WP_CAPABILITY', 'read');
   ```

   Usar una cuenta de servicio nueva, de solo lectura y con permisos mínimos **en Spring Boot**. Si la API todavía no tiene ese control por usuario/rol, no utilizar credenciales privilegiadas en producción; el piloto de WordPress limita las rutas, pero no modifica los permisos directos de la API. No reutilizar la credencial expuesta ni poner secretos en GitHub.

3. Activar el plugin en WordPress de pruebas y crear una nueva página con el shortcode `[club_padel_resultados_pilot]`. Mantener la página actual sin cambios. Excluir esa URL de la caché compartida de LiteSpeed/CDN y las rutas `club-padel-pilot/v1` de la caché REST, si está activa. El plugin marca la página detectada por shortcode como no cacheable y las respuestas autorizadas como privadas, pero la caché externa debe respetarlo.
4. Iniciar sesión con un administrador de pruebas y comprobar filtros, lista y sets. Para probar con socios, definir solo la capacidad que represente la política real del club y verificar usuario invitado, usuario sin permiso, sesión caducada y socio autorizado. Si los resultados deben ser accesibles a invitados, decidirlo explícitamente antes de habilitar una ruta pública de campos limitados.
5. Revisar la pestaña Red: el navegador únicamente llama a WordPress, no a Heroku ni presenta el JWT de Spring. Probar sin tercer set y simular un fallo del backend.

## Pruebas y vuelta atrás

`tests/contract.php` es un test autocontenido PHP con sesión y transporte HTTP simulados, sin conexión a la API real: `php tests/contract.php`. El piloto tiene su propio shortcode; desactivar el plugin de staging elimina la ruta nueva, y la página original permanece intacta. No volver a introducir una credencial en el HTML como mecanismo de rollback.

Aún hay que validar el flujo en el hosting real de pruebas y la política de socios. El piloto no revoca ni rota la credencial expuesta anteriormente.
