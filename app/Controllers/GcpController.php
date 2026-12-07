<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB, Secreto};
use App\Services\{GcloudSesion, Gcp, MarcasGcp};

/** Google Cloud: conexiones (alcance + identidad) y la lista de VMs que trae el barrido */
class GcpController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        $fam = (string) $this->input('familia', 'linux');
        $f = ['ambiente' => (string) $this->input('ambiente', ''), 'familia' => $fam === 'todas' ? '' : $fam,
              'estado' => (string) $this->input('estado', ''), 'gke' => (bool) $this->input('gke'), 'ver' => $this->input('ver') === 'desaparecidas' ? 'desaparecidas' : 'vigentes',
              'ssh' => in_array($this->input('ssh'), ['si', 'no'], true) ? $this->input('ssh') : '',
              'clase' => MarcasGcp::valida((string) $this->input('clase')) ? (string) $this->input('clase') : ''];
        $todas = DB::all('SELECT g.*, c.nombre conexion, c.credencial_id conexion_cred, s.hostname s_hostname, s.fqdn s_fqdn, s.so s_so, s.kernel s_kernel, s.ram_mb s_ram, s.swap_mb s_swap, s.uuid s_uuid,
                          s.ultimo_parche s_parche, s.ultima_recoleccion s_recoleccion FROM vm_gcp g JOIN gcp_conexiones c ON c.id = g.conexion_id
                          LEFT JOIN servidores s ON s.id = g.servidor_id WHERE g.cuenta_id = ? AND g.desaparecida_en IS '
                         . ($f['ver'] === 'desaparecidas' ? 'NOT NULL' : 'NULL') . ' ORDER BY g.proyecto, g.nombre', [$id]);
        if (!$f['gke']) $todas = array_values(array_filter($todas, fn($v) => !$v['gke']));
        // Si dos conexiones se traslapan (organización + un proyecto suyo), cada instancia se muestra una vez (la vista más reciente)
        $uno = []; foreach ($todas as $v) if (!isset($uno[$v['instance_id']]) || $v['visto_en'] > $uno[$v['instance_id']]['visto_en']) $uno[$v['instance_id']] = $v;
        $todas = array_values($uno);
        $vista = $this->input('vista') === 'reporte' ? 'reporte' : 'inventario';
        // Clasificación (no administradas / appliances): fuera de la vista normal, de los pendientes y del reporte
        $porClase = array_count_values(array_filter(array_column($todas, 'marca')));
        if ($vista === 'reporte') $f['clase'] = '';
        $todas = array_values(array_filter($todas, fn($v) => (string) $v['marca'] === $f['clase']));
        // Reporte Linux: solo las que ya se escanearon por SSH (datos reales del SO); el resto queda en el inventario
        $linux = array_filter($todas, fn($v) => $v['familia'] === 'linux' && !$v['gke']);
        $escaneo = ['linux' => count($linux), 'ok' => count(array_filter($linux, fn($v) => $v['s_recoleccion'])),
                    'auth' => count(array_filter($linux, fn($v) => !$v['s_recoleccion'] && $v['escaneo_res'] === 'auth')),
                    'red' => count(array_filter($linux, fn($v) => !$v['s_recoleccion'] && in_array($v['escaneo_res'], ['red', 'error', 'fallo'], true))),
                    'sin' => count(array_filter($linux, fn($v) => !$v['s_recoleccion'] && !$v['escaneo_res']))];
        if ($vista === 'reporte') $todas = array_values(array_filter($todas, fn($v) => $v['s_recoleccion'] && $v['familia'] === 'linux'));
        $pasa = fn(array $v, ?string $sin = null) => ($sin === 'ambiente' || $f['ambiente'] === '' || $v['ambiente'] === $f['ambiente'])
            && ($sin === 'familia' || $f['familia'] === '' || $v['familia'] === $f['familia']) && ($sin === 'estado' || $f['estado'] === '' || $v['estado'] === $f['estado'])
            && ($sin === 'ssh' || $f['ssh'] === '' || ($f['ssh'] === 'si') === (bool) $v['s_recoleccion']);
        $conteo = fn(string $k) => array_count_values(array_column(array_filter($todas, fn($v) => $pasa($v, $k)), $k));
        $filas = array_values(array_filter($todas, $pasa));
        if ($this->input('exportar') && $vista === 'reporte') {
            $this->csv('atalaya_gcp_linux_' . date('Ymd_His') . '.csv', Gcp::REPORTE,
                array_map(fn($v) => array_values(Gcp::filaReporte($v)), $filas));
        }
        if ($this->input('exportar')) {
            $this->csv('atalaya_gcp_' . date('Ymd_His') . '.csv', ['Instancia', 'Proyecto', 'Ambiente', 'Zona', 'Estado', 'SO', 'Licencias', 'Familia', 'Tipo de máquina', 'IP privada', 'IPs', 'IP pública', 'GKE', 'Creada', 'Visto', 'Etiquetas', 'ID'],
                array_map(fn($v) => [$v['nombre'], $v['proyecto'], $v['ambiente'], $v['zona'], $v['estado'], Gcp::soLegible($v['so']), $v['so'], $v['familia'], $v['tipo_maquina'], $v['ip_primaria'],
                    implode(' ', json_decode((string) $v['ips'], true) ?: []), $v['ip_publica'], $v['gke'] ? 'sí' : '', $v['creada_en'], $v['visto_en'],
                    implode('; ', array_map(fn($k, $x) => "$k=$x", array_keys($l = json_decode((string) $v['labels'], true) ?: []), $l)), $v['instance_id']], $filas));
        }
        $ambientes = $conteo('ambiente');
        $sshVis = array_filter($todas, fn($v) => $pasa($v, 'ssh'));
        $porSsh = ['si' => count(array_filter($sshVis, fn($v) => $v['s_recoleccion'])), 'no' => count(array_filter($sshVis, fn($v) => !$v['s_recoleccion']))];
        uksort($ambientes, fn($a, $b) => array_search($a, array_keys(Gcp::AMBIENTES)) <=> array_search($b, array_keys(Gcp::AMBIENTES)));
        $this->render('gcp/index', ['titulo' => 'VMs en GCP', 'filas' => $filas, 'f' => $f, 'vista' => $vista, 'escaneo' => $escaneo, 'porSsh' => $porSsh, 'porClase' => $porClase, 'ambientes' => $ambientes, 'familias' => $conteo('familia'), 'estados' => $conteo('estado'),
            'conexiones' => DB::all('SELECT * FROM gcp_conexiones WHERE cuenta_id = ? ORDER BY nombre', [$id]),
            'creds' => DB::all('SELECT id, nombre, usuario, auth FROM credenciales WHERE cuenta_id = ? ORDER BY prioridad, id', [$id]),
            'nGke' => (int) DB::val('SELECT COUNT(*) FROM vm_gcp WHERE cuenta_id = ? AND gke = 1 AND desaparecida_en IS NULL', [$id]),
            'nDesap' => (int) DB::val('SELECT COUNT(*) FROM vm_gcp WHERE cuenta_id = ? AND desaparecida_en IS NOT NULL', [$id])]);
    }

    private function conexion(): array
    {
        $c = DB::one('SELECT * FROM gcp_conexiones WHERE id = ? AND cuenta_id = ?', [(int) ($_POST['id'] ?? $_GET['id'] ?? 0), Cuenta::id()]);
        if (!$c) $this->json(['ok' => false, 'msg' => 'No existe esa conexión en esta cuenta.']);
        return $c;
    }

    /** Estado de la identidad de Google de cada conexión (JSON). ?id=N para una sola. */
    public function sesion(): void
    {
        $w = 'cuenta_id = ?'; $p = [Cuenta::id()];
        if ($id = (int) $this->input('id')) { $w .= ' AND id = ?'; $p[] = $id; }
        $puede = puede('operador');
        soltar_sesion();   // gcloud puede tardar (sin red, hasta su límite): que no frene las demás páginas
        $this->json(['puede' => $puede, 'conexiones' => array_map([GcloudSesion::class, 'estadoRapido'], DB::all("SELECT * FROM gcp_conexiones WHERE $w ORDER BY nombre", $p))]);
    }

    public function sesionIniciar(): void
    {
        $c = $this->conexion();
        soltar_sesion();
        $r = GcloudSesion::iniciar($c);
        Auth::evento('gcp_sesion', "{$c['nombre']}: " . ($r['ok'] ? "inicio de sesión de Google para {$c['cuenta_google']} (liga generada)" : 'no se pudo iniciar sesión: ' . $r['msg']));
        $this->json($r);
    }

    public function sesionCodigo(): void
    {
        $c = $this->conexion();
        soltar_sesion();   // espera hasta ~45 s la respuesta de Google
        $r = GcloudSesion::codigo($c, (string) ($_POST['codigo'] ?? ''));
        Auth::evento('gcp_sesion', "{$c['nombre']}: " . ($r['ok'] ? "sesión de Google iniciada como {$r['cuenta']}" : 'código rechazado: ' . $r['msg']));
        $this->json($r);
    }

    /** Clasificar VMs (no administradas / appliances): se excluyen del escaneo y de los pendientes; el barrido respeta la marca */
    public function marcar(): void
    {
        $clase = (string) $this->input('clase'); $vms = (array) ($_POST['vms'] ?? []);
        if (!MarcasGcp::valida($clase) || !$vms) { flash('Marca al menos una VM y elige la clasificación.', 'error'); $this->redirect('/gcp'); }
        $n = MarcasGcp::marcar(Cuenta::id(), $clase, $vms, mb_substr(trim((string) $this->input('marca_tipo', '')), 0, 60), mb_substr(trim((string) $this->input('marca_nota', '')), 0, 300));
        flash(count($n) . ' VM(s) enviadas a ' . MarcasGcp::CLASES[$clase][1] . '. Ya no se escanean ni cuentan como pendientes; el barrido respeta la clasificación.');
        $this->redirect('/gcp', ['clase' => $clase]);
    }

    public function quitarMarca(): void
    {
        $n = MarcasGcp::quitar(Cuenta::id(), (array) ($_POST['vms'] ?? []));
        flash($n ? count($n) . ' VM(s) regresadas: vuelven al inventario y al escaneo (' . implode(', ', array_slice($n, 0, 5)) . (count($n) > 5 ? '…' : '') . ').' : 'No había VMs clasificadas en lo que marcaste.', $n ? 'ok' : 'error');
        $this->redirect('/gcp');
    }

    /** «Probar conexión» (JSON): pasos sin cambios ni contraseñas */
    public function probar(): void
    {
        $c = $this->conexion();
        soltar_sesion();
        $pasos = Gcp::probar($c);
        Auth::evento('conexion', "gcp {$c['nombre']}: prueba de conexión → " . implode(' · ', array_map(fn($p) => $p['paso'] . ': ' . ($p['ok'] === null ? 'omitido' : ($p['ok'] ? 'ok' : 'falló')), $pasos)));
        $this->json(['ok' => !in_array(false, array_column($pasos, 'ok'), true), 'pasos' => $pasos]);
    }

    public function sesionCancelar(): void { GcloudSesion::cancelar($this->conexion()); $this->json(['ok' => true]); }

    public function editar(): void
    {
        $r = $this->id() ? DB::one('SELECT * FROM gcp_conexiones WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]) : [];
        if ($this->id() && !$r) $this->redirect('/conexiones');
        $tieneLlave = !empty($r['llave_sa']); unset($r['llave_sa']);
        $certs = GcloudSesion::describir($r['ca_pem'] ?? null);
        // Sugerencia de alcance: las organizaciones que ve la identidad de ESTA conexión (si ya tiene sesión)
        $orgs = [];
        // Solo si la sesión sirve (sin red gcloud se tarda hasta su límite) y sin frenar las demás páginas
        if ($r && ($g = Gcp::gcloud()) && GcloudSesion::estadoRapido($r + ['llave_sa' => DB::val('SELECT llave_sa FROM gcp_conexiones WHERE id = ?', [$r['id']])])['valida']) {
            soltar_sesion();
            [$env, $limpiar, $err] = GcloudSesion::abrir($r + ['llave_sa' => DB::val('SELECT llave_sa FROM gcp_conexiones WHERE id = ?', [$r['id']])]);
            if (!$err) {
                $o = shell_exec(GcloudSesion::prefijo($env) . 'timeout 10 ' . escapeshellarg($g) . " organizations list --format='value(name,displayName)' 2>/dev/null");
                foreach (preg_split('/\r?\n/', trim((string) $o)) as $l) if (preg_match('/^(?:organizations\/)?(\d+)\s+(.+)$/', trim($l), $m)) $orgs['organizations/' . $m[1]] = $m[2];
            }
            $limpiar();
        }
        $this->render('gcp/form', ['titulo' => ($this->id() ? 'Editar' : 'Nueva') . ' conexión a Google Cloud', 'r' => $r,
            'creds' => DB::all('SELECT id, nombre, usuario, auth, activo FROM credenciales WHERE cuenta_id = ? ORDER BY prioridad, id', [Cuenta::id()]), 'tieneLlave' => $tieneLlave, 'certs' => $certs, 'caSistema' => GcloudSesion::ca(), 'orgs' => $orgs, 'gcloud' => Gcp::gcloud()]);
    }

    public function guardar(): void
    {
        $cta = Cuenta::id(); $id = $this->id();
        if ($id && !DB::val('SELECT 1 FROM gcp_conexiones WHERE id = ? AND cuenta_id = ?', [$id, $cta])) $this->redirect('/conexiones');
        $d = ['nombre' => mb_substr(trim((string) $this->input('nombre', '')), 0, 60), 'alcance' => trim((string) $this->input('alcance', '')),
              'auth' => $this->input('auth') === 'service_account' ? 'service_account' : 'gcloud', 'activo' => $this->input('activo') ? 1 : 0,
              'cuenta_google' => strtolower(trim((string) $this->input('cuenta_google', ''))) ?: null,
              'credencial_id' => DB::val('SELECT id FROM credenciales WHERE id = ? AND cuenta_id = ?', [(int) $this->input('credencial_id'), $cta]) ?: null,
              'escanear' => json_encode(array_values(array_intersect(array_keys(Gcp::AMBIENTES), (array) ($_POST['escanear'] ?? []))))];
        $volver = fn(string $m) => [flash($m, 'error'), $this->redirect('/conexiones/gcp/editar', ['id' => $id])];
        if ($d['nombre'] === '') $volver('Falta el nombre.');
        if (!Gcp::alcanceValido($d['alcance'])) $volver('El alcance debe ser organizations/NÚMERO, folders/NÚMERO o projects/ID-DEL-PROYECTO.');
        if ($d['auth'] === 'gcloud' && !filter_var((string) $d['cuenta_google'], FILTER_VALIDATE_EMAIL)) $volver('Falta la cuenta de Google (correo) con la que se va a conectar.');
        if ($id && $d['auth'] === 'gcloud' && strcasecmp((string) DB::val('SELECT cuenta_google FROM gcp_conexiones WHERE id = ?', [$id]), (string) $d['cuenta_google']) !== 0)
            GcloudSesion::borrar(['id' => $id]);   // cambió la cuenta: la sesión anterior ya no aplica
        if ($otra = DB::val('SELECT nombre FROM gcp_conexiones WHERE cuenta_id = ? AND alcance = ? AND id <> ?', [$cta, $d['alcance'], (int) $id])) $volver("Ese alcance ya lo tiene la conexión «{$otra}»: se duplicarían las VMs.");
        $json = (string) ($_POST['llave_sa'] ?? '');
        if (!empty($_FILES['llave_archivo']['tmp_name']) && is_uploaded_file($_FILES['llave_archivo']['tmp_name']) && $_FILES['llave_archivo']['size'] < 20000)
            $json = (string) file_get_contents($_FILES['llave_archivo']['tmp_name']);
        if (trim($json) !== '') {
            $k = json_decode($json, true);
            if (($k['type'] ?? '') !== 'service_account' || empty($k['private_key']) || empty($k['client_email'])) $volver('Eso no parece la llave JSON de una service account (faltan type/client_email/private_key).');
            $d['llave_sa'] = Secreto::cifrar($json);
        } elseif ($this->input('quitar_llave')) $d['llave_sa'] = null;
        // Certificado de la red (CA de un proxy con inspección SSL): se suma a los del sistema
        $ca = (string) ($_POST['ca_texto'] ?? '');
        if (!empty($_FILES['ca_archivo']['tmp_name']) && is_uploaded_file($_FILES['ca_archivo']['tmp_name']) && $_FILES['ca_archivo']['size'] < 200000)
            $ca = (string) file_get_contents($_FILES['ca_archivo']['tmp_name']);
        if (trim($ca) !== '') {
            [$pem, $desc, $err] = GcloudSesion::leerCertificados($ca);
            if ($err) $volver($err);
            $d['ca_pem'] = $pem;
        } elseif ($this->input('quitar_ca')) $d['ca_pem'] = null;
        if ($id) DB::update('gcp_conexiones', $id, $d); else $id = DB::insert('gcp_conexiones', $d + ['cuenta_id' => $cta]);
        $f = DB::one('SELECT auth, llave_sa FROM gcp_conexiones WHERE id = ?', [$id]);
        if ($f['auth'] === 'service_account' && !$f['llave_sa']) flash('Ojo: la conexión es por service account y aún no tiene la llave JSON.', 'info');
        if (array_key_exists('ca_pem', $d)) Auth::evento('conexion', "gcp {$d['nombre']}: " . ($d['ca_pem'] ? 'certificado de red cargado: ' . implode('; ', GcloudSesion::describir($d['ca_pem'])) : 'certificado de red quitado'));
        Auth::evento('conexion', "gcp {$d['nombre']} ({$d['alcance']}) guardado (sin secretos); escaneo " . ($d['credencial_id'] ? "con credencial #{$d['credencial_id']} en " . implode(',', json_decode($d['escanear'], true)) : 'apagado'));
        if ($d['auth'] === 'gcloud' && !GcloudSesion::estado(['id' => $id] + $d)['valida']) {
            flash("Guardado. Falta iniciar sesión con {$d['cuenta_google']}: usa el botón «Iniciar sesión».", 'info');
            $this->redirect('/conexiones/gcp/editar', ['id' => $id]);
        }
        flash('Guardado. Usa «Barrer ahora» para traer la lista de VMs.');
        $this->redirect('/conexiones');
    }

    public function borrar(): void
    {
        $c = DB::one('SELECT id, nombre FROM gcp_conexiones WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        if ($c) { GcloudSesion::borrar($c); DB::run('DELETE FROM vm_gcp WHERE conexion_id = ?', [$c['id']]); DB::run('DELETE FROM gcp_conexiones WHERE id = ?', [$c['id']]); Auth::evento('conexion', "gcp {$c['nombre']} borrado"); flash("Se borró la conexión {$c['nombre']} y sus VMs de GCP."); }
        $this->redirect('/conexiones');
    }
}
