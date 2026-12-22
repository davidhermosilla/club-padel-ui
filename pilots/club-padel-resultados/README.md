# Pasarela global WordPress → Spring Boot (fase 1, v0.3.0)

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

Nota: el código fuente del plugin se encuentra bajo `pilots/` y no se despliega por el workflow FTP actual. El ZIP de instalación contiene solo los archivos de ejecución, no los tests. La cuenta de servicio debe estar limitada a lectura en Spring Boot antes de ampliar su uso. No se han tocado los permisos de las páginas de WordPress.
