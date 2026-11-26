# Promociones de suppliers

Dot63: `view/promotions_supplier/index.php`, desde **Manage Promotions** en el dashboard
o **Promotions** en el menú. Promo Flow: `view/supplier_promotions/index.php`, desde
**Supplier Promotions** en el menú izquierdo, disponible para usuarios con rol `Admin`.

En Promo Flow, seleccionar un supplier y autorizar customers en **Customer access**.
El supplier solamente ve los customers autorizados en Dot63. En **Promotions**, el
administrador puede consultar y editar los mismos códigos y descuentos que el supplier.

**By customer** guarda un código y un descuento por customer. Se puede elegir
**Percentage (%)** o **Fixed amount (£)**. **All customers** guarda
un código común para todos los customers actualmente autorizados y los que se autoricen
después. Los códigos no se acumulan: el customer introduce uno en el carrito. Los
descuentos se calculan en el servidor solamente sobre los productos del supplier.
El valor fijo está en GBP, igual que el checkout; se aplica una vez por pedido y se
limita al subtotal elegible del supplier. Admite dos decimales. El porcentaje admite
valores mayores que 0 y hasta 100. Los códigos existentes conservan su porcentaje.
Los códigos se pueden desactivar con **Active** y guardar. Retirar un acceso elimina
el código individual de ese customer y bloquea su uso del código común.

## Instalación

Ejecutar una vez, con la conexión de Dot63 configurada:

```sh
php controller/config/migrations/install_supplier_promotions.php
```

También se puede importar únicamente
`controller/config/migrations/20261126_supplier_promotions.sql` y luego
`controller/config/migrations/20261126_supplier_promotion_amounts.sql` en la base Dot63.
Si las tablas ya existen, solo hace falta la segunda migración. Esta usa la sintaxis
de MariaDB disponible en Hostinger y XAMPP.
La migración es aditiva y repetible; no concede accesos ni modifica los customers.
No importar `mySQL.sql` en una base existente: ese archivo es el esquema de instalación completa.

Ambos proyectos deben estar en el mismo servidor. Promo Flow reutiliza el modelo,
la configuración MySQL y la vista compartida de Dot63. Detecta `dot63` o `Dot63_v1`
dentro del directorio de Promo Flow (por ejemplo, `public_html/dot63` en Hostinger),
así como los directorios hermanos `Dot63_v1` o `dot63` usados en XAMPP.
Si la ubicación es diferente, configurar:

- `DOT63_APP_ROOT`: ruta absoluta del directorio de Dot63.
- `DOT63_ASSET_BASE`: prefijo público de Dot63, por ejemplo `/dot63`.
- `DOT63_DB_*`: opciones de conexión descritas en `database-hosting.md`, si se usa entorno.
- `PROMOFLOW_DB_HOST`, `PROMOFLOW_DB_NAME`, `PROMOFLOW_DB_USER`,
  `PROMOFLOW_DB_PASSWORD`: opciones de conexión propias de Promo Flow.

En XAMPP, Promo Flow usa la base local `Promoflow` salvo configuración de entorno.
En hosting conserva la configuración existente. El rol administrador se vuelve a
consultar en la base de Promo Flow en cada petición; no se acepta un rol enviado por
el navegador. User Manager también exige un administrador para evitar crear o
elevar cuentas desde una sesión sin ese rol.

## Validación

```sh
/Applications/XAMPP/xamppfiles/bin/php tests/supplier_promotions_integration.php
/Applications/XAMPP/xamppfiles/bin/php tests/stripe_checkout_integration.php
```

La primera prueba crea dos bases temporales y comprueba permisos, CSRF, aislamiento
entre suppliers, códigos duplicados, descuentos en carritos mixtos, All, revocaciones
y compatibilidad con códigos anteriores. No usa Stripe real. La opción `--serve`
mantiene abiertos dos servidores locales con datos ficticios para revisar las páginas;
al pulsar Enter elimina las bases y sesiones de prueba.
