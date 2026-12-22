# Despliegue crítico de reservas: pendiente de autorización

No integrar ni desplegar esta PR sin revisión expresa del propietario. El frontend de reservas hoy en producción permanece funcionando con su implementación anterior.

## Antes de integrar
- Validar el contrato PHP completo con HTTP y datos ficticios: propietario, deportista, cuenta nueva, administrador WordPress con rol deportivo diferente, entrenador y tercero.
- Probar la interfaz con sesión, agenda invitada, días normales/especiales, errores de API, reserva propia, reservas administrativas explícitas, cancelación propia/ajena, cobros y gastos con datos ficticios.
- Confirmar el funcionamiento de pago y correo con la plantilla de producción sobre un entorno controlado (sin reservas, cobros o correos reales).
- Revisar la copia de seguridad reciente del sitio; conservar la versión anterior como reversión. No rotar ni retirar todavía la credencial antigua mientras haya páginas o sesiones heredadas dependientes de ella.

## Orden del workflow
1. Pasarela nueva primero, compatible con todas las páginas anteriores.
2. Funciones del tema después; los handlers de correo/contactos heredados quedan temporalmente disponibles con restricciones, sin envío anónimo.
3. HTML nuevo al final. No modificar páginas WordPress, cookies ni credenciales.

## Validación de producción
- Abrir la agenda, revisar varios días y las fechas especiales; comprobar los datos visualizados como invitado y usuario real.
- Comprobar el flujo autenticado de cada rol y la gestión de pagos sin contabilizar operaciones ficticias como reales.
- Cualquier prueba que cree/cancele una reserva real, modifique pagos o envíe correo requiere permiso específico y un horario/cuenta de prueba acordados.

## Reversión
Si se detecta un fallo que impida reservar, detener nuevas fases. Restaurar **solamente** `public/reservas.html` y `public/cerrar-liberar-pistas.html` a la versión revisada pre-migración en un commit de reversión aprobado; el plugin nuevo y los handlers compatibles permanecerán disponibles. No volver a publicar la credencial en texto ni crear nuevas copias: la versión heredada solo puede usarse de emergencia mientras exista y su retirada/rotación sigue pendiente. Validar de nuevo la agenda antes de seguir. Si la credencial antigua ya no existe, la reversión debe ser a una versión del proxy previamente validada, nunca reintroducirla.

Tras confirmar el nuevo flujo y expirar las sesiones/páginas cacheadas, retirar los handlers anteriores y rotar la credencial antigua con todas las restantes páginas ya migradas.
