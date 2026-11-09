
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
    die("Error: No se pudo identificar al cajero. Verifica el inicio de sesión.");
}

$id_cajero = (int) $_SESSION['id'];

// ============================================
// 2. CONEXION A BASE DE DATOS
// ============================================

require_once("conexion.php");

// ============================================
// 3. CONSULTAR CAJA ABIERTA
// ============================================

$sql = "SELECT id_caja, fecha_apertura, monto_inicial,
               observaciones, estado
        FROM caja
        WHERE id_cajero = ?
        AND estado = 'ABIERTA'
        LIMIT 1";

$stmt = mysqli_prepare($conexion, $sql);

mysqli_stmt_bind_param($stmt, "i", $id_cajero);

mysqli_stmt_execute($stmt);

mysqli_stmt_bind_result(
    $stmt,
    $id_caja,
    $fecha_apertura,
    $monto_inicial,
    $observaciones_caja,
    $estado_caja
);

$tieneCajaAbierta = mysqli_stmt_fetch($stmt);

mysqli_stmt_close($stmt);

// ============================================
// 4. GENERAR TOKEN DE SEGURIDAD
// ============================================

if (empty($_SESSION['csrf_apertura'])) {
    $_SESSION['csrf_apertura'] = bin2hex(random_bytes(32));
}

// ============================================
// 5. DATOS DEL USUARIO
// ============================================

$nombre = htmlspecialchars(
    ($_SESSION['nombre'] ?? '') . ' ' .
    ($_SESSION['apellido'] ?? ''),
    ENT_QUOTES,
    'UTF-8'
);

$correo = htmlspecialchars(
    $_SESSION['correo'],
    ENT_QUOTES,
    'UTF-8'
);

$mensaje = $_GET['mensaje'] ?? '';

?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Apertura de Caja - SABORA</title>

<style>

/* =========================================
   ESTILOS GENERALES SABORA
========================================= */

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: 'Segoe UI', sans-serif;
}

body {
    background: #efe7e2;
    color: #333;
}

/* =========================================
   HEADER
========================================= */

header {
    background: #ff6b35;
    color: white;
    padding: 20px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-shadow: 0 3px 10px rgba(0,0,0,.15);
}

header h1 {
    font-size: 30px;
}

.usuario {
    text-align: right;
    font-size: 15px;
    line-height: 24px;
}

/* =========================================
   CONTENEDOR
========================================= */

.container {
    width: 90%;
    max-width: 1250px;
    margin: 35px auto;
}

/* =========================================
   TARJETA PRINCIPAL
========================================= */

.card {
    background: white;
    border-radius: 15px;
    padding: 30px;
    margin-bottom: 35px;
    box-shadow: 0 5px 15px rgba(0,0,0,.12);
}

.card h2 {
    color: #ff6b35;
    margin-bottom: 15px;
    font-size: 26px;
}

.descripcion {
    margin: 10px 0 25px;
    font-size: 17px;
    color: #666;
    line-height: 1.6;
}

/* =========================================
   INFORMACION DEL CAJERO
========================================= */

.info {
    background: #f5ede6;
    border-radius: 10px;
    padding: 20px;
    margin: 20px 0;
    line-height: 28px;
    color: #444;
}

.info strong {
    color: #333;
}

/* =========================================
   FORMULARIO
========================================= */

label {
    display: block;
    font-weight: 600;
    margin-bottom: 10px;
    color: #333;
    font-size: 16px;
}

input,
textarea {
    width: 100%;
    padding: 13px;
    border: 1px solid #ddd;
    border-radius: 8px;
    margin-bottom: 22px;
    font-size: 16px;
    background: white;
    color: #333;
}

input:focus,
textarea:focus {
    outline: none;
    border-color: #ff6b35;
    box-shadow: 0 0 5px rgba(255,107,53,.25);
}

textarea {
    min-height: 110px;
    resize: vertical;
}

/* =========================================
   BOTONES
========================================= */

.btn {
    display: inline-block;
    min-width: 150px;
    text-align: center;
    text-decoration: none;
    background: #ff6b35;
    color: white;
    padding: 12px 22px;
    border: none;
    border-radius: 8px;
    font-size: 16px;
    font-weight: 500;
    cursor: pointer;
    transition: all .3s ease;
    box-shadow: 0 3px 8px rgba(0,0,0,.15);
}

.btn:hover {
    background: #e85a2a;
    color: white;
}

.btn-volver {
    background: #666;
}

.btn-volver:hover {
    background: #555;
}

/* =========================================
   MENSAJES
========================================= */

.alerta {
    padding: 15px;
    border-radius: 8px;
    margin-bottom: 20px;
    line-height: 1.5;
}

.exito {
    background: #e5f5e9;
    color: #236b37;
}

