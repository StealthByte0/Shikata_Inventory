<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Database as DB, Secreto};
use App\Services\Sso;

/** Inicio de sesión único (OpenID Connect): el botón del login, el regreso del proveedor y su configuración */
class SsoController extends Controller
{
    public function entrar(): void
    {
        if (Auth::usuario()) $this->redirect('');
        try { header('Location: ' . Sso::urlInicio()); exit; }
        catch (\Throwable $e) { Auth::log(null, null, 'sso_falla', mb_substr($e->getMessage(), 0, 300)); flash('No se pudo iniciar sesión con SSO: ' . $e->getMessage(), 'error'); $this->redirect('login'); }
    }

    public function regreso(): void
    {
        try { $u = Sso::regreso($_GET); }
        catch (\Throwable $e) {
            Auth::log(null, Sso::$intento, 'sso_falla', mb_substr($e->getMessage(), 0, 300));
            flash('No se pudo iniciar sesión con SSO: ' . ($e instanceof \RuntimeException ? $e->getMessage() : 'error interno.'), 'error');
            $this->redirect('login');
        }
        Auth::abrirSesion($u, 'login_ok', 'SSO');
        $volver = $_SESSION['volver'] ?? '/'; unset($_SESSION['volver']);
        if (!is_string($volver) || !str_starts_with($volver, '/') || str_starts_with($volver, '//')) $volver = '/';
        header('Location: ' . $volver); exit;
    }

    // ------------------------------------------------------------------ administración

    public function index(): void
    {
        $c = Sso::config();
        $this->render('admin/sso', ['titulo' => 'Inicio de sesión único (SSO)', 'c' => $c, 'listo' => Sso::habilitado($c),
            'cuentas' => DB::all('SELECT id, nombre FROM cuentas WHERE activa = 1 ORDER BY nombre'),
            'usuarios' => (int) DB::val("SELECT COUNT(*) FROM app_usuarios WHERE origen = 'sso'"),
            'prueba' => $_SESSION['sso_prueba'] ?? null]);
        unset($_SESSION['sso_prueba']);
    }

