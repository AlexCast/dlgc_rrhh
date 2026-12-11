<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/helpers/ContractExpiryNotifier.php';

$failures = [];
$total = 0;
$timezone = new DateTimeZone('America/Bogota');
$today = new DateTimeImmutable('2026-12-11 23:50:00', $timezone);

$assertSame = static function (string $name, mixed $expected, mixed $actual) use (&$failures, &$total): void {
    $total++;
    if ($expected !== $actual) {
        $failures[] = sprintf(
            "%s: esperado %s, obtenido %s",
            $name,
            var_export($expected, true),
            var_export($actual, true)
        );
    }
};

$assertContains = static function (string $name, string $needle, string $haystack) use (&$failures, &$total): void {
    $total++;
    if (!str_contains($haystack, $needle)) {
        $failures[] = "{$name}: no se encontró " . var_export($needle, true);
    }
};

$assertSame(
    'aviso tres días antes',
    3,
    ContractExpiryNotifier::getReminderMilestone('2026-12-14', $today)
);
$assertSame(
    'aviso un día antes',
    1,
    ContractExpiryNotifier::getReminderMilestone('2026-12-12', $today)
);
$assertSame(
    'aviso el mismo día incluso después de medianoche',
    0,
    ContractExpiryNotifier::getReminderMilestone('2026-12-11', $today)
);
$assertSame(
    'sin aviso dos días antes',
    null,
    ContractExpiryNotifier::getReminderMilestone('2026-12-13', $today)
);
$assertSame(
    'sin aviso para fecha pasada',
    null,
    ContractExpiryNotifier::getReminderMilestone('2026-12-10', $today)
);

$html = PortalEmailTemplate::renderHtml(
    'Alerta <contrato>',
    'RRHH',
    'Revisar <b>contrato</b>',
    ['Empleado & puesto' => '<script>alert(1)</script>'],
    'https://ejemplo.test/bandeja?x=1&y=2',
    'Abrir <bandeja>'
);
$assertContains('plantilla conserva encabezado DLGC', 'Portal DLGC RRHH', $html);
$assertContains('plantilla conserva estilo corporativo', '#3ba86a', $html);
$assertContains('título HTML escapado', 'Alerta &lt;contrato&gt;', $html);
$assertContains('detalles HTML escapados', '&lt;script&gt;alert(1)&lt;/script&gt;', $html);
$assertContains('URL HTML escapada', 'x=1&amp;y=2', $html);

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
}

echo "Todas las pruebas pasaron ({$total}).\n";
