<?php
// ARCHIVO: prestigio_reglas_sirve_para_ver_y_guardar.php
// CAPA: BACKEND (API del servidor)
// SIRVE PARA: que el personal vea las reglas de prestigio y el administrador pueda cambiarlas desde el panel.
// QUÉ HACE: GET (Administrador o Bibliotecario) devuelve las reglas. POST (solo Administrador) guarda los valores
//   válidos, uno por uno, y registra el cambio en la bitácora.
// CONECTA CON: prestigio_sirve_para_calcular_puntos.php; db/migracion_prestigio_config.sql; principal/admin.html (sección Prestigio).
require_once __DIR__ . '/conexion_sirve_para_conectar_base_datos.php';
require_once __DIR__ . '/prestigio_sirve_para_calcular_puntos.php';

// Rangos permitidos por regla: [mínimo, máximo]. Una regla fuera de rango no se guarda.
const PRESTIGIO_RANGOS = [
    'tope_superior' => [1, 5000], 'bloqueo_umbral' => [-5000, 0], 'restauracion_tras_pago' => [-5000, 0],
    'puntos_a_tiempo' => [0, 500], 'retraso_1_3' => [-500, 0], 'retraso_4_14' => [-500, 0], 'retraso_15' => [-500, 0],
    'dano' => [-500, 0], 'perdido' => [-500, 0], 'racha_cada' => [1, 50], 'racha_bono' => [0, 500],
    'dias_gracia' => [0, 30], 'monto_multa_prestigio' => [0, 10000], 'umbral_oro' => [1, 5000],
    'umbral_plata' => [-5000, 5000], 'umbral_bronce' => [-5000, 5000], 'umbral_restringido' => [-5000, 0],
    'plazo_oro' => [1, 60], 'plazo_plata' => [1, 60], 'plazo_bronce' => [1, 60], 'plazo_observacion' => [1, 60],
    'plazo_restringido' => [1, 60], 'max_libros_observacion' => [0, 20], 'max_libros_restringido' => [0, 20],
];

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    semsad_requerir_rol(['Administrador', 'Bibliotecario']);
    $cfg = prestigio_config($conexion);
    $reglas = [];
    try {
        foreach ($conexion->query('SELECT clave, valor, descripcion FROM prestigio_configuracion ORDER BY clave') as $f) {
            $reglas[] = ['clave' => $f['clave'], 'valor' => (int)$f['valor'], 'descripcion' => $f['descripcion']];
        }
    } catch (PDOException $e) {
        foreach ($cfg as $clave => $valor) {
            $reglas[] = ['clave' => $clave, 'valor' => $valor, 'descripcion' => ''];
        }
    }
    semsad_responder(['status' => 'success', 'reglas' => $reglas, 'puede_editar' => ($_SESSION['rol'] ?? '') === 'Administrador']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    semsad_responder(['status' => 'error', 'mensaje' => 'Método no permitido.'], 405);
}

// Guardar reglas: solo el administrador.
semsad_requerir_rol(['Administrador']);
$input = json_decode(file_get_contents('php://input') ?: '', true) ?: [];
$cambios = $input['reglas'] ?? [];
if (!is_array($cambios) || empty($cambios)) {
    semsad_responder(['status' => 'error', 'mensaje' => 'No llegaron reglas para guardar.']);
}

// Valida todo antes de guardar: si una regla está mal, no se guarda ninguna.
$limpios = [];
foreach ($cambios as $clave => $valor) {
    if (!isset(PRESTIGIO_RANGOS[$clave])) {
        semsad_responder(['status' => 'error', 'mensaje' => "Regla desconocida: $clave."]);
    }
    if (!is_numeric($valor) || (float)$valor != (int)$valor) {
        semsad_responder(['status' => 'error', 'mensaje' => "El valor de $clave debe ser un número entero."]);
    }
    [$min, $max] = PRESTIGIO_RANGOS[$clave];
    $v = (int)$valor;
    if ($v < $min || $v > $max) {
        semsad_responder(['status' => 'error', 'mensaje' => "$clave debe estar entre $min y $max."]);
    }
    $limpios[$clave] = $v;
}

// Coherencia: los umbrales de nivel deben estar en orden.
$cfg = array_merge(prestigio_config($conexion), $limpios);
if (!($cfg['umbral_oro'] > $cfg['umbral_plata'] && $cfg['umbral_plata'] > $cfg['umbral_bronce']
      && $cfg['umbral_bronce'] > $cfg['umbral_restringido'] && $cfg['umbral_restringido'] > $cfg['bloqueo_umbral'])) {
    semsad_responder(['status' => 'error', 'mensaje' => 'Los umbrales deben ir en orden: Oro > Plata > Bronce > En observación > Bloqueo.']);
}

try {
    $conexion->beginTransaction();
    $up = $conexion->prepare('INSERT INTO prestigio_configuracion (clave, valor, descripcion) VALUES (:c, :v, \'\')
                              ON DUPLICATE KEY UPDATE valor = VALUES(valor)');
    foreach ($limpios as $clave => $v) {
        $up->execute([':c' => $clave, ':v' => $v]);
    }
    $conexion->commit();
    semsad_bitacora('Reglas de prestigio', 'Prestigio', 'Se cambiaron reglas de prestigio: ' . implode(', ', array_keys($limpios)), true);
    semsad_responder(['status' => 'success', 'mensaje' => 'Reglas de prestigio guardadas.']);
} catch (Exception $e) {
    if ($conexion->inTransaction()) {
        $conexion->rollBack();
    }
    semsad_responder(['status' => 'error', 'mensaje' => 'No se pudieron guardar las reglas.' . semsad_detalle_error($e)], 500);
}
