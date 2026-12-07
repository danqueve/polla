<?php

namespace Polla\Services;

use DateTimeImmutable;
use PDO;
use PDOException;
use Polla\Support\ValidacionException;
use Throwable;

/**
 * Carga del extracto de la Nocturna (registrar(), semanal) o de un turno
 * del sabado (registrarTurnoSabado()), y motor de cotejo compartido por
 * los dos.
 *
 * Guardar un sorteo dispara toda la cadena en una sola transaccion:
 * validar, insertar, cotejar contra las jugadas activas del ciclo y,
 * segun el resultado, liquidar el pozo y cerrar la secuencia (semana o
 * sabado).
 *
 * El candado es CicloService::bloquearAbierto($tipo): mientras esta
 * transaccion corre, ningun otro request puede tocar ese ciclo.
 */
class SorteoService
{
    /** Dias con sorteo de la Nocturna (ISO-8601: 1 = lunes). */
    private const DIAS_HABILES = [1, 2, 3, 4, 5];

    private PDO $db;
    private CicloService $ciclos;
    private PozoService $pozo;
    private ParametroService $parametros;
    private CotejoService $cotejo;
    private FeriadoService $feriados;

    public function __construct(
        PDO $db,
        CicloService $ciclos,
        PozoService $pozo,
        ParametroService $parametros,
        ?CotejoService $cotejo = null,
        ?FeriadoService $feriados = null
    ) {
        $this->db         = $db;
        $this->ciclos     = $ciclos;
        $this->pozo       = $pozo;
        $this->parametros = $parametros;
        $this->cotejo     = $cotejo ?? new CotejoService($db, $ciclos, $pozo, $parametros);
        $this->feriados   = $feriados ?? new FeriadoService($db);
    }

    public static function crearDesde(PDO $db): self
    {
        $ciclos     = new CicloService($db);
        $pozo       = new PozoService($db);
        $parametros = new ParametroService($db);
        return new self($db, $ciclos, $pozo, $parametros, new CotejoService($db, $ciclos, $pozo, $parametros));
    }

    /**
     * Registra el extracto y corre el cotejo.
     *
     * @param string   $fechaCruda   'YYYY-MM-DD' del sorteo.
     * @param string[] $numerosCrudos Los 20 valores del formulario.
     *
     * @return array{
     *     sorteo_id:int, ciclo_id:int, ganadores:array<int,float>,
     *     cerro_ciclo:bool, estado_cierre:?string, pozo_repartido:float,
     *     ciclo_nuevo_id:?int, arrastre:float
     * }
     * @throws ValidacionException
     */
    public function registrar(string $fechaCruda, array $numerosCrudos, ?int $cargadoPor): array
    {
        $fecha   = $this->validarFecha($fechaCruda);
        $numeros = $this->validarNumeros($numerosCrudos);

        $this->db->beginTransaction();
        try {
            // A partir de aca el ciclo es nuestro hasta el commit.
            $ciclo = $this->ciclos->bloquearAbierto(CicloService::TIPO_SEMANAL);
            if (!$ciclo) {
                throw ValidacionException::de(
                    'No hay ningún ciclo abierto. Entrá al tablero para que se abra el de esta semana.'
                );
            }

            $this->validarFechaContraCiclo($fecha, $ciclo);
            $this->validarFechaLibre($fecha);

            $sorteoId = $this->insertarSorteo((int) $ciclo['id'], $fecha, 1, $numeros, $cargadoPor);

            // Replay completo, no solo este sorteo: un extracto atrasado
            // (ver validarFechaContraCiclo()) puede completar el acumulado
            // de una jugada en un dia anterior a este. Ver recotejarCiclo().
            $resultado = $this->cotejo->recotejarCiclo($ciclo, CicloService::TIPO_SEMANAL);

            $this->db->commit();

            return ['sorteo_id' => $sorteoId, 'ciclo_id' => (int) $ciclo['id']] + $resultado;

        } catch (Throwable $e) {
            $this->db->rollBack();

            // Dos supervisores cargando la misma fecha a la vez: el UNIQUE
            // frena al segundo y le damos el mensaje de negocio, no el error crudo.
            if ($e instanceof PDOException && strpos($e->getMessage(), 'uk_sorteos_fecha_turno') !== false) {
                throw ValidacionException::de(
                    'El sorteo del ' . $fecha->format('d/m/Y') . ' ya estaba cargado.'
                );
            }
            throw $e;
        }
    }

    /**
     * Registra el proximo turno (1 a 5) del sabado en curso y corre el
     * mismo motor de cotejo que el semanal.
     *
     * A diferencia de registrar(), no recibe fecha: usa la del ciclo
     * sabado abierto (fecha_inicio === fecha_fin), y el turno se calcula
     * solo contando cuantos sorteos tiene ya cargados ese ciclo.
     *
     * @param string[] $numerosCrudos Los 20 valores del formulario.
     * @return array{
     *     sorteo_id:int, ciclo_id:int, ganadores:array<int,float>,
     *     cerro_ciclo:bool, estado_cierre:?string, pozo_repartido:float,
     *     ciclo_nuevo_id:?int, arrastre:float
     * }
     * @throws ValidacionException
     */
    public function registrarTurnoSabado(array $numerosCrudos, ?int $cargadoPor): array
    {
        $numeros = $this->validarNumeros($numerosCrudos);

        $this->db->beginTransaction();
        try {
            $ciclo = $this->ciclos->bloquearAbierto(CicloService::TIPO_SABADO);
            if (!$ciclo) {
                throw ValidacionException::de(
                    'No hay ningún ciclo de sábado abierto. Entrá al tablero de sábados para que se abra.'
                );
            }

            $turno = $this->proximoTurno((int) $ciclo['id']);
            if ($turno > 5) {
                throw ValidacionException::de('Ya se cargaron los 5 sorteos de este sábado.');
            }

            $fecha = new DateTimeImmutable($ciclo['fecha_inicio']);
            if ($this->feriados->esFeriado($fecha)) {
                throw ValidacionException::de(
                    'Este sábado (' . $fecha->format('d/m/Y') . ') está marcado como feriado: no se puede '
                  . 'cargar un turno. Si en realidad hubo sorteo, primero quitá el feriado en Feriados.'
                );
            }

            $sorteoId = $this->insertarSorteo((int) $ciclo['id'], $fecha, $turno, $numeros, $cargadoPor);

            // Replay completo por simetria con registrar() -- ver recotejarCiclo().
            $resultado = $this->cotejo->recotejarCiclo($ciclo, CicloService::TIPO_SABADO);

            $this->db->commit();

            return ['sorteo_id' => $sorteoId, 'ciclo_id' => (int) $ciclo['id']] + $resultado;

        } catch (Throwable $e) {
            $this->db->rollBack();

            if ($e instanceof PDOException && strpos($e->getMessage(), 'uk_sorteos_fecha_turno') !== false) {
                throw ValidacionException::de('Ese turno ya estaba cargado.');
            }
            throw $e;
        }
    }

