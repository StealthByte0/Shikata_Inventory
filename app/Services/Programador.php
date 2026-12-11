<?php
namespace App\Services;

use App\Core\{Auth, Database as DB};

/**
 * Programaciones: corridas que Shikata lanza sola según un horario tipo cron.
 * bin/programador.php corre cada minuto (crontab del usuario que corre la app) y llama a tick().
 * Solo se programan tareas de LECTURA; producción queda fuera salvo que quien programa lo autorice explícitamente.
 */
class Programador
{
    /** tipo => [nombre, icono, descripción, ¿usa servidores?] */
    public const TIPOS = [
        'completo' => ['Inventario completo', 'arrow-repeat', 'Barre VMware y GCP y recolecta el SO de todos los servidores: el inventario se mantiene al día.', false],
        'barrido'  => ['Barrido de cambios (VMware + GCP)', 'binoculars', 'Solo consulta VMware y Google Cloud, sin entrar a los servidores (1–2 min): detecta VMs nuevas, borradas, renombradas, apagadas/encendidas y cambios de CPU, RAM, IP o ubicación. Ideal cada 1–2 horas.', false],
        'sal'      => ['Healthcheck', 'heart-pulse', 'CPU, memoria, discos, montajes, hora, servicios y clusters.', true],
        'dsc'      => ['Descubrimiento de software', 'radar', 'Qué corre en cada servidor (bases de datos, middleware, agentes).', true],
        'dep'      => ['Dependencias de aplicaciones', 'diagram-2', 'Fotos de las conexiones entre servidores (quién consume qué y por qué puerto). Programada varias veces al día, el mapa sale más completo.', true],
        'csd'      => ['Medición de cumplimiento', 'shield-check', 'Mide el estándar de seguridad configurado (solo lectura).', true],
        'acc'      => ['Auditoría de cuentas y sudo', 'person-lock', 'Cuentas, vencimientos y reglas de sudo de cada servidor.', true],
        'cve'      => ['Escaneo de CVE', 'bug', 'Paquetes instalados contra las fuentes de vulnerabilidades.', true],
        'respaldo' => ['Respaldo cifrado', 'safe', 'Base de datos, llaves y configuración de Shikata, cifrados híbrido postcuántico (ML-KEM-768 + X25519).', false],
        'pqc'      => ['Preparación postcuántica', 'shield-lock', 'Qué servidores ofrecen SSH híbrido postcuántico y cuáles algoritmos débiles (sin iniciar sesión).', true],
    ];

    /** Plantillas rápidas del formulario: etiqueta => cron */
    public const PLANTILLAS = [
        'Cada día a las 07:00' => '0 7 * * *',
        'Lunes a viernes 07:00' => '0 7 * * 1-5',
        'Cada lunes a las 06:00' => '0 6 * * 1',
        'Cada domingo a las 02:00' => '0 2 * * 0',
        'Día 1 de cada mes 03:00' => '0 3 1 * *',
        'Cada 6 horas' => '0 */6 * * *',
        'Cada 2 horas' => '5 */2 * * *',
    ];

    public const ESPERA_MAX_H = 6;   // si hay otra corrida, se reintenta cada minuto durante este tiempo

