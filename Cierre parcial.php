
<?php
session_start();

/* =====================================================
   1. VALIDAR SESION DEL CAJERO
===================================================== */

if (
    !isset($_SESSION['correo']) ||
    strtolower(trim($_SESSION['rol'] ?? '')) !== 'cajero'
) {
    header("Location: Cajero.html");
    exit();
}

$idCajero = filter_var(
    $_SESSION['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if (!$idCajero) {
    exit("No se pudo identificar al cajero.");
}

require_once __DIR__ . "/conexion.php";
mysqli_set_charset($conexion, "utf8mb4");

/* =====================================================
   2. FUNCIONES AUXILIARES
===================================================== */

function e($valor) {
    return htmlspecialchars((string)$valor, ENT_QUOTES, 'UTF-8');
}

function dinero($valor) {
    return '$' . number_format((float)$valor, 2, ',', '.');
}

/* =====================================================
   3. CONSULTAR ULTIMO CORTE
===================================================== */

function consultarUltimoCorte($conexion, $idCaja) {

    $sql = "
        SELECT
            id_cierre_parcial,
            fecha_cierre,
            efectivo_restante
        FROM cierre_parcial
        WHERE id_caja = ?
        ORDER BY fecha_cierre DESC, id_cierre_parcial DESC
        LIMIT 1
    ";

    $stmt = mysqli_prepare($conexion, $sql);

    if (!$stmt) {
        throw new Exception("Error consultando el último corte.");
    }

    mysqli_stmt_bind_param($stmt, "i", $idCaja);
    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $idCorte,
        $fechaCorte,
        $efectivoRestante
    );

    $existe = mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    if (!$existe) {
        return null;
    }

    return [
        'id' => (int)$idCorte,
        'fecha' => $fechaCorte,
        'restante' => (float)$efectivoRestante
    ];
}

/* =====================================================
   4. CONSULTAR VENTAS POR METODO DE PAGO
===================================================== */

function consultarVentasPeriodo($conexion, $idCaja, $fechaInicio) {

    $sql = "
        SELECT
            COUNT(*) AS cantidad,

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
                    WHEN LOWER(TRIM(metodo_pago)) LIKE 'tarjeta%'
                    THEN total
                    ELSE 0
                END
            ), 0) AS ventas_tarjeta

        FROM factura

        WHERE id_caja = ?
          AND fecha > ?
          AND fecha <= NOW()
          AND LOWER(TRIM(estado)) = 'pagada'
    ";

    $stmt = mysqli_prepare($conexion, $sql);

    if (!$stmt) {
        throw new Exception("Error consultando las ventas.");
    }

    mysqli_stmt_bind_param(
        $stmt,
        "is",
        $idCaja,
        $fechaInicio
    );

    mysqli_stmt_execute($stmt);

    mysqli_stmt_bind_result(
        $stmt,
        $cantidad,
        $totalVentas,
        $ventasEfectivo,
        $ventasTransferencia,
        $ventasTarjeta
    );

    mysqli_stmt_fetch($stmt);
    mysqli_stmt_close($stmt);

    return [
        'cantidad' => (int)$cantidad,
        'total' => (float)$totalVentas,
        'efectivo' => (float)$ventasEfectivo,
        'transferencia' => (float)$ventasTransferencia,
        'tarjeta' => (float)$ventasTarjeta
    ];
}

/* =====================================================
   5. TOKEN DE SEGURIDAD
===================================================== */

if (empty($_SESSION['csrf_parcial'])) {
    $_SESSION['csrf_parcial'] = bin2hex(random_bytes(32));
}

$mensaje = '';
$caja = null;
$ultimoCorte = null;

$ventas = [
    'cantidad' => 0,
    'total' => 0,
    'efectivo' => 0,
    'transferencia' => 0,
    'tarjeta' => 0
];

$efectivoBase = 0;
$efectivoEsperado = 0;

$historial = [];

