# Despliegue de WordPress (Hostinger)

El workflow se activa en pushes a `main` y calcula los cambios reales entre el commit anterior y el nuevo. También permite elegir un componente manualmente. El plugin se publica antes que el tema y el HTML/JS:

| Cambios | Destino de producción |
|---|---|
| `plugins/club-padel-plugin/` (los cuatro archivos de ejecución) | `wp-content/plugins/club-padel-plugin/` |
| `functions.php` | `wp-content/themes/inspiro/functions.php` |
| `public/**` | `wp-content/themes/inspiro/` |
| `js/**` | `wp-content/themes/inspiro/js/` |
| `wp-config.php` (plantilla de ajustes permitidos) | `wp-config-managed.php`, junto al archivo real |

Todos los despliegues nuevos tienen estados de sincronización separados; ninguno usa borrado completo. Se comprueba la sintaxis PHP, las pruebas del plugin y el contrato de configuración antes de transferir archivos. No se suben tests, README ni archivos de configuración privados.

## Configuración privada: no sobrescribir producción

El archivo del repositorio `wp-config.php` es ahora **solo una plantilla de ajustes booleanos no secretos**. El proceso genera un fragmento PHP protegido y nunca descarga ni reemplaza el `wp-config.php` real de Hostinger. No publicar credenciales de BD, claves JWT, salts, ni `CP_RESULTS_API_*`.

El fragmento no cambia ningún ajuste del sitio hasta que se conecte **una única vez** en el archivo real, después de comprobar el archivo existente y realizar copia de seguridad privada. El fragmento deberá existir antes de conectar.

1. En un editor autorizado en el servidor (no GitHub), localizar las definiciones de los ajustes que se gestionarán desde la plantilla y conservar su valor actual hasta revisar cualquier diferencia.
2. Incluir el archivo generado cerca del inicio del archivo real, antes de esos ajustes y antes del arranque de WordPress:

   ```php
   define('CLUB_PADEL_LOAD_MANAGED_CONFIG', true);
   if (is_readable(__DIR__ . '/wp-config-managed.php')) {
       require_once __DIR__ . '/wp-config-managed.php';
   }
   ```

3. Convertir las definiciones existentes de los ajustes gestionados en valores por defecto protegidos con `if (!defined(...))`. Mantener todos los demás ajustes, claves y credenciales sin cambios. No introducir variables sensibles en la plantilla del repositorio.
4. Verificar inicio de sesión, consulta de resultados y reservas; después cualquier cambio válido en la plantilla se publicará automáticamente.

La lista de opciones se limita a valores booleanos explícitos en `scripts/deploy/prepare.py`. Una opción nueva requiere revisión del contrato. El workflow rechaza cualquier línea no permitida y no muestra valores al fallar. No se aplican ajustes del repositorio al archivo real sin esa integración inicial.

**Aviso:** eliminar credenciales de la versión actual del repositorio público no las elimina del historial. Si las credenciales antiguas siguen vigentes, rotarlas en sus servicios correspondientes mediante un cambio coordinado antes de limpiar el historial.
