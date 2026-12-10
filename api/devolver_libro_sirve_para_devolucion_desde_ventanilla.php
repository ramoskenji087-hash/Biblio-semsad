<?php
// ARCHIVO: devolver_libro_sirve_para_devolucion_desde_ventanilla.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: Registrar la devolución de un libro prestado cuando la persona lo entrega en la ventanilla.
// QUÉ HACE: Solo personal de la biblioteca. Recibe por POST el id del préstamo y, opcionalmente, el estado físico
//   (Bueno, Regular, Malo o Perdido; por defecto Bueno). En una transacción marca el préstamo como Devuelto (o Perdido),
//   pone sus ejemplares como Disponibles (o en Baja si se perdieron), corrige ejemplares huérfanos y aplica los puntos
//   de prestigio del estudiante. Responde un JSON con el resultado.
// CONECTA CON: conexion_sirve_para_conectar_base_datos.php; prestigio_sirve_para_calcular_puntos.php;
//   pantalla de administración de préstamos (principal/admin.html).
require_once 'conexion_sirve_para_conectar_base_datos.php';
require_once 'prestigio_sirve_para_calcular_puntos.php';
// Solo personal (Administrador o Bibliotecario). Si no lo es, la petición se corta aquí.
semsad_requerir_rol(['Administrador', 'Bibliotecario']);

header('Content-Type: application/json; charset=utf-8');

// Solo se acepta POST. Cualquier otro método recibe error 405 (al final del archivo).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Lee los datos desde JSON. Si no llegan así, los toma del formulario.
    $input = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
    $id_prestamo = (int)($input['id_prestamo'] ?? $_POST['id_prestamo'] ?? 0);
    $condicion = trim((string)($input['condicion'] ?? $_POST['condicion'] ?? 'Bueno'));

    // Validación: el id del préstamo debe ser un número mayor que cero.
    if ($id_prestamo <= 0) {
        semsad_responder(['status' => 'error', 'mensaje' => 'ID de préstamo no válido.']);
    }
    // Solo se aceptan los estados físicos conocidos.
    if (!in_array($condicion, ['Bueno', 'Regular', 'Malo', 'Perdido'], true)) {
        semsad_responder(['status' => 'error', 'mensaje' => 'Estado físico no válido. Use Bueno, Regular, Malo o Perdido.']);
    }

    try {
        // Inicia la transacción: si algo falla a mitad del proceso, todos los cambios se deshacen.
        $conexion->beginTransaction();

        // 0. Estado actual del préstamo: los puntos solo se aplican si estaba vigente (evita contar dos veces).
        $sp = $conexion->prepare("SELECT id_usuario, fecha_limite, estado FROM prestamo WHERE id_prestamo = :p FOR UPDATE");
        $sp->execute([':p' => $id_prestamo]);
        $prestamo = $sp->fetch(PDO::FETCH_ASSOC);
        $estaba_vigente = $prestamo && in_array($prestamo['estado'], ['Activo', 'Vencido', 'Con Mora', 'Solicitado'], true);

        // 1. Obtener ejemplares asociados
        $stmtD = $conexion->prepare("SELECT id_ejemplar FROM detalle_prestamo WHERE id_prestamo = :p");
        $stmtD->execute([':p' => $id_prestamo]);
        $ejemplares = $stmtD->fetchAll(PDO::FETCH_COLUMN);

        // 2. Marcar préstamo como Devuelto, o como Perdido si el libro no regresó
        $nuevo_estado = $condicion === 'Perdido' ? 'Perdido' : 'Devuelto';
        $stmtP = $conexion->prepare("UPDATE prestamo SET estado = :e WHERE id_prestamo = :p");
        $stmtP->execute([':e' => $nuevo_estado, ':p' => $id_prestamo]);
        semsad_bitacora('Devolución', 'Préstamos', "Devolución registrada del préstamo #$id_prestamo (estado: $condicion)", false);

        // Fecha real de devolución (la usan los reportes). Si la columna no existe, se ignora.
        try {
            $conexion->prepare("UPDATE prestamo SET fecha_devolucion_real = NOW() WHERE id_prestamo = :p")->execute([':p' => $id_prestamo]);
        } catch (Exception $ignorar) {}

        // 3. Marcar ejemplares: Disponibles, o en Baja si se perdieron
        if (!empty($ejemplares)) {
            // array_map con intval deja solo números en la lista de ids, así no se puede meter texto dentro de la consulta.
            $inClause = implode(',', array_map('intval', $ejemplares));
            if ($condicion === 'Perdido') {
                $conexion->exec("UPDATE ejemplar SET estado_ejemplar = 'Baja' WHERE id_ejemplar IN ($inClause)");
            } else {
                $conexion->exec("UPDATE ejemplar SET estado_ejemplar = 'Disponible' WHERE id_ejemplar IN ($inClause)");
                // Guarda el estado físico con que llegó el libro.
                $conexion->prepare("UPDATE ejemplar SET condicion_fisica = :c WHERE id_ejemplar IN ($inClause)")->execute([':c' => $condicion]);
                $conexion->prepare("UPDATE detalle_prestamo SET condicion_devolucion = :c WHERE id_prestamo = :p")->execute([':c' => $condicion, ':p' => $id_prestamo]);
            }
        }

        // 4. Autocorrección de seguridad: Liberar cualquier ejemplar huérfano
        $conexion->exec("
            UPDATE ejemplar
            SET estado_ejemplar = 'Disponible'
            WHERE estado_ejemplar = 'Prestado'
            AND id_ejemplar NOT IN (
                SELECT DISTINCT dp.id_ejemplar
                FROM detalle_prestamo dp
                INNER JOIN prestamo p ON dp.id_prestamo = p.id_prestamo
                WHERE p.estado IN ('Solicitado', 'Activo', 'Vencido', 'Con Mora')
            )
        ");

        // 5. Prestigio del estudiante (dentro de la misma transacción)
        $mensaje_extra = '';
        if ($prestamo && $estaba_vigente) {
            if ($condicion === 'Perdido') {
                prestigio_procesar_perdida($conexion, (int)$prestamo['id_usuario'], $id_prestamo);
                $mensaje_extra = ' Se aplicaron los puntos de libro perdido y la cuenta quedó bloqueada.';
            } else {
                prestigio_procesar_devolucion($conexion, (int)$prestamo['id_usuario'], $id_prestamo, $prestamo['fecha_limite'], $condicion);
            }
        }

        // Confirma todos los cambios de la transacción.
        $conexion->commit();

        semsad_responder([
            'status' => 'success',
            'mensaje' => $condicion === 'Perdido'
                ? '¡Libro marcado como perdido!' . $mensaje_extra
                : '¡Libro devuelto con éxito! El ejemplar ya se encuentra disponible en el catálogo.'
        ]);

    } catch (Exception $e) {
        // Si hubo error y la transacción sigue abierta, se deshace para no dejar datos a medias.
        if ($conexion->inTransaction()) {
            $conexion->rollBack();
        }
        semsad_responder(['status' => 'error', 'mensaje' => 'Error al procesar devolución.' . semsad_detalle_error($e)], 500);
    }
} else {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}
