
<?php
session_start();

// ==========================================
// 1. VALIDACIÓN DE SESIÓN
// ==========================================

if (
    !isset($_SESSION['correo']) ||
    !isset($_SESSION['rol'])
) {
    header("Location: Administrador.html");
    exit();
}

// ==========================================
// 2. VALIDACIÓN DEL ROL
// ==========================================

if (strtolower(trim($_SESSION['rol'])) !== "administrador") {
    header("Location: Cliente.html");
    exit();
}

// ==========================================
// 3. PROTECCIÓN DE DATOS DE SALIDA
// ==========================================

function escapar($valor) {
    return htmlspecialchars(
        (string)($valor ?? ''),
        ENT_QUOTES,
        'UTF-8'
    );
}

$nombre = escapar($_SESSION['nombre'] ?? '');
$apellido = escapar($_SESSION['apellido'] ?? '');
$correo = escapar($_SESSION['correo'] ?? '');
$rol = escapar(ucfirst($_SESSION['rol']));
?>

<!DOCTYPE html>
<html lang="es">

<head>

<meta charset="UTF-8">

<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Panel Administrador - SABORA</title>

<style>

/* ==========================================
   CONFIGURACIÓN GENERAL
========================================== */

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

/* ==========================================
   ENCABEZADO
========================================== */

header {
    background: #ff6b35;
    color: white;
    padding: 20px 5%;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

header h1 {
    font-size: 30px;
}

.usuario {
    text-align: right;
    font-size: 15px;
    line-height: 1.6;
}

/* ==========================================
   CONTENEDOR PRINCIPAL
========================================== */

.container {
    width: 90%;
    max-width: 1200px;
    margin: 40px auto;
}

/* ==========================================
   TARJETA DE BIENVENIDA
========================================== */

.tarjeta {
    background: white;
    border-radius: 15px;
    padding: 30px;
    box-shadow: 0 5px 15px rgba(0,0,0,.1);
    margin-bottom: 30px;
}

.tarjeta h2 {
    color: #ff7a3d;
    margin-bottom: 20px;
}

.tarjeta p {
    margin: 10px 0;
    font-size: 17px;
    overflow-wrap: anywhere;
}

/* ==========================================
   MENÚ DE OPCIONES
========================================== */

.menu {
    display: grid;
    grid-template-columns: repeat(
        auto-fit,
        minmax(240px, 1fr)
    );
    gap: 20px;
}

.opcion {
    background: white;
    border-radius: 15px;
    padding: 25px;
    text-align: center;
    box-shadow: 0 5px 15px rgba(0,0,0,.1);
    transition: transform .3s ease, box-shadow .3s ease;
}

.opcion:hover {
    transform: translateY(-5px);
    box-shadow: 0 8px 20px rgba(0,0,0,.15);
}

.opcion h3 {
    color: #ff7a3d;
    margin-bottom: 15px;
}

.opcion p {
    color: #555;
    font-size: 15px;
    margin-bottom: 20px;
    min-height: 40px;
}

.opcion a {
    text-decoration: none;
    color: white;
    background: #ff7a3d;
    padding: 10px 20px;
    border-radius: 8px;
    display: inline-block;
    transition: background .3s ease;
}

.opcion a:hover {
    background: #e5672f;
}

/* ==========================================
   CERRAR SESIÓN
========================================== */

.logout {
    text-align: center;
    margin-top: 40px;
}

.logout a {
    background: #ff6b35;
    color: white;
    text-decoration: none;
    padding: 12px 35px;
    border-radius: 10px;
    display: inline-block;
    transition: background .3s ease;
}

.logout a:hover {
    background: #e85a2a;
}

/* ==========================================
   PIE DE PÁGINA
========================================== */

footer {
    text-align: center;
    margin: 40px 15px;
    color: #666;
    font-size: 15px;
    line-height: 1.7;
}

/* ==========================================
   RESPONSIVIDAD
========================================== */

@media (max-width: 600px) {

    header {
        flex-direction: column;
        text-align: center;
    }

    .usuario {
        text-align: center;
    }

    .container {
        width: 94%;
        margin: 25px auto;
    }

    .tarjeta {
        padding: 20px;
    }

    .tarjeta p {
        font-size: 15px;
    }

    .menu {
        grid-template-columns: 1fr;
    }

    .opcion {
        padding: 22px;
    }

    .logout a {
        width: 100%;
        max-width: 280px;
    }

}

</style>

</head>

<body>

<!-- ==========================================
     ENCABEZADO
========================================== -->

<header>

    <h1>SABORA</h1>

    <div class="usuario">

        <strong>
            <?php echo $nombre . ' ' . $apellido; ?>
        </strong>

        <br>

        <?php echo $correo; ?>

        <br>

        Rol:
        <strong><?php echo $rol; ?></strong>

    </div>

</header>

<!-- ==========================================
     CONTENIDO PRINCIPAL
========================================== -->

<main class="container">

    <section class="tarjeta">

        <h2>Bienvenido al Panel del Administrador</h2>

        <p>
            <strong>Nombre:</strong>
            <?php echo $nombre; ?>
        </p>

        <p>
            <strong>Apellido:</strong>
            <?php echo $apellido; ?>
        </p>

        <p>
            <strong>Correo:</strong>
            <?php echo $correo; ?>
        </p>

        <p>
            <strong>Rol:</strong>
            <?php echo $rol; ?>
        </p>

    </section>

    <!-- ======================================
         MENÚ ADMINISTRATIVO
    ======================================= -->

    <section class="menu">

        <div class="opcion">

            <h3>👥 Usuarios</h3>

            <p>Administrar usuarios registrados.</p>

            <a href="usuarios.php">Gestionar</a>

        </div>

        <div class="opcion">

            <h3>🍔 Productos</h3>

            <p>Registrar, editar y eliminar productos.</p>

            <a href="productos.php">Administrar</a>

        </div>

        <div class="opcion">

            <h3>📦 Inventario</h3>

            <p>Control de existencias e inventario.</p>

            <a href="inventario.php">Ingresar</a>

        </div>

        <div class="opcion">

            <h3>🛒 Pedidos</h3>

            <p>Administrar pedidos realizados.</p>

            <a href="pedidos_admin.php">Consultar</a>

        </div>

        <div class="opcion">

            <h3>💵 Ventas</h3>

            <p>Consultar historial de ventas.</p>

            <a href="ventas.php">Ver Ventas</a>

        </div>

        <div class="opcion">

            <h3>📊 Reportes</h3>

            <p>Generar reportes administrativos.</p>

            <a href="reportes.php">Generar</a>

        </div>

        <div class="opcion">

            <h3>⚙️ Configuración</h3>

            <p>Configurar parámetros del sistema.</p>

            <a href="configuracion.php">Abrir</a>

        </div>

        <div class="opcion">

            <h3>👤 Mi Perfil</h3>

            <p>Actualizar información personal.</p>

            <a href="perfil_admin.php">Actualizar</a>

        </div>

    </section>

    <!-- ======================================
         CERRAR SESIÓN
    ======================================= -->

    <div class="logout">

        <a href="logout.php">
            Cerrar Sesión
        </a>

    </div>

</main>

<!-- ==========================================
     PIE DE PÁGINA
========================================== -->

<footer>

    Sistema de Gestión Restaurante
    <strong>SABORA</strong>

    <br>

    Panel exclusivo para Administradores.

    <br>

    &copy; 2026 - Todos los derechos reservados.

</footer>

</body>

</html>
