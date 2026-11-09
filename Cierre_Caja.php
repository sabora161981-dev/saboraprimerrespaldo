
<?php
session_start();

/* =====================================================
   1. VALIDAR SESION Y ROL
===================================================== */

if (!isset($_SESSION['correo'])) {
    header("Location: Cajero.html");
    exit();
}

if (strtolower(trim($_SESSION['rol'] ?? '')) !== 'cajero') {
    header("Location: Cliente.html");
    exit();
}

$id_cajero = filter_var(
    $_SESSION['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($id_cajero === false || $id_cajero === null) {
    exit("No se pudo identificar al cajero.");
}

/* =====================================================
   2. CONEXION
===================================================== */

require_once("conexion.php");

mysqli_set_charset($conexion, "utf8mb4");

/* =====================================================
   3. FUNCIONES
===================================================== */

function e($valor)
{
    return htmlspecialchars(
        (string)$valor,
        ENT_QUOTES,
        'UTF-8'
    );
}

function dinero($valor)
{
    return '$' . number_format(
        (float)$valor,
        2,
        ',',
        '.'
    );
}

/*
 * Consulta los totales de facturas pagadas
 * pertenecientes exclusivamente a una caja.
 *
 * Se utilizan los nombres reales de las columnas
 * de la tabla factura de SABORA.
 */
function consultarVentasCaja($conexion, $idCaja)
{
    $sql = "
        SELECT
            COUNT(*) AS cantidad_ventas,

            COALESCE(SUM(total), 0) AS total_ventas,

            COALESCE(SUM(
                CASE
                    WHEN LOWER(TRIM(metodo_pago)) = 'efectivo'
                    THEN total
                    ELSE 0
                END
            ), 0) AS ventas_efectivo,

            COALESCE(SUM(
                CASE
                    WHEN LOWER(TRIM(metodo_pago)) = 'transferencia'
                    THEN total
                    ELSE 0
                END
            ), 0) AS ventas_transferencia,

            COALESCE(SUM(
                CASE
                    WHEN LOWER(TRIM(metodo_pago)) = 'tarjeta'
                    THEN total
                    ELSE 0
                END
            ), 0) AS ventas_tarjeta

        FROM factura

        WHERE id_caja = ?
          AND LOWER(TRIM(estado)) = 'pagada'
    ";

    $stmt = mysqli_prepare($conexion, $sql);

    if (!$stmt) {
        throw new Exception(
            "No se pudo consultar el resumen de ventas."
        );
    }

    mysqli_stmt_bind_param($stmt, "i", $idCaja);

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $cantidadVentas,
        $totalVentas,
        $ventasEfectivo,
        $ventasTransferencia,
        $ventasTarjeta
    );

    mysqli_stmt_fetch($stmt);

    mysqli_stmt_close($stmt);

    return [
        'cantidad' => (int)$cantidadVentas,
        'total' => (float)$totalVentas,
        'efectivo' => (float)$ventasEfectivo,
        'transferencia' => (float)$ventasTransferencia,
        'tarjeta' => (float)$ventasTarjeta
    ];
}

/*
 * Obtiene el número de cierres parciales y la suma de los retiros
 * asociados exclusivamente a la caja consultada.
 */
function consultarCierresParciales($conexion, $idCaja)
{
    $sql = "
        SELECT
            COUNT(*) AS cantidad_cierres,
            COALESCE(SUM(retiro), 0) AS retiros_acumulados
        FROM cierre_parcial
        WHERE id_caja = ?
    ";

    $stmt = mysqli_prepare($conexion, $sql);

    if (!$stmt) {
        throw new Exception("No se pudieron consultar los cierres parciales.");
    }

    mysqli_stmt_bind_param($stmt, "i", $idCaja);
    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $cantidadCierres,
        $retirosAcumulados
    );

    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    return [
        'cantidad' => (int)$cantidadCierres,
        'retiros' => (float)$retirosAcumulados
    ];
}

