# Fabricantes y órdenes de producción

## Permisos en PromoFlow

El administrador crea, consulta, modifica y elimina fabricantes en PromoFlow. Tanto el controlador como el modelo están en el proyecto PromoFlow, en `controller/promoflow/manufacturers.php` y `model/promoflow/manufacturers.php`. Las relaciones se guardan junto al catálogo en la base de Dot63. Dot63 consulta los permisos para enviar órdenes y registra el historial. Su controlador de órdenes rechaza las operaciones de administración del directorio.

1. Inicia sesión como administrador y abre **Manufacturers** en la barra lateral.
2. Usa **Add manufacturer** o **View & edit**. Escribe el nombre y el correo de producción del fabricante. Este correo será el único destinatario de cada envío.
3. En **Suppliers & products**, marca uno o varios suppliers. En cada uno, selecciona los productos permitidos o activa **All products, including future products** si también quieres autorizar productos futuros.
4. Marca **Allow sharing the delivery address** únicamente si ese fabricante puede recibir la dirección de entrega para ese supplier. Compartirla en cada correo sigue siendo opcional.
5. Pulsa **Save manufacturer**. Puedes desactivar al fabricante para suspender los envíos y su acceso al perfil. Eliminarlo conserva el historial de envíos.

La contraseña del fabricante es opcional y sirve únicamente para consultar su ficha desde **Manufacturer sign in**. Un fabricante puede recibir correos sin tener contraseña. El sistema no envía invitaciones. Para operar como supplier necesita un registro de supplier independiente.

## Envío desde Dot63

- **Administrador**. Abre **Orders** en PromoFlow. El enlace lleva a Dot63 y muestra todas las órdenes. Puedes buscar por número o filtrar por supplier. En una orden con varios suppliers, escoge el que corresponda a los Jobs que vas a enviar.
- **Supplier**. En el dashboard de Dot63, abre **Manage** en una orden pagada. Solo se muestran los Jobs de tu cuenta.

1. Pulsa **Email manufacturer** y selecciona los Jobs. La lista de fabricantes contiene únicamente los autorizados para todos los productos elegidos. Si no tienen un fabricante en común, envíalos por separado.
2. Elige fabricante y revisa los campos. El mensaje incluye la referencia de la orden, el supplier, los Jobs, sus productos y las cantidades. La fecha, el SKU, las especificaciones, los PDF y la dirección de entrega son opcionales.
3. Abre **Preview email** y comprueba el destinatario y el contenido. Solo **Send email** inicia el envío. La vista previa caduca a los 15 minutos y se usa una sola vez. El servidor vuelve a validar el pago, los permisos y el contenido.
4. En **Send history** puedes consultar los últimos 50 intentos de esa orden y supplier. **Accepted by SMTP** indica que el servidor de correo aceptó el mensaje. La entrega en la bandeja de entrada depende del servicio de correo. Si se interrumpe la conexión, comprueba el historial antes de volver a enviar.

La plantilla excluye precios, subtotales, descuentos, pagos, notas libres, correo y teléfono del cliente. Si activas **Artwork PDFs**, revisa antes el contenido de los originales. El sistema adjunta los PDF de los Jobs seleccionados sin modificar su contenido. El límite es de 8 MiB por archivo y 16 MiB en conjunto. Si falta un archivo solicitado o supera el límite, el envío se detiene.

## Instalación en Hostinger

El paquete actualiza las dos aplicaciones existentes. Se asume que PromoFlow está en `public_html/` y Dot63 en `public_html/dot63/`, en el mismo dominio y con una sesión PHP compartida para el administrador.

1. Guarda una copia de los archivos afectados y de la base de Dot63. Compara cualquier cambio que esté únicamente en el hosting antes de sustituir archivos.
2. En phpMyAdmin, selecciona la base de **Dot63** e importa solo [20261230_manufacturers.sql](../controller/config/migrations/20261230_manufacturers.sql). El script usa `CREATE TABLE IF NOT EXISTS` y añade cinco tablas. Conserva las órdenes, proveedores y productos existentes. No hace falta importar el esquema completo ni cambiar la base de PromoFlow.
3. Extrae `Dot63-PromoFlow-Manufacturers.zip` dentro de `public_html/` conservando las rutas internas. El ZIP excluye credenciales, datos y el script SQL. Conserva la configuración de base de datos y SMTP existente. El módulo usa el mismo buzón de PromoFlow que el resto de los envíos de Dot63.
4. Entra como administrador y comprueba **Manufacturers** y **Orders**. Antes de enviar, revisa la vista previa de una orden pagada. Si se usa una estructura distinta, ajusta en el servidor `DOT63_APP_ROOT` y `DOT63_ASSET_BASE` para PromoFlow, y `PROMOFLOW_APP_ROOT` y `PROMOFLOW_BASE_URL` para Dot63.

## Entorno local

- [Directorio de fabricantes](http://localhost/Promoflow_v1/view/manufacturers/index.php)
- [Todas las órdenes para el administrador](http://localhost/Dot63_v1/view/manufacturer_orders/index.php)
- [Dashboard del supplier](http://localhost/Dot63_v1/view/dashboard_supplier/index.php)
- [Acceso del fabricante](http://localhost/Promoflow_v1/view/manufacturer/index.php)

La prueba `/Applications/XAMPP/xamppfiles/bin/php tests/manufacturers_integration.php --browser` se ejecuta desde Dot63 con MySQL local, los dos proyectos hermanos, Node, Playwright y Chrome. Usa una base temporal, un servidor local y correo simulado. Omite `--browser` para ejecutar solo las comprobaciones de modelo y HTTP.