    public function guardar(): void
    {
        $antes = Sso::config();
        $mal = function (string $m) { flash($m, 'error'); $this->redirect('/admin/sso'); };
        $t = fn(string $k, int $max = 200) => mb_substr(trim((string) $this->input($k, '')), 0, $max);
        $d = ['nombre_boton' => $t('nombre_boton', 60) ?: 'Entrar con SSO', 'emisor' => rtrim($t('emisor', 300), '/'), 'client_id' => $t('client_id', 300),
              'scopes' => $t('scopes') ?: 'openid profile email', 'claim_usuario' => $t('claim_usuario', 80) ?: 'preferred_username',
              'claim_nombre' => $t('claim_nombre', 80) ?: 'name', 'claim_correo' => $t('claim_correo', 80) ?: 'email', 'claim_grupos' => $t('claim_grupos', 80) ?: 'groups',
              'grupos_admin' => $t('grupos_admin', 2000), 'grupos_operador' => $t('grupos_operador', 2000), 'grupos_consulta' => $t('grupos_consulta', 2000),
              'rol_defecto' => isset(Auth::ROLES[$r = (string) $this->input('rol_defecto')]) && $r !== 'admin' ? $r : '',
              'crear_usuarios' => (int) (bool) $this->input('crear_usuarios'), 'dominios' => $t('dominios', 500),
              'cuentas' => json_encode(array_values(array_map('intval', (array) ($_POST['cuentas'] ?? [])))),
              'url_base' => rtrim($t('url_base', 300), '/'), 'proxy' => $t('proxy'), 'habilitado' => (int) (bool) $this->input('habilitado'),
              'actualizado_por' => Auth::usuario()['usuario'] ?? null, 'actualizado_en' => date('Y-m-d H:i:s')];
        if (!str_contains(' ' . $d['scopes'] . ' ', ' openid ')) $d['scopes'] = 'openid ' . $d['scopes'];
        if ($d['emisor'] !== '' && !Sso::urlValida($d['emisor'])) $mal('El emisor debe ser una URL https.');
        if ($d['url_base'] !== '' && !Sso::urlValida($d['url_base'])) $mal('La URL pública de Shikata debe ser https (http solo con localhost, para pruebas).');
        if ($d['proxy'] !== '' && !preg_match('~^(https?://)?[A-Za-z0-9.\-\[\]:]+(:\d+)?/?$~', $d['proxy'])) $mal('Proxy inválido (ej. http://proxy.ejemplo.com:3128).');
        foreach (['claim_usuario', 'claim_nombre', 'claim_correo', 'claim_grupos'] as $k) if ($d[$k] !== '' && !preg_match('/^[A-Za-z0-9_:.\/-]+$/', $d[$k])) $mal("Nombre de claim inválido: {$d[$k]}");
        $secreto = (string) ($_POST['client_secret'] ?? '');
        if ($secreto !== '') $d['client_secret'] = Secreto::cifrar($secreto);
        elseif ($this->input('quitar_secreto')) $d['client_secret'] = null;
        $ca = trim((string) ($_POST['ca_pem'] ?? ''));
        if ($ca !== '' && !str_contains($ca, '-----BEGIN CERTIFICATE-----')) $mal('La CA debe venir en formato PEM (-----BEGIN CERTIFICATE-----).');
        $d['ca_pem'] = $ca;
        $c = array_merge($antes, $d);
        // Para encenderlo, todo tiene que estar completo y el proveedor tiene que contestar
        if ($d['habilitado']) {
            if ($c['emisor'] === '' || $c['client_id'] === '' || $c['url_base'] === '') $mal('Para habilitarlo faltan el emisor, el client ID o la URL pública de Shikata.');
            if (!$c['grupos_admin'] && !$c['grupos_operador'] && !$c['grupos_consulta'] && !$c['rol_defecto']) $mal('Para habilitarlo define qué grupos entran (o un rol por defecto); si no, nadie podría entrar.');
        }
        $this->guardarCa($ca);
        if (DB::val('SELECT 1 FROM sso_config WHERE id = 1')) DB::update('sso_config', 1, $d);
        else DB::insert('sso_config', $d + ['id' => 1]);
        if ($d['habilitado']) {
            try { Sso::probar($c); }
            catch (\Throwable $e) { DB::update('sso_config', 1, ['habilitado' => 0]); $mal('Se guardó pero NO se habilitó: el proveedor no respondió bien (' . $e->getMessage() . ').'); }
        }
        $cambio = (int) $antes['habilitado'] !== $d['habilitado'] ? ($d['habilitado'] ? ' y lo HABILITÓ' : ' y lo deshabilitó') : '';
        Auth::evento('sso_config', 'Guardó la configuración de SSO' . $cambio . ($secreto !== '' ? ' (nuevo client secret)' : ''));
        flash('Configuración de SSO guardada' . ($d['habilitado'] ? '. El botón ya aparece en el login.' : '. Sigue deshabilitado.'));
        $this->redirect('/admin/sso');
    }

    /** Descarga la configuración del proveedor y sus llaves con lo guardado: no inicia sesión ni cambia nada */
    public function probar(): void
    {
        try { $_SESSION['sso_prueba'] = ['ok' => true] + Sso::probar(Sso::config()); }
        catch (\Throwable $e) { $_SESSION['sso_prueba'] = ['ok' => false, 'error' => $e->getMessage()]; }
        $this->redirect('/admin/sso');
    }

    private function guardarCa(string $ca): void
    {
        $dir = BASE_PATH . '/storage/sso'; if (!is_dir($dir)) @mkdir($dir, 0700, true);
        if ($ca === '') { @unlink("$dir/ca.pem"); return; }
        file_put_contents("$dir/ca.pem", $ca . "\n"); @chmod("$dir/ca.pem", 0600);
    }
}
