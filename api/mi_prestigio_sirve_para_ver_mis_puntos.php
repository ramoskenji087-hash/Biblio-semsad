<?php
// ARCHIVO: mi_prestigio_sirve_para_ver_mis_puntos.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: mostrar al estudiante su puntaje de prestigio, su nivel, el plazo que le corresponde y sus últimos movimientos.
// QUÉ HACE: Solo la sesión del servidor identifica al usuario. Responde en JSON. No recibe datos del cliente.
// CONECTA CON: prestigio_sirve_para_calcular_puntos.php; principal/index.html (tarjeta "Mi prestigio").
require_once __DIR__ . '/usuario_actual_sirve_para_identificar_quien_pide.php';
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
require_once __DIR__ . '/prestigio_sirve_para_calcular_puntos.php';
semsad_iniciar_sesion();

$yo = semsad_usuario_actual($conexion);
if (!$yo) {
    semsad_responder(['status' => 'error', 'codigo' => 'sin_sesion', 'mensaje' => 'Tu sesión expiró. Inicia sesión nuevamente.'], 401);
}

try {
    $idUsuario = (int)$yo['id_usuario'];
    $cfg = prestigio_config($conexion);
    $puntaje = prestigio_puntaje($conexion, $idUsuario);
    $nivel = prestigio_nivel($puntaje, $cfg);

    $q = $conexion->prepare("SELECT tipo, puntos, saldo_resultante, motivo, fecha
                               FROM movimiento_prestigio WHERE id_usuario = :u
                              ORDER BY id_movimiento DESC LIMIT 10");
    $q->execute([':u' => $idUsuario]);
    $movimientos = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $movimientos[] = [
            'puntos'   => (int)$m['puntos'],
            'saldo'    => (int)$m['saldo_resultante'],
            'motivo'   => $m['motivo'],
            'fecha'    => date('d/m/Y', strtotime($m['fecha'])),
        ];
    }

    semsad_responder([
        'status'      => 'success',
        'puntaje'     => $puntaje,
        'tope'        => $cfg['tope_superior'],
        'nivel'       => $nivel['nombre'],
        'plazo_dias'  => $nivel['plazo'],
        'max_libros'  => $nivel['max_libros'],
        'puede_reservar' => $nivel['reservas'],
        'movimientos' => $movimientos,
    ]);
} catch (Exception $e) {
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudo cargar tu prestigio.' . semsad_detalle_error($e)], 500);
}