/* =====================================================
   6. PROCESAR CIERRE PARCIAL
===================================================== */

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = $_POST['csrf_token'] ?? '';

    if (
        !is_string($token) ||
        !hash_equals($_SESSION['csrf_parcial'], $token)
    ) {
        $mensaje = "Solicitud no válida. Actualiza la página.";

    } else {

        $entradaContado = trim(
            $_POST['efectivo_contado'] ?? ''
        );

        $entradaRetiro = trim(
            $_POST['retiro'] ?? '0'
        );

        $observaciones = trim(
            $_POST['observaciones'] ?? ''
        );

        if (
            $entradaContado === '' ||
            !is_numeric($entradaContado) ||
            !is_finite((float)$entradaContado)
        ) {
            $mensaje = "Ingresa un efectivo contado válido.";

        } elseif (
            !is_numeric($entradaRetiro) ||
            !is_finite((float)$entradaRetiro)
        ) {
            $mensaje = "Ingresa un retiro válido.";

        } elseif (
            (float)$entradaContado < 0 ||
            (float)$entradaRetiro < 0 ||
            (float)$entradaContado > 99999999.99 ||
            (float)$entradaRetiro > 99999999.99
        ) {
            $mensaje = "Los valores ingresados están fuera del rango permitido.";

        } elseif (strlen($observaciones) > 1000) {

            $mensaje = "Las observaciones superan los 1000 caracteres.";

        } else {

            $efectivoContado = round((float)$entradaContado, 2);
            $retiro = round((float)$entradaRetiro, 2);

            if ($retiro > $efectivoContado) {

                $mensaje = "El retiro no puede superar el efectivo contado.";

            } else {

                $transaccionIniciada = false;

                try {

                    mysqli_begin_transaction($conexion);
                    $transaccionIniciada = true;

                    /*
                     * BLOQUEAR LA CAJA ABIERTA
                     */

                    $sqlCaja = "
                        SELECT
                            id_caja,
                            monto_inicial,
                            fecha_apertura
                        FROM caja
                        WHERE id_cajero = ?
                          AND estado = 'ABIERTA'
                        LIMIT 1
                        FOR UPDATE
                    ";

                    $stmtCaja = mysqli_prepare($conexion, $sqlCaja);

                    if (!$stmtCaja) {
                        throw new Exception("No se pudo consultar la caja.");
                    }

                    mysqli_stmt_bind_param(
                        $stmtCaja,
                        "i",
                        $idCajero
                    );

                    mysqli_stmt_execute($stmtCaja);

                    mysqli_stmt_bind_result(
                        $stmtCaja,
                        $idCaja,
                        $montoInicial,
                        $fechaApertura
                    );

                    $existeCaja = mysqli_stmt_fetch($stmtCaja);
                    mysqli_stmt_close($stmtCaja);

                    if (!$existeCaja) {
                        throw new Exception("No tienes una caja abierta.");
                    }

                    $idCaja = (int)$idCaja;
                    $montoInicial = (float)$montoInicial;

                    /*
                     * CONSULTAR ULTIMO CORTE
                     */

                    $ultimoCorte = consultarUltimoCorte(
                        $conexion,
                        $idCaja
                    );

                    /*
                     * DETERMINAR BASE DEL EFECTIVO
                     */

                    if ($ultimoCorte !== null) {

                        $fechaInicio = $ultimoCorte['fecha'];
                        $efectivoBase = $ultimoCorte['restante'];

                    } else {

                        $fechaInicio = $fechaApertura;
                        $efectivoBase = $montoInicial;
                    }

                    /*
                     * CONSULTAR VENTAS DEL PERIODO
                     */

                    $ventas = consultarVentasPeriodo(
                        $conexion,
                        $idCaja,
                        $fechaInicio
                    );

                    /*
                     * CALCULAR EFECTIVO ESPERADO
                     */

                    $efectivoEsperado = round(
                        $efectivoBase + $ventas['efectivo'],
                        2
                    );

                    /*
                     * CALCULAR DIFERENCIA
                     */

                    $diferencia = round(
                        $efectivoContado - $efectivoEsperado,
                        2
                    );

                    /*
                     * CALCULAR EFECTIVO RESTANTE
                     */

                    $efectivoRestante = round(
                        $efectivoContado - $retiro,
                        2
                    );

                    /*
                     * GUARDAR CIERRE PARCIAL
                     */

                    $sqlInsertar = "
                        INSERT INTO cierre_parcial (
                            id_caja,
                            id_cajero,
                            fecha_cierre,
                            total_ventas,
                            ventas_efectivo,
                            ventas_transferencia,
                            ventas_tarjeta,
                            efectivo_esperado,
                            efectivo_contado,
                            diferencia,
                            retiro,
                            efectivo_restante,
                            observaciones
                        )
                        VALUES (
                            ?, ?, NOW(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
                        )
                    ";

                    $stmtInsertar = mysqli_prepare(
                        $conexion,
                        $sqlInsertar
                    );

                    if (!$stmtInsertar) {
                        throw new Exception(
                            "No se pudo preparar el registro del corte."
                        );
                    }

                    mysqli_stmt_bind_param(
                        $stmtInsertar,
                        "iiddddddddds",
                        $idCaja,
                        $idCajero,
                        $ventas['total'],
                        $ventas['efectivo'],
                        $ventas['transferencia'],
                        $ventas['tarjeta'],
                        $efectivoEsperado,
                        $efectivoContado,
                        $diferencia,
                        $retiro,
                        $efectivoRestante,
                        $observaciones
                    );

                    if (!mysqli_stmt_execute($stmtInsertar)) {

                        throw new Exception(
                            "Error guardando el cierre parcial: " .
                            mysqli_stmt_error($stmtInsertar)
                        );
                    }

                    $idNuevoCorte = mysqli_insert_id($conexion);

                    mysqli_stmt_close($stmtInsertar);

                    mysqli_commit($conexion);
                    $transaccionIniciada = false;

                    unset($_SESSION['csrf_parcial']);

                    header(
                        "Location: Cierre_Parcial.php?guardado=1&id=" .
                        $idNuevoCorte
                    );

                    exit();

                } catch (Throwable $e) {

                    if ($transaccionIniciada) {
                        mysqli_rollback($conexion);
                    }

                    error_log(
                        "Cierre parcial SABORA: " . $e->getMessage()
                    );

                    $mensaje = $e->getMessage();
                }
            }
        }
    }
}

