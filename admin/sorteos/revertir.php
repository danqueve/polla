<?php
/** Revierte la finalizacion anticipada de un ciclo. */
require_once __DIR__ . '/../../config/app.php';

use Polla\Services\AuditoriaService;
use Polla\Services\SorteoService;
use Polla\Support\ValidacionException;

requireAdmin();
requirePost();

$cicloId = (int) ($_POST['ciclo_id'] ?? 0);

try {
    $resultado = SorteoService::crearDesde(getPDO())->revertirFinalizacion($cicloId);

    AuditoriaService::crearDesde(getPDO())->registrar(
        AuditoriaService::CICLO_REVERTIDO, 'ciclos', $cicloId, 'usuario', currentUserId()
    );

    $msg = 'Ciclo reabierto.';
    if ($resultado['jugadas_reactivadas'] > 0) {
        $msg .= ' ' . $resultado['jugadas_reactivadas'] . ' '
              . ($resultado['jugadas_reactivadas'] === 1 ? 'jugada reactivada' : 'jugadas reactivadas') . '.';
    }

    setFlash('success', $msg);

} catch (ValidacionException $e) {
    setFlash('danger', implode("\n", $e->errores()));
}

$destino = APP_URL . '/admin/sorteos/index.php';
if ($cicloId > 0) {
    $destino .= '?ciclo=' . $cicloId;
}

header('Location: ' . $destino);
exit;
