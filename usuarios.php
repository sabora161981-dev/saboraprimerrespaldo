
<?php
session_start();

/* =====================================================
   1. SEGURIDAD Y CONEXIÓN
===================================================== */

if (
    !isset($_SESSION['id'], $_SESSION['correo'], $_SESSION['rol']) ||
    strtolower(trim($_SESSION['rol'])) !== 'administrador'
) {
    header('Location: Administrador.html');
    exit();
}

require_once __DIR__ . '/conexion.php';
mysqli_set_charset($conexion, 'utf8mb4');

if (empty($_SESSION['csrf_usuarios'])) {
    $_SESSION['csrf_usuarios'] = bin2hex(random_bytes(32));
}

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ''), ENT_QUOTES, 'UTF-8');
}

function mensaje(string $texto, string $tipo = 'ok'): void {
    $_SESSION['mensaje_usuarios'] = $texto;
    $_SESSION['tipo_mensaje_usuarios'] = $tipo;
    header('Location: usuarios.php');
    exit();
}

$roles = [
    'cliente',
    'administrador',
    'cajero',
    'contador',
    'proveedor'
];

/* =====================================================
   2. PROCESAMIENTO DE ACCIONES
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    // Validar token de seguridad
    if (
        !isset($_POST['csrf_token'], $_SESSION['csrf_usuarios']) ||
        !hash_equals($_SESSION['csrf_usuarios'], $_POST['csrf_token'])
    ) {
        http_response_code(403);
        exit('Solicitud no válida. Recarga la página.');
    }

    $accion = $_POST['accion'] ?? '';
    $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);

    if (!$id || $id < 1) {
        mensaje('Identificador de usuario no válido.', 'error');
    }

    /* ---------------------------------------------
       EDITAR USUARIO
    --------------------------------------------- */

    if ($accion === 'editar') {

        $nombre = trim($_POST['nombre'] ?? '');
        $apellido = trim($_POST['apellido'] ?? '');
        $identificacion = trim($_POST['identificacion'] ?? '');
        $correo = trim($_POST['correo'] ?? '');
        $direccion = trim($_POST['direccion'] ?? '');
        $rol = strtolower(trim($_POST['rol'] ?? ''));

        if (
            $nombre === '' ||
            $apellido === '' ||
            !filter_var($correo, FILTER_VALIDATE_EMAIL) ||
            !in_array($rol, $roles, true)
        ) {
            mensaje('Verifica los datos ingresados.', 'error');
        }

        if (
            mb_strlen($nombre) > 100 ||
            mb_strlen($apellido) > 100 ||
            mb_strlen($identificacion) > 50 ||
            mb_strlen($correo) > 100 ||
            mb_strlen($direccion) > 150
        ) {
            mensaje('Uno o más campos superan la longitud permitida.', 'error');
        }

        mysqli_begin_transaction($conexion);

        try {

            // Consultar y bloquear el usuario
            $stmt = mysqli_prepare(
                $conexion,
                "SELECT rol FROM usuarios WHERE id = ? FOR UPDATE"
            );

            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);

            $actual = mysqli_fetch_assoc(
                mysqli_stmt_get_result($stmt)
            );

            mysqli_stmt_close($stmt);

            if (!$actual) {
                throw new Exception('El usuario no existe.');
            }

            // Impedir retirar el rol al último administrador
            $eraAdmin = strtolower(trim($actual['rol'])) === 'administrador';

            if ($eraAdmin && $rol !== 'administrador') {

                $consulta = mysqli_query(
                    $conexion,
                    "SELECT id FROM usuarios
                     WHERE LOWER(TRIM(rol)) = 'administrador'
                     FOR UPDATE"
                );

                if (!$consulta || mysqli_num_rows($consulta) <= 1) {
                    throw new Exception(
                        'No puedes retirar el rol al último administrador.'
                    );
                }
            }

            // Impedir cambiar el propio rol
            if (
                (int)$_SESSION['id'] === $id &&
                $rol !== 'administrador'
            ) {
                throw new Exception(
                    'No puedes cambiar tu propio rol de administrador.'
                );
            }

            $stmt = mysqli_prepare(
                $conexion,
                "UPDATE usuarios
                 SET nombre = ?,
                     apellido = ?,
                     identificacion = ?,
                     correo = ?,
                     direccion = ?,
                     rol = ?
                 WHERE id = ?"
            );

            mysqli_stmt_bind_param(
                $stmt,
                'ssssssi',
                $nombre,
                $apellido,
                $identificacion,
                $correo,
                $direccion,
                $rol,
                $id
            );

            if (!mysqli_stmt_execute($stmt)) {

                $error = mysqli_stmt_errno($stmt);
                mysqli_stmt_close($stmt);

                if ($error === 1062) {
                    throw new Exception(
                        'Ese correo electrónico ya está registrado.'
                    );
                }

                throw new Exception(
                    'No fue posible actualizar el usuario.'
                );
            }

            mysqli_stmt_close($stmt);
            mysqli_commit($conexion);

            // Actualizar datos de sesión si se editó al administrador actual
            if ((int)$_SESSION['id'] === $id) {
                $_SESSION['nombre'] = $nombre;
                $_SESSION['apellido'] = $apellido;
                $_SESSION['correo'] = $correo;
            }

            mensaje('Los datos del usuario se actualizaron correctamente.');

        } catch (Throwable $ex) {

            mysqli_rollback($conexion);
            mensaje($ex->getMessage(), 'error');
        }
    }

    /* ---------------------------------------------
       BLOQUEAR O DESBLOQUEAR
    --------------------------------------------- */

    elseif ($accion === 'estado') {

        if ((int)$_SESSION['id'] === $id) {
            mensaje('No puedes bloquear tu propia cuenta.', 'error');
        }

        $nuevoEstado = (
            ($_POST['estado'] ?? '') === 'bloqueado'
        ) ? 'bloqueado' : 'activo';

        mysqli_begin_transaction($conexion);

        try {

            $stmt = mysqli_prepare(
                $conexion,
                "SELECT rol, estado
                 FROM usuarios
                 WHERE id = ?
                 FOR UPDATE"
            );

            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);

            $usuario = mysqli_fetch_assoc(
                mysqli_stmt_get_result($stmt)
            );

            mysqli_stmt_close($stmt);

            if (!$usuario) {
                throw new Exception('El usuario no existe.');
            }

            // No permitir bloquear al último administrador activo
            if (
                strtolower(trim($usuario['rol'])) === 'administrador' &&
                $nuevoEstado === 'bloqueado'
            ) {

                $consulta = mysqli_query(
                    $conexion,
                    "SELECT id FROM usuarios
                     WHERE LOWER(TRIM(rol)) = 'administrador'
                     AND estado = 'activo'
                     FOR UPDATE"
                );

                if (!$consulta || mysqli_num_rows($consulta) <= 1) {
                    throw new Exception(
                        'No puedes bloquear al último administrador activo.'
                    );
                }
            }

            $stmt = mysqli_prepare(
                $conexion,
                "UPDATE usuarios SET estado = ? WHERE id = ?"
            );

            mysqli_stmt_bind_param(
                $stmt,
                'si',
                $nuevoEstado,
                $id
            );

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception('No fue posible cambiar el estado.');
            }

            mysqli_stmt_close($stmt);
            mysqli_commit($conexion);

            mensaje(
                $nuevoEstado === 'bloqueado'
                    ? 'La cuenta fue bloqueada correctamente.'
                    : 'La cuenta fue desbloqueada correctamente.'
            );

        } catch (Throwable $ex) {

            mysqli_rollback($conexion);
            mensaje($ex->getMessage(), 'error');
        }
    }

    /* ---------------------------------------------
       ELIMINAR USUARIO
    --------------------------------------------- */

    elseif ($accion === 'eliminar') {

        if ((int)$_SESSION['id'] === $id) {
            mensaje('No puedes eliminar tu propia cuenta.', 'error');
        }

        mysqli_begin_transaction($conexion);

        try {

            $stmt = mysqli_prepare(
                $conexion,
                "SELECT rol FROM usuarios WHERE id = ? FOR UPDATE"
            );

            mysqli_stmt_bind_param($stmt, 'i', $id);
            mysqli_stmt_execute($stmt);

            $usuario = mysqli_fetch_assoc(
                mysqli_stmt_get_result($stmt)
            );

            mysqli_stmt_close($stmt);

            if (!$usuario) {
                throw new Exception('El usuario no existe.');
            }

            if (strtolower(trim($usuario['rol'])) === 'administrador') {

                $consulta = mysqli_query(
                    $conexion,
                    "SELECT id FROM usuarios
                     WHERE LOWER(TRIM(rol)) = 'administrador'
                     FOR UPDATE"
                );

                if (!$consulta || mysqli_num_rows($consulta) <= 1) {
                    throw new Exception(
                        'No puedes eliminar al último administrador.'
                    );
                }
            }

            $stmt = mysqli_prepare(
                $conexion,
                "DELETE FROM usuarios WHERE id = ?"
            );

            mysqli_stmt_bind_param($stmt, 'i', $id);

            if (!mysqli_stmt_execute($stmt)) {
                throw new Exception(
                    'No fue posible eliminar el usuario.'
                );
            }

            mysqli_stmt_close($stmt);
            mysqli_commit($conexion);

            mensaje('El usuario fue eliminado correctamente.');

        } catch (Throwable $ex) {

            mysqli_rollback($conexion);

            mensaje(
                'No se pudo eliminar el usuario. Puede tener facturas, pedidos o movimientos asociados. En ese caso, es preferible bloquearlo.',
                'error'
            );
        }
    }

    else {
        mensaje('Acción no reconocida.', 'error');
    }
}

