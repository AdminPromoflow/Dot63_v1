<?php
if (!defined('DOT63_SMTP_CONFIG_ALLOWED')) {
    http_response_code(404);
    exit;
}

// Solo cambia la línea 9 por la contraseña de admin@promoflow.net, sin comillas.
return <<<'FIN_CLAVE_DOT63'
PEGA_AQUI_TU_CONTRASENA
FIN_CLAVE_DOT63;
