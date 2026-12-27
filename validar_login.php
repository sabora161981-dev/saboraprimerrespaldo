
<?php
session_start();

require_once __DIR__ . '/Autenticacion.php';
require_once __DIR__ . '/conexion.php';

mysqli_set_charset($conexion, 'utf8mb4');

// =====================================================
// 1. RECIBIR Y VALIDAR DATOS DEL FORMULARIO
// =====================================================

$correo = $_POST['correo'] ?? '';
$clave = $_POST['clave'] ?? '';
$tipo_login = $_POST['tipo_login'] ?? '';

if (
    !is_string($correo) ||
    !is_string($clave) ||
    !is_string($tipo_login)
) {
    exit('Datos de inicio de sesión no válidos.');
}

$correo = trim($correo);
$tipo_login = strtolower(trim($tipo_login));

// No aplicar trim() a la contraseña.

if ($correo === '' || $clave === '' || $tipo_login === '') {
    echo "<script>
        alert('Completa todos los campos.');
        window.history.back();
    </script>";
    exit();
}

// =====================================================
// 2. CONSULTAR USUARIO
// =====================================================

$sql = "SELECT * FROM usuarios WHERE correo = ?";

$stmt = mysqli_prepare($conexion, $sql);

if (!$stmt) {
    error_log("Error preparando consulta de login: " . mysqli_error($conexion));
    http_response_code(500);
    exit('No fue posible procesar el inicio de sesión.');
}

mysqli_stmt_bind_param($stmt, 's', $correo);

if (!mysqli_stmt_execute($stmt)) {
    error_log("Error ejecutando consulta de login: " . mysqli_stmt_error($stmt));
    mysqli_stmt_close($stmt);
    http_response_code(500);
    exit('No fue posible procesar el inicio de sesión.');
}

$resultado = mysqli_stmt_get_result($stmt);

// =====================================================
// 3. VERIFICAR EXISTENCIA DEL USUARIO
// =====================================================

if (!$resultado || mysqli_num_rows($resultado) === 0) {
    mysqli_stmt_close($stmt);

    echo "<script>
        alert('Correo o contraseña incorrectos.');
        window.location='Cliente.html';
    </script>";
    exit();
}

$usuario = mysqli_fetch_assoc($resultado);
mysqli_stmt_close($stmt);

// =====================================================
// 4. VALIDAR CONTRASEÑA Y DETECTAR FORMATO
// =====================================================

$claveAlmacenada = (string)($usuario['clave'] ?? '');

$informacionHash = password_get_info($claveAlmacenada);

$esHash = ($informacionHash['algoName'] !== 'unknown');
$esClaveAntigua = false;

if ($esHash) {

    // Contraseña almacenada mediante password_hash()

    if (!password_verify($clave, $claveAlmacenada)) {

        echo "<script>
            alert('Correo o contraseña incorrectos.');
            window.location='Cliente.html';
        </script>";
        exit();
    }

} else {

    // Compatibilidad temporal con contraseñas antiguas

    if (!hash_equals($claveAlmacenada, $clave)) {

        echo "<script>
            alert('Correo o contraseña incorrectos.');
            window.location='Cliente.html';
        </script>";
        exit();
    }

    $esClaveAntigua = true;
}

// =====================================================
// 5. VALIDAR ESTADO DEL USUARIO
// =====================================================

$estado = strtolower(trim($usuario['estado'] ?? ''));

if ($estado !== 'activo') {

    echo "<script>
        alert('Tu cuenta se encuentra bloqueada. Comunícate con el administrador de SABORA.');
        window.location='Cliente.html';
    </script>";
    exit();
}

// =====================================================
// 6. VALIDAR TIPO DE USUARIO
// =====================================================

$rol = strtolower(trim($usuario['rol'] ?? ''));

if (!coincideRol($tipo_login, $rol)) {

    echo "<script>
        alert('Estas credenciales no pertenecen al tipo de usuario seleccionado.');
        window.history.back();
    </script>";
    exit();
}

// =====================================================
// 7. MIGRACIÓN AUTOMÁTICA DE CONTRASEÑA ANTIGUA
// =====================================================

if ($esClaveAntigua) {

    $nuevoHash = password_hash($clave, PASSWORD_DEFAULT);

    if ($nuevoHash === false) {
        error_log("No fue posible generar el hash de la contraseña.");
        exit('No fue posible procesar el inicio de sesión.');
    }

    $sqlActualizar = "
        UPDATE usuarios
        SET clave = ?
        WHERE id = ? AND clave = ?
    ";

    $stmtActualizar = mysqli_prepare($conexion, $sqlActualizar);

    if (!$stmtActualizar) {
        error_log("Error preparando migración de contraseña: " . mysqli_error($conexion));
        exit('No fue posible actualizar la seguridad de tu cuenta.');
    }

    $idUsuario = $usuario['id'];

    mysqli_stmt_bind_param(
        $stmtActualizar,
        'sis',
        $nuevoHash,
        $idUsuario,
        $claveAlmacenada
    );

    $actualizacionExitosa = mysqli_stmt_execute($stmtActualizar);

    $filasActualizadas = mysqli_stmt_affected_rows($stmtActualizar);

    mysqli_stmt_close($stmtActualizar);

    if (!$actualizacionExitosa || $filasActualizadas !== 1) {
        error_log("No fue posible migrar la contraseña del usuario ID: " . $idUsuario);
        exit('No fue posible actualizar la seguridad de tu cuenta. Intenta nuevamente.');
    }
}

// =====================================================
// 8. CREAR SESIÓN SEGURA
// =====================================================

session_regenerate_id(true);

$_SESSION['id'] = $usuario['id'];
$_SESSION['nombre'] = $usuario['nombre'];
$_SESSION['apellido'] = $usuario['apellido'];
$_SESSION['correo'] = $usuario['correo'];
$_SESSION['rol'] = $rol;

// =====================================================
// 9. REDIRECCIONAR SEGÚN EL ROL
// =====================================================

switch ($rol) {

    case 'administrador':
        header("Location: Administrador.php");
        exit();

    case 'cliente':
        header("Location: Cliente.php");
        exit();

    case 'cajero':
        header("Location: Cajero.php");
        exit();

    case 'contador':
        header("Location: Contador.php");
        exit();

    case 'proveedor':
        header("Location: Proveedor.php");
        exit();

    default:

        session_unset();
        session_destroy();

        echo "<script>
            alert('Rol de usuario no válido.');
            window.location='Cliente.html';
        </script>";
        exit();
}
?>