/* =====================================================
   4. TOKEN DE SEGURIDAD
===================================================== */

if (empty($_SESSION['csrf_cierre'])) {
    $_SESSION['csrf_cierre'] = bin2hex(
        random_bytes(32)
    );
}

/* =====================================================
   5. VARIABLES
===================================================== */

$mensajeError = '';

$caja = null;

$ventas = [
    'cantidad' => 0,
    'total' => 0,
    'efectivo' => 0,
    'transferencia' => 0,
    'tarjeta' => 0
];

$cierresParciales = [
    'cantidad' => 0,
    'retiros' => 0
];

$efectivoEsperado = 0;
$efectivoContado = 0;
$diferencia = 0;

/* =====================================================
   6. PROCESAR CIERRE DE CAJA
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_cierre'], $token)
    ) {
        $mensajeError = "La solicitud no es válida. Actualiza la página.";
    } else {

        $entrada = trim(
            $_POST['efectivo_contado'] ?? ''
        );

        $observacionesCierre = trim(
            $_POST['observaciones_cierre'] ?? ''
        );

        if (
            $entrada === '' ||
            !is_numeric($entrada) ||
            !is_finite((float)$entrada)
        ) {
            $mensajeError =
                "Ingresa un valor válido para el efectivo contado.";

        } elseif (
            (float)$entrada < 0 ||
            (float)$entrada > 99999999.99
        ) {
            $mensajeError =
                "El efectivo contado está fuera del rango permitido.";

        } elseif (strlen($observacionesCierre) > 1000) {
            $mensajeError =
                "Las observaciones no pueden superar 1000 caracteres.";

        } else {

            $efectivoContado = round((float)$entrada, 2);

            try {

                /*
                 * INICIAR TRANSACCION
                 */

                mysqli_begin_transaction($conexion);

                /*
                 * BLOQUEAR LA CAJA ABIERTA.
                 *
                 * Esto impide que otra operación cierre
                 * la misma caja o registre una venta
                 * simultáneamente mientras se procesa
                 * el cierre.
                 */

                $sqlBloqueo = "
                    SELECT
                        id_caja,
                        monto_inicial,
                        observaciones

                    FROM caja

                    WHERE id_cajero = ?
                      AND estado = 'ABIERTA'

                    LIMIT 1

                    FOR UPDATE
                ";

                $stmt = mysqli_prepare(
                    $conexion,
                    $sqlBloqueo
                );

                if (!$stmt) {
                    throw new Exception(
                        "No se pudo preparar la consulta de caja."
                    );
                }

                mysqli_stmt_bind_param(
                    $stmt,
                    "i",
                    $id_cajero
                );

                mysqli_stmt_execute($stmt);

                mysqli_stmt_bind_result(
                    $stmt,
                    $idCaja,
                    $montoInicial,
                    $observacionesAnteriores
                );

                $existeCaja = mysqli_stmt_fetch($stmt);

                mysqli_stmt_close($stmt);

                if (!$existeCaja) {
                    throw new Exception(
                        "No tienes una caja abierta para cerrar."
                    );
                }

                $idCaja = (int)$idCaja;
                $montoInicial = (float)$montoInicial;

                /*
                 * CONSULTAR VENTAS DENTRO
                 * DE LA TRANSACCION
                 */

                $ventas = consultarVentasCaja(
                    $conexion,
                    $idCaja
                );

                $cierresParciales = consultarCierresParciales(
                    $conexion,
                    $idCaja
                );

                /*
                 * CALCULAR EFECTIVO FISICO ESPERADO.
                 * Los retiros parciales ya salieron del efectivo disponible
                 * en caja, por eso se descuentan una sola vez.
                 */

                $efectivoEsperado = round(
                    $montoInicial
                    + $ventas['efectivo']
                    - $cierresParciales['retiros'],
                    2
                );

                if ($efectivoEsperado < 0) {
                    throw new Exception(
                        "El efectivo esperado resultó negativo. "
                        . "Verifica las ventas y los retiros parciales."
                    );
                }

                /*
                 * CALCULAR DIFERENCIA
                 *
                 * Positiva = sobrante.
                 * Negativa = faltante.
                 * Cero = caja cuadrada.
                 */

                $diferencia = round(
                    $efectivoContado - $efectivoEsperado,
                    2
                );

                /*
                 * PREPARAR OBSERVACIONES DEL CIERRE
                 */

                $notaCierre =
                    "\nCIERRE DE CAJA: " . date('Y-m-d H:i:s') .
                    "\nEfectivo esperado: " . number_format(
                        $efectivoEsperado,
                        2,
                        '.',
                        ''
                    ) .
                    "\nEfectivo contado: " . number_format(
                        $efectivoContado,
                        2,
                        '.',
                        ''
                    ) .
                    "\nCantidad de cierres parciales: " .
                    $cierresParciales['cantidad'] .
                    "\nRetiros parciales acumulados: " .
                    number_format(
                        $cierresParciales['retiros'],
                        2,
                        '.',
                        ''
                    ) .
                    "\nDiferencia: " . number_format(
                        $diferencia,
                        2,
                        '.',
                        ''
                    );

                if ($observacionesCierre !== '') {
                    $notaCierre .=
                        "\nObservaciones del cierre: " .
                        $observacionesCierre;
                }

                /*
                 * ACTUALIZAR CAJA
                 *
                 * monto_final almacena el efectivo
                 * realmente contado por el cajero.
                 */

                $sqlCerrar = "
                    UPDATE caja

                    SET
                        estado = 'CERRADA',
                        fecha_cierre = NOW(),
                        monto_final = ?,

                        observaciones = CONCAT(
                            COALESCE(observaciones, ''),
                            ?
                        )

                    WHERE id_caja = ?
                      AND id_cajero = ?
                      AND estado = 'ABIERTA'
                ";

                $stmtCerrar = mysqli_prepare(
                    $conexion,
                    $sqlCerrar
                );

                if (!$stmtCerrar) {
                    throw new Exception(
                        "No se pudo preparar el cierre de caja."
                    );
                }

                mysqli_stmt_bind_param(
                    $stmtCerrar,
                    "dsii",
                    $efectivoContado,
                    $notaCierre,
                    $idCaja,
                    $id_cajero
                );

                mysqli_stmt_execute($stmtCerrar);

                if (mysqli_stmt_affected_rows($stmtCerrar) !== 1) {
                    mysqli_stmt_close($stmtCerrar);

                    throw new Exception(
                        "No se pudo cerrar la caja. Verifica su estado."
                    );
                }

                mysqli_stmt_close($stmtCerrar);

                /*
                 * CONFIRMAR TRANSACCION
                 */

                mysqli_commit($conexion);

                /*
                 * CAMBIAR TOKEN Y REDIRIGIR
                 */

                unset($_SESSION['csrf_cierre']);

                header(
                    "Location: Cierre_Caja.php?cerrada=1&id_caja=" .
                    $idCaja
                );

                exit();

            } catch (Throwable $e) {

                mysqli_rollback($conexion);

                error_log(
                    "Error cierre SABORA: " . $e->getMessage()
                );

                $mensajeError = $e->getMessage();
            }
        }
    }
}

