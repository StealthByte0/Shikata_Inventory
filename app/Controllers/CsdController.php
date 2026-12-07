<?php
namespace App\Controllers;

use App\Core\Auth;
use App\Core\Controller;
use App\Core\Database as DB;
use App\Core\Cuenta;
use App\Services\{CatalogoCsd, Csd, Estandar};

class CsdController extends Controller
{
    /** El catálogo es el del estándar escogido en Cumplimiento (los CIS con OpenSCAP no tienen catálogo Excel) */
    private function est(): array
    {
        $e = Csd::usar(Estandar::actual(Cuenta::id()));
        if ($e['motor'] !== 'playbook') { flash("{$e['nombre']} se evalúa con OpenSCAP: no tiene catálogo Excel. Escoge un CSD importado.", 'info'); $this->redirect('/csd/estandares'); }
        return $e;
    }

    /** Catálogo CSD: resumen por plataforma y controles de la elegida */
    public function catalogo(): void { $this->catalogoCon(null); }

    private function catalogoCon(?array $validacion): void
    {
        $est = $this->est();
        $resumen = CatalogoCsd::resumen();
        $plataformas = array_values(array_unique(array_column($resumen, 'os')));
        $os = (string) $this->input('os', '');
        if (!in_array($os, $plataformas, true)) $os = in_array('RHEL9', $plataformas, true) ? 'RHEL9' : ($plataformas[0] ?? '');
        $tipo = (string) $this->input('tipo', '');
        $cond = ['estandar_id = ?', 'os = ?']; $p = [$est['id'], $os];
        if (isset(CatalogoCsd::TIPOS[$tipo])) { $cond[] = 'tipo = ?'; $p[] = $tipo; }
        $controles = $os ? DB::all('SELECT id, section_id, tipo, heading, parametro, recomendado, acordado, cis_id, version FROM csd_catalogo WHERE '
                                   . implode(' AND ', $cond) . ' ORDER BY section_id', $p) : [];
        if ($this->input('exportar')) {
            $todo = DB::all('SELECT ' . implode(',', CatalogoCsd::CAMPOS) . ', version FROM csd_catalogo WHERE ' . implode(' AND ', $cond) . ' ORDER BY section_id', $p);
            $this->csv("catalogo_csd_{$os}.csv", [...CatalogoCsd::CAMPOS, 'version'], $todo);
        }
        $this->render('csd/catalogo', ['titulo' => 'Catálogo · ' . $est['nombre'], 'est' => $est, 'resumen' => $resumen, 'os' => $os,
            'tipo' => $tipo, 'controles' => $controles, 'validacion' => $validacion]);
    }

    /** Ficha completa de un control */
    public function control(): void
    {
        $est = $this->est();
        $c = DB::one('SELECT * FROM csd_catalogo WHERE id = ? AND estandar_id = ?', [$this->id(), $est['id']]);
        if (!$c) { flash('Ese control ya no existe en el catálogo', 'error'); $this->redirect('csd/catalogo'); }
        $vecinos = DB::one('SELECT (SELECT id FROM csd_catalogo WHERE estandar_id = :e AND os = :o AND version = :v AND section_id < :s ORDER BY section_id DESC LIMIT 1) ant,
                                   (SELECT id FROM csd_catalogo WHERE estandar_id = :e AND os = :o AND version = :v AND section_id > :s ORDER BY section_id LIMIT 1) sig',
                           ['e' => $est['id'], 'o' => $c['os'], 'v' => $c['version'], 's' => $c['section_id']]);
        $this->render('csd/control', ['titulo' => $c['section_id'] . ' · ' . $c['os'], 'c' => $c, 'vecinos' => $vecinos]);
    }

    /** Paso 1 (admin): valida el archivo sin cargarlo y muestra el informe */
    public function validar(): void
    {
        $this->est();
        $f = $_FILES['archivo'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK) {
            $err = ($f['error'] ?? 0) === UPLOAD_ERR_INI_SIZE ? 'El archivo es más grande de lo que permite PHP (upload_max_filesize).' : 'No se recibió ningún archivo.';
            flash($err, 'error'); $this->redirect('csd/catalogo');
        }
        $v = CatalogoCsd::validar($f['tmp_name'], (string) $f['name']);
        Auth::evento('csd_catalogo_validado', $v['nombre'] . ': ' . ($v['ok'] ? "OK, {$v['total']} controles" : 'con errores'));
        $_GET['os'] = $v['ok'] ? $v['os'] : ($_POST['os'] ?? '');
        $this->catalogoCon($v);
    }

    /** Paso 2 (admin): carga lo que ya se validó */
    public function subir(): void
    {
        $this->est();
        try {
            [$os, $version, $n, $antes] = CatalogoCsd::cargarValidado((string) $this->input('token'));
        } catch (\Throwable $t) {
            flash('No se cargó el catálogo: ' . $t->getMessage(), 'error'); $this->redirect('csd/catalogo');
        }
        Auth::evento('csd_catalogo_cargado', "$os $version: $n controles (antes $antes)");
        flash("Catálogo $os $version cargado: $n controles" . ($antes ? " (reemplazó $antes anteriores)" : ' (plataforma nueva)'));
        // Los umbrales del playbook salen del «Agreed to Value»: se recalculan con el catálogo nuevo
        $cambios = \App\Services\Csd::sincronizarParametros();
        if ($cambios) flash('Umbrales del CSD que cambiaron con este catálogo: ' . implode('; ', array_map(fn($c) => "RHEL{$c[0]} {$c[1]}: {$c[2]} → {$c[3]}", $cambios))
            . '. Las próximas mediciones ya los usan; para las anteriores vuelve a medir (Cumplimiento CSD).', 'info');
        $this->redirect('csd/catalogo', ['os' => $os]);
    }

    /** Admin: elimina una plataforma completa. Pide escribir el nombre de la plataforma para confirmar. */
    public function eliminar(): void
    {
        $est = $this->est();
        $os = (string) $this->input('os');
        $existe = (int) DB::val('SELECT COUNT(*) FROM csd_catalogo WHERE estandar_id = ? AND os = ?', [$est['id'], $os]);
        if (!$existe) { flash("La plataforma $os no está en el catálogo", 'error'); $this->redirect('csd/catalogo'); }
        if ((string) $this->input('confirmar') !== $os) {
            flash("No se eliminó: para confirmar hay que escribir exactamente «{$os}».", 'error'); $this->redirect('csd/catalogo', ['os' => $os]);
        }
        $ver = (string) DB::val('SELECT version FROM csd_catalogo WHERE estandar_id = ? AND os = ? LIMIT 1', [$est['id'], $os]);
        $n = CatalogoCsd::eliminar($os);
        Auth::evento('csd_catalogo_eliminado', "$os $ver: $n controles");
        flash("Se eliminó $os ($ver) del catálogo: $n controles. Puedes volver a cargarla cuando quieras.");
        $this->redirect('csd/catalogo');
    }
}