/* =====================================================
   3. CONSULTAR USUARIO PARA EDICIÓN
===================================================== */

$editarId = filter_var(
    $_GET['editar'] ?? null,
    FILTER_VALIDATE_INT
);

$usuarioEditar = null;

if ($editarId) {

    $stmt = mysqli_prepare(
        $conexion,
        "SELECT id, nombre, apellido, identificacion,
                correo, direccion, rol
         FROM usuarios
         WHERE id = ?"
    );

    mysqli_stmt_bind_param($stmt, 'i', $editarId);
    mysqli_stmt_execute($stmt);

    $usuarioEditar = mysqli_fetch_assoc(
        mysqli_stmt_get_result($stmt)
    );

    mysqli_stmt_close($stmt);
}

/* =====================================================
   4. BÚSQUEDA Y FILTROS
===================================================== */

$busqueda = trim($_GET['buscar'] ?? '');
$filtroRol = strtolower(trim($_GET['rol'] ?? 'todos'));

if (!in_array($filtroRol, array_merge(['todos'], $roles), true)) {
    $filtroRol = 'todos';
}

// Resumen de usuarios
$res = mysqli_query(
    $conexion,
    "SELECT
        COUNT(*) AS total,
        SUM(LOWER(TRIM(rol)) = 'cliente') AS clientes,
        SUM(LOWER(TRIM(rol)) <> 'cliente' OR rol IS NULL) AS empleados
     FROM usuarios"
);

