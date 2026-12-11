<?php
declare(strict_types=1);

/**
 * Punto de entrada de la raíz del sitio.
 *
 * Si hay una sesión activa (o una cookie "Recordarme" válida), redirige al
 * dashboard. En caso contrario, sirve la landing pública.
 */

require_once __DIR__ . '/app/session_bootstrap.php';

$sesionActiva = !empty($_SESSION['user_id'])
    && isset($_SESSION['last_activity_timestamp'])
    && is_int($_SESSION['last_activity_timestamp'])
    && (time() - $_SESSION['last_activity_timestamp']) <= SESSION_INACTIVITY_TIMEOUT_SECONDS;

if ($sesionActiva) {
    header('Location: /templates/firstpage.php', true, 302);
    exit;
}

// Intentar reautenticación mediante cookie "Recordarme" solo si el navegador
// trae esa cookie. Así la landing pública no depende de la base de datos.
if (!empty($_COOKIE['remember'])) {
    require_once __DIR__ . '/app/conexion.php';
    require_once __DIR__ . '/app/csrf_guard.php';
    require_once __DIR__ . '/app/helpers/RememberMeHelper.php';
    require_once __DIR__ . '/app/helpers/SessionUserLoader.php';

    $rememberedUserId = RememberMeHelper::validate($conexion);

    if ($rememberedUserId !== null && load_user_session($conexion, $rememberedUserId)) {
        // Regenerar ID de sesión y token CSRF para mitigar fijación de sesión.
        session_regenerate_id(true);
        csrf_regenerate_token();

        header('Location: /templates/firstpage.php', true, 302);
        exit;
    }
}

// Sin sesión activa: mostrar la landing pública.
include __DIR__ . '/templates/index.html';