/* =====================================================
   7. CONSULTAR CAJA ABIERTA
===================================================== */

$sqlCaja = "
    SELECT
        id_caja,
        monto_inicial,
        fecha_apertura,
        estado
    FROM caja
    WHERE id_cajero = ?
      AND estado = 'ABIERTA'
    LIMIT 1
";

$stmtCaja = mysqli_prepare($conexion, $sqlCaja);

if (!$stmtCaja) {
    exit("Error consultando la caja.");
}

mysqli_stmt_bind_param($stmtCaja, "i", $idCajero);
mysqli_stmt_execute($stmtCaja);

mysqli_stmt_bind_result(
    $stmtCaja,
    $idCajaConsulta,
    $montoConsulta,
    $fechaConsulta,
    $estadoConsulta
);

if (mysqli_stmt_fetch($stmtCaja)) {

    $caja = [
        'id' => (int)$idCajaConsulta,
        'monto' => (float)$montoConsulta,
        'fecha' => $fechaConsulta,
        'estado' => $estadoConsulta
    ];
}

mysqli_stmt_close($stmtCaja);

/* =====================================================
   8. CALCULAR RESUMEN ACTUAL
===================================================== */

if ($caja !== null) {

    $ultimoCorte = consultarUltimoCorte(
        $conexion,
        $caja['id']
    );

    if ($ultimoCorte !== null) {

        $fechaInicio = $ultimoCorte['fecha'];
        $efectivoBase = $ultimoCorte['restante'];

    } else {

        $fechaInicio = $caja['fecha'];
        $efectivoBase = $caja['monto'];
    }

    $ventas = consultarVentasPeriodo(
        $conexion,
        $caja['id'],
        $fechaInicio
    );

    $efectivoEsperado = round(
        $efectivoBase + $ventas['efectivo'],
        2
    );
}

/* =====================================================
   9. HISTORIAL DE CIERRES PARCIALES
===================================================== */

