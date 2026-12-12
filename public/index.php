<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
    $ruta = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $archivo = __DIR__ . $ruta;
    // Nada fuera de public/ (con «../» el servidor de PHP llegaría a ejecutar config/ o bin/)
    if (str_contains(rawurldecode($ruta), '..') || (is_file($archivo) && !str_starts_with((string) realpath($archivo), __DIR__ . '/'))) { http_response_code(404); return true; }
    if ($archivo !== __DIR__ . '/' && is_file($archivo)) {
        if (str_ends_with(strtolower($archivo), '.php')) { http_response_code(404); return true; }   // solo index.php se ejecuta
        // Librerías, fuentes e imágenes: el servidor de PHP no manda caché y el navegador las volvería a pedir en cada página
        // (las fuentes parpadean). Con ?v= (la versión va en la URL) se guardan un año; sin ella, se revalidan con ETag.
        $real = realpath($archivo);
        if (preg_match('#^/(vendor|assets)/#', $ruta) && $real && str_starts_with($real, __DIR__ . '/')) {
            $tipos = ['css' => 'text/css; charset=UTF-8', 'js' => 'application/javascript; charset=UTF-8', 'woff2' => 'font/woff2', 'woff' => 'font/woff',
                      'png' => 'image/png', 'jpg' => 'image/jpeg', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'json' => 'application/json'];
            $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
            if (!isset($tipos[$ext])) return false;
            $mt = filemtime($real); $etag = '"' . dechex($mt) . '-' . dechex(filesize($real)) . '"';
            header('Content-Type: ' . $tipos[$ext]);
            header('Cache-Control: ' . (isset($_GET['v']) || str_starts_with($ruta, '/vendor/fuentes/') || str_starts_with($ruta, '/vendor/bootstrap-icons/fonts/')
                ? 'public, max-age=31536000, immutable' : 'public, max-age=3600, must-revalidate'));
            header('ETag: ' . $etag);
            header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mt) . ' GMT');
            header('X-Content-Type-Options: nosniff');
            if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); return true; }
            header('Content-Length: ' . filesize($real));
            readfile($real);
            return true;
        }
        return false;
    }
}