$resumen = mysqli_fetch_assoc($res);

// Consulta principal
$sql = "SELECT
            id, nombre, apellido, identificacion,
            correo, direccion, rol, verificado,
            fecha_registro, estado
        FROM usuarios
        WHERE 1=1";

$tipos = '';
$parametros = [];

if ($busqueda !== '') {

    $sql .= " AND (
        nombre LIKE ? OR
        apellido LIKE ? OR
        identificacion LIKE ? OR
        correo LIKE ?
    )";

    $like = '%' . $busqueda . '%';

    $tipos .= 'ssss';

    array_push(
        $parametros,
        $like,
        $like,
        $like,
        $like
    );
}

if ($filtroRol !== 'todos') {

    $sql .= " AND LOWER(TRIM(rol)) = ?";

    $tipos .= 's';
    $parametros[] = $filtroRol;
}

$sql .= " ORDER BY fecha_registro DESC, id DESC";

$stmt = mysqli_prepare($conexion, $sql);

if (!$stmt) {
    http_response_code(500);
    exit('No fue posible consultar los usuarios.');
}

if ($tipos !== '') {
    mysqli_stmt_bind_param($stmt, $tipos, ...$parametros);
}

mysqli_stmt_execute($stmt);

$usuarios = mysqli_fetch_all(
    mysqli_stmt_get_result($stmt),
    MYSQLI_ASSOC
);

mysqli_stmt_close($stmt);

/* =====================================================
   5. MENSAJES
===================================================== */

$mensaje = $_SESSION['mensaje_usuarios'] ?? '';
$tipoMensaje = $_SESSION['tipo_mensaje_usuarios'] ?? 'ok';

unset(
    $_SESSION['mensaje_usuarios'],
    $_SESSION['tipo_mensaje_usuarios']
);

?>

<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Usuarios registrados - SABORA</title>

   <link rel="stylesheet" href="css/usuarios.css?v=10">
</head>

<body>

<header class="encabezado">

    <div class="marca">SABORA</div>

    <div class="usuario-sesion">

        <strong>
            <?= e(($_SESSION['nombre'] ?? '') . ' ' . ($_SESSION['apellido'] ?? '')) ?>
        </strong>

        <br>

        <?= e($_SESSION['correo']) ?>

        <br>

        <span>Rol: Administrador</span>

    </div>

</header>

