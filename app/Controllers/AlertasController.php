<?php
namespace App\Controllers;

use App\Core\{Auth, Controller, Cuenta, Database as DB, Secreto};
use App\Services\{Alertas, Barrido};

/** Administración → Alertas de cambios: a dónde avisar (Teams, webhook, correo) y qué cambios */
class AlertasController extends Controller
{
    public function index(): void
    {
        $id = Cuenta::id();
        $this->render('alertas/index', ['titulo' => 'Alertas de cambios',
            'canales' => DB::all('SELECT * FROM alertas_canales WHERE cuenta_id = ? ORDER BY activo DESC, nombre', [$id]),
            'envios' => DB::all('SELECT e.*, c.nombre canal FROM alertas_envios e LEFT JOIN alertas_canales c ON c.id = e.canal_id WHERE e.cuenta_id = ? ORDER BY e.id DESC LIMIT 30', [$id])]);
    }

    public function guardar(): void
    {
        $cuenta = Cuenta::id(); $cid = $this->id();
        $volver = fn($m) => [flash($m, 'error'), $this->redirect('/admin/alertas')];
        $antes = $cid ? DB::one('SELECT * FROM alertas_canales WHERE id = ? AND cuenta_id = ?', [$cid, $cuenta]) : null;
        if ($cid && !$antes) $volver('Ese canal no existe en esta cuenta.');
        $tipo = (string) $this->input('tipo'); if (!isset(Alertas::CANALES[$tipo])) $volver('Escoge el tipo de canal.');
        $nombre = mb_substr((string) $this->input('nombre'), 0, 80) ?: Alertas::CANALES[$tipo][0];
        $tipos = array_values(array_intersect(array_keys(Barrido::TIPOS), (array) ($_POST['tipos'] ?? [])));
        if (!$tipos) $volver('Marca al menos un tipo de cambio.');
        $secreto = (string) $this->input('secreto');   // vacío al editar = se conserva
        $cfg = ['proxy' => mb_substr((string) $this->input('proxy'), 0, 200) ?: null];
        $destino = null;
        if ($tipo === 'correo') {
            $destino = implode(', ', array_filter(array_map('trim', explode(',', (string) $this->input('destino')))));
            foreach (explode(', ', $destino) as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) $volver("Correo inválido: $a");
            $cfg = ['smtp_host' => (string) $this->input('smtp_host'), 'smtp_puerto' => (int) $this->input('smtp_puerto') ?: 587,
                    'smtp_tls' => in_array($t = (string) $this->input('smtp_tls'), ['starttls', 'ssl', 'ninguno'], true) ? $t : 'starttls',
                    'smtp_usuario' => (string) $this->input('smtp_usuario') ?: null, 'remitente' => (string) $this->input('remitente'),
                    'smtp_sin_verificar' => (int) (bool) $this->input('smtp_sin_verificar')];
            if ($cfg['smtp_host'] === '' || !filter_var($cfg['remitente'], FILTER_VALIDATE_EMAIL)) $volver('Falta el servidor SMTP o el remitente es inválido.');
        } elseif ($secreto !== '' && !preg_match('~^https://~i', $secreto)) $volver('La URL del webhook debe empezar con https://');
        elseif ($secreto === '' && !$antes) $volver('Pega la URL del webhook.');
        $d = ['nombre' => $nombre, 'tipo' => $tipo, 'destino' => $destino, 'config' => json_encode($cfg), 'tipos' => json_encode($tipos),
              'apagadas_solo_prod' => (int) (bool) $this->input('apagadas_solo_prod')];
        if ($secreto !== '') $d['secreto'] = Secreto::cifrar($secreto);
        if ($antes) DB::update('alertas_canales', $cid, $d);
        else $cid = DB::insert('alertas_canales', $d + ['cuenta_id' => $cuenta, 'activo' => 1, 'creado_por' => Auth::usuario()['usuario'] ?? null]);
        Auth::evento('alertas', ($antes ? 'editó' : 'creó') . " el canal «{$nombre}» ($tipo)");
        flash("Canal «{$nombre}» guardado. Usa «Probar» para confirmar que llega.");
        $this->redirect('/admin/alertas');
    }

    private function uno(): array
    {
        $c = DB::one('SELECT * FROM alertas_canales WHERE id = ? AND cuenta_id = ?', [$this->id(), Cuenta::id()]);
        if (!$c) { flash('Ese canal no existe en esta cuenta.', 'error'); $this->redirect('/admin/alertas'); }
        return $c;
    }

    public function activar(): void
    {
        $c = $this->uno(); $on = $c['activo'] ? 0 : 1;
        DB::update('alertas_canales', (int) $c['id'], ['activo' => $on]);
        Auth::evento('alertas', ($on ? 'activó' : 'pausó') . " el canal «{$c['nombre']}»");
        flash("«{$c['nombre']}» " . ($on ? 'activo' : 'en pausa') . '.');
        $this->redirect('/admin/alertas');
    }

    public function borrar(): void
    {
        $c = $this->uno();
        DB::run('DELETE FROM alertas_canales WHERE id = ?', [$c['id']]);
        Auth::evento('alertas', "borró el canal «{$c['nombre']}»");
        flash("Canal «{$c['nombre']}» borrado.");
        $this->redirect('/admin/alertas');
    }

    /** Manda un mensaje de prueba con los cambios del último barrido que le tocarían (o uno de ejemplo) */
    public function probar(): void
    {
        $c = $this->uno(); $cuenta = Cuenta::id();
        $ult = (int) DB::val("SELECT MAX(corrida_id) FROM (SELECT corrida_id FROM cambios_vmware WHERE cuenta_id = ? UNION ALL SELECT corrida_id FROM cambios_gcp WHERE cuenta_id = ?)", [$cuenta, $cuenta]);
        $sel = $ult ? Alertas::filtrar($c, Alertas::cambiosDe($cuenta, $ult)) : [];
        $m = Alertas::armar($cuenta, $ult ?: null, $sel);
        $m['titulo'] = '[PRUEBA] ' . ($sel ? $m['titulo'] : 'Shikata: el canal de alertas funciona');
        if (!$sel) { $m['resumen'] = 'El último barrido no tuvo cambios de los tipos que avisa este canal. Así se verá cuando los haya.'; $m['lineas'] = []; }
        try { Alertas::enviar($c, $m); DB::update('alertas_canales', (int) $c['id'], ['ultimo_envio' => date('Y-m-d H:i:s'), 'ultimo_error' => null]); flash("Prueba enviada a «{$c['nombre']}». Revisa que haya llegado."); }
        catch (\Throwable $e) { DB::update('alertas_canales', (int) $c['id'], ['ultimo_error' => mb_substr($e->getMessage(), 0, 300)]); flash('No se pudo enviar: ' . $e->getMessage(), 'error'); }
        Auth::evento('alertas', "probó el canal «{$c['nombre']}»");
        $this->redirect('/admin/alertas');
    }
}