require dirname(__DIR__) . '/app/bootstrap.php';
// Cabeceras de seguridad en todas las respuestas de la app (las que bajan archivos o reportes pueden poner su propia CSP)
header_remove('X-Powered-By');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
header('Cross-Origin-Opener-Policy: same-origin');
header('Cross-Origin-Resource-Policy: same-origin');
if (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') header('Strict-Transport-Security: max-age=31536000');
ini_set('display_errors', '0');   // los errores van al log, nunca a la página
App\Core\Auth::iniciarSesion();

$r = new App\Core\Router();
// Acceso y perfil
$r->get('/login', 'AuthController@login');            $r->post('/login', 'AuthController@entrar');
$r->post('/logout', 'AuthController@salir');
$r->get('/idioma', 'IdiomaController@cambiar');        // ?l=es|en&volver=/ruta
$r->get('/instalar', 'AuthController@instalar');      $r->post('/instalar', 'AuthController@crearAdmin');
$r->get('/perfil', 'PerfilController@index');
$r->post('/perfil/guardar', 'PerfilController@guardar');
$r->post('/perfil/password', 'PerfilController@password');
$r->post('/perfil/foto', 'PerfilController@foto');
$r->post('/perfil/foto/quitar', 'PerfilController@quitarFoto');
$r->get('/avatar', 'PerfilController@avatar');
$r->post('/cuenta/cambiar', 'CuentaController@cambiar');
// Inventario
$r->get('/', 'InventarioController@tablero');
$r->get('/mapa', 'MapaController@index');
// Dependencias de aplicaciones
$r->get('/dependencias', 'DependenciasController@index');
$r->get('/dependencias/flujos', 'DependenciasController@flujos');
$r->get('/dependencias/servidores', 'DependenciasController@servidores');
$r->get('/dependencias/servidor', 'DependenciasController@servidor');
$r->get('/dependencias/corrida', 'DependenciasController@corrida');
$r->get('/dependencias/progreso', 'DependenciasController@progreso');
$r->post('/dependencias/lanzar', 'DependenciasController@lanzar');
$r->get('/dependencias/hallazgos', 'DependenciasController@hallazgos');
$r->post('/dependencias/puerto', 'DependenciasController@puerto');
$r->post('/dependencias/aceptar', 'DependenciasController@aceptar');
$r->get('/servidores', 'InventarioController@servidores');
$r->get('/servidores/ver', 'InventarioController@ver');
$r->get('/servidores/sugerir', 'InventarioController@sugerir');
// Grupos de aplicación
$r->get('/grupos', 'GruposController@index');
$r->get('/grupos/ver', 'GruposController@ver');
$r->get('/grupos/reporte', 'GruposController@reporte');
$r->post('/grupos/guardar', 'GruposController@guardar');
$r->post('/grupos/borrar', 'GruposController@borrar');
$r->post('/grupos/agregar', 'GruposController@agregar');
$r->post('/grupos/quitar', 'GruposController@quitar');
$r->post('/grupos/rol', 'GruposController@rol');
$r->post('/grupos/aplicativo', 'GruposController@aplicativo');
$r->get('/servidores/editar', 'InventarioController@editar');
$r->post('/servidores/guardar', 'InventarioController@guardar');
$r->get('/vmware', 'InventarioController@vmware');
$r->get('/cambios', 'InventarioController@cambios');
$r->get('/cambios/eventos', 'InventarioController@eventos');
$r->post('/notificaciones/vistas', 'PerfilController@notificacionesVistas');
$r->post('/notificaciones/limpiar', 'PerfilController@notificacionesLimpiar');
$r->get('/sin-acceso', 'InventarioController@sinAcceso');
$r->post('/marcas/marcar', 'InventarioController@marcar');
$r->post('/marcas/quitar', 'InventarioController@quitarMarca');
$r->get('/ayuda', 'InventarioController@ayuda');
// Descubrimiento
$r->get('/conexiones', 'ConexionController@index');
$r->get('/conexiones/editar', 'ConexionController@editar');
$r->post('/conexiones/guardar', 'ConexionController@guardar');
$r->post('/conexiones/borrar', 'ConexionController@borrar');
$r->post('/conexiones/probar', 'ConexionController@probar');
$r->post('/conexiones/probar-credencial', 'ConexionController@probarCredencial');
$r->post('/conexiones/mover', 'ConexionController@mover');
$r->get('/gcp', 'GcpController@index');
$r->get('/reportes', 'ReportesController@index');
$r->get('/reportes/generar', 'ReportesController@generar');
$r->get('/reportes/descargar', 'ReportesController@descargar');
$r->get('/gcp/sesion', 'GcpController@sesion');
$r->post('/gcp/sesion/iniciar', 'GcpController@sesionIniciar');
$r->post('/gcp/sesion/codigo', 'GcpController@sesionCodigo');
$r->post('/gcp/sesion/cancelar', 'GcpController@sesionCancelar');
$r->post('/conexiones/gcp/probar', 'GcpController@probar');
$r->post('/gcp/marcar', 'GcpController@marcar');
$r->post('/gcp/quitar-marca', 'GcpController@quitarMarca');
$r->get('/conexiones/gcp/editar', 'GcpController@editar');
$r->post('/conexiones/gcp/guardar', 'GcpController@guardar');
$r->post('/conexiones/gcp/borrar', 'GcpController@borrar');
$r->get('/equipos', 'EquiposController@index');
$r->post('/equipos/agregar', 'EquiposController@agregar');
$r->post('/equipos/importar', 'EquiposController@importar');
$r->post('/equipos/accion', 'EquiposController@accion');
$r->get('/corridas', 'InventarioController@corridas');
$r->get('/corridas/ver', 'InventarioController@corrida');
$r->get('/corridas/en-curso', 'InventarioController@enCurso');
$r->post('/corridas/lanzar', 'InventarioController@lanzar');
$r->post('/corridas/cancelar', 'InventarioController@cancelar');
// Seguridad
$r->get('/cve', 'CveController@index');
$r->post('/cve/lanzar', 'CveController@lanzar');
$r->get('/cve/corrida', 'CveController@corrida');
$r->get('/cve/progreso', 'CveController@progreso');
$r->get('/cve/servidor', 'CveController@servidor');
$r->get('/cve/avisos', 'CveController@avisos');
$r->get('/cve/aviso', 'CveController@aviso');
$r->get('/cve/fuentes', 'CveController@fuentes');
$r->post('/cve/reevaluar', 'CveController@reevaluar');
$r->post('/admin/cve/fuentes/actualizar', 'CveController@actualizarFuentes');
$r->post('/admin/cve/fuentes/subir', 'CveController@subirFuente');
$r->get('/descubrimiento', 'DescubrimientoController@index');
$r->get('/descubrimiento/componentes', 'DescubrimientoController@componentes');
$r->get('/descubrimiento/servidor', 'DescubrimientoController@servidor');
$r->post('/descubrimiento/lanzar', 'DescubrimientoController@lanzar');
$r->get('/descubrimiento/corrida', 'DescubrimientoController@corrida');
$r->get('/descubrimiento/progreso', 'DescubrimientoController@progreso');
$r->get('/descubrimiento/reporte', 'DescubrimientoController@reporte');
$r->get('/salud', 'SaludController@index');
$r->get('/salud/clusters', 'SaludController@clusters');
$r->get('/salud/servidor', 'SaludController@servidor');
$r->post('/salud/lanzar', 'SaludController@lanzar');
$r->get('/salud/corrida', 'SaludController@corrida');
$r->get('/salud/progreso', 'SaludController@progreso');
$r->get('/salud/reporte', 'SaludController@reporte');
$r->get('/alcance', 'AlcanceController@mapa');
$r->get('/postcuantico', 'PostcuanticoController@index');
$r->get('/postcuantico/servidor', 'PostcuanticoController@servidor');
$r->post('/postcuantico/lanzar', 'PostcuanticoController@lanzar');
$r->get('/postcuantico/corrida', 'PostcuanticoController@corrida');
$r->get('/postcuantico/progreso', 'PostcuanticoController@progreso');
$r->get('/postcuantico/reporte', 'PostcuanticoController@reporte');
$r->get('/admin/cripto', 'CriptoController@index');
$r->post('/admin/cripto/llave/nueva', 'CriptoController@nuevaLlave');
$r->post('/admin/cripto/llave/activar', 'CriptoController@activarLlave');
$r->post('/admin/cripto/respaldar', 'CriptoController@respaldar');
$r->get('/admin/cripto/descargar', 'CriptoController@descargar');
$r->post('/admin/cripto/borrar', 'CriptoController@borrar');
$r->get('/admin/cripto/llaves-firma', 'CriptoController@llavesFirma');
$r->get('/verificar', 'CriptoController@verificar');
$r->post('/verificar', 'CriptoController@verificar');
$r->get('/verificar/paquete', 'CriptoController@paqueteFirma');
$r->get('/programaciones', 'ProgramacionesController@index');
$r->get('/programaciones/horario', 'ProgramacionesController@horario');
$r->post('/programaciones/guardar', 'ProgramacionesController@guardar');
$r->post('/programaciones/activar', 'ProgramacionesController@activar');
$r->post('/programaciones/borrar', 'ProgramacionesController@borrar');
$r->post('/programaciones/ahora', 'ProgramacionesController@ahora');
$r->get('/accesos', 'AccesosController@index');
$r->post('/accesos/lanzar', 'AccesosController@lanzar');
$r->get('/accesos/corrida', 'AccesosController@corrida');
$r->get('/accesos/progreso', 'AccesosController@progreso');
$r->get('/accesos/servidor', 'AccesosController@servidor');
$r->get('/accesos/cuentas', 'AccesosController@cuentas');
$r->get('/accesos/vigencias', 'AccesosController@vigencias');
$r->get('/accesos/sfit', 'AccesosController@sfit');
$r->get('/accesos/roles', 'AccesosController@roles');
$r->get('/accesos/reporte', 'AccesosController@reporte');
$r->post('/admin/accesos/roles/guardar', 'AccesosController@guardarRol');
$r->post('/admin/accesos/roles/borrar', 'AccesosController@borrarRol');
$r->get('/admin/ambientes', 'AmbientesController@index');
$r->post('/admin/ambientes/regla', 'AmbientesController@regla');
$r->post('/admin/ambientes/patron', 'AmbientesController@patron');
$r->post('/admin/ambientes/servidores', 'AmbientesController@servidores');
$r->post('/admin/ambientes/catalogo', 'AmbientesController@catalogo');
$r->post('/admin/ambientes/quitar', 'AmbientesController@quitar');
$r->get('/cis', 'CisController@index');
$r->post('/cis/lanzar', 'CisController@lanzar');
$r->get('/cis/corrida', 'CisController@corrida');
$r->get('/cis/progreso', 'CisController@progreso');
$r->get('/cis/perfiles', 'CisController@perfiles');
$r->get('/cis/perfil', 'CisController@perfil');
$r->post('/cis/perfil/guardar', 'CisController@guardarPerfil');
$r->post('/cis/perfil/borrar', 'CisController@borrarPerfil');
$r->get('/cis/tailoring', 'CisController@tailoring');
$r->get('/admin/cis/respaldo', 'CisController@respaldo');
$r->get('/csd/estandares', 'CumplimientoController@estandares');
$r->post('/csd/estandar/escoger', 'CumplimientoController@escoger');
$r->get('/csd/estandar/exportar', 'CumplimientoController@exportarEstandar');
$r->post('/admin/csd/estandar/importar', 'CumplimientoController@importarEstandar');
$r->post('/admin/csd/estandar/eliminar', 'CumplimientoController@eliminarEstandar');
$r->get('/csd/catalogo', 'CsdController@catalogo');
$r->get('/csd/catalogo/control', 'CsdController@control');
// Administración
$r->get('/csd', 'CumplimientoController@index');
$r->post('/csd/medir', 'CumplimientoController@medir');
$r->post('/csd/permisos', 'CumplimientoController@permisos');
$r->get('/csd/corrida', 'CumplimientoController@corrida');
$r->get('/csd/progreso', 'CumplimientoController@progreso');
$r->get('/csd/servidor', 'CumplimientoController@servidor');
$r->get('/csd/reporte', 'CumplimientoController@reporte');
$r->post('/csd/reevaluar', 'CumplimientoController@reevaluar');
$r->get('/csd/cobertura', 'CumplimientoController@cobertura');
$r->get('/csd/exclusiones', 'CumplimientoController@exclusiones');
$r->post('/csd/exclusiones/guardar', 'CumplimientoController@guardarExclusion');
$r->post('/csd/exclusiones/borrar', 'CumplimientoController@borrarExclusion');
$r->post('/admin/csd/exclusiones/importar', 'CumplimientoController@importarExclusiones');
$r->get('/csd/playbook', 'CumplimientoController@playbook');
$r->get('/csd/playbook/archivo', 'CumplimientoController@archivo');
$r->post('/admin/csd/playbook/guardar', 'CumplimientoController@guardarArchivo');
$r->post('/admin/csd/playbook/restaurar', 'CumplimientoController@restaurar');
$r->post('/admin/csd/parametro', 'CumplimientoController@parametro');
$r->post('/admin/csd/sincronizar', 'CumplimientoController@sincronizar');
$r->post('/admin/csd/catalogo/validar', 'CsdController@validar');
$r->post('/admin/csd/catalogo', 'CsdController@subir');
$r->post('/admin/csd/catalogo/eliminar', 'CsdController@eliminar');
$r->get('/admin/cuentas', 'CuentaController@index');
$r->get('/admin/cuentas/editar', 'CuentaController@editar');
$r->post('/admin/cuentas/guardar', 'CuentaController@guardar');
$r->get('/admin/usuarios', 'AdminController@usuarios');
$r->get('/admin/usuarios/nuevo', 'AdminController@nuevo');
$r->get('/admin/usuarios/editar', 'AdminController@editar');
$r->post('/admin/usuarios/guardar', 'AdminController@guardar');
$r->post('/admin/usuarios/estado', 'AdminController@estado');
$r->post('/admin/usuarios/reset', 'AdminController@reset');
$r->get('/admin/bitacora', 'AdminController@bitacora');
$r->get('/admin/integridad', 'AdminController@integridad');
$r->post('/admin/integridad', 'AdminController@integridad');
$r->get('/sso/entrar', 'SsoController@entrar');        $r->get('/sso/regreso', 'SsoController@regreso');
$r->get('/admin/sso', 'SsoController@index');
$r->post('/admin/sso/guardar', 'SsoController@guardar');
$r->post('/admin/sso/probar', 'SsoController@probar');
$r->get('/admin/alertas', 'AlertasController@index');
$r->post('/admin/alertas/guardar', 'AlertasController@guardar');
$r->post('/admin/alertas/activar', 'AlertasController@activar');
$r->post('/admin/alertas/borrar', 'AlertasController@borrar');
$r->post('/admin/alertas/probar', 'AlertasController@probar');

$r->despachar($_SERVER['REQUEST_METHOD'], parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