if ($caja !== null) {

    $sqlHistorial = "
        SELECT
            id_cierre_parcial,
            fecha_cierre,
            total_ventas,
            ventas_efectivo,
            ventas_transferencia,
            ventas_tarjeta,
            efectivo_esperado,
            efectivo_contado,
            diferencia,
            retiro,
            efectivo_restante,
            observaciones
        FROM cierre_parcial
        WHERE id_caja = ?
        ORDER BY id_cierre_parcial DESC
    ";

    $stmtHistorial = mysqli_prepare(
        $conexion,
        $sqlHistorial
    );

    if (!$stmtHistorial) {
        throw new Exception("Error consultando el historial.");
    }

    mysqli_stmt_bind_param(
        $stmtHistorial,
        "i",
        $caja['id']
    );

    mysqli_stmt_execute($stmtHistorial);

    mysqli_stmt_bind_result(
        $stmtHistorial,
        $histId,
        $histFecha,
        $histTotal,
        $histVentasEfectivo,
        $histVentasTransferencia,
        $histVentasTarjeta,
        $histEsperado,
        $histContado,
        $histDiferencia,
        $histRetiro,
        $histRestante,
        $histObservaciones
    );

    while (mysqli_stmt_fetch($stmtHistorial)) {

        $historial[] = [
            'id' => $histId,
            'fecha' => $histFecha,
            'total' => $histTotal,
            'ventas_efectivo' => $histVentasEfectivo,
            'ventas_transferencia' => $histVentasTransferencia,
            'ventas_tarjeta' => $histVentasTarjeta,
            'esperado' => $histEsperado,
            'contado' => $histContado,
            'diferencia' => $histDiferencia,
            'retiro' => $histRetiro,
            'restante' => $histRestante,
            'observaciones' => $histObservaciones
        ];
    }

    mysqli_stmt_close($stmtHistorial);
}

$nombre = trim(
    ($_SESSION['nombre'] ?? '') . ' ' .
    ($_SESSION['apellido'] ?? '')
);

$guardado = isset($_GET['guardado']) &&
            $_GET['guardado'] === '1';

?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Cierres Parciales | SABORA</title>

<style>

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

header {
    background: #ff6b35;
    color: white;
    padding: 20px 5%;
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
    line-height: 23px;
}

.container {
    width: 92%;
    max-width: 1250px;
    margin: 30px auto;
}

.panel {
    background: white;
    border-radius: 14px;
    padding: 25px;
    margin-bottom: 22px;
    box-shadow: 0 5px 15px rgba(0,0,0,.10);
}

h2, h3 {
    color: #ff6b35;
    margin-bottom: 17px;
}

.descripcion {
    color: #666;
    line-height: 1.6;
    margin-bottom: 20px;
}

.estado {
    background: #e5f5e9;
    color: #236b37;
    padding: 13px;
    border-radius: 8px;
    margin-bottom: 18px;
    font-weight: bold;
}

.info {
    background: #f5ede6;
    padding: 18px;
    border-radius: 9px;
    line-height: 1.9;
    margin-bottom: 20px;
}

.resumen {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
    margin: 20px 0;
}

.resumen-item {
    background: #fff8f4;
    border-left: 5px solid #ff6b35;
    padding: 18px;
    border-radius: 9px;
}

.resumen-item span {
    display: block;
    color: #666;
    font-size: 13px;
    margin-bottom: 9px;
}

.resumen-item strong {
    font-size: 21px;
}

label {
    display: block;
    font-weight: 600;
    margin: 15px 0 8px;
}

input, textarea {
    width: 100%;
    padding: 13px;
    border: 1px solid #ccc;
    border-radius: 8px;
    font-size: 15px;
}

input:focus, textarea:focus {
    outline: none;
    border-color: #ff6b35;
}

textarea {
    resize: vertical;
    min-height: 100px;
}

.nota {
    color: #777;
    font-size: 13px;
    margin-top: 7px;
}

.botones {
    display: flex;
    gap: 12px;
    margin-top: 22px;
    flex-wrap: wrap;
}

.btn {
    display: inline-block;
    background: #ff6b35;
    color: white;
    border: none;
    border-radius: 8px;
    padding: 13px 22px;
    font-size: 15px;
    font-weight: bold;
    text-decoration: none;
    cursor: pointer;
}

.btn:hover {
    background: #e85a2a;
}

.btn-cancelar {
    background: #666;
}

.btn-cancelar:hover {
    background: #555;
}

.alerta {
    padding: 14px;
    border-radius: 8px;
    margin-bottom: 18px;
}

.error {
    background: #fde8e7;
    color: #a52a2a;
}

.exito {
    background: #e5f5e9;
    color: #236b37;
}

.tabla-contenedor {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 1150px;
}

