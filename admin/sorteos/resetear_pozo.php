<?php
/** Pone el pozo del ciclo abierto en $0. */
require_once __DIR__ . '/../../config/app.php';

use Polla\Services\AuditoriaService;
use Polla\Services\CicloService;
use Polla\Services\PozoService;

requireAdmin();
requirePost();

$cicloId = (int) ($_POST['ciclo_id'] ?? 0);
$db      = getPDO();
$ciclos  = new CicloService($db);
$pozo    = new PozoService($db);

$ciclo = $ciclos->buscarPorId($cicloId);

if (!$ciclo) {
    setFlash('danger', 'El ciclo no existe.');
} elseif ($ciclo['estado'] !== CicloService::ESTADO_ABIERTO) {
    setFlash('danger', 'Solo se puede resetear el pozo de un ciclo abierto.');
} else {
    $anterior = $pozo->montoAcumulado($cicloId);
    $pozo->resetear($cicloId);

    AuditoriaService::crearDesde($db)->registrar(
        AuditoriaService::POZO_RESETEADO, 'pozo_ciclo', $cicloId, 'usuario', currentUserId()
    );

    setFlash('success', 'Pozo reseteado a $0 (antes: ' . formatPesos($anterior) . ').');
}

$destino = APP_URL . '/admin/sorteos/index.php';
if ($cicloId > 0) {
    $destino .= '?ciclo=' . $cicloId;
}

header('Location: ' . $destino);
exit;