    /**
     * Publico porque la pantalla de carga (admin/sabados/sorteo_nuevo.php)
     * tiene que anunciar EL MISMO turno que despues va a guardar: antes
     * lo calculaba por su cuenta con count()+1 y, con un turno borrado
     * del medio, decia "Turno 3 de 5" y guardaba el 4.
     */
    public function proximoTurno(int $cicloId): int
    {
        // MAX(turno), no COUNT(*): si se borra un turno del medio (p.ej.
        // el 2 de {1,2,3}), COUNT(*) da 2 y vuelve a proponer el 3 --
        // que ya existe y choca contra uk_sorteos_fecha_turno para
        // siempre, sin poder avanzar nunca al 4.
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(turno), 0) FROM sorteos WHERE ciclo_id = :ciclo');
        $stmt->execute([':ciclo' => $cicloId]);

        return (int) $stmt->fetchColumn() + 1;
    }

    // ── Finalizacion anticipada de un ciclo ──────────────────────

    /**
     * Finaliza un ciclo anticipadamente sin esperar a cargar todos los
     * sorteos de la secuencia. Todas las jugadas activas pasan a
     * perdedoras, el pozo arrastra al ciclo siguiente y se abre el
     * nuevo ciclo inmediatamente.
     *
     * Uso tipico: nadie jugo esa semana/sabado, o hubo jugadas pero el
     * admin decide cerrar sin esperar a completar los 5 extractos.
     *
     * @return array{ciclo_id:int, jugadas_marcadas:int, arrastre:float, ciclo_nuevo_id:?int}
     * @throws ValidacionException
     */
    public function finalizarAnticipado(int $cicloId): array
    {
        $this->db->beginTransaction();
        try {
            $ciclo = $this->ciclos->bloquearPorId($cicloId);
            if (!$ciclo) {
                throw ValidacionException::de('El ciclo no existe.');
            }
            if ($ciclo['estado'] !== CicloService::ESTADO_ABIERTO) {
                throw ValidacionException::de('Solo se puede finalizar un ciclo que esté abierto.');
            }

            $stmtContar = $this->db->prepare(
                "SELECT COUNT(*) FROM jugadas WHERE ciclo_id = :ciclo AND estado = 'activa'"
            );
            $stmtContar->execute([':ciclo' => $cicloId]);
            $jugadasMarcadas = (int) $stmtContar->fetchColumn();

            $resultado = $this->cotejo->finalizarAnticipado($cicloId, $ciclo['tipo']);

            $this->db->commit();

            return [
                'ciclo_id'          => $cicloId,
                'jugadas_marcadas'  => $jugadasMarcadas,
                'arrastre'          => $resultado['arrastre'],
                'ciclo_nuevo_id'    => $resultado['ciclo_nuevo_id'],
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Revierte una finalizacion anticipada: reabre el ciclo cerrado,
     * devuelve las jugadas a "activa" y baja el ciclo siguiente (el
     * que se abrio al finalizar) a "programado".
     *
     * Solo vale para el ULTIMO ciclo cerrado de su tipo y si el
     * siguiente todavia no tiene sorteos propios cargados.
     *
     * No toca el pozo porque finalizarAnticipado() no arrastro nada:
     * el ciclo siguiente nacio con pozo en $0.
     *
     * @return array{ciclo_id:int, jugadas_reactivadas:int}
     * @throws ValidacionException
     */
    public function revertirFinalizacion(int $cicloId): array
    {
        $this->db->beginTransaction();
        try {
            $viejo = $this->ciclos->bloquearPorId($cicloId);
            if (!$viejo) {
                throw ValidacionException::de('El ciclo no existe.');
            }
            if ($viejo['estado'] !== CicloService::ESTADO_SIN_GANADOR) {
                throw ValidacionException::de('Solo se puede revertir un ciclo cerrado sin ganador.');
            }

            $tipo = $viejo['tipo'];

            $siguiente = $this->ciclos->bloquearAbierto($tipo);
            if (!$siguiente || (int) $siguiente['numero'] !== (int) $viejo['numero'] + 1) {
                throw ValidacionException::de(
                    'No se puede revertir: ya pasaron más ciclos desde que este se cerró.'
                );
            }
            if ($this->tieneSorteosPropios((int) $siguiente['id'])) {
                throw ValidacionException::de(
                    'No se puede revertir: el ciclo siguiente ya tiene sorteos cargados.'
                );
            }

            // Si hay un "programado" mas adelante, absorber sus jugadas y
            // pozo en $siguiente (que va a volver a ser "programado") y
            // eliminarlo, igual que reabrirCicloCerrado().
            $extra = $this->ciclos->buscarProgramado($tipo);
            if ($extra) {
                if ($this->tieneSorteosPropios((int) $extra['id'])) {
                    throw ValidacionException::de(
                        'No se puede revertir: el ciclo siguiente ya tiene sorteos cargados.'
                    );
                }

                $this->db->prepare('UPDATE jugadas SET ciclo_id = :nuevo WHERE ciclo_id = :extra')
                    ->execute([':nuevo' => $siguiente['id'], ':extra' => $extra['id']]);
                $this->db->prepare(
                    'UPDATE pozo_ciclo AS destino
                        JOIN pozo_ciclo AS origen ON origen.ciclo_id = :extra
                        SET destino.monto_acumulado = destino.monto_acumulado + origen.monto_acumulado
                      WHERE destino.ciclo_id = :siguiente'
                )->execute([':extra' => $extra['id'], ':siguiente' => $siguiente['id']]);
                $this->db->prepare('DELETE FROM pozo_ciclo WHERE ciclo_id = :id')
                    ->execute([':id' => $extra['id']]);
                $this->db->prepare('DELETE FROM ciclos WHERE id = :id')
                    ->execute([':id' => $extra['id']]);
            }

            // Reactivar las jugadas que se marcaron como perdedoras.
            $stmt = $this->db->prepare(
                "UPDATE jugadas SET estado = 'activa'
                  WHERE ciclo_id = :ciclo AND estado = 'perdedora'"
            );
            $stmt->execute([':ciclo' => $cicloId]);
            $reactivadas = $stmt->rowCount();

            // Orden por el UNIQUE(tipo, *_flag): primero $siguiente
            // sale de 'abierto', recien despues $viejo puede entrar.
            $this->db->prepare("UPDATE ciclos SET estado = 'programado' WHERE id = :id")
                ->execute([':id' => $siguiente['id']]);
            $this->db->prepare(
                "UPDATE ciclos SET estado = 'abierto', fecha_cierre = NULL WHERE id = :id"
            )->execute([':id' => $viejo['id']]);

            $this->db->commit();

            return [
                'ciclo_id'             => $cicloId,
                'jugadas_reactivadas'  => $reactivadas,
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Hint de UI: ¿se puede revertir la finalizacion de este ciclo?
     *
     * @return array{permitido:bool, motivo:?string}
     */
    public function puedeRevertirse(array $ciclo): array
    {
        if ($ciclo['estado'] !== CicloService::ESTADO_SIN_GANADOR) {
            return ['permitido' => false, 'motivo' => null];
        }

        $siguiente = $this->ciclos->buscarAbierto($ciclo['tipo']);
        if (!$siguiente || (int) $siguiente['numero'] !== (int) $ciclo['numero'] + 1) {
            return ['permitido' => false, 'motivo' => 'Ya pasaron más ciclos.'];
        }
        if ($this->tieneSorteosPropios((int) $siguiente['id'])) {
            return ['permitido' => false, 'motivo' => 'El ciclo siguiente ya tiene sorteos cargados.'];
        }

        return ['permitido' => true, 'motivo' => null];
    }

    // ── Correccion de un sorteo mal cargado ────────────────────

    /**
     * Id del sorteo mas nuevo (mayor fecha/turno) de un ciclo, o null
     * si no tiene ninguno. Para sabados, todos los turnos comparten la
     * misma fecha, asi que "turno DESC" es lo que realmente desempata
     * al mas nuevo.
     */
    public function idDelUltimoSorteo(int $cicloId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM sorteos WHERE ciclo_id = :ciclo
              ORDER BY fecha DESC, turno DESC LIMIT 1'
        );
        $stmt->execute([':ciclo' => $cicloId]);
        $id = $stmt->fetchColumn();

        return $id !== false ? (int) $id : null;
    }

    /**
     * Hint de solo lectura para la UI: ¿se puede corregir un
     * sorteo de este ciclo? corregir() vuelve a validar esto mismo con
     * los candados ya tomados -- esto es solo para no mostrarle al
     * admin un formulario condenado a fallar.
     *
     * @return array{permitido:bool, motivo:?string}
     */
    public function puedeCorregirse(array $ciclo): array
    {
        if ($ciclo['estado'] === CicloService::ESTADO_ABIERTO) {
            return ['permitido' => true, 'motivo' => null];
        }
        if ($ciclo['estado'] !== CicloService::ESTADO_CON_GANADOR
            && $ciclo['estado'] !== CicloService::ESTADO_SIN_GANADOR) {
            return ['permitido' => false, 'motivo' => 'Este ciclo todavía no tiene sorteos.'];
        }

        $siguiente = $this->ciclos->buscarAbierto($ciclo['tipo']);
        if (!$siguiente || (int) $siguiente['numero'] !== (int) $ciclo['numero'] + 1) {
            return ['permitido' => false, 'motivo' =>
                'No se puede corregir: ya pasaron más ciclos desde que este se cerró.'];
        }
        if ($this->tieneSorteosPropios((int) $siguiente['id'])) {
            return ['permitido' => false, 'motivo' =>
                'No se puede corregir: el ciclo siguiente ya tiene sorteos propios cargados '
              . '(ya pasó una semana/sábado real). Se puede reacomodar mientras solo tenga '
              . 'jugadas o pozo acumulado, pero no sorteos.'];
        }

        return ['permitido' => true, 'motivo' => null];
    }

    private function tieneSorteosPropios(int $cicloId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM sorteos WHERE ciclo_id = :id LIMIT 1');
        $stmt->execute([':id' => $cicloId]);

        return (bool) $stmt->fetchColumn();
    }

    /**
     * Deshace el cierre de un ciclo cerrado para poder tocar sus sorteos
     * (corregir() un numero, o anular el sorteo de un dia que resulto ser
     * feriado): revierte el pozo y los ganadores, devuelve las jugadas a
     * "activa", baja el ciclo siguiente a "programado" y deja este abierto.
     *
     * Solo se puede con el ciclo que cerro LO ULTIMO: el siguiente tiene
     * que ser exactamente numero+1 y no tener sorteos propios (si los
     * tuviera, ya paso una semana o sabado real). Debe llamarse dentro de
     * una transaccion, con $viejo ya bloqueado (bloquearPorId()).
     *
     * @param string $prefijo Como empieza el mensaje de rechazo, segun
     *                        quien lo pide ("No se puede corregir", ...).
     * @throws ValidacionException
     */
    private function reabrirCicloCerrado(array $viejo, string $tipo, string $prefijo): void
    {
        $siguiente = $this->ciclos->bloquearAbierto($tipo);
        if (!$siguiente || (int) $siguiente['numero'] !== (int) $viejo['numero'] + 1) {
            throw ValidacionException::de(
                $prefijo . ': ya pasaron más ciclos desde que este se cerró.'
            );
        }
        if ($this->tieneSorteosPropios((int) $siguiente['id'])) {
            throw ValidacionException::de(
                $prefijo . ': el ciclo siguiente ya tiene sorteos propios cargados '
              . '(ya pasó una semana/sábado real). Se puede reacomodar mientras solo tenga '
              . 'jugadas o pozo acumulado, pero no sorteos.'
            );
        }

        // El "programado" (un paso mas adelante que $siguiente)
        // retoma $siguiente en cuanto lo bajemos de categoria.
        // Desde 8913716 es NORMAL que ya tenga jugadas propias
        // (el corte del lunes 22hs las manda ahi sin que haya
        // corrido ningun sorteo de $siguiente todavia) -- lo
        // unico que de verdad impide reacomodar son sorteos
        // propios, que significarian que ya paso una semana o
        // sabado real.
        $extra = $this->ciclos->buscarProgramado($tipo);
        if ($extra) {
            if ($this->tieneSorteosPropios((int) $extra['id'])) {
                throw ValidacionException::de(
                    $prefijo . ': el ciclo siguiente ya tiene sorteos propios cargados '
                  . '(ya pasó una semana/sábado real). Se puede reacomodar mientras solo tenga '
                  . 'jugadas o pozo acumulado, pero no sorteos.'
                );
            }

            // Las jugadas y el pozo que ya tenia $extra pasan a
            // $siguiente, que es quien retoma su rol de
            // "programado" -- antes de borrar $extra, que un
            // FK RESTRICT rechazaria si todavia tuviera jugadas
            // colgando.
            $this->db->prepare('UPDATE jugadas SET ciclo_id = :nuevo WHERE ciclo_id = :extra')
                ->execute([':nuevo' => $siguiente['id'], ':extra' => $extra['id']]);
            $this->db->prepare(
                'UPDATE pozo_ciclo AS destino
                    JOIN pozo_ciclo AS origen ON origen.ciclo_id = :extra
                    SET destino.monto_acumulado = destino.monto_acumulado + origen.monto_acumulado
                  WHERE destino.ciclo_id = :siguiente'
            )->execute([':extra' => $extra['id'], ':siguiente' => $siguiente['id']]);

            // El pozo de $extra hay que borrarlo a mano: el
            // comentario de arriba daba por hecho un FK en
            // cascada que el esquema no tiene (solo hay FK en
            // clientes.alta_por y comisiones.jugada_id), asi que
            // cada correccion dejaba una fila de pozo_ciclo
            // colgada -- y con la plata ya sumada a $siguiente,
            // o sea contada dos veces si alguien la leyera.
            $this->db->prepare('DELETE FROM pozo_ciclo WHERE ciclo_id = :id')
                ->execute([':id' => $extra['id']]);

            $this->db->prepare('DELETE FROM ciclos WHERE id = :id')
                ->execute([':id' => $extra['id']]);
        }

        if ($viejo['estado'] === CicloService::ESTADO_SIN_GANADOR) {
            // Deshacer el arrastre que la promocion erronea le
            // sumo al pozo del siguiente.
            $arrastre = $this->pozo->montoAcumulado((int) $viejo['id']);
            if ($arrastre > 0) {
                $this->db->prepare(
                    'UPDATE pozo_ciclo
                        SET monto_arrastrado = monto_arrastrado - :a1,
                            monto_acumulado  = monto_acumulado  - :a2
                      WHERE ciclo_id = :ciclo'
                )->execute([':a1' => $arrastre, ':a2' => $arrastre, ':ciclo' => $siguiente['id']]);
            }
        } else {
            // CON_GANADOR: deshacer la liquidacion falsa.
            $this->db->prepare('DELETE FROM ganadores WHERE ciclo_id = :ciclo')
                ->execute([':ciclo' => $viejo['id']]);
            $this->db->prepare(
                'UPDATE pozo_ciclo
                    SET monto_piso_aplicado = NULL, monto_pagado = 0, fecha_liquidacion = NULL
                  WHERE ciclo_id = :ciclo'
            )->execute([':ciclo' => $viejo['id']]);
        }

        $this->db->prepare(
            "UPDATE jugadas SET estado = 'activa'
              WHERE ciclo_id = :ciclo AND estado IN ('ganadora','perdedora')"
        )->execute([':ciclo' => $viejo['id']]);

        // Orden OBLIGATORIO por el UNIQUE(tipo, *_flag): primero
        // el siguiente sale de 'abierto' (a 'programado'),
        // recien despues el viejo puede entrar a 'abierto'.
        $this->db->prepare("UPDATE ciclos SET estado = 'programado' WHERE id = :id")
            ->execute([':id' => $siguiente['id']]);
        $this->db->prepare(
            "UPDATE ciclos SET estado = 'abierto', fecha_cierre = NULL WHERE id = :id"
        )->execute([':id' => $viejo['id']]);
    }

    /**
     * Corrige los 20 numeros de un sorteo ya cargado y vuelve a correr
     * el cotejo desde cero. Solo corrige numeros, no fecha ni turno.
     *
     * Reglas duras (puedeCorregirse() da el mismo veredicto de
     * antemano para la UI; aca se revalidan con los candados ya
     * tomados, que es la autoridad real):
     *  - Si el ciclo ya cerro, el ciclo siguiente del mismo tipo tiene
     *    que ser exactamente numero+1 y no tener sorteos propios.
     *
     * Si el ciclo estaba cerrado, antes de recotejar: revierte el
     * cierre (jugadas ganadora/perdedora -> activa; si fue con
     * ganador, borra `ganadores` y resetea la liquidacion del pozo; si
     * fue sin ganador, resta del pozo del siguiente el arrastre que se
     * le habia sumado de mas) y devuelve el ciclo siguiente a
     * `programado` -- sin tocar sus jugadas ni su pozo propio, que ya
     * estan donde deben estar segun la regla de corte automatico de
     * semana ya iniciada (Fase 12).
     *
     * @param string[] $numerosCrudos
     * @return array{sorteo_id:int, ciclo_id:int, reabierto:bool, ganadores:array<int,float>,
     *               cerro_ciclo:bool, estado_cierre:?string, pozo_repartido:float,
     *               ciclo_nuevo_id:?int, arrastre:float}
     * @throws ValidacionException
     */
    public function corregir(int $sorteoId, array $numerosCrudos, ?int $usuarioId): array
    {
        $numeros = $this->validarNumeros($numerosCrudos);

        $this->db->beginTransaction();
        try {
            $sorteo = $this->buscarPorId($sorteoId);
            if (!$sorteo) {
                throw ValidacionException::de('El sorteo no existe.');
            }

            $viejo = $this->ciclos->bloquearPorId((int) $sorteo['ciclo_id']);
            if (!$viejo) {
                throw ValidacionException::de('El ciclo de ese sorteo no existe.');
            }

            $tipo      = $viejo['tipo'];
            $reabierto = false;

            if ($viejo['estado'] !== CicloService::ESTADO_ABIERTO) {
                $reabierto = true;
                $this->reabrirCicloCerrado($viejo, $tipo, 'No se puede corregir');
            }

            // Reemplazar los 20 numeros del sorteo.
            $this->db->prepare('DELETE FROM sorteo_numeros WHERE sorteo_id = :id')
                ->execute([':id' => $sorteoId]);
            $this->insertarNumeros($sorteoId, $numeros);

            $this->db->prepare(
                'UPDATE sorteos SET corregido_por = :u, corregido_en = NOW() WHERE id = :id'
            )->execute([':u' => $usuarioId, ':id' => $sorteoId]);

            // Una correccion puede ser de un sorteo anterior. Repetimos el
            // cotejo cronologico completo para que el primer ganador (o el
            // arrastre final) sea el que realmente corresponde.
            $resultado = $this->cotejo->recotejarCiclo($viejo, $tipo);

            $this->db->commit();

            return ['sorteo_id' => $sorteoId, 'ciclo_id' => (int) $viejo['id'], 'reabierto' => $reabierto]
                 + $resultado;

        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Recorre los extractos existentes en orden cronologico y detiene la
     * secuencia en cuanto el ciclo se cierra. La usan tanto una carga
     * normal (registrar()/registrarTurnoSabado()) como corregir() al
     * reabrir un ciclo cerrado -- las dos necesitan el mismo replay
     * completo, no solo cotejar el sorteo que se acaba de guardar.
     *
     * Por que hace falta el replay completo y no alcanza con cotejar
     * el sorteo nuevo: los extractos no siempre entran en orden (un
     * sorteo atrasado es un caso soportado, ver validarFechaContraCiclo()).
     * Si faltara el jueves y se cargara el viernes, cotejar solo el
     * viernes cerraria la semana "sin ganador" -- con el jueves cargado
     * despues ya no hay forma de que compita, y una jugada que se
     * completaba con sus numeros pierde el premio para siempre. El
     * replay evita esto: nunca declara "ultimo sorteo de la secuencia"
     * hasta que secuenciaCompleta() confirma que no falta ningun dia
     * (o turno) intermedio, sin importar en que orden se cargaron.
     *
     * @return array{ganadores:array<int,float>, cerro_ciclo:bool, estado_cierre:?string,
     *               pozo_repartido:float, ciclo_nuevo_id:?int, arrastre:float}
     */
    // ── Cotejo ──────────────────────────────────────────────
    // La logica de cotejo, cierre de ciclo y replay vive en
    // CotejoService (extraida en P2). SorteoService delega via
    // $this->cotejo->recotejarCiclo() y ->jugadasGanadoras().

    /**
     * Proxy para que el admin de ranking siga accediendo sin cambios.
     */
    public function jugadasGanadoras(int $sorteoId, int $cicloId): array
    {
        return $this->cotejo->jugadasGanadoras($sorteoId, $cicloId);
    }

    // ── Validaciones ────────────────────────────────────────

    /** @throws ValidacionException */
    private function validarFecha(string $cruda): DateTimeImmutable
    {
        $fecha = DateTimeImmutable::createFromFormat('!Y-m-d', trim($cruda));
        if (!$fecha) {
            throw ValidacionException::de('Elegí la fecha del sorteo.');
        }

        if (!in_array((int) $fecha->format('N'), self::DIAS_HABILES, true)) {
            throw ValidacionException::de(
                'La Nocturna sortea de lunes a viernes. El ' . $fecha->format('d/m/Y') . ' no tuvo sorteo.'
            );
        }

        $hoy = new DateTimeImmutable('today');
        if ($fecha > $hoy) {
            throw ValidacionException::de('No se puede cargar un sorteo que todavía no ocurrió.');
        }

        if ($this->feriados->esFeriado($fecha)) {
            throw ValidacionException::de(
                'El ' . $fecha->format('d/m/Y') . ' está marcado como feriado: no se puede cargar un sorteo '
              . 'ese día. Si en realidad hubo sorteo, primero quitá el feriado en Feriados.'
            );
        }

        return $fecha;
    }

    /**
     * La fecha tiene que caer dentro del ciclo abierto.
     *
     * Esta unica regla resuelve los dos casos raros:
     *
     *  - Corte a mitad de semana. Gano alguien el martes, el ciclo nuevo
     *    arranca el lunes siguiente. El miercoles queda antes de ese inicio
     *    y se rechaza, que es lo que pide el punto 3.2: los sorteos que
     *    quedan de esa semana ya no participan.
     *
     *  - Sorteo atrasado. Es lunes y falto cargar el viernes pasado. Ese
     *    viernes sigue dentro del ciclo, que nunca se cerro, asi que entra
     *    normal y su carga es justamente la que cierra la semana.
     *
     * @throws ValidacionException
     */
    private function validarFechaContraCiclo(DateTimeImmutable $fecha, array $ciclo): void
    {
        $inicio = new DateTimeImmutable($ciclo['fecha_inicio']);
        $fin    = new DateTimeImmutable($ciclo['fecha_fin']);

        if ($fecha < $inicio) {
            $corte = $this->ultimoCicloCerradoConGanador();
            if ($corte) {
                throw ValidacionException::de(
                    'Ese sorteo no participa: el ciclo ' . $corte['numero'] . ' se cortó el '
                    . (new DateTimeImmutable($corte['fecha_cierre']))->format('d/m')
                    . ' porque hubo ganador. El próximo sorteo que juega es el del '
                    . $inicio->format('d/m/Y') . '.'
                );
            }
            throw ValidacionException::de(
                'Ese sorteo es anterior al ciclo abierto, que arranca el ' . $inicio->format('d/m/Y') . '.'
            );
        }

        if ($fecha > $fin) {
            throw ValidacionException::de(
                'Todavía falta cargar el sorteo del ' . $fin->format('d/m/Y')
                . ' para cerrar la semana. Cargá ese primero y después seguí con este.'
            );
        }
    }

    private function ultimoCicloCerradoConGanador(): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT numero, fecha_cierre FROM ciclos
              WHERE estado = :estado
              ORDER BY numero DESC LIMIT 1'
        );
        $stmt->execute([':estado' => CicloService::ESTADO_CON_GANADOR]);
        $fila = $stmt->fetch();

        return $fila ?: null;
    }

    /** @throws ValidacionException */
    private function validarFechaLibre(DateTimeImmutable $fecha): void
    {
        $stmt = $this->db->prepare('SELECT 1 FROM sorteos WHERE fecha = :fecha LIMIT 1');
        $stmt->execute([':fecha' => $fecha->format('Y-m-d')]);

        if ($stmt->fetchColumn()) {
            throw ValidacionException::de(
                'El sorteo del ' . $fecha->format('d/m/Y') . ' ya estaba cargado.'
            );
        }
    }

    /**
     * Normaliza los 20 numeros del extracto.
     *
     * A diferencia de una jugada, aca los repetidos SI valen: la Nocturna
     * puede sacar el mismo numero en dos posiciones distintas. Por eso se
     * devuelve la lista en el orden de sorteo, sin deduplicar.
     *
     * @param string[] $crudos
     * @return int[]
     * @throws ValidacionException
     */
    public function validarNumeros(array $crudos): array
    {
        $esperados = $this->parametros->getInt('numeros_por_sorteo');

        $numeros   = [];
        $invalidos = [];
        $vacios    = 0;

        foreach ($crudos as $crudo) {
            $valor = trim((string) $crudo);

            if ($valor === '') {
                $vacios++;
                continue;
            }
            if (!preg_match('/^\d{1,2}$/', $valor)) {
                $invalidos[] = $valor;
                continue;
            }
            $numeros[] = (int) $valor;
        }

        $errores = [];
        if ($invalidos) {
            $errores[] = 'Hay valores que no son números de dos cifras: '
                       . implode(', ', array_unique($invalidos)) . '.';
        }
        if ($vacios > 0 && !$invalidos) {
            $errores[] = 'Faltan ' . $vacios . ' ' . ($vacios === 1 ? 'numero' : 'numeros')
                       . ' para completar los ' . $esperados . ' del extracto.';
        }
        if (!$errores && count($numeros) !== $esperados) {
            $errores[] = 'El extracto tiene que tener exactamente ' . $esperados . ' números.';
        }
        if ($errores) {
            throw new ValidacionException($errores);
        }

        return $numeros;
    }

    // ── Escritura ───────────────────────────────────────────

    /** @param int[] $numeros */
    private function insertarSorteo(
        int $cicloId,
        DateTimeImmutable $fecha,
        int $turno,
        array $numeros,
        ?int $cargadoPor
    ): int {
        $this->db->prepare(
            'INSERT INTO sorteos (ciclo_id, fecha, turno, cargado_por) VALUES (:ciclo, :fecha, :turno, :usuario)'
        )->execute([
            ':ciclo'   => $cicloId,
            ':fecha'   => $fecha->format('Y-m-d'),
            ':turno'   => $turno,
            ':usuario' => $cargadoPor,
        ]);

        $sorteoId = (int) $this->db->lastInsertId();

        // Un solo INSERT multi-fila en vez de 20 de a uno: eran 20
        // round-trips a la base, la mitad de las sentencias de todo el
        // POST de carga de un sorteo.
        $this->insertarNumeros($sorteoId, $numeros);

        return $sorteoId;
    }

    /**
     * Guarda los 20 numeros del extracto en una sola sentencia.
     *
     * De a uno eran 20 round-trips a la base: 26 de las 26 sentencias
     * del POST de carga de un turno, contra 7 asi.
     *
     * Cada fila lleva su propio placeholder incluso para el sorteo_id
     * porque con EMULATE_PREPARES en false MySQL no admite repetir un
     * nombre en varios lugares de la misma sentencia.
     *
     * @param int[] $numeros En el orden del extracto (1° a 20° premio).
     */
    private function insertarNumeros(int $sorteoId, array $numeros): void
    {
        $filas  = [];
        $params = [];
        foreach (array_values($numeros) as $i => $numero) {
            $filas[]          = "(:sor$i, :pos$i, :num$i)";
            $params[":sor$i"] = $sorteoId;
            $params[":pos$i"] = $i + 1;
            $params[":num$i"] = $numero;
        }

        $this->db->prepare(
            'INSERT INTO sorteo_numeros (sorteo_id, posicion, numero) VALUES ' . implode(', ', $filas)
        )->execute($params);
    }

    // ── Consultas ───────────────────────────────────────────

    /**
     * Sorteos de un ciclo, con sus numeros en orden de sorteo.
     *
     * @return array<int,array>
     */
    public function listarPorCiclo(int $cicloId): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.id, s.fecha, s.turno, s.creado_en,
                    u.nombre AS cargado_por_nombre,
                    GROUP_CONCAT(n.numero ORDER BY n.posicion ASC) AS numeros,
                    (SELECT COUNT(*) FROM ganadores g WHERE g.sorteo_id = s.id) AS ganadores_total
               FROM sorteos s
               LEFT JOIN usuarios u       ON u.id = s.cargado_por
               LEFT JOIN sorteo_numeros n ON n.sorteo_id = s.id
              WHERE s.ciclo_id = :ciclo
              GROUP BY s.id
              ORDER BY s.fecha DESC, s.turno ASC'
        );
        $stmt->execute([':ciclo' => $cicloId]);

        $filas = $stmt->fetchAll();
        foreach ($filas as &$fila) {
            $fila['numeros'] = self::explotarNumeros($fila['numeros']);
        }

        return $filas;
    }

    public function buscarPorId(int $id): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.*, u.nombre AS cargado_por_nombre, c.numero AS ciclo_numero, c.estado AS ciclo_estado,
                    c.tipo AS ciclo_tipo
               FROM sorteos s
               LEFT JOIN usuarios u ON u.id = s.cargado_por
               JOIN ciclos c        ON c.id = s.ciclo_id
              WHERE s.id = :id LIMIT 1'
        );
        $stmt->execute([':id' => $id]);

        $sorteo = $stmt->fetch();
        if (!$sorteo) {
            return null;
        }

        $stmtNum = $this->db->prepare(
            'SELECT numero FROM sorteo_numeros WHERE sorteo_id = :id ORDER BY posicion ASC'
        );
        $stmtNum->execute([':id' => $id]);
        $sorteo['numeros'] = array_map('intval', $stmtNum->fetchAll(PDO::FETCH_COLUMN));

        return $sorteo;
    }

    /**
     * Ganadores de un ciclo, con el cliente y el premio que le toco.
     *
     * @return array<int,array>
     */
    public function ganadoresDeCiclo(int $cicloId): array
    {
        $stmt = $this->db->prepare(
            'SELECT g.id, g.monto_premio, g.creado_en,
                    j.id AS jugada_id,
                    c.nombre AS cliente_nombre, c.nro_cliente, c.dni, c.telefono,
                    s.fecha AS sorteo_fecha,
                    GROUP_CONCAT(n.numero ORDER BY n.numero ASC) AS numeros
               FROM ganadores g
               JOIN jugadas  j ON j.id = g.jugada_id
               JOIN clientes c ON c.id = j.cliente_id
               JOIN sorteos  s ON s.id = g.sorteo_id
               LEFT JOIN jugada_numeros n ON n.jugada_id = j.id
              WHERE g.ciclo_id = :ciclo
              GROUP BY g.id
              ORDER BY c.nombre ASC'
        );
        $stmt->execute([':ciclo' => $cicloId]);

        $filas = $stmt->fetchAll();
        foreach ($filas as &$fila) {
            $fila['numeros'] = self::explotarNumeros($fila['numeros']);
        }

        return $filas;
    }

    /**
     * Borra un sorteo. Exclusivo del admin y solo si el ciclo sigue abierto:
     * una vez liquidado el pozo, deshacer el cotejo dejaria premios pagados
     * sin sorteo que los respalde.
     *
     * En sabados, solo el ULTIMO turno cargado: proximoTurno() es
     * MAX(turno)+1, asi que borrar uno del medio (el 2 de 1-2-3) dejaba un
     * hueco imposible de volver a cargar -- el proximo seria el 4 -- y con
     * 1-3-4-5 pedia el turno 6, que se rechaza: ese sabado no podia cerrar
     * nunca. Un turno del medio mal cargado se arregla con Editar.
     *
     * @throws ValidacionException
     */
    public function eliminar(int $id): void
    {
        $sorteo = $this->buscarPorId($id);
        if (!$sorteo) {
            throw ValidacionException::de('El sorteo no existe.');
        }
        if ($sorteo['ciclo_estado'] !== CicloService::ESTADO_ABIERTO) {
            throw ValidacionException::de(
                'No se puede borrar: el ciclo ' . $sorteo['ciclo_numero'] . ' ya está cerrado y liquidado.'
            );
        }

        if ($sorteo['ciclo_tipo'] === CicloService::TIPO_SABADO) {
            $ultimo = $this->proximoTurno((int) $sorteo['ciclo_id']) - 1;
            if ((int) $sorteo['turno'] !== $ultimo) {
                throw ValidacionException::de(
                    'Solo se puede borrar el último turno cargado (el ' . $ultimo . '). '
                  . 'Para corregir el turno ' . (int) $sorteo['turno'] . ', usá Editar.'
                );
            }
        }

        // Los numeros se borran a mano: sorteo_numeros es MyISAM, no tiene
        // FK ni ON DELETE CASCADE (el comentario que habia aca lo daba por
        // hecho y cada borrado dejaba 20 numeros sueltos). Hoy no los lee
        // ninguna consulta, pero si un id de sorteo se llegara a reusar --
        // por ejemplo al pasar la tabla a InnoDB -- se pegarian a un sorteo
        // nuevo y el cotejo veria 40 numeros en vez de 20.
        //
        // Sin transaccion a proposito: MyISAM no las soporta, asi que no
        // protegeria nada. Lo que importa es el ORDEN: primero el sorteo.
        // Si falla el segundo DELETE quedan numeros sueltos (lo de antes,
        // inofensivo); al reves podia quedar un sorteo SIN numeros, que el
        // cotejo tomaria como un extracto vacio.
        $this->db->prepare('DELETE FROM sorteos WHERE id = :id')->execute([':id' => $id]);
        $this->db->prepare('DELETE FROM sorteo_numeros WHERE sorteo_id = :id')->execute([':id' => $id]);
    }

    // ── Anulacion por feriado ──────────────────────────────────

    /**
     * Sorteos cargados en una fecha, con el estado de su ciclo. Solo
     * lectura. Un sabado puede devolver varios (un turno cada uno).
     *
     * @return array<int,array{id:int,turno:int,ciclo_id:?int,ciclo_numero:?int,
     *                         ciclo_tipo:?string,ciclo_estado:?string}>
     */
    public function sorteosDeFecha(DateTimeImmutable $fecha): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.id, s.turno, s.ciclo_id,
                    c.numero AS ciclo_numero, c.tipo AS ciclo_tipo, c.estado AS ciclo_estado
               FROM sorteos s
               LEFT JOIN ciclos c ON c.id = s.ciclo_id
              WHERE s.fecha = :fecha
              ORDER BY s.turno ASC, s.id ASC'
        );
        $stmt->execute([':fecha' => $fecha->format('Y-m-d')]);

        return $stmt->fetchAll();
    }

    /**
     * Fechas que ya tienen sorteo cargado, para que la pantalla de
     * Feriados le pida confirmacion al admin ANTES de enviar: marcar
     * feriado una de ellas anula ese sorteo.
     *
     * @return array<string,array{cantidad:int,ciclo:?string,cerrado:bool}> fecha 'Y-m-d' => datos
     */
    public function fechasConSorteo(int $dias = 400): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.fecha, COUNT(*) AS cantidad,
                    MIN(c.numero) AS ciclo_numero, MIN(c.tipo) AS ciclo_tipo, MIN(c.estado) AS ciclo_estado
               FROM sorteos s
               LEFT JOIN ciclos c ON c.id = s.ciclo_id
              WHERE s.fecha >= :desde
              GROUP BY s.fecha'
        );
        $stmt->execute([':desde' => (new DateTimeImmutable('today'))->modify("-{$dias} days")->format('Y-m-d')]);

        $mapa = [];
        foreach ($stmt->fetchAll() as $fila) {
            $mapa[$fila['fecha']] = [
                'cantidad' => (int) $fila['cantidad'],
                'ciclo'    => $fila['ciclo_numero'] !== null
                    ? self::etiquetaCiclo($fila['ciclo_tipo'], (int) $fila['ciclo_numero'])
                    : null,
                'cerrado'  => in_array($fila['ciclo_estado'], [
                    CicloService::ESTADO_CON_GANADOR, CicloService::ESTADO_SIN_GANADOR,
                ], true),
            ];
        }

        return $mapa;
    }

    /**
     * Anula TODOS los sorteos cargados en una fecha: ese dia resulto ser
     * feriado y no hubo extracto. Se llama antes de marcar el feriado
     * (admin/feriados/guardar.php), y despues ese handler recoteja el
     * ciclo -- este metodo no coteja, solo deja los sorteos afuera.
     *
     * Si el sorteo estaba en un ciclo que ya cerro, se aplican las MISMAS
     * reglas que para corregirlo (reabrirCicloCerrado()): solo si es el
     * ultimo ciclo cerrado y el siguiente todavia no tiene sorteos
     * propios. Si no se puede, lanza y NO cambia nada: ni se anula el
     * sorteo ni (en el handler) se marca el feriado.
     *
     * Orden: primero todo lo transaccional (reabrir el ciclo), y recien al
     * final el borrado de sorteos/sorteo_numeros, que son MyISAM y no se
     * deshacen con rollBack() -- igual que eliminar().
     *
     * @return array<int,array{id:int,turno:int,ciclo_id:?int,ciclo:?string,numeros:int[],reabrio:bool}>
     *         Lo anulado, con los numeros que tenia (para la auditoria).
     * @throws ValidacionException
     */
    public function anularDeFecha(DateTimeImmutable $fecha): array
    {
        $sorteos = $this->sorteosDeFecha($fecha);
        if (!$sorteos) {
            return [];
        }

        $this->db->beginTransaction();
        try {
            $porCiclo = [];
            foreach ($sorteos as $sorteo) {
                $porCiclo[(int) ($sorteo['ciclo_id'] ?? 0)][] = $sorteo;
            }

            $anulados = [];
            foreach ($porCiclo as $cicloId => $lista) {
                $reabrio  = false;
                $etiqueta = null;

                // Un sorteo sin ciclo (reasignado al cerrarse otro) no
                // afecta ningun pozo: alcanza con borrarlo.
                $ciclo = $cicloId > 0 ? $this->ciclos->bloquearPorId($cicloId) : null;
                if ($ciclo) {
                    $etiqueta = self::etiquetaCiclo($ciclo['tipo'], (int) $ciclo['numero']);

                    if (in_array($ciclo['estado'], [
                        CicloService::ESTADO_CON_GANADOR, CicloService::ESTADO_SIN_GANADOR,
                    ], true)) {
                        $this->reabrirCicloCerrado(
                            $ciclo,
                            $ciclo['tipo'],
                            'El ' . $fecha->format('d/m/Y') . ' ya tiene un sorteo cargado y no se puede anular'
                        );
                        $reabrio = true;
                    }
                }

                foreach ($lista as $sorteo) {
                    $stmt = $this->db->prepare(
                        'SELECT numero FROM sorteo_numeros WHERE sorteo_id = :id ORDER BY posicion ASC'
                    );
                    $stmt->execute([':id' => $sorteo['id']]);

                    $anulados[] = [
                        'id'       => (int) $sorteo['id'],
                        'turno'    => (int) $sorteo['turno'],
                        'ciclo_id' => $cicloId > 0 ? $cicloId : null,
                        'ciclo'    => $etiqueta,
                        'numeros'  => array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
                        'reabrio'  => $reabrio,
                    ];
                }
            }

            foreach ($anulados as $anulado) {
                $this->db->prepare('DELETE FROM sorteos WHERE id = :id')->execute([':id' => $anulado['id']]);
                $this->db->prepare('DELETE FROM sorteo_numeros WHERE sorteo_id = :id')
                    ->execute([':id' => $anulado['id']]);
            }

            $this->db->commit();

            return $anulados;

        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** "Semanal 5" / "Sábado 12". */
    private static function etiquetaCiclo(?string $tipo, int $numero): string
    {
        return ($tipo === CicloService::TIPO_SABADO ? 'Sábado' : 'Semanal') . ' ' . $numero;
    }

    /** "3,17,42" -> [3, 17, 42] */
    private static function explotarNumeros(?string $concatenado): array
    {
        if ($concatenado === null || $concatenado === '') {
            return [];
        }
        return array_map('intval', explode(',', $concatenado));
    }
}
