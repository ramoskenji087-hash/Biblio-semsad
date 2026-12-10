<?php
// ARCHIVO: prestigio_sirve_para_calcular_puntos.php
// CAPA: BACKEND (lógica compartida; se incluye desde otros endpoints y no se llama directamente)
// SIRVE PARA: Calcular y aplicar los puntos de prestigio del estudiante: devoluciones a tiempo, retrasos,
//             daños, pérdidas, rachas, bloqueo con multa y restauración al pagar la multa.
// CONECTA CON: db/migracion_prestigio.sql, db/migracion_prestigio_config.sql,
//              devolver_libro_sirve_para_devolucion_desde_ventanilla.php, registrar_pago_multa_sirve_para_cobrar_multa.php,
//              registrar_prestamo_sirve_para_pedir_libro_estudiante.php, renovar_prestamo_sirve_para_ampliar_7_dias.php.

// Protege el archivo: si alguien lo pide directamente por la web, no responde nada.
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

// Valores por defecto. Si la tabla de configuración no existe, se usan estos.
const PRESTIGIO_DEFAULTS = [
    'tope_superior' => 1000, 'bloqueo_umbral' => -300, 'restauracion_tras_pago' => -250,
    'puntos_a_tiempo' => 50, 'retraso_1_3' => -25, 'retraso_4_14' => -75, 'retraso_15' => -150,
    'dano' => -50, 'perdido' => -150, 'racha_cada' => 5, 'racha_bono' => 25, 'dias_gracia' => 1,
    'monto_multa_prestigio' => 50, 'umbral_oro' => 600, 'umbral_plata' => 200, 'umbral_bronce' => 0,
    'umbral_restringido' => -150, 'plazo_oro' => 14, 'plazo_plata' => 10, 'plazo_bronce' => 7,
    'plazo_observacion' => 5, 'plazo_restringido' => 3, 'max_libros_observacion' => 2,
    'max_libros_restringido' => 1,
];

/** Devuelve todas las reglas (desde la tabla si existe; si no, los valores por defecto). */
function prestigio_config(PDO $c): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    $cfg = PRESTIGIO_DEFAULTS;
    try {
        foreach ($c->query('SELECT clave, valor FROM prestigio_configuracion')->fetchAll(PDO::FETCH_ASSOC) as $f) {
            if (array_key_exists($f['clave'], $cfg)) {
                $cfg[$f['clave']] = (int)$f['valor'];
            }
        }
    } catch (PDOException $e) {
        // Sin tabla de configuración: se usan los valores por defecto.
    }
    return $cache = $cfg;
}

/** Nivel de prestigio según el puntaje, con su plazo y sus límites. */
function prestigio_nivel(int $p, array $cfg): array
{
    if ($p >= $cfg['umbral_oro']) {
        return ['nombre' => 'Oro', 'plazo' => $cfg['plazo_oro'], 'max_libros' => null, 'reservas' => true];
    }
    if ($p >= $cfg['umbral_plata']) {
        return ['nombre' => 'Plata', 'plazo' => $cfg['plazo_plata'], 'max_libros' => null, 'reservas' => true];
    }
    if ($p >= $cfg['umbral_bronce']) {
        return ['nombre' => 'Bronce', 'plazo' => $cfg['plazo_bronce'], 'max_libros' => null, 'reservas' => true];
    }
    if ($p > $cfg['umbral_restringido']) {
        return ['nombre' => 'En observación', 'plazo' => $cfg['plazo_observacion'], 'max_libros' => $cfg['max_libros_observacion'], 'reservas' => true];
    }
    if ($p > $cfg['bloqueo_umbral']) {
        return ['nombre' => 'Restringido', 'plazo' => $cfg['plazo_restringido'], 'max_libros' => $cfg['max_libros_restringido'], 'reservas' => false];
    }
    return ['nombre' => 'Bloqueado', 'plazo' => 0, 'max_libros' => 0, 'reservas' => false];
}