th {
    background: #ff6b35;
    color: white;
    padding: 13px;
    text-align: left;
}

td {
    padding: 12px;
    border-bottom: 1px solid #eee;
}

tr:nth-child(even) {
    background: #fff8f4;
}

.sin-datos {
    text-align: center;
    padding: 25px;
    color: #777;
}

footer {
    text-align: center;
    padding: 25px;
    color: #666;
    line-height: 1.8;
}

@media(max-width: 850px) {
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

    .resumen {
        grid-template-columns: 1fr;
    }

    .botones {
        flex-direction: column;
    }

    .btn {
        text-align: center;
    }
}

</style>

</head>

<body>

<header>

    <h1>SABORA</h1>

    <div class="usuario">

        <strong><?php echo e($nombre); ?></strong>

        <br>

        <?php echo e($_SESSION['correo'] ?? ''); ?>

        <br>

        Módulo de caja - Cajero

    </div>

</header>

<div class="container">

    <div class="panel">

        <h2>📊 Cierres parciales de caja</h2>

        <p class="descripcion">
            Realiza un arqueo durante tu jornada,
            registra el efectivo contado y, si lo necesitas,
            realiza un retiro parcial sin cerrar la caja.
        </p>

        <?php if ($guardado): ?>

            <div class="alerta exito">

                El cierre parcial fue registrado correctamente.
                La caja continúa abierta.

                <?php if (isset($_GET['id'])): ?>
                    <br>
                    Número de corte:
                    <?php echo (int)$_GET['id']; ?>
                <?php endif; ?>

            </div>

        <?php endif; ?>

        <?php if ($mensaje !== ''): ?>

            <div class="alerta error">
                <?php echo e($mensaje); ?>
            </div>

        <?php endif; ?>

        <?php if ($caja === null): ?>

            <div class="alerta error">
                No tienes una caja abierta.
                Debes abrir caja antes de realizar un arqueo.
            </div>

            <a href="Apertura_Caja.php" class="btn">
                Ir a apertura de caja
            </a>

        <?php else: ?>

            <div class="estado">
                ✓ Caja abierta - Puedes realizar un cierre parcial.
            </div>

            <div class="info">

                <strong>Número de caja:</strong>
                <?php echo $caja['id']; ?>

                <br>

                <strong>Cajero:</strong>
                <?php echo e($nombre); ?>

                <br>

                <strong>Fecha de apertura:</strong>
                <?php echo e($caja['fecha']); ?>

                <br>

                <strong>Monto inicial:</strong>
                <?php echo dinero($caja['monto']); ?>

                <br>

                <strong>Último corte:</strong>

                <?php
                echo $ultimoCorte
                    ? e($ultimoCorte['fecha'])
                    : 'Sin cierres parciales anteriores';
                ?>

            </div>

            <h3>Resumen del período actual</h3>

            <div class="resumen">

                <div class="resumen-item">
                    <span>Ventas registradas</span>
                    <strong><?php echo $ventas['cantidad']; ?></strong>
                </div>

                <div class="resumen-item">
                    <span>Total de ventas pagadas</span>
                    <strong><?php echo dinero($ventas['total']); ?></strong>
                </div>

                <div class="resumen-item">
                    <span>Ventas en efectivo</span>
                    <strong><?php echo dinero($ventas['efectivo']); ?></strong>
                </div>

                <div class="resumen-item">
                    <span>Ventas por transferencia</span>
                    <strong><?php echo dinero($ventas['transferencia']); ?></strong>
                </div>

                <div class="resumen-item">
                    <span>Ventas con tarjeta</span>
                    <strong><?php echo dinero($ventas['tarjeta']); ?></strong>
                </div>

                <div class="resumen-item">
                    <span>Efectivo base</span>
                    <strong><?php echo dinero($efectivoBase); ?></strong>
                </div>

                <div class="resumen-item">
                    <span>Efectivo esperado</span>
                    <strong><?php echo dinero($efectivoEsperado); ?></strong>
                </div>

            </div>

            <h3>Registrar arqueo parcial</h3>

            <form
                method="POST"
                action="Cierre_Parcial.php"
                onsubmit="return validarCierre();"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo e($_SESSION['csrf_parcial']); ?>"
                >

                <label for="efectivo_contado">
                    Efectivo contado físicamente ($)
                </label>

                <input
                    type="number"
                    id="efectivo_contado"
                    name="efectivo_contado"
                    min="0"
                    max="99999999.99"
                    step="0.01"
                    required
                    placeholder="Ingrese el dinero contado"
                >

                <p class="nota">
                    Registra el dinero que realmente tienes en caja.
                </p>

                <label for="retiro">
                    Retiro opcional ($)
                </label>

                <input
                    type="number"
                    id="retiro"
                    name="retiro"
                    min="0"
                    max="99999999.99"
                    step="0.01"
                    value="0"
                    required
                >

                <p class="nota">
                    Si no necesitas retirar dinero, deja este valor en cero.
                    El retiro no puede superar el efectivo contado.
                </p>

                <label for="observaciones">
                    Comprobantes de transferencias, tarjetas y observaciones
                </label>

                <textarea
                    id="observaciones"
                    name="observaciones"
                    maxlength="1000"
                    placeholder="Ejemplo:
