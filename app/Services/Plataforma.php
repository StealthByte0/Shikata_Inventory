<?php
namespace App\Services;

/**
 * En qué corre un servidor, deducido de lo que reporta el propio SO (/sys/class/dmi/id/sys_vendor y product_name,
 * legibles sin root) y de si vino del barrido de VMware.
 */
class Plataforma
{
    /** plataforma => [ícono, color] */
    public const TIPOS = ['VMware' => ['hdd-stack', 'primary'], 'Físico' => ['pc-display', 'warning'], 'GCP' => ['google', 'info'],
                          'Otra virtual' => ['boxes', 'secondary'], 'Sin dato' => ['question-circle', 'light']];

    public static function de(?int $vmId, ?string $fabricante, ?string $modelo): string
    {
        if ($vmId) return 'VMware';
        $f = strtolower(trim($fabricante . ' ' . $modelo));
        if ($f === '') return 'Sin dato';
        if (str_contains($f, 'google')) return 'GCP';
        if (str_contains($f, 'vmware')) return 'VMware';
        if (preg_match('/qemu|kvm|microsoft|hyper-v|virtual machine|amazon|ec2|xen|openstack|ovirt|red hat|rhev|nutanix|ahv|bochs|innotek|virtualbox|parallels|alibaba|oracle cloud/', $f)) return 'Otra virtual';
        return 'Físico';
    }

    /** Sitio efectivo: el datacenter de VMware manda; si no, el capturado (equipo por IP o edición manual); GCP sin sitio = «GCP» */
    public static function sitio(?string $datacenter, ?string $sitio, string $plataforma): ?string
    {
        $s = trim((string) $datacenter) ?: trim((string) $sitio);
        return $s !== '' ? $s : ($plataforma === 'GCP' ? 'GCP' : null);
    }

    public static function badge(string $p): string
    {
        [$ico, $color] = self::TIPOS[$p] ?? ['question-circle', 'light'];
        return '<span class="badge text-bg-' . $color . ($color === 'light' ? ' border' : '') . ' fw-normal"><i class="bi bi-' . $ico . ' me-1"></i>' . e($p) . '</span>';
    }
}
