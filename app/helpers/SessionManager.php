<?php
declare(strict_types=1);

/**
 * Registro de la sesión activa por usuario (una sola sesión por cuenta).
 *
 * Al autenticar (login o "Recordarme") se guarda un token aleatorio en
 * $_SESSION y en t_sesiones. En cada petición protegida, auth_guard.php
 * compara ambos: si otro navegador inicia sesión con la misma cuenta, el
 * token de la base de datos cambia y la sesión anterior queda invalidada.
 */
class SessionManager
{
    private const TOKEN_BYTES = 32;

    /**
     * Registra (o renueva) la sesión activa del usuario y devuelve el token.
     *
     * Devuelve null si no se pudo persistir; en ese caso el control de sesión
     * única queda desactivado para ese login (falla abierta) y se registra en
     * el log del servidor.
     */
    public static function register(PDO $conexion, string $idUsuario): ?string
    {
        if ($idUsuario === '') {
            return null;
        }

        $token = bin2hex(random_bytes(self::TOKEN_BYTES));

        try {
            $stmt = $conexion->prepare(
                "INSERT INTO t_sesiones (id_usuario, session_token)
                 VALUES (?, ?)
                 ON DUPLICATE KEY UPDATE
                     session_token = VALUES(session_token),
                     fec_update = CURRENT_TIMESTAMP"
            );
            $stmt->execute([$idUsuario, $token]);
        } catch (PDOException $e) {
            error_log('Error al registrar la sesión activa: ' . $e->getMessage());
            return null;
        }

        return $token;
    }

    /**
     * Indica si el token dado sigue siendo la sesión activa del usuario.
     *
     * Falla abierta: si no hay fila registrada o no se puede consultar, se
     * devuelve true para no cerrar sesiones por un fallo transitorio.
     */
    public static function isCurrent(PDO $conexion, string $idUsuario, string $token): bool
    {
        try {
            $stmt = $conexion->prepare(
                "SELECT session_token
                 FROM t_sesiones
                 WHERE id_usuario = ?
                   AND fec_delete IS NULL"
            );
            $stmt->execute([$idUsuario]);
            $row = $stmt->fetch();
        } catch (PDOException $e) {
            error_log('Error al verificar la sesión activa: ' . $e->getMessage());
            return true;
        }

        $stored = $row['session_token'] ?? null;
        if (!is_string($stored) || $stored === '') {
            return true;
        }

        return hash_equals($stored, $token);
    }
}