    private const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];
    private const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    // ------------------------------------------------------------------ cron

    /** Expande un campo cron a la lista de valores permitidos. Acepta * , - / (y 7 = domingo). */
    private static function campo(string $f, int $min, int $max, string $nombre): array
    {
        $v = [];
        foreach (explode(',', $f) as $parte) {
            if (!preg_match('#^(\*|(\d+)(?:-(\d+))?)(?:/(\d+))?$#', $parte, $m)) throw new \InvalidArgumentException("El campo «{$nombre}» no se entiende: «{$parte}»");
            $paso = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : 1;
            if ($paso < 1) throw new \InvalidArgumentException("Paso inválido en «{$nombre}»");
            if ($m[1] === '*') { $a = $min; $b = $max; }
            else { $a = (int) $m[2]; $b = isset($m[3]) && $m[3] !== '' ? (int) $m[3] : ($paso > 1 ? $max : $a); }
            if ($a < $min || $b > $max || $a > $b) throw new \InvalidArgumentException("«{$parte}» está fuera de rango en «{$nombre}» ({$min}–{$max})");
            for ($i = $a; $i <= $b; $i += $paso) $v[$i] = true;
        }
        if ($nombre === 'día de la semana' && isset($v[7])) { $v[0] = true; unset($v[7]); }   // 7 también es domingo
        return $v;
    }

    /** Valida y descompone «m h dom mes dow» */
    public static function parsear(string $cron): array
    {
        $p = preg_split('/\s+/', trim($cron));
        if (count($p) !== 5) throw new \InvalidArgumentException('El horario lleva 5 campos: minuto hora día-del-mes mes día-de-la-semana');
        return ['min' => self::campo($p[0], 0, 59, 'minuto'), 'hora' => self::campo($p[1], 0, 23, 'hora'), 'dom' => self::campo($p[2], 1, 31, 'día del mes'),
                'mes' => self::campo($p[3], 1, 12, 'mes'), 'dow' => self::campo($p[4], 0, 7, 'día de la semana'), 'domEstrella' => $p[2] === '*', 'dowEstrella' => $p[4] === '*'];
    }

    /** Siguiente minuto (después de $desde) que cumple el horario, o null si no hay en 2 años */
    public static function siguiente(string $cron, ?\DateTimeImmutable $desde = null): ?\DateTimeImmutable
    {
        $c = self::parsear($cron);
        $d = $desde ?? new \DateTimeImmutable();
        $t = $d->setTime((int) $d->format('G'), (int) $d->format('i'))->modify('+1 minute');
        $limite = $t->modify('+2 years');
        while ($t < $limite) {
            $dom = isset($c['dom'][(int) $t->format('j')]); $dow = isset($c['dow'][(int) $t->format('w')]);
            // Como cron: si se dan día del mes Y día de la semana, basta con que cumpla uno
            $diaOk = $c['domEstrella'] && $c['dowEstrella'] ? true : ($c['domEstrella'] ? $dow : ($c['dowEstrella'] ? $dom : ($dom || $dow)));
            if (!isset($c['mes'][(int) $t->format('n')]) || !$diaOk) { $t = $t->modify('+1 day')->setTime(0, 0); continue; }
            if (!isset($c['hora'][(int) $t->format('G')])) { $t = $t->setTime((int) $t->format('G'), 0)->modify('+1 hour'); continue; }
            if (!isset($c['min'][(int) $t->format('i')])) { $t = $t->modify('+1 minute'); continue; }
            return $t;
        }
        return null;
    }

    /** Las próximas n ejecuciones (para que quien programa vea qué entendió Shikata) */
    public static function proximas(string $cron, int $n = 5): array
    {
        $r = []; $t = new \DateTimeImmutable();
        while (count($r) < $n && ($t = self::siguiente($cron, $t))) $r[] = $t->format('Y-m-d H:i');
        return $r;
    }

    /** El horario en palabras (lo más común; si no, el cron tal cual) */
    public static function describir(string $cron): string
    {
        $p = preg_split('/\s+/', trim($cron));
        if (count($p) !== 5) return $cron;
        [$mi, $h, $dom, $mes, $dow] = $p;
        $hora = ctype_digit($mi) && ctype_digit($h) ? sprintf('%02d:%02d', $h, $mi) : null;
        if ($hora && $dom === '*' && $mes === '*') {
            if ($dow === '*') return "Cada día a las $hora";
            if ($dow === '1-5') return "Lunes a viernes a las $hora";
            if (preg_match('/^[0-7](,[0-7])*$/', $dow)) return 'Cada ' . implode(', ', array_unique(array_map(fn($d) => self::DIAS[(int) $d % 7], explode(',', $dow)))) . " a las $hora";
        }
        if ($hora && ctype_digit($dom) && $mes === '*' && $dow === '*') return "Día $dom de cada mes a las $hora";
        if ($hora && ctype_digit($dom) && ctype_digit($mes) && $dow === '*') return "Cada $dom de " . (self::MESES[(int) $mes] ?? $mes) . " a las $hora";
        if (ctype_digit($mi) && preg_match('#^\*/(\d+)$#', $h, $m) && $dom === '*' && $mes === '*' && $dow === '*') return "Cada {$m[1]} horas (al minuto $mi)";
        if (preg_match('#^\*/(\d+)$#', $mi, $m) && $h === '*' && $dom === '*' && $mes === '*' && $dow === '*') return "Cada {$m[1]} minutos";
        return "cron «{$cron}»";
    }

    // ------------------------------------------------------------------ alcance

    public const ALCANCES = ['todos' => 'Todos los servidores', 'sitios' => 'Por sitio', 'ambientes' => 'Por ambiente', 'lista' => 'Servidores elegidos'];

    /** Lista de servidores (la misma de Healthcheck/Descubrimiento) */
    public static function candidatos(int $cuenta): array { return Descubrimiento::escaneables($cuenta); }

    /** [ids, excluidos de producción] que tocan HOY según el alcance (los servidores nuevos entran solos) */
    public static function objetivo(array $p, ?array $cand = null): array
    {
        $al = json_decode((string) $p['alcance'], true) ?: ['modo' => 'todos'];
        $val = array_map('strval', $al['valores'] ?? []);
        $ids = []; $fueraProd = 0;
        foreach ($cand ?? self::candidatos((int) $p['cuenta_id']) as $s) {
            $ok = match ($al['modo'] ?? 'todos') {
                'sitios' => in_array((string) $s['sk'], $val, true),
                'ambientes' => in_array((string) ($s['amb']['clave'] ?? '') ?: '-', $val, true),
                'lista' => in_array((string) $s['id'], $val, true),
                default => true,
            };
            if (!$ok || $s['motivo']) continue;
            if ($s['prod'] && !$p['incluir_prod']) { $fueraProd++; continue; }
            $ids[] = (int) $s['id'];
        }
        return [$ids, $fueraProd];
    }

    /** Texto corto del alcance para la tabla */
    public static function alcanceTexto(array $p, array $sitios = [], array $amb = []): string
    {
        $al = json_decode((string) $p['alcance'], true) ?: ['modo' => 'todos'];
        $v = $al['valores'] ?? [];
        return match ($al['modo'] ?? 'todos') {
            'sitios' => 'Sitio: ' . implode(', ', array_map(fn($x) => $sitios[$x] ?? $x, $v)),
            'ambientes' => 'Ambiente: ' . implode(', ', array_map(fn($x) => $x === '-' ? 'sin ambiente' : ($amb[$x]['nombre'] ?? $x), $v)),
            'lista' => count($v) . ' servidor(es) elegidos',
            default => 'Todos los servidores',
        };
    }

    // ------------------------------------------------------------------ ejecución

    /** Parámetros de la corrida tal como los arma la pantalla de cada módulo */
    public static function parametros(array $p, array $ids): array
    {
        $par = json_decode((string) $p['parametros'], true) ?: [];
        $base = ['programacion_id' => (int) $p['id'], 'credencial_id' => $p['credencial_id'] ? (int) $p['credencial_id'] : null, 'prod' => (int) $p['incluir_prod']];
        return match ($p['tipo']) {
            'completo' => $base,
            'sal' => $base + ['servidores' => $ids, 'modo' => $par['modo'] ?? 'todo', 'sudo' => (int) ($par['sudo'] ?? 1)],
            'csd' => $base + ['servidores' => $ids, 'estandar_id' => !empty($par['estandar_id']) ? (int) $par['estandar_id'] : null],
            'dep' => $base + ['servidores' => $ids, 'muestras' => (int) ($par['muestras'] ?? 6), 'sudo' => (int) ($par['sudo'] ?? 1)],
            default => $base + ['servidores' => $ids],
        };
    }

    /** Lanza la corrida de una programación. Devuelve [corrida|null, mensaje]. */
    public static function lanzar(array $p, bool $manual = false): array
    {
        if (!isset(self::TIPOS[$p['tipo']])) return [null, "tipo desconocido «{$p['tipo']}»"];
        $ids = []; $fuera = 0;
        if (self::TIPOS[$p['tipo']][3]) {
            [$ids, $fuera] = self::objetivo($p);
            if (!$ids) return [null, 'ningún servidor en el alcance' . ($fuera ? " ($fuera de producción excluidos)" : '')];
        }
        Trabajos::limpiarHuerfanas();
        $c = Trabajos::lanzar((int) $p['cuenta_id'], $p['tipo'], self::parametros($p, $ids));   // lanza RuntimeException si hay otra corrida
        $msg = "corrida #$c" . ($ids ? ' · ' . count($ids) . ' servidor(es)' : '') . ($fuera ? " · $fuera de producción excluidos" : '');
        Auth::log($manual ? (Auth::usuario()['id'] ?? null) : null, $manual ? null : 'programador', 'programacion', "«{$p['nombre']}» " . ($manual ? '(a mano) ' : '') . $msg);
        return [$c, $msg];
    }

    /** Página de la corrida según el módulo */
    public static function urlCorrida(string $tipo, int $id): string
    {
        return (['sal' => '/salud/corrida', 'dsc' => '/descubrimiento/corrida', 'csd' => '/csd/corrida', 'acc' => '/accesos/corrida', 'cve' => '/cve/corrida', 'pqc' => '/postcuantico/corrida', 'dep' => '/dependencias/corrida', 'respaldo' => '/corridas/ver'][$tipo] ?? '/corridas/ver') . '?id=' . $id;
    }

    /** Una vuelta del programador: lanza lo que ya tocó. Devuelve líneas para el log. */
    public static function tick(?\DateTimeImmutable $ahora = null): array
    {
        $ahora ??= new \DateTimeImmutable();
        $log = [];
        $n = $ahora->format('Y-m-d H:i:s');
        foreach (DB::all("SELECT * FROM programaciones WHERE activo = 1 AND ((proxima IS NOT NULL AND proxima <= ?) OR pendiente_desde IS NOT NULL) ORDER BY proxima, id", [$n]) as $p) {
            $set = ['actualizado_en' => $n];
            try {
                [$c, $msg] = self::lanzar($p);
                $set += ['ultima_ejecucion' => $n, 'ultima_corrida_id' => $c, 'ultimo_resultado' => $c ? $msg : "no se lanzó: $msg", 'pendiente_desde' => null];
                $log[] = "«{$p['nombre']}»: " . ($c ? $msg : "no se lanzó: $msg");
            } catch (\RuntimeException $e) {
                // Hay otra corrida en la cuenta: se queda pendiente y se reintenta cada minuto, hasta ESPERA_MAX_H horas
                $desde = $p['pendiente_desde'] ?: $n;
                if (strtotime($n) - strtotime($desde) > self::ESPERA_MAX_H * 3600) {
                    $set += ['pendiente_desde' => null, 'ultima_ejecucion' => $n, 'ultimo_resultado' => 'se omitió: ' . self::ESPERA_MAX_H . ' h esperando a que terminara otra corrida'];
                    $log[] = "«{$p['nombre']}»: se omitió (otra corrida no terminó en " . self::ESPERA_MAX_H . ' h)';
                } else {
                    $set += ['pendiente_desde' => $desde, 'ultimo_resultado' => 'esperando: ' . $e->getMessage()];
                    if (!$p['pendiente_desde']) $log[] = "«{$p['nombre']}»: en espera, " . $e->getMessage();
                }
            } catch (\Throwable $e) {
                $set += ['pendiente_desde' => null, 'ultima_ejecucion' => $n, 'ultimo_resultado' => 'error: ' . $e->getMessage()];
                $log[] = "«{$p['nombre']}»: error " . $e->getMessage();
            }
            // la próxima se calcula desde la hora programada (no se acumulan las que se perdieron con la máquina apagada)
            if (empty($set['pendiente_desde'])) {
                try { $sig = self::siguiente($p['cron'], $ahora); } catch (\Throwable $e) { $sig = null; }
                $set['proxima'] = $sig?->format('Y-m-d H:i:s');
            }
            DB::update('programaciones', (int) $p['id'], $set);
        }
        return $log;
    }

    /** Estado del programador: ¿está en el crontab y cuándo corrió por última vez? */
    public static function latido(): array
    {
        $f = BASE_PATH . '/storage/programador.latido';
        $t = is_file($f) ? (int) file_get_contents($f) : 0;
        return ['ultimo' => $t ? date('Y-m-d H:i:s', $t) : null, 'vivo' => $t && time() - $t < 180,
                'linea' => '* * * * * ' . PHP_BINARY . ' ' . BASE_PATH . '/bin/programador.php >> ' . BASE_PATH . '/storage/programador.log 2>&1'];
    }
}