/* =====================================================
   7. CONSULTAR CAJA ABIERTA
===================================================== */

if (!$mensajeError || $_SERVER['REQUEST_METHOD'] !== 'POST') {

    $sqlCaja = "
        SELECT
            id_caja,
            fecha_apertura,
            monto_inicial,
            observaciones,
            estado

        FROM caja

        WHERE id_cajero = ?
          AND estado = 'ABIERTA'

        LIMIT 1
    ";

    $stmtCaja = mysqli_prepare(
        $conexion,
        $sqlCaja
    );

    if (!$stmtCaja) {
        exit("Error al consultar la caja.");
    }

    mysqli_stmt_bind_param(
        $stmtCaja,
        "i",
        $id_cajero
    );

    mysqli_stmt_execute($stmtCaja);

    mysqli_stmt_bind_result(
        $stmtCaja,
        $idCajaConsulta,
        $fechaApertura,
        $montoInicialConsulta,
        $observacionesCaja,
        $estadoCaja
    );

    if (mysqli_stmt_fetch($stmtCaja)) {

        $caja = [
            'id' => (int)$idCajaConsulta,
            'fecha' => $fechaApertura,
            'monto' => (float)$montoInicialConsulta,
            'observaciones' => $observacionesCaja,
            'estado' => $estadoCaja
        ];
    }

    mysqli_stmt_close($stmtCaja);

    /*
     * CONSULTAR VENTAS Y CALCULAR RESUMEN
     */

    if ($caja !== null) {

        $ventas = consultarVentasCaja(
            $conexion,
            $caja['id']
        );

        $cierresParciales = consultarCierresParciales(
            $conexion,
            $caja['id']
        );

        $efectivoEsperado = round(
            $caja['monto']
            + $ventas['efectivo']
            - $cierresParciales['retiros'],
            2
        );
    }
}

