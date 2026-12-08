<?php
namespace App\Services;

use App\Core\{Cuenta, Database as DB};

/** Dice cuál es el siguiente paso para dejar lista la cuenta activa, y detecta errores típicos de configuración. */
class Asistente
{
    /** @return array{paso:int,total:int,titulo:string,texto:string,url:?string,boton:?string,tipo:string}|null */
    public static function siguiente(): ?array
    {
        $total = 6;
        $p = fn($n, $t, $x, $u = null, $b = null, $tipo = 'info') => ['paso' => $n, 'total' => $total, 'titulo' => $t, 'texto' => $x, 'url' => $u, 'boton' => $b, 'tipo' => $tipo];
        $cta = Cuenta::actual();
        if (!$cta) return puede('admin')
            ? $p(1, 'Crea tu primera cuenta', 'Una cuenta es un cliente o proyecto. Todo lo demás (vCenters, credenciales, servidores) vive dentro de ella.', '/admin/cuentas/editar', 'Crear cuenta')
            : $p(1, 'Sin cuentas asignadas', 'Pide a un administrador que te asigne una cuenta.');
        $id = (int) $cta['id'];
        $vcs = DB::all('SELECT * FROM vcenters WHERE cuenta_id = ? AND activo = 1', [$id]);
        if (!$vcs) return $p(2, 'Agrega tu vCenter', 'De ahí sale la lista de VMs con sus IPs. Si el vCenter solo se alcanza por un jump, primero agrega el bastión en Conexiones.', '/conexiones/editar?tipo=vcenter', 'Agregar vCenter');
        foreach ($vcs as $v) {
            if ($v['ultimo_error'] && preg_match('/timed out|timeout|No route|unreachable|Connection refused/i', $v['ultimo_error']))
                return $v['bastion_id']
                    ? $p(2, "No se llega al vCenter «{$v['nombre']}»", 'Ni pasando por el bastión. Revisa que el host del vCenter sea correcto y que el bastión sí lo alcance (puerto 443).', "/conexiones/editar?tipo=vcenter&id={$v['id']}", 'Revisar vCenter', 'warning')
                    : $p(2, "No se llega al vCenter «{$v['nombre']}»", 'Está configurado para conectarse directo. Si solo se alcanza por un jump, edítalo y elige el bastión.', "/conexiones/editar?tipo=vcenter&id={$v['id']}", 'Elegir bastión', 'warning');
            if ($v['ultimo_error']) return $p(2, "El vCenter «{$v['nombre']}» dio error", mb_substr($v['ultimo_error'], 0, 200), "/conexiones/editar?tipo=vcenter&id={$v['id']}", 'Revisar', 'warning');
        }
        if (!DB::val('SELECT 1 FROM vm_vmware WHERE cuenta_id = ? LIMIT 1', [$id]))
            return $p(3, 'Haz el primer barrido de VMware', 'Shikata lee del vCenter todas las VMs: power, DNS, IPs, datacenter, SO y UUID. Solo lectura, tarda menos de un minuto.', '/corridas', 'Ir a barrer');
        $creds = DB::all('SELECT * FROM credenciales WHERE cuenta_id = ? AND activo = 1', [$id]);
        if (!$creds) return $p(4, 'Agrega una credencial SSH', 'El usuario con el que Shikata entrará a cada Linux: contraseña, o llave privada (+ passphrase). Si el vCenter usa bastión, la credencial casi seguro también.', '/conexiones/editar?tipo=credencial', 'Agregar credencial');
        $conBast = (bool) array_filter($vcs, fn($v) => $v['bastion_id']);
        foreach ($creds as $c) {
            if ($c['auth'] === 'llave' && !$c['llave']) return $p(4, "A «{$c['nombre']}» le falta la llave", 'Es por llave pero no tiene llave cargada.', "/conexiones/editar?tipo=credencial&id={$c['id']}", 'Cargar llave', 'warning');
            if ($c['auth'] === 'password' && !$c['secreto']) return $p(4, "A «{$c['nombre']}» le falta la contraseña", 'Es por contraseña pero no tiene contraseña guardada.', "/conexiones/editar?tipo=credencial&id={$c['id']}", 'Poner contraseña', 'warning');
            if ($conBast && !$c['bastion_id']) return $p(4, "«{$c['nombre']}» no usa bastión", 'Tu vCenter va por bastión y esta credencial va directo: si los servidores tampoco se ven desde aquí, todos saldrán «sin red».', "/conexiones/editar?tipo=credencial&id={$c['id']}", 'Elegir bastión', 'warning');
        }
        if ($e = Recoleccion::disponible()) return $p(5, 'Falta instalar Ansible en el servidor de Shikata', 'Lo hace quien administra Shikata: sudo apt install python3-venv y luego bin/instalar_ansible.sh.', '/ayuda#instalar', 'Ver cómo', 'warning');
        if (!DB::val('SELECT 1 FROM servidores WHERE cuenta_id = ? LIMIT 1', [$id]))
            return $p(5, 'Recolecta los datos del sistema operativo', 'Shikata entra a cada VM Linux encendida (probando cada IP con el usuario que elijas) y arma el inventario por UUID. Te sugerimos empezar con pocas VMs desde «Sin acceso».', '/sin-acceso', 'Elegir VMs');
        $pend = count(Recoleccion::candidatas($id)) - (int) DB::val('SELECT COUNT(DISTINCT vm_id) FROM servidores WHERE cuenta_id = ? AND vm_id IS NOT NULL', [$id]);
        if ($pend > 0) return $p(6, "$pend VMs Linux aún sin inventario", 'Revisa por qué no entró (sin red o credencial rechazada) y reintenta.', '/sin-acceso', 'Ver sin acceso');
        return null;
    }
}
