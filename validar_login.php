
<?php
session_start();

require_once __DIR__ . '/Autenticacion.php';
require_once __DIR__ . '/conexion.php';

mysqli_set_charset($conexion, 'utf8mb4');

// =====================================================
// 1. RECIBIR DATOS DEL FORMULARIO
// =====================================================

$correo = trim($_POST['correo'] ?? '');
$clave = trim($_POST['clave'] ?? '');
$tipo_login = strtolower(trim($_POST['tipo_login'] ?? ''));

// NUEVO: validar que los campos estén completos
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

// MODIFICADO: consulta preparada para mayor seguridad
$sql = "SELECT * FROM usuarios WHERE correo = ?";

$stmt = mysqli_prepare($conexion, $sql);

if (!$stmt) {
    exit('Error al preparar la consulta de acceso.');
}

// NUEVO: vincular el correo a la consulta
mysqli_stmt_bind_param($stmt, 's', $correo);

mysqli_stmt_execute($stmt);

$resultado = mysqli_stmt_get_result($stmt);

// =====================================================
// 3. VERIFICAR SI EXISTE EL USUARIO
// =====================================================

if (mysqli_num_rows($resultado) > 0) {

    $usuario = mysqli_fetch_assoc($resultado);

    mysqli_stmt_close($stmt);

    // =================================================
    // 4. VALIDAR CONTRASEÑA
    // =================================================

    // Se conserva la comparación utilizada actualmente
    if ($clave !== $usuario['clave']) {

        echo "<script>
            alert('Correo o contraseña incorrectos.');
            window.location='Cliente.html';
        </script>";

        exit();
    }

    // =================================================
    // 5. VALIDAR ESTADO DEL USUARIO
    // =================================================

    // NUEVO: impedir el ingreso de usuarios bloqueados
    $estado = strtolower(trim($usuario['estado'] ?? ''));

    if ($estado !== 'activo') {

        echo "<script>
            alert('Tu cuenta se encuentra bloqueada. Comunícate con el administrador de SABORA.');
            window.location='Cliente.html';
        </script>";

        exit();
    }

    // =================================================
    // 6. VALIDAR TIPO DE USUARIO
    // =================================================

    $rol = strtolower(trim($usuario['rol']));

    // Se conserva la validación de roles existente
    if (!coincideRol($tipo_login, $rol)) {

        echo "<script>
            alert('Estas credenciales no pertenecen al tipo de usuario seleccionado.');
            window.history.back();
        </script>";

        exit();
    }

    // =================================================
    // 7. CREAR SESIÓN
    // =================================================

    // MODIFICADO: crear sesión solamente después
    // de superar las validaciones anteriores.

    // NUEVO: regenerar identificador de sesión
    session_regenerate_id(true);

    $_SESSION['id'] = $usuario['id'];
    $_SESSION['nombre'] = $usuario['nombre'];
    $_SESSION['apellido'] = $usuario['apellido'];
    $_SESSION['correo'] = $usuario['correo'];

    $_SESSION['rol'] = $rol;

    // =================================================
    // 8. REDIRECCIONAR SEGÚN EL ROL
    // =================================================

    // Se conservan las redirecciones originales
    switch ($rol) {

        case "administrador":
            header("Location: Administrador.php");
            exit();

        case "cliente":
            header("Location: Cliente.php");
            exit();

        case "cajero":
            header("Location: Cajero.php");
            exit();

        case "contador":
            header("Location: Contador.php");
            exit();

        case "proveedor":
            header("Location: Proveedor.php");
            exit();

        default:

            // NUEVO: limpiar sesión ante un rol inválido
            session_unset();
            session_destroy();

            echo "<script>
                alert('Rol de usuario no válido.');
                window.location='Cliente.html';
            </script>";

            exit();
    }

} else {

    // Se conserva el mensaje de credenciales incorrectas
    mysqli_stmt_close($stmt);

    echo "<script>
        alert('Correo o contraseña incorrectos.');
        window.location='Cliente.html';
    </script>";

    exit();
}

?>