/** Puntaje actual del estudiante. */
function prestigio_puntaje(PDO $c, int $idUsuario): int
{
    $q = $c->prepare('SELECT prestigio FROM usuario WHERE id_usuario = :u');
    $q->execute([':u' => $idUsuario]);
    return (int)$q->fetchColumn();
}

/**
 * Suma (o resta) puntos y guarda el movimiento. No pasa de tope_superior.
 * Debe llamarse dentro de una transacción. Devuelve el nuevo puntaje, o null si ese movimiento ya estaba aplicado.
 */
function prestigio_sumar(PDO $c, array $cfg, int $idUsuario, ?int $idPrestamo, string $tipo, int $puntos, string $motivo): ?int
{
    $q = $c->prepare('SELECT prestigio FROM usuario WHERE id_usuario = :u FOR UPDATE');
    $q->execute([':u' => $idUsuario]);
    $previo = (int)$q->fetchColumn();
    $nuevo = $previo + $puntos;
    if ($puntos > 0) {
        $nuevo = min($nuevo, $cfg['tope_superior']);
    }
    $delta = $nuevo - $previo;
    try {
        $m = $c->prepare('INSERT INTO movimiento_prestigio (id_usuario, id_prestamo, tipo, puntos, saldo_resultante, motivo) VALUES (:u, :p, :t, :d, :s, :m)');
        $m->execute([':u' => $idUsuario, ':p' => $idPrestamo, ':t' => $tipo, ':d' => $delta, ':s' => $nuevo, ':m' => $motivo]);
    } catch (PDOException $e) {
        // Clave única (préstamo, tipo): este movimiento ya se aplicó antes; no se cuenta dos veces.
        if ((int)($e->errorInfo[1] ?? 0) === 1062) {
            return null;
        }
        throw $e;
    }
    $c->prepare('UPDATE usuario SET prestigio = :s WHERE id_usuario = :u')->execute([':s' => $nuevo, ':u' => $idUsuario]);
    return $nuevo;
}

/**
 * Bloquea la cuenta. Si $conMulta, cobra la multa de prestigio una sola vez
 * (no se crea otra mientras haya una pendiente).
 */
function prestigio_bloquear(PDO $c, array $cfg, int $idUsuario, ?int $idPrestamo, bool $conMulta): void
{
    $c->prepare("UPDATE usuario SET estado = 'Bloqueado' WHERE id_usuario = :u")->execute([':u' => $idUsuario]);
    if (!$conMulta || !$idPrestamo) {
        return;
    }
    $q = $c->prepare("SELECT COUNT(*) FROM multa m INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
                       WHERE p.id_usuario = :u AND m.tipo_multa = 'Por Prestigio' AND m.estado_pago = 'Pendiente'");
    $q->execute([':u' => $idUsuario]);
    if ((int)$q->fetchColumn() === 0) {
        $c->prepare("INSERT INTO multa (id_prestamo, monto, estado_pago, tipo_multa) VALUES (:p, :m, 'Pendiente', 'Por Prestigio')")
          ->execute([':p' => $idPrestamo, ':m' => $cfg['monto_multa_prestigio']]);
    }
}

/**
 * Aplica los puntos de una devolución. $fechaLimite es la fecha límite del préstamo;
 * $condicion es el estado físico con que llegó el libro (Bueno, Regular, Malo).
 * Debe llamarse dentro de la transacción de la devolución.
 */
function prestigio_procesar_devolucion(PDO $c, int $idUsuario, int $idPrestamo, ?string $fechaLimite, string $condicion): void
{
    $cfg = prestigio_config($c);
    $dias = $fechaLimite ? max(0, (int)floor((time() - strtotime($fechaLimite)) / 86400)) : 0;
    $retraso = max(0, $dias - $cfg['dias_gracia']);

    if ($retraso === 0) {
        $nuevo = prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'devolucion_tiempo', $cfg['puntos_a_tiempo'], 'Devolución a tiempo');
        if ($nuevo !== null) {
            prestigio_bonificar_racha($c, $cfg, $idUsuario, $idPrestamo);
        }
    } elseif ($retraso <= 3) {
        prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'retraso', $cfg['retraso_1_3'], "Retraso de $retraso día(s)");
    } elseif ($retraso <= 14) {
        prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'retraso', $cfg['retraso_4_14'], "Retraso de $retraso días");
    } else {
        prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'retraso', $cfg['retraso_15'], "Retraso de $retraso días");
        prestigio_bloquear($c, $cfg, $idUsuario, $idPrestamo, true);
    }

    if ($condicion === 'Malo') {
        prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'dano', $cfg['dano'], 'Libro devuelto en mal estado');
    }

    if (prestigio_puntaje($c, $idUsuario) <= $cfg['bloqueo_umbral']) {
        prestigio_bloquear($c, $cfg, $idUsuario, $idPrestamo, true);
    }
}

