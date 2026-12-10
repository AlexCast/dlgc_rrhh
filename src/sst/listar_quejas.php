<?php

declare(strict_types=1);

$moduleId = 26;
require_once __DIR__ . '/../../app/src_guard.php';
require_once __DIR__ . '/../../app/conexion.php';

date_default_timezone_set('America/Bogota');

$filtroEstado = isset($_GET['estado']) ? trim($_GET['estado']) : '';
$estadosValidos = ['RECIBIDA', 'EN_REVISION', 'AMPLIACION_SOLICITADA', 'CERRADA', 'CANCELADO_ENCARGADO'];
if ($filtroEstado !== '' && !in_array($filtroEstado, $estadosValidos, true)) {
    $filtroEstado = '';
}

$sentencia = $conexion->prepare('CALL proc_listar_sst_quejas_encargado(?)');
$sentencia->execute([$filtroEstado]);
$quejas = $sentencia->fetchAll(PDO::FETCH_OBJ);
$sentencia->closeCursor();

$csrfToken = htmlspecialchars(csrf_get_token(), ENT_QUOTES, 'UTF-8');

include_once 'encab_sst.php';
require_once __DIR__ . '/../../app/alert_helper.php';
render_alert_banner();
?>

<main class="main-container">
    <div class="comunicados-admin-header">
        <div class="comunicados-admin-title">
            <h1>Buzón de Quejas y Sugerencias</h1>
            <p class="comunicados-admin-subtitle">Gestiona las solicitudes recibidas. Recuerda: no puedes modificar el contenido de una queja.</p>
        </div>
    </div>

    <section class="data-card">
        <form method="GET" class="sst-filters">
            <div class="sst-filter-field">
                <label for="estado" class="sst-filter-label">
                    <i class="fas fa-filter" aria-hidden="true"></i>
                    Filtrar por estado
                </label>
                <div class="sst-select-wrap">
                    <select name="estado" id="estado" class="sst-select" onchange="this.form.submit()">
                        <option value="">Todos</option>
                        <?php foreach ($estadosValidos as $estado): ?>
                            <option value="<?php echo htmlspecialchars($estado, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $filtroEstado === $estado ? 'selected' : ''; ?>>
                                <?php echo htmlspecialchars($estado); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <i class="fas fa-chevron-down sst-select-chevron" aria-hidden="true"></i>
                </div>
            </div>
        </form>

        <?php if (empty($quejas)): ?>
            <div class="sst-empty">No hay solicitudes para mostrar.</div>
        <?php else: ?>
            <div class="sst-quejas-list">
                <?php foreach ($quejas as $q): ?>
                    <?php
                    $evidenciasQueja = [];
                    if ((int) ($q->cantidad_evidencias ?? 0) > 0) {
                        $sEv = $conexion->prepare('CALL proc_listar_sst_queja_evidencias(?)');
                        $sEv->execute([(int) $q->id_queja]);
                        $evidenciasQueja = $sEv->fetchAll(PDO::FETCH_OBJ);
                        $sEv->closeCursor();
                    }
                    $puedeGestionar = !in_array($q->estado, ['CERRADA', 'CANCELADO_ENCARGADO'], true);

                    $iconosTipo = [
                        'QUEJA'      => 'fa-bullhorn',
                        'SUGERENCIA' => 'fa-lightbulb',
                        'RECLAMO'    => 'fa-comment-dots',
                        'DENUNCIA'   => 'fa-shield-alt',
                    ];
                    $iconosEstado = [
                        'RECIBIDA'               => 'fa-inbox',
                        'EN_REVISION'            => 'fa-eye',
                        'AMPLIACION_SOLICITADA'  => 'fa-envelope-open-text',
                        'CERRADA'                => 'fa-check-circle',
                        'CANCELADO_ENCARGADO'    => 'fa-ban',
                        'CANCELADO_USUARIO'      => 'fa-ban',
                    ];
                    $tipoClase  = strtolower(str_replace([' ', '_'], '-', $q->tipo_peticion));
                    $estadoClase = strtolower(str_replace([' ', '_'], '-', $q->estado));
                    $iconoTipo  = $iconosTipo[$q->tipo_peticion] ?? 'fa-inbox';
                    $iconoEstado = $iconosEstado[$q->estado] ?? 'fa-circle';

                    // Iniciales para el avatar del reportante.
                    $nombreReportante = trim((string) ($q->nombre_usuario ?? ''));
                    $partesNombre = preg_split('/\s+/', $nombreReportante, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $iniciales = '';
                    if (!empty($partesNombre)) {
                        $iniciales = mb_strtoupper(mb_substr($partesNombre[0], 0, 1));
                        if (count($partesNombre) > 1) {
                            $iniciales .= mb_strtoupper(mb_substr($partesNombre[count($partesNombre) - 1], 0, 1));
                        }
                    }
                    ?>
                    <article class="sst-queja-card sst-queja-card--admin" data-search-item data-search-extra="<?php echo htmlspecialchars((string) $q->id_usuario, ENT_QUOTES, 'UTF-8'); ?>">
                        <header class="sst-card-head">
                            <div class="sst-card-head-left">
                                <span class="sst-type-badge sst-type-<?php echo $tipoClase; ?>">
                                    <i class="fas <?php echo $iconoTipo; ?>" aria-hidden="true"></i>
                                    <?php echo htmlspecialchars($q->tipo_peticion); ?>
                                </span>
                                <span class="sst-queja-status status-<?php echo $estadoClase; ?>">
                                    <i class="fas <?php echo $iconoEstado; ?>" aria-hidden="true"></i>
                                    <?php echo htmlspecialchars($q->estado); ?>
                                </span>
                            </div>
                            <div class="sst-card-head-right">
                                <a class="sst-pdf-btn" href="/app/sst_descargar_pdf.php?id_queja=<?php echo (int) $q->id_queja; ?>" title="Descargar PDF" target="_blank" rel="noopener">
                                    <i class="fas fa-file-pdf" aria-hidden="true"></i> PDF
                                </a>
                                <span class="sst-ticket">#<?php echo (int) $q->id_queja; ?></span>
                                <span class="sst-queja-date">
                                    <i class="far fa-clock" aria-hidden="true"></i>
                                    <?php echo date('d/m/Y H:i', strtotime($q->fec_insert)); ?>
                                </span>
                            </div>
                        </header>

                        <div class="sst-reporter">
                            <div class="sst-reporter-avatar" aria-hidden="true"><?php echo htmlspecialchars($iniciales); ?></div>
                            <div class="sst-reporter-body">
                                <div class="sst-reporter-name"><?php echo htmlspecialchars($nombreReportante); ?></div>
                                <div class="sst-reporter-meta">
                                    <span class="sst-reporter-item">
                                        <i class="fas fa-id-card" aria-hidden="true"></i>
                                        <?php echo htmlspecialchars($q->id_usuario); ?>
                                    </span>
                                    <?php if (!empty($q->correo_usuario)): ?>
                                        <span class="sst-reporter-item">
                                            <i class="fas fa-envelope" aria-hidden="true"></i>
                                            <?php echo htmlspecialchars($q->correo_usuario); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <div class="sst-reporter-meta">
                                    <?php if (!empty($q->dependencia)): ?>
                                        <span class="sst-reporter-item">
                                            <i class="fas fa-building" aria-hidden="true"></i>
                                            <?php echo htmlspecialchars($q->dependencia); ?>
                                        </span>
                                    <?php endif; ?>
                                    <?php if (!empty($q->cargo)): ?>
                                        <span class="sst-reporter-item">
                                            <i class="fas fa-user-tie" aria-hidden="true"></i>
                                            <?php echo htmlspecialchars($q->cargo); ?>
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <h3 class="sst-queja-subject"><?php echo htmlspecialchars($q->asunto); ?></h3>

                        <?php if ($q->tipo_peticion === 'QUEJA'): ?>
                            <div class="sst-section-label">
                                <i class="fas fa-book-open" aria-hidden="true"></i> Relación de los hechos
                            </div>
                            <dl class="sst-facts">
                                <div class="sst-fact">
                                    <dt>Sujeto</dt>
                                    <dd><?php echo nl2br(htmlspecialchars($q->hechos_sujeto ?? '')); ?></dd>
                                </div>
                                <div class="sst-fact">
                                    <dt>Tiempo</dt>
                                    <dd><?php echo nl2br(htmlspecialchars($q->hechos_tiempo ?? '')); ?></dd>
                                </div>
                                <div class="sst-fact">
                                    <dt>Modo</dt>
                                    <dd><?php echo nl2br(htmlspecialchars($q->hechos_modo ?? '')); ?></dd>
                                </div>
                                <div class="sst-fact">
                                    <dt>Lugar</dt>
                                    <dd><?php echo nl2br(htmlspecialchars($q->hechos_lugar ?? '')); ?></dd>
                                </div>
                                <?php if (!empty($q->hechos_detalles)): ?>
                                    <div class="sst-fact sst-fact--full">
                                        <dt>Detalles</dt>
                                        <dd><?php echo nl2br(htmlspecialchars($q->hechos_detalles)); ?></dd>
                                    </div>
                                <?php endif; ?>
                                <?php if ((bool) $q->has_evidence): ?>
                                    <div class="sst-fact sst-fact--full">
                                        <dt>Pruebas</dt>
                                        <dd><?php echo nl2br(htmlspecialchars($q->pruebas_descripcion ?? '')); ?></dd>
                                    </div>
                                <?php endif; ?>
                            </dl>
                        <?php elseif ($q->tipo_peticion === 'SUGERENCIA'): ?>
                            <div class="sst-sugerencia-list">
                                <?php if (!empty($q->sugerencia_prevencion)): ?>
                                    <div class="sst-sugerencia-block">
                                        <div class="sst-sugerencia-tag">2.1 Prevención</div>
                                        <p><?php echo nl2br(htmlspecialchars($q->sugerencia_prevencion)); ?></p>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($q->sugerencia_correccion)): ?>
                                    <div class="sst-sugerencia-block">
                                        <div class="sst-sugerencia-tag">2.2 Corrección</div>
                                        <p><?php echo nl2br(htmlspecialchars($q->sugerencia_correccion)); ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php else: ?>
                            <div class="sst-queja-desc"><?php echo nl2br(htmlspecialchars($q->descripcion ?? '')); ?></div>
                        <?php endif; ?>

                        <?php if (!empty($evidenciasQueja)): ?>
                            <div class="sst-section-label">
                                <i class="fas fa-paperclip" aria-hidden="true"></i> Archivos de prueba
                            </div>
                            <div class="sst-evidencias">
                                <?php foreach ($evidenciasQueja as $ev): ?>
                                    <a class="sst-evidencia-chip" href="/app/sst_evidencia_archivo.php?id_evidencia=<?php echo (int) $ev->id_evidencia; ?>" target="_blank" rel="noopener">
                                        <i class="fas fa-file-alt" aria-hidden="true"></i>
                                        <span class="sst-evidencia-chip-name"><?php echo htmlspecialchars($ev->nombre_original); ?></span>
                                        <i class="fas fa-external-link-alt" aria-hidden="true"></i>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <?php if ((bool) $q->ampliacion_solicitada): ?>
                            <div class="sst-callout sst-callout--ampliacion">
                                <div class="sst-callout-head">
                                    <i class="fas fa-envelope-open-text" aria-hidden="true"></i>
                                    Ampliación solicitada por el Comité
                                </div>
                                <p><?php echo nl2br(htmlspecialchars($q->ampliacion_motivo ?? '')); ?></p>
                                <?php if (!empty($q->ampliacion_respuesta)): ?>
                                    <div class="sst-callout-sub">
                                        <strong>Respuesta del empleado:</strong>
                                        <p><?php echo nl2br(htmlspecialchars($q->ampliacion_respuesta)); ?></p>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($q->respuesta)): ?>
                            <div class="sst-callout sst-callout--respuesta">
                                <div class="sst-callout-head">
                                    <i class="fas fa-reply" aria-hidden="true"></i>
                                    Respuesta del encargado
                                </div>
                                <p><?php echo nl2br(htmlspecialchars($q->respuesta)); ?></p>
                            </div>
                        <?php endif; ?>

                        <?php if ($puedeGestionar): ?>
                            <footer class="sst-card-actions">
                                <form action="cambiar_estado_queja.php" method="POST" class="sst-action-panel">
                                    <?php echo csrf_input(); ?>
                                    <input type="hidden" name="id_queja" value="<?php echo (int) $q->id_queja; ?>">
                                    <div class="sst-action-panel-title">
                                        <i class="fas fa-sliders-h" aria-hidden="true"></i> Cambiar estado
                                    </div>
                                    <div class="sst-admin-row">
                                        <div class="sst-admin-field">
                                            <label class="form-label">Nuevo estado</label>
                                            <select name="estado" class="form-select" required>
                                                <option value="EN_REVISION" <?php echo $q->estado === 'EN_REVISION' ? 'selected' : ''; ?>>EN REVISIÓN</option>
                                                <option value="CERRADA">CERRADA</option>
                                                <option value="CANCELADO_ENCARGADO">CANCELADO</option>
                                            </select>
                                        </div>
                                        <div class="sst-admin-field sst-admin-field-large">
                                            <label class="form-label">Respuesta / Observación</label>
                                            <textarea name="respuesta" class="form-control" rows="1" placeholder="Opcional"><?php echo htmlspecialchars($q->respuesta ?? ''); ?></textarea>
                                        </div>
                                        <div class="sst-admin-field sst-admin-field-actions">
                                            <button type="submit" class="btn btn-primary"><i class="fas fa-check" aria-hidden="true"></i> Actualizar</button>
                                        </div>
                                    </div>
                                </form>

                                <?php if ($q->estado !== 'AMPLIACION_SOLICITADA'): ?>
                                    <form action="solicitar_ampliacion.php" method="POST" class="sst-action-panel sst-action-panel--ampliacion">
                                        <?php echo csrf_input(); ?>
                                        <input type="hidden" name="id_queja" value="<?php echo (int) $q->id_queja; ?>">
                                        <div class="sst-action-panel-title">
                                            <i class="fas fa-file-signature" aria-hidden="true"></i> Solicitar ampliación de información
                                        </div>
                                        <div class="sst-admin-row">
                                            <div class="sst-admin-field sst-admin-field-large">
                                                <label class="form-label">Motivo de la ampliación</label>
                                                <textarea name="ampliacion_motivo" class="form-control" rows="1" placeholder="Indica qué información adicional necesitas" required></textarea>
                                            </div>
                                            <div class="sst-admin-field sst-admin-field-actions">
                                                <button type="submit" class="btn btn-warning"><i class="fas fa-paper-plane" aria-hidden="true"></i> Solicitar ampliación</button>
                                            </div>
                                        </div>
                                    </form>
                                <?php endif; ?>
                            </footer>
                        <?php endif; ?>
                    </article>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>
</main>

<?php $exportarModulo = 'quejas'; include __DIR__ . '/../../templates/partials/exportar_src_modal.php'; ?>
<?php include_once 'pie_sst.php'; ?>