/* =====================================================
   8. DATOS DEL USUARIO
===================================================== */

$nombre = e(
    ($_SESSION['nombre'] ?? '') . ' ' .
    ($_SESSION['apellido'] ?? '')
);

$correo = e($_SESSION['correo'] ?? '');

$cierreExitoso = (
    isset($_GET['cerrada']) &&
    $_GET['cerrada'] === '1'
);

?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Cierre de Caja - SABORA</title>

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
   TARJETAS
========================================= */

.card {
    background: white;
    border-radius: 15px;
    padding: 30px;
    margin-bottom: 25px;
    box-shadow: 0 5px 15px rgba(0,0,0,.12);
}

.card h2 {
    color: #ff6b35;
    margin-bottom: 15px;
    font-size: 26px;
}

.descripcion {
    margin: 10px 0 25px;
    font-size: 16px;
    color: #666;
    line-height: 1.6;
}

/* =========================================
   INFORMACION
========================================= */

.info {
    background: #f5ede6;
    border-radius: 10px;
    padding: 20px;
    margin: 20px 0;
    line-height: 28px;
}

.info strong {
    color: #333;
}

/* =========================================
   RESUMEN
========================================= */

.resumen {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin: 25px 0;
}

.resumen-item {
    background: #fff8f4;
    border-left: 5px solid #ff6b35;
    padding: 20px;
    border-radius: 10px;
}

.resumen-item span {
    display: block;
    color: #666;
    font-size: 14px;
    margin-bottom: 10px;
}

.resumen-item strong {
    font-size: 21px;
    color: #333;
}

/* =========================================
   TABLA DE VENTAS
========================================= */

.tabla-contenedor {
    overflow-x: auto;
    margin: 20px 0;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 450px;
}

th {
    background: #ff6b35;
    color: white;
    padding: 14px;
    text-align: left;
}

td {
    padding: 14px;
    border-bottom: 1px solid #eee;
}

tr:nth-child(even) {
    background: #fff8f4;
}

/* =========================================
   FORMULARIO
========================================= */

label {
    display: block;
    font-weight: 600;
    margin-bottom: 10px;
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
}

input:focus,
textarea:focus {
    outline: none;
    border-color: #ff6b35;
    box-shadow: 0 0 5px rgba(255,107,53,.25);
}

textarea {
    min-height: 100px;
    resize: vertical;
}

/* =========================================
   DIFERENCIA
========================================= */

.diferencia {
    background: #f5ede6;
    border-radius: 10px;
    padding: 20px;
    margin: 20px 0;
    font-size: 17px;
    font-weight: bold;
}

.nota {
    color: #666;
    font-size: 13px;
    margin-top: -12px;
    margin-bottom: 20px;
}