<main class="contenedor">

    <section class="panel-titulo">

        <div>
            <h1>Usuarios registrados</h1>
            <p>Consulta y administra los clientes y empleados de SABORA.</p>
        </div>

        <a class="boton boton-secundario" href="Administrador.php">
            ← Regresar
        </a>

    </section>

    <?php if ($mensaje !== ''): ?>

        <div class="<?= $tipoMensaje === 'error' ? 'mensaje-error' : 'mensaje-exito' ?>">
            <?= e($mensaje) ?>
        </div>

    <?php endif; ?>


    <?php if ($editarId): ?>

        <!-- FORMULARIO DE EDICIÓN -->

        <section class="formulario-card">

            <div class="panel-titulo">

                <div>
                    <h2>Editar usuario</h2>
                    <p>Actualiza la información de la cuenta seleccionada.</p>
                </div>

                <a class="boton boton-claro" href="usuarios.php">
                    Cancelar
                </a>

            </div>

            <?php if (!$usuarioEditar): ?>

                <p>No se encontró el usuario solicitado.</p>

            <?php else: ?>

                <form method="POST" action="usuarios.php" class="formulario-usuario">

                    <input type="hidden" name="csrf_token"
                           value="<?= e($_SESSION['csrf_usuarios']) ?>">

                    <input type="hidden" name="accion" value="editar">

                    <input type="hidden" name="id"
                           value="<?= (int)$usuarioEditar['id'] ?>">

                    <label>
                        Nombre
                        <input name="nombre" maxlength="100" required
                               value="<?= e($usuarioEditar['nombre']) ?>">
                    </label>

                    <label>
                        Apellido
                        <input name="apellido" maxlength="100" required
                               value="<?= e($usuarioEditar['apellido']) ?>">
                    </label>

                    <label>
                        Identificación
                        <input name="identificacion" maxlength="50"
                               value="<?= e($usuarioEditar['identificacion']) ?>">
                    </label>

                    <label>
                        Correo electrónico
                        <input type="email" name="correo" maxlength="100" required
                               value="<?= e($usuarioEditar['correo']) ?>">
                    </label>

                    <label class="campo-completo">
                        Dirección
                        <input name="direccion" maxlength="150"
                               value="<?= e($usuarioEditar['direccion']) ?>">
                    </label>

                    <label>
                        Rol

                        <select name="rol" required>

                            <?php foreach ($roles as $rol): ?>

                                <option value="<?= e($rol) ?>"
                                    <?= strtolower(trim($usuarioEditar['rol'])) === $rol ? 'selected' : '' ?>>

                                    <?= e(ucfirst($rol)) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </label>

                    <div class="ayuda campo-completo">
                        La contraseña actual se conserva y no se muestra en este formulario.
                    </div>

                    <div class="acciones-formulario campo-completo">

                        <button class="boton" type="submit">
                            Guardar cambios
                        </button>

                        <a class="boton boton-claro" href="usuarios.php">
                            Cancelar
                        </a>

                    </div>

                </form>

            <?php endif; ?>

        </section>


    <?php else: ?>

        <!-- RESUMEN -->

        <section class="resumen">

            <article class="resumen-card">
                <span>Total de usuarios</span>
                <strong><?= (int)$resumen['total'] ?></strong>
            </article>

            <article class="resumen-card">
                <span>Clientes</span>
                <strong><?= (int)$resumen['clientes'] ?></strong>
            </article>

            <article class="resumen-card">
                <span>Empleados y administradores</span>
                <strong><?= (int)$resumen['empleados'] ?></strong>
            </article>

        </section>


        <!-- LISTADO -->

        <section class="panel-listado">

            <form class="filtros" method="GET" action="usuarios.php">

                <label class="buscador">

                    <span>Buscar usuario</span>

                    <input
                        type="search"
                        name="buscar"
                        value="<?= e($busqueda) ?>"
                        placeholder="Nombre, apellido, documento o correo"
                    >

                </label>

                <label class="filtro-rol">

                    <span>Tipo de usuario</span>

                    <select name="rol">

                        <?php foreach (array_merge(['todos'], $roles) as $r): ?>

                            <option value="<?= e($r) ?>"
                                <?= $filtroRol === $r ? 'selected' : '' ?>>

                                <?= e($r === 'todos' ? 'Todos los roles' : ucfirst($r)) ?>

                            </option>

                        <?php endforeach; ?>

                    </select>

                </label>

                <button class="boton" type="submit">
                    Buscar
                </button>

                <a class="boton boton-claro" href="usuarios.php">
                    Limpiar
                </a>

            </form>


            <div class="resultado-info">
                Usuarios encontrados:
                <strong><?= count($usuarios) ?></strong>
            </div>


            <div class="tabla-contenedor">

                <table>

                    <thead>

                        <tr>
                            <th>ID</th>
                            <th>Nombre completo</th>
                            <th>Identificación</th>
                            <th>Correo</th>
                            <th>Rol</th>
                            <th>Verificación</th>
                            <th>Estado</th>
                            <th>Fecha de registro</th>
                            <th>Acciones</th>
                        </tr>

                    </thead>

                    <tbody>

                    <?php if (!$usuarios): ?>

                        <tr>
                            <td colspan="9" class="sin-resultados">
                                No se encontraron usuarios.
                            </td>
                        </tr>

                    <?php else: ?>

                        <?php foreach ($usuarios as $u): ?>

                            <?php
                            $rolCss = strtolower(
                                preg_replace('/[^a-z]/', '', (string)$u['rol'])
                            );

                            $bloqueado = ($u['estado'] ?? 'activo') === 'bloqueado';
                            ?>

                            <tr>

                                <td><?= (int)$u['id'] ?></td>

                                <td>
                                    <?= e(trim($u['nombre'] . ' ' . $u['apellido'])) ?>
                                </td>

                                <td><?= e($u['identificacion']) ?></td>

                                <td><?= e($u['correo']) ?></td>

                                <td>
                                    <span class="rol rol-<?= e($rolCss) ?>">
                                        <?= e(ucfirst($u['rol'])) ?>
                                    </span>
                                </td>

                                <td>

                                    <span class="estado <?= (int)$u['verificado'] === 1 ? 'verificado' : 'pendiente' ?>">

                                        <?= (int)$u['verificado'] === 1 ? 'Verificado' : 'Pendiente' ?>

                                    </span>

                                </td>

                                <td>

                                    <span class="estado <?= $bloqueado ? 'bloqueado' : 'activo' ?>">

                                        <?= $bloqueado ? 'Bloqueado' : 'Activo' ?>

                                    </span>

                                </td>

                                <td><?= e($u['fecha_registro']) ?></td>

                                <td>

                                    <div class="acciones-tabla">

                                        <!-- EDITAR -->

                                        <a
                                            class="boton-accion"
                                            href="usuarios.php?editar=<?= (int)$u['id'] ?>"
                                        >
                                            Editar
                                        </a>


                                        <!-- BLOQUEAR / DESBLOQUEAR -->

                                        <?php if ((int)$u['id'] !== (int)$_SESSION['id']): ?>

                                            <form method="POST"
                                                  action="usuarios.php"
                                                  onsubmit="return confirm('¿Deseas <?= $bloqueado ? 'desbloquear' : 'bloquear' ?> esta cuenta?');">

                                                <input type="hidden" name="csrf_token"
                                                       value="<?= e($_SESSION['csrf_usuarios']) ?>">

                                                <input type="hidden" name="accion" value="estado">

                                                <input type="hidden" name="id"
                                                       value="<?= (int)$u['id'] ?>">

                                                <input type="hidden" name="estado"
                                                       value="<?= $bloqueado ? 'activo' : 'bloqueado' ?>">

                                                <button
                                                    class="boton-accion <?= $bloqueado ? 'boton-desbloquear' : 'boton-bloquear' ?>"
                                                    type="submit"
                                                >
                                                    <?= $bloqueado ? 'Desbloquear' : 'Bloquear' ?>
                                                </button>

                                            </form>

                                        <?php endif; ?>


                                        <!-- ELIMINAR -->

                                        <?php if ((int)$u['id'] !== (int)$_SESSION['id']): ?>

                                            <form method="POST"
                                                  action="usuarios.php"
                                                  onsubmit="return confirm('ATENCIÓN: Esta acción intentará eliminar permanentemente al usuario. ¿Deseas continuar?');">

                                                <input type="hidden" name="csrf_token"
                                                       value="<?= e($_SESSION['csrf_usuarios']) ?>">

                                                <input type="hidden" name="accion" value="eliminar">

                                                <input type="hidden" name="id"
                                                       value="<?= (int)$u['id'] ?>">

                                                <button
                                                    class="boton-accion boton-eliminar"
                                                    type="submit"
                                                >
                                                    Eliminar 
                                                </button>

                                            </form>

                                        <?php endif; ?>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <p class="nota">
                El bloqueo conserva la información del usuario.
                La eliminación puede ser impedida por relaciones con facturas,
                pedidos o movimientos de inventario.
            </p>

        </section>

    <?php endif; ?>

</main>

<footer>
    Sistema de Gestión Restaurante <strong>Sabora</strong><br>
    Panel exclusivo para Administradores.<br>
    © 2026 - Todos los derechos reservados.
</footer>

</body>
</html>
