<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

date_default_timezone_set('America/Bogota');

require_once __DIR__ . '/../app/conexion.php';
require_once __DIR__ . '/../app/helpers/ContractExpiryNotifier.php';

try {
    $summary = (new ContractExpiryNotifier($conexion))->run();
    printf(
        "Alertas de vencimiento: eventos=%d, enviados=%d, fallidos=%d, cancelados=%d, vencidos=%d%s\n",
        $summary['events'],
        $summary['sent'],
        $summary['failed'],
        $summary['cancelled'],
        $summary['expired'],
        $summary['lock_skipped'] ? ', ejecución omitida por bloqueo' : ''
    );

    exit($summary['failed'] > 0 ? 1 : 0);
} catch (Throwable $exception) {
    error_log('notify_contract_expirations.php: ' . $exception->getMessage());
    fwrite(STDERR, "No se pudieron procesar las alertas de vencimiento. Revise el log del servidor.\n");
    exit(1);
}