/* =========================================
   BOTONES
========================================= */

.botones {
    display: flex;
    gap: 12px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    min-width: 150px;
    text-align: center;
    text-decoration: none;
    background: #ff6b35;
    color: white;
    padding: 13px 22px;
    border: none;
    border-radius: 8px;
    font-size: 16px;
    font-weight: 600;
    cursor: pointer;
    transition: .3s;
}

.btn:hover {
    background: #e85a2a;
}

.btn-volver {
    background: #666;
}

.btn-volver:hover {
    background: #555;
}

.btn-cerrar {
    background: #b02a37;
}

.btn-cerrar:hover {
    background: #8f202b;
}

/* =========================================
   ALERTAS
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
    margin: 40px 15px;
    font-size: 15px;
    line-height: 1.8;
}

/* =========================================
   RESPONSIVE
========================================= */

@media(max-width: 800px) {

    .resumen {
        grid-template-columns: repeat(2, 1fr);
    }

}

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

    .resumen {
        grid-template-columns: 1fr;
    }

    .botones {
        flex-direction: column;
    }

    .btn {
        width: 100%;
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

    <h2>🔒 Cierre de Caja</h2>

    <p class="descripcion">

        Consulta las ventas registradas durante tu jornada,
        verifica el efectivo disponible y registra el cierre
        de tu caja.

    </p>

    <?php if ($mensajeError !== ''): ?>

        <div class="alerta error">
            <?php echo e($mensajeError); ?>
        </div>

    <?php endif; ?>


    <?php if ($cierreExitoso): ?>

        <div class="alerta exito">

            ¡La caja se cerró correctamente!

            <br>

            Número de caja: <?php echo (int)($_GET['id_caja'] ?? 0); ?>

        </div>

        <p class="descripcion">
            El cierre quedó registrado en la base de datos.
            Ya puedes regresar al panel del cajero.
        </p>

        <a href="Cajero.php" class="btn btn-volver">
            Volver al panel
        </a>


    <?php elseif ($caja !== null): ?>

        <div class="estado">

            ✓ Tienes una caja abierta disponible para cerrar.

        </div>

        <!-- INFORMACION DE LA CAJA -->

        <div class="info">

            <strong>Número de caja:</strong>

            <?php echo $caja['id']; ?>

            <br>

            <strong>Cajero:</strong>

            <?php echo $nombre; ?>

            <br>

            <strong>Fecha de apertura:</strong>

            <?php echo e($caja['fecha']); ?>

            <br>

            <strong>Monto inicial:</strong>

            <?php echo dinero($caja['monto']); ?>

            <br>

            <strong>Estado:</strong>

            <?php echo e($caja['estado']); ?>

        </div>


        <!-- RESUMEN DE VENTAS -->

        <h3 style="color:#ff6b35; margin:25px 0 15px;">

            Resumen de ventas

        </h3>

        <div class="resumen">

            <div class="resumen-item">

                <span>Cantidad de ventas pagadas</span>

                <strong>
                    <?php echo $ventas['cantidad']; ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Total de ventas pagadas</span>

                <strong>
                    <?php echo dinero($ventas['total']); ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Dinero inicial</span>

                <strong>
                    <?php echo dinero($caja['monto']); ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Cantidad de cierres parciales</span>

                <strong>
                    <?php echo (int)$cierresParciales['cantidad']; ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Retiros parciales acumulados</span>

                <strong>
                    <?php echo dinero($cierresParciales['retiros']); ?>
                </strong>

            </div>

        </div>


        <!-- DETALLE POR METODO DE PAGO -->

        <h3 style="color:#ff6b35; margin:25px 0 15px;">

            Ventas por método de pago

        </h3>

        <div class="tabla-contenedor">

            <table>

                <thead>

                    <tr>
                        <th>Método de pago</th>
                        <th>Total registrado</th>
                    </tr>

                </thead>

                <tbody>

                    <tr>

                        <td>Efectivo</td>

                        <td>
                            <?php echo dinero($ventas['efectivo']); ?>
                        </td>

                    </tr>

                    <tr>

                        <td>Transferencia</td>

                        <td>
                            <?php echo dinero($ventas['transferencia']); ?>
                        </td>

                    </tr>

                    <tr>

                        <td>Tarjeta</td>

                        <td>
                            <?php echo dinero($ventas['tarjeta']); ?>
                        </td>

                    </tr>

                    <tr>

                        <th>Total ventas pagadas</th>

                        <th>
                            <?php echo dinero($ventas['total']); ?>
                        </th>

                    </tr>

                </tbody>

            </table>

        </div>


        <!-- CALCULO DEL EFECTIVO -->

        <h3 style="color:#ff6b35; margin:25px 0 15px;">

            Arqueo de efectivo

        </h3>

        <div class="resumen">

            <div class="resumen-item">

                <span>Dinero inicial</span>

                <strong>
                    <?php echo dinero($caja['monto']); ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Ventas en efectivo</span>

                <strong>
                    <?php echo dinero($ventas['efectivo']); ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Retiros parciales descontados</span>

                <strong>
                    <?php echo dinero($cierresParciales['retiros']); ?>
                </strong>

            </div>

            <div class="resumen-item">

                <span>Efectivo esperado en caja</span>

                <strong>
                    <?php echo dinero($efectivoEsperado); ?>
                </strong>

            </div>

        </div>

        <div class="info">

            <strong>Fórmula del efectivo esperado:</strong>

            <br>

            Dinero inicial + ventas en efectivo - retiros parciales acumulados.

            <br><br>

            <strong>Importante:</strong>

            Las transferencias y los pagos con tarjeta
            no se incluyen en el efectivo físico esperado.

        </div>


        <!-- FORMULARIO DE CIERRE -->

        <form method="POST" action="Cierre_Caja.php">

            <input
                type="hidden"
                name="csrf_token"
                value="<?php echo e($_SESSION['csrf_cierre']); ?>"
            >

            <label for="efectivo_contado">

                Dinero físico contado en caja ($)

            </label>

            <input
                type="number"
                id="efectivo_contado"
                name="efectivo_contado"
                min="0"
                max="99999999.99"
                step="0.01"
                placeholder="Ingrese el dinero contado"
                required
            >

            <p class="nota">

                Registra el dinero que realmente tienes
                en efectivo al finalizar la jornada.

            </p>


            <label for="observaciones_cierre">

                Observaciones del cierre

            </label>

            <textarea
                id="observaciones_cierre"
                name="observaciones_cierre"
                maxlength="1000"
                placeholder="Describe faltantes, sobrantes o novedades..."
            ></textarea>


            <div class="botones">

                <button
                    type="submit"
                    class="btn btn-cerrar"
                    onclick="return confirm(
                        '¿Confirmas que deseas cerrar definitivamente esta caja?'
                    );"
                >

                    Cerrar caja

                </button>

                <a
                    href="Cajero.php"
                    class="btn btn-volver"
                >

                    Volver al panel

                </a>

            </div>

        </form>


    <?php else: ?>

        <div class="alerta error">

            No tienes una caja abierta.

            <br>

            Para realizar un cierre debes registrar
            primero una apertura de caja.

        </div>

        <a href="Apertura_Caja.php" class="btn">

            Ir a apertura de caja

        </a>

        <a href="Cajero.php" class="btn btn-volver">

            Volver al panel

        </a>

    <?php endif; ?>

</div>

</div>

<!-- =========================================
     FOOTER SABORA
========================================= -->

<footer>

    <strong>Sistema de Gestión Restaurante SABORA</strong>

    <br>

    Panel exclusivo para el personal de Caja.

    <br>

    © <?php echo date("Y"); ?> - Todos los derechos reservados.

</footer>

</body>

</html>
