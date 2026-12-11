<?php

declare(strict_types=1);

final class PortalEmailTemplate
{
    /**
     * @param array<string, string> $detalles
     */
    public static function renderHtml(
        string $titulo,
        string $nombre,
        string $introduccion,
        array $detalles,
        string $url,
        string $textoBoton
    ): string {
        $filas = '';
        $totalDetalles = count($detalles);
        $indiceDetalle = 0;
        foreach ($detalles as $etiqueta => $valor) {
            $indiceDetalle++;
            $margenInferior = $indiceDetalle === $totalDetalles ? '0' : '0 0 12px';
            $filas .= '<p style="margin:' . $margenInferior . ';line-height:1.5;font-size:0.95rem;color:#0D130F;">'
                . '<strong style="color:#0D130F;">'
                . htmlspecialchars($etiqueta, ENT_QUOTES, 'UTF-8')
                . ':</strong> '
                . nl2br(htmlspecialchars($valor, ENT_QUOTES, 'UTF-8'), false)
                . '</p>';
        }

        return '<!DOCTYPE html>
            <html lang="es">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0">
                <title>' . htmlspecialchars($titulo, ENT_QUOTES, 'UTF-8') . '</title>
            </head>
            <body style="margin:0;padding:0;background-color:#ececec;font-family:Inter,system-ui,-apple-system,sans-serif;color:#0D130F;">
                <div style="width:100%;padding:40px 16px;">
                    <div style="max-width:480px;margin:0 auto;background-color:#ffffff;border-radius:24px;border:2px solid #3ba86a;box-shadow:0 12px 30px rgba(59,168,106,0.12);overflow:hidden;">
                        <div style="background-color:#3ba86a;padding:24px;text-align:center;">
                            <h1 style="color:#ffffff;margin:0;font-size:1.25rem;font-weight:700;">Portal DLGC RRHH</h1>
                        </div>
                        <div style="padding:32px;">
                            <p style="margin:0 0 16px;line-height:1.6;font-size:0.95rem;color:#0D130F;">Hola <strong style="color:#0D130F;">'
            . htmlspecialchars($nombre, ENT_QUOTES, 'UTF-8')
            . '</strong>,</p>
                            <p style="margin:0 0 16px;line-height:1.6;font-size:0.95rem;color:#0D130F;">'
            . htmlspecialchars($introduccion, ENT_QUOTES, 'UTF-8')
            . '</p>
                            <div style="background-color:#f8faf9;border-radius:12px;padding:20px;margin:24px 0;border:1px solid #e5e7eb;">'
            . $filas
            . '</div>
                            <div style="text-align:center;margin:24px 0;">
                                <a href="'
            . htmlspecialchars($url, ENT_QUOTES, 'UTF-8')
            . '" style="display:inline-block;background-color:#3ba86a;color:#ffffff !important;text-decoration:none;padding:14px 28px;border-radius:12px;font-weight:600;font-size:1rem;">'
            . htmlspecialchars($textoBoton, ENT_QUOTES, 'UTF-8')
            . '</a>
                            </div>
                            <p style="margin:0;line-height:1.6;font-size:0.85rem;color:#6b7280;">Ingresa al portal DLGC RRHH para consultar los detalles y continuar con la gestión.</p>
                        </div>
                        <div style="text-align:center;padding:16px 32px;font-size:0.8rem;color:#6b7280;border-top:1px solid #e5e7eb;">
                            &copy; Distribuciones La Gran Cacharrería. Todos los derechos reservados.
                        </div>
                    </div>
                </div>
            </body>
            </html>';
    }

    /**
     * @param array<string, string> $detalles
     */
    public static function renderText(
        string $nombre,
        string $introduccion,
        array $detalles,
        string $url
    ): string {
        $lineas = ["Hola {$nombre},", '', $introduccion, ''];
        foreach ($detalles as $etiqueta => $valor) {
            $lineas[] = $etiqueta . ': ' . $valor;
        }
        $lineas[] = '';
        $lineas[] = 'Ingresa al portal DLGC RRHH: ' . $url;
        $lineas[] = 'Distribuciones La Gran Cacharrería';
        return implode("\n", $lineas);
    }
}