Transferencia: TRX-458921
Tarjeta: AUT-785412
Observaciones: ..."
                ></textarea>

                <p class="nota">
                    Escribe los números de comprobante o referencias de las
                    transacciones electrónicas. Estos datos quedarán guardados
                    en el historial de este cierre parcial.
                </p>

                <div class="botones">

                    <button type="submit" class="btn">
                        Registrar cierre parcial
                    </button>

                    <a href="Cajero.php" class="btn btn-cancelar">
                        Volver al panel
                    </a>

                </div>

            </form>

        <?php endif; ?>

    </div>

    <?php if ($caja !== null): ?>

        <div class="panel">

            <h2>📚 Historial de cierres parciales</h2>

            <?php if (count($historial) === 0): ?>

                <div class="sin-datos">
                    Todavía no se han registrado cierres parciales
                    para esta caja.
                </div>

            <?php else: ?>

                <div class="tabla-contenedor">

                    <table>

                        <thead>
                            <tr>
                                <th>Corte</th>
                                <th>Fecha</th>
                                <th>Ventas</th>
                                <th>En efectivo</th>
                                <th>Transferencia</th>
                                <th>Tarjeta</th>
                                <th>Efectivo esperado</th>
                                <th>Contado</th>
                                <th>Diferencia</th>
                                <th>Retiro</th>
                                <th>Restante</th>
                            </tr>
                        </thead>

                        <tbody>

                            <?php foreach ($historial as $registro): ?>

                                <tr>

                                    <td>
                                        #<?php echo (int)$registro['id']; ?>
                                    </td>

                                    <td>
                                        <?php echo e($registro['fecha']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['total']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['ventas_efectivo']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['ventas_transferencia']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['ventas_tarjeta']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['esperado']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['contado']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['diferencia']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['retiro']); ?>
                                    </td>

                                    <td>
                                        <?php echo dinero($registro['restante']); ?>
                                    </td>

                                </tr>

                                <?php if (!empty($registro['observaciones'])): ?>

                                    <tr>
                                        <td colspan="11">
                                            <strong>Comprobantes y observaciones:</strong>
                                            <?php echo nl2br(e($registro['observaciones'])); ?>
                                        </td>
                                    </tr>

                                <?php endif; ?>

                            <?php endforeach; ?>

                        </tbody>

                    </table>

                </div>

            <?php endif; ?>

        </div>

    <?php endif; ?>

</div>

<footer>

    <strong>Sistema de Gestión Restaurante SABORA</strong>

    <br>

    Control de caja y cierres parciales.

    <br>

    © <?php echo date('Y'); ?> - Todos los derechos reservados.

</footer>

<script>

function validarCierre() {

    const contado = Number(
        document.getElementById('efectivo_contado').value
    );

    const retiro = Number(
        document.getElementById('retiro').value
    );

    if (
        !Number.isFinite(contado) ||
        !Number.isFinite(retiro) ||
        contado < 0 ||
        retiro < 0
    ) {
        alert('Verifica los valores ingresados.');
        return false;
    }

    if (retiro > contado) {
        alert('El retiro no puede superar el dinero contado.');
        return false;
    }

    return confirm(
        '¿Confirmas el registro de este cierre parcial? ' +
        'La caja continuará abierta.'
    );
}

</script>

</body>
</html>
