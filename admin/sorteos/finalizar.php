<?php
/** Finaliza un ciclo anticipadamente (sin esperar los 5 sorteos). */
require_once __DIR__ . '/../../config/app.php';

use Polla\Services\AuditoriaService;
use Polla\Services\SorteoService;
use Polla\Support\ValidacionException;

requireAdmin();
requirePost();

$cicloId = (int) ($_POST['ciclo_id'] ?? 0);

try {
    $resultado = SorteoService::crearDesde(getPDO())->finalizarAnticipado($cicloId);

    AuditoriaService::crearDesde(getPDO())->registrar(
        AuditoriaService::CICLO_FINALIZADO, 'ciclos', $cicloId, 'usuario', currentUserId()
    );

    $partes = [];
    if ($resultado['jugadas_marcadas'] > 0) {
        $partes[] = $resultado['jugadas_marcadas'] . ' '
                  . ($resultado['jugadas_marcadas'] === 1 ? 'jugada marcada como perdedora' : 'jugadas marcadas como perdedoras');
    } else {
        $partes[] = 'no había jugadas activas';
    }
    if ($resultado['arrastre'] > 0) {
        $partes[] = 'se arrastró ' . formatPesos($resultado['arrastre']) . ' al ciclo siguiente';
    }

    setFlash('success', 'Ciclo finalizado. ' . ucfirst(implode('; ', $partes)) . '.');

} catch (ValidacionException $e) {
    setFlash('danger', implode("\n", $e->errores()));
}

$destino = APP_URL . '/admin/sorteos/index.php';
if ($cicloId > 0) {
    $destino .= '?ciclo=' . $cicloId;
}

header('Location: ' . $destino);
exit;
