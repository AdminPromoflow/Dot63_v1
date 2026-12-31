# Recuperación de contraseña de Dot63

La página `view/forg_password/index.php?account=customer` recupera cuentas de clientes; con `account=supplier` recupera proveedores. Los enlaces están en los dos logins y en los diálogos de acceso de clientes de la portada y del detalle de producto.

## Instalación

1. Ejecutar **solo** `controller/config/migrations/20261027_add_password_recovery.sql` en la base de datos de la instalación. La migración es aditiva e idempotente. El archivo completo `mySQL.sql` es para reconstrucciones y elimina tablas existentes.
2. Configurar `DOT63_PUBLIC_URL` con la URL pública HTTPS de la instalación, incluyendo su subdirectorio si existe. El valor predeterminado es `https://lanyardsforyou.com`. Para desarrollo se admite una URL local HTTP.
3. Configurar el [correo de Dot63](#correo-de-dot63).
4. Comprobar las credenciales de base de datos en el entorno PHP o en `controller/config/database.local.php`.

La migración se aplicó a `dot63` local durante el desarrollo. La configuración local existente apuntaba a `u273173398_dot63` y devolvía acceso denegado. Se conservó ese archivo; las pruebas usaron variables explícitas y una base temporal. No se verificó entrega a un buzón real.

## Correo de Dot63

Recuperación, registro, aprobaciones, pagos y pedidos usan el mismo remitente.

### Buzón de PromoFlow en Hostinger

1. Sube `controller/emails/send_emails.php` y `controller/config/smtp.local.php` a las mismas rutas dentro de Dot63. Si instalas desde Git, crea `smtp.local.php` copiando `smtp.local.example.php` en esa carpeta. Git excluye el archivo con la contraseña.
2. En `controller/config/smtp.local.php`, reemplaza solo `PEGA_AQUI_TU_CONTRASENA` en la línea 9 por la contraseña vigente de `admin@promoflow.net`. Pégala en una sola línea, sin añadir comillas ni espacios. Conserva las dos líneas que la rodean. Para cambiar la clave en el futuro, edita únicamente esa línea en el servidor.
3. Comprueba la entrega con una cuenta de prueba. Conserva el archivo privado en futuros despliegues.

Con `smtp.hostinger.com` en el puerto `587`, la contraseña local activa la cuenta de PromoFlow y tiene prioridad sobre los datos de cuenta del entorno. Si usas otro servidor o puerto, Dot63 solo usa las credenciales del entorno.

### Configuración alternativa mediante variables de entorno

Si falta el archivo, la línea 9 está en blanco o se conserva el marcador, Dot63 utiliza `DOT63_SMTP_PASSWORD` y las variables del entorno PHP. `.env.example` es una referencia y la aplicación no carga un archivo `.env` automáticamente. No guardes la clave en el repositorio.

| Variable | Valor predeterminado |
| --- | --- |
| `DOT63_SMTP_USERNAME` | `admin@promoflow.net` |
| `DOT63_SMTP_FROM_EMAIL` | El usuario SMTP, también para respuestas y devoluciones |
| `DOT63_SMTP_FROM_NAME` | `.63` |
| `DOT63_SMTP_HELO_HOST` | `promoflow.net` |
| `DOT63_SMTP_HOST` | `smtp.hostinger.com` |
| `DOT63_SMTP_PORT` | `587` con STARTTLS |

Conserva `DOT63_PUBLIC_URL` con la URL de la tienda para que los enlaces de recuperación y de pedidos sigan apuntando a Dot63.

Si cambias la contraseña del buzón en el proveedor, actualiza también las demás aplicaciones que la usan. El módulo Ullman Sails de Promoflow lee `.ullman-smtp-password` en la carpeta superior a la raíz de esa instalación.

## Comportamiento

- Enlaces aleatorios de 256 bits, vigentes durante 30 minutos y utilizables una sola vez. La base guarda únicamente su hash SHA-256.
- El token viaja en el fragmento `#token=...` del enlace, fuera de los registros HTTP y del Referer. JavaScript lo envía al controlador en el cuerpo POST.
- Customer y supplier se mantienen separados, incluso cuando comparten correo o identificador. Un nuevo enlace reemplaza al anterior del mismo tipo de cuenta. Cambiar la contraseña invalida los enlaces pendientes.
- Límites persistentes de 3 solicitudes por tipo de cuenta/correo y 10 por dirección IP en 15 minutos. Se cuentan también correos inexistentes; no se confía en cabeceras de IP reenviadas.
- Las respuestas indican correo no registrado para el rol seleccionado (404), límite alcanzado (429) o fallo de envío (503). Solo se confirma el envío cuando el transporte de correo lo acepta; esto no garantiza entrega en bandeja de entrada. Los fallos SMTP se registran en el log de PHP y se elimina el token correspondiente. Esta distinción permite comprobar la existencia de una cuenta; se mantienen los límites persistentes y CSRF.
- Todas las acciones exigen POST y CSRF. La contraseña debe cumplir la política del registro de clientes y coincidir con su confirmación.
- El cambio de contraseña y la eliminación del token se ejecutan en una transacción con bloqueos. Consultar el enlace no lo consume. Tras restablecer la contraseña se vuelve al login, sin inicio automático de sesión.
- Las sesiones ya iniciadas conservan el comportamiento actual de la aplicación; este cambio no incorpora revocación global de sesiones.

## Verificación

```sh
/Applications/XAMPP/xamppfiles/bin/php tests/password_recovery_integration.php
/Applications/XAMPP/xamppfiles/bin/php tests/email_notifications.php
node --check view/forg_password/password/password.js
```

La prueba de integración requiere MySQL local con el esquema `dot63`; clona únicamente las estructuras de customers y suppliers en una base temporal que elimina al terminar. Verifica ambos roles, contraseñas anteriores/nuevas, CSRF, validación, expiración, reutilización, límites y errores de envío. No cambia cuentas existentes ni envía correos reales. Las pruebas de correo verifican contenido, destinatario y URL mediante un transporte simulado.
