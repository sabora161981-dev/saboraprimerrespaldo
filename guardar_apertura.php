
<?php

session_start();

// ============================================
// 1. VALIDAR SESION
// ============================================

if (!isset($_SESSION['correo'])) {
    header("Location: Cajero.html");
    exit();
}

// Validar rol
if (strtolower(trim($_SESSION['rol'] ?? '')) !== 'cajero') {
    header("Location: Cliente.html");
    exit();
}

// Validar identificador
if (!isset($_SESSION['id']) || !is_numeric($_SESSION['id'])) {
    die("Error: No se pudo identificar al cajero.");
}

$id_cajero = (int) $_SESSION['id'];

// ============================================
// 2. VALIDAR METODO DE ENVIO
// ============================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: apertura_caja.php");
    exit();
}

// ============================================
// 3. VALIDAR TOKEN DE SEGURIDAD
// ============================================

if (
    !isset($_POST['csrf_token']) ||
    !isset($_SESSION['csrf_apertura']) ||
    !hash_equals(
        $_SESSION['csrf_apertura'],
        $_POST['csrf_token']
    )
) {
    die("Error de seguridad: solicitud no válida.");
}

// ============================================
// 4. VALIDAR MONTO INICIAL
// ============================================

$monto = trim($_POST['monto_inicial'] ?? '');

if (
    $monto === '' ||
    !is_numeric($monto) ||
    (float)$monto < 0 ||
    (float)$monto > 99999999.99
) {
    header("Location: apertura_caja.php?mensaje=error");
    exit();
}

$monto = number_format((float)$monto, 2, '.', '');

// ============================================
// 5. VALIDAR OBSERVACIONES
// ============================================

$observaciones = trim($_POST['observaciones'] ?? '');

if (strlen($observaciones) > 1000) {
    header("Location: apertura_caja.php?mensaje=error");
    exit();
}

// ============================================
// 6. CONEXION A BASE DE DATOS
// ============================================

require_once("conexion.php");

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

// ============================================
// 7. REGISTRAR APERTURA
// ============================================

try {

    $sql = "INSERT INTO caja
            (
                id_cajero,
                monto_inicial,
                observaciones
            )
            VALUES (?, ?, ?)";

    $stmt = mysqli_prepare($conexion, $sql);

    mysqli_stmt_bind_param(
        $stmt,
        "iss",
        $id_cajero,
        $monto,
        $observaciones
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_close($stmt);

    // Renovar token después del registro
    unset($_SESSION['csrf_apertura']);

    // Redirigir con confirmación
    header("Location: apertura_caja.php?mensaje=registrada");
    exit();

} catch (mysqli_sql_exception $e) {

    // Código 1062: ya existe una caja abierta
    if ((int)$e->getCode() === 1062) {

        header("Location: apertura_caja.php?mensaje=abierta");
        exit();
    }

    // Guardar error técnico en el registro del servidor
    error_log(
        "Error al registrar apertura de caja: " .
        $e->getMessage()
    );

    header("Location: apertura_caja.php?mensaje=error");
    exit();
}