.error {
    background: #fde8e7;
    color: #a52a2a;
}

.estado {
    background: #e5f5e9;
    color: #236b37;
    padding: 15px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-weight: bold;
}

/* =========================================
   FOOTER
========================================= */

footer {
    text-align: center;
    color: #666;
    margin: 40px;
    font-size: 15px;
}

/* =========================================
   RESPONSIVE
========================================= */

@media(max-width: 600px) {

    header {
        flex-direction: column;
        gap: 12px;
    }

    .usuario {
        text-align: center;
    }

    .card {
        padding: 22px;
    }

    .card h2 {
        font-size: 23px;
    }

    .btn {
        display: block;
        width: 100%;
        margin: 10px 0;
    }

}

</style>

</head>

<body>

<!-- =========================================
     HEADER SABORA
========================================= -->

<header>

    <h1>SABORA</h1>

    <div class="usuario">

        <strong><?php echo $nombre; ?></strong>

        <br>

        <?php echo $correo; ?>

        <br>

        Rol: <strong>Cajero</strong>

    </div>

</header>

<!-- =========================================
     CONTENIDO PRINCIPAL
========================================= -->

<div class="container">

<div class="card">

    <h2>💵 Apertura de Caja</h2>

    <p class="descripcion">

        Registra el dinero inicial disponible
        para comenzar tu jornada laboral.

    </p>

    <?php if ($mensaje === 'error'): ?>

        <div class="alerta error">

            No fue posible registrar la apertura.
            Verifica la información e inténtalo nuevamente.

        </div>

    <?php elseif ($mensaje === 'abierta'): ?>

        <div class="alerta exito">

            La caja ya se encuentra abierta.
            Consulta los datos de tu apertura actual.

        </div>

    <?php elseif ($mensaje === 'registrada'): ?>

        <div class="alerta exito">

            ¡La apertura de caja se registró correctamente!

        </div>

    <?php endif; ?>


    <?php if ($tieneCajaAbierta): ?>

        <!-- =================================
             CAJA YA ABIERTA
        ================================== -->

        <div class="estado">

            ✓ Actualmente tienes una caja ABIERTA.

        </div>

        <div class="info">

            <strong>Número de caja:</strong>

            <?php echo (int)$id_caja; ?>

            <br>

            <strong>Cajero:</strong>

            <?php echo $nombre; ?>

            <br>

            <strong>Fecha de apertura:</strong>

            <?php echo htmlspecialchars($fecha_apertura); ?>

            <br>

            <strong>Monto inicial:</strong>

            $<?php echo number_format(
                (float)$monto_inicial,
                2,
                ',',
                '.'
            ); ?>

            <br>

            <strong>Estado:</strong>

            <?php echo htmlspecialchars($estado_caja); ?>

            <br>

            <strong>Observaciones:</strong>

            <?php echo htmlspecialchars(
                $observaciones_caja ?? 'Sin observaciones',
                ENT_QUOTES,
                'UTF-8'
            ); ?>

        </div>

        <a href="Cajero.php" class="btn btn-volver">

            Volver al panel

        </a>

    <?php else: ?>

        <!-- =================================
             FORMULARIO DE APERTURA
        ================================== -->

        <div class="info">

            <strong>Información del cajero</strong>

            <br>

            <strong>Nombre:</strong>

            <?php echo $nombre; ?>

            <br>

            <strong>Correo:</strong>

            <?php echo $correo; ?>

            <br>

            <strong>Fecha:</strong>

            <?php echo date('d/m/Y H:i'); ?>

        </div>

        <form action="guardar_apertura.php" method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo htmlspecialchars(
                    $_SESSION['csrf_apertura'],
                    ENT_QUOTES,
                    'UTF-8'
                ); ?>"
            >

            <label for="monto_inicial">

                Dinero inicial en caja ($)

            </label>

            <input
                type="number"
                id="monto_inicial"
                name="monto_inicial"
                min="0"
                max="99999999.99"
                step="0.01"
                placeholder="Ejemplo: 100000"
                required
            >

            <label for="observaciones">

                Observaciones

            </label>

            <textarea
                id="observaciones"
                name="observaciones"
                maxlength="1000"
                placeholder="Describe alguna novedad al iniciar la jornada..."
            ></textarea>

            <button type="submit" class="btn">

                Registrar apertura

            </button>

            <a href="Cajero.php" class="btn btn-volver">

                Cancelar

            </a>

        </form>

    <?php endif; ?>

</div>

</div>

<!-- =========================================
     FOOTER SABORA
========================================= -->

<footer>

    <strong>Sistema de Gestión Restaurante SABORA</strong>

    <br><br>

    Panel exclusivo para el personal de Caja.

    <br>

    © <?php echo date("Y"); ?> - Todos los derechos reservados.

</footer>

</body>

</html>
