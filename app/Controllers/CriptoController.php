<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Database as DB, Pq};
use App\Services\{Firmas, Respaldos};

/** Criptografía postcuántica: respaldos cifrados híbridos, llaves de destinatario y firma de reportes */
class CriptoController extends Controller
{
    public function index(): void
    {
        $k = Firmas::publicas();
        $this->render('cripto/index', ['titulo' => 'Respaldos cifrados y firmas', 'sop' => Pq::soporte(), 'dest' => Respaldos::destinatarios(false),
            'resp' => DB::all('SELECT * FROM respaldos ORDER BY id DESC'), 'dir' => Respaldos::dir(), 'conservar' => Respaldos::conservar(), 'llaves' => $k,
            'nFirmas' => (int) DB::val('SELECT COUNT(*) FROM firmas'), 'ultFirmas' => DB::all('SELECT id, archivo, usuario, fecha, firma_mldsa IS NOT NULL pq FROM firmas ORDER BY id DESC LIMIT 10')]);
    }

    /** Alta de destinatario: genera el par y entrega la llave privada UNA sola vez (no se guarda) */
    public function nuevaLlave(): void
    {
        $nombre = trim((string) $this->input('nombre'));
        $frase = (string) ($_POST['frase'] ?? '');
        if ($nombre === '' || mb_strlen($nombre) > 80) { flash('Ponle un nombre a la llave (quién la guarda).', 'error'); $this->redirect('/admin/cripto'); }
        if ($frase !== '' && mb_strlen($frase) < 12) { flash('La frase de paso debe tener al menos 12 caracteres (o déjala vacía).', 'error'); $this->redirect('/admin/cripto'); }
        $p = Pq::nuevoDestinatario($nombre, $frase);
        DB::insert('pq_destinatarios', $p['publica'] + ['protegida' => $frase !== '' ? 1 : 0, 'creado_por' => Auth::usuario()['usuario'] ?? null]);
        Auth::evento('pq_llave_alta', "$nombre {$p['publica']['huella']} ({$p['publica']['alg']})");
        $arch = 'shikata_' . trim(preg_replace('/[^a-z0-9]+/', '_', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT', $nombre))), '_') . '_' . str_replace(':', '', substr($p['publica']['huella'], 0, 9)) . '.shkkey';
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $arch . '"');
        header('Cache-Control: no-store');
        echo $p['privada'];
        exit;
    }

    public function activarLlave(): void
    {
        $d = DB::one('SELECT * FROM pq_destinatarios WHERE id = ?', [$this->id()]);
        if (!$d) $this->redirect('/admin/cripto');
        $on = $d['activo'] ? 0 : 1;
        if (!$on && (int) DB::val('SELECT COUNT(*) FROM pq_destinatarios WHERE activo = 1') <= 1 && DB::val('SELECT COUNT(*) FROM respaldos'))
            flash('Es la única llave activa: los siguientes respaldos no tendrían a quién cifrarse. Da de alta otra antes.', 'error');
        else { DB::run('UPDATE pq_destinatarios SET activo = ? WHERE id = ?', [$on, $d['id']]); Auth::evento('pq_llave_' . ($on ? 'activada' : 'pausada'), "{$d['nombre']} {$d['huella']}");
               flash($on ? 'Llave activa: los siguientes respaldos se cifran también para ella.' : 'Llave pausada: los siguientes respaldos ya no se cifran para ella (los anteriores sí los abre).', 'ok'); }
        $this->redirect('/admin/cripto');
    }

    public function respaldar(): void
    {
        try { $r = Respaldos::crear(); Auth::evento('respaldo_cifrado', $r['archivo']); flash("Respaldo listo: {$r['archivo']} (" . Respaldos::tam((int) $r['bytes']) . ", {$r['alg']}).", 'ok'); }
        catch (\RuntimeException $e) { flash($e->getMessage(), 'error'); }
        $this->redirect('/admin/cripto');
    }

    public function descargar(): void
    {
        $r = DB::one('SELECT * FROM respaldos WHERE id = ?', [$this->id()]);
        if (!$r || !is_file(Respaldos::ruta($r))) { flash('Ese respaldo ya no existe.', 'error'); $this->redirect('/admin/cripto'); }
        Auth::evento('respaldo_descargado', $r['archivo']);
        soltar_sesion();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($r['archivo']) . '"');
        header('Content-Length: ' . filesize(Respaldos::ruta($r)));
        readfile(Respaldos::ruta($r)); exit;
    }

    public function borrar(): void
    {
        $r = DB::one('SELECT * FROM respaldos WHERE id = ?', [$this->id()]);
        if ($r) { @unlink(Respaldos::ruta($r)); DB::run('DELETE FROM respaldos WHERE id = ?', [$r['id']]); Auth::evento('respaldo_borrado', $r['archivo']); flash('Respaldo borrado.', 'ok'); }
        $this->redirect('/admin/cripto');
    }

    /** Llaves públicas de firma (para verificar fuera de Shikata) */
    public function llavesFirma(): void
    {
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="shikata_llaves_firma.json"');
        echo json_encode(Firmas::publicas(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES); exit;
    }

    // ------------------------------------------------------------------ verificar documento (cualquier usuario)

    public function verificar(): void
    {
        $res = null;
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $f = $_FILES['archivo'] ?? null;
            if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) flash('Escoge el archivo a verificar.', 'error');
            else { $res = Firmas::verificar($f['tmp_name']) + ['nombre' => (string) $f['name']]; @unlink($f['tmp_name']);
                   Auth::evento('firma_verificada', $res['nombre'] . ' → ' . ($res['res']['valida'] ?? false ? 'auténtico' : 'sin firma válida')); }
        }
        $this->render('cripto/verificar', ['titulo' => 'Verificar documento', 'res' => $res, 'llaves' => Firmas::publicas()]);
    }

    public function paqueteFirma(): void
    {
        $f = DB::one('SELECT * FROM firmas WHERE id = ?', [$this->id()]);
        if (!$f) { flash('Esa firma no existe.', 'error'); $this->redirect('/verificar'); }
        header('Content-Type: application/json');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) $f['archivo']) . '.firma.json"');
        echo json_encode(Firmas::paquete($f), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE); exit;
    }
}