/** Bonificación cada N devoluciones seguidas a tiempo (un retraso o daño corta la racha). */
function prestigio_bonificar_racha(PDO $c, array $cfg, int $idUsuario, int $idPrestamo): void
{
    $q = $c->prepare("SELECT tipo FROM movimiento_prestigio WHERE id_usuario = :u AND tipo IN ('devolucion_tiempo','retraso','dano','racha')
                       ORDER BY id_movimiento DESC LIMIT 60");
    $q->execute([':u' => $idUsuario]);
    $seguidas = 0;
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $tipo) {
        if ($tipo === 'devolucion_tiempo') {
            $seguidas++;
        } elseif ($tipo !== 'racha') {
            break;
        }
    }
    if ($seguidas > 0 && $seguidas % $cfg['racha_cada'] === 0) {
        prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'racha', $cfg['racha_bono'], "Racha de $seguidas devoluciones a tiempo");
    }
}

/** Libro perdido: -150 y bloqueo. Debe llamarse dentro de la transacción. */
function prestigio_procesar_perdida(PDO $c, int $idUsuario, int $idPrestamo): void
{
    $cfg = prestigio_config($c);
    prestigio_sumar($c, $cfg, $idUsuario, $idPrestamo, 'perdida', $cfg['perdido'], 'Libro perdido');
    prestigio_bloquear($c, $cfg, $idUsuario, $idPrestamo, false);
}

/**
 * Al pagar una multa de prestigio: el puntaje sube a restauracion_tras_pago (si estaba más abajo),
 * y la cuenta se desbloquea si ya no debe multas pendientes. Dentro de la transacción del cobro.
 */
function prestigio_restaurar_tras_pago(PDO $c, int $idUsuario): void
{
    $cfg = prestigio_config($c);
    $q = $c->prepare('SELECT prestigio FROM usuario WHERE id_usuario = :u FOR UPDATE');
    $q->execute([':u' => $idUsuario]);
    if ((int)$q->fetchColumn() < $cfg['restauracion_tras_pago']) {
        prestigio_sumar($c, $cfg, $idUsuario, null, 'restauracion', $cfg['restauracion_tras_pago'] - prestigio_puntaje($c, $idUsuario), 'Multa de prestigio pagada');
    }
    $pendientes = $c->prepare("SELECT COUNT(*) FROM multa m INNER JOIN prestamo p ON p.id_prestamo = m.id_prestamo
                               WHERE p.id_usuario = :u AND m.estado_pago = 'Pendiente'");
    $pendientes->execute([':u' => $idUsuario]);
    if ((int)$pendientes->fetchColumn() === 0) {
        $c->prepare("UPDATE usuario SET estado = 'Activo' WHERE id_usuario = :u AND estado = 'Bloqueado' AND bloqueo_por_mora = 0")
          ->execute([':u' => $idUsuario]);
    }
}
