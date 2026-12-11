<?php

function e(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Traduce los errores técnicos de red/SSL/HTTP (Python urllib, ssl, socket, ssh) a un mensaje que se entiende.
 * Sirve para texto suelto o para un resumen con varios («Sitio A: ERROR <urlopen error …> · Sitio B: …»): cambia
 * solo los pedazos técnicos y deja lo demás. El detalle original queda en el log de la corrida.
 * Lo que ya es un mensaje en español no coincide con nada y se regresa igual.
 */
function error_humano(?string $t): string
{
    $t = (string) $t;
    if ($t === '') return '';
    static $reglas = [
        ['/UNEXPECTED_EOF_WHILE_READING|EOF occurred in violation of protocol/i', 'El servidor cortó la conexión segura (SSL) a media negociación. Suele ser un firewall, proxy o balanceador en medio, o el servicio estaba reiniciando. Se reintenta en el siguiente barrido; si sigue, revisa la ruta o el bastión.'],
        ['/CERTIFICATE_VERIFY_FAILED|self[- ]signed certificate|unable to get local issuer/i', 'No se confía en el certificado SSL del servidor (autofirmado o la red inspecciona el tráfico). Carga el certificado raíz en la conexión.'],
        ['/WRONG_VERSION_NUMBER|HANDSHAKE_FAILURE|TLSV1_ALERT|UNSUPPORTED_PROTOCOL|NO_PROTOCOLS_AVAILABLE/i', 'No se pudo acordar la conexión segura (versión de TLS o cifrado). Revisa que el puerto sea el de HTTPS.'],
        ['/\[SSL[^\]]*\]/i', 'Falló la conexión segura (SSL) con el servidor. Reintenta; si sigue, revisa la ruta o el bastión.'],
        ['/Errno -[235]\]|Name or service not known|Temporary failure in name resolution|nodename nor servname|getaddrinfo failed|Could not resolve hostname/i', 'No se encontró el nombre del servidor (DNS). Revisa el nombre o usa la IP.'],
        ['/Errno 111\]|Connection refused/i', 'El servidor rechazó la conexión: el servicio no está escuchando en ese puerto o un firewall lo bloquea.'],
        ['/Errno 104\]|Connection reset by peer|ConnectionResetError/i', 'El otro lado cortó la conexión de golpe. Suele ser un firewall o el servicio reiniciando. Se reintenta en el siguiente barrido.'],
        ['/Errno 113\]|No route to host|Errno 101\]|Network is unreachable/i', 'No hay ruta de red hacia el servidor. ¿Falta el bastión o una regla de firewall?'],
        ['/Errno 110\]|timed out|TimeoutError|Read timed out|Connection timed out/i', 'Se agotó el tiempo de espera: el servidor no contestó a tiempo (red lenta, firewall o servicio saturado).'],
        ['/Errno 32\]|Broken pipe|Remote end closed connection|RemoteDisconnected|Connection aborted/i', 'Se cayó la conexión con el servidor antes de terminar. Se reintenta en el siguiente barrido.'],
        ['/HTTP Error 40[13]\b/i', 'El servidor rechazó el usuario o la contraseña (o la cuenta no tiene permiso).'],
        ['/HTTP Error 50[234]\b/i', 'El servicio del otro lado no está disponible por ahora (HTTP 502/503/504). Reintenta más tarde.'],
        ['/Permission denied \((publickey|password)/i', 'El servidor rechazó la credencial (usuario, contraseña o llave).'],
    ];
    $traduce = function (string $raw) use ($reglas): string {
        foreach ($reglas as [$re, $msg]) if (preg_match($re, $raw)) return $msg;
        return 'Falló la conexión con el servidor. El detalle técnico está en el log de la corrida.';
    };
    // 1) Envolturas de Python: <urlopen error …>
    $t = preg_replace_callback('/<urlopen error .*?>(?=\s*(?:·|$))/s', fn($m) => $traduce($m[0]), $t);
    // 2) Pedazos sueltos con [Errno N] o [SSL: …] hasta el siguiente « · »
    $t = preg_replace_callback('/(?:\[Errno -?\d+\]|\[SSL[^\]]*\]|HTTP Error \d{3}:)[^·]*/', fn($m) => $traduce($m[0]) . (str_ends_with($m[0], ' ') ? ' ' : ''), $t);
    // 3) Mensajes técnicos completos sin marca (str() de socket.timeout, etc.)
    if (preg_match('/^(timed out|The read operation timed out|Connection reset by peer|Remote end closed connection without response)$/i', trim($t))) $t = $traduce($t);
    return $t;
}

/** Log de corrida para mostrar: cada línea ✖ con error técnico sale con el mensaje claro y el original debajo (logs viejos incluidos). */
function log_humano(string $log): string
{
    if (!str_contains($log, '✖')) return $log;
    $ls = explode("\n", $log); $out = [];
    foreach ($ls as $i => $l) {
        if (str_contains($l, '✖') && !str_contains($ls[$i + 1] ?? '', 'detalle técnico') && ($h = error_humano($l)) !== $l) {
            $out[] = $h;
            $out[] = (preg_match('/^\[[\d:]+\] /', $l, $m) ? $m[0] : '') . '   ↳ detalle técnico: ' . trim(preg_replace('/^\[[\d:]+\]\s*✖\s*/u', '', $l));
        } else $out[] = $l;
    }
    return implode("\n", $out);
}

/** Duración legible: 45 s, 12 min, 3 h 20 min, 2 d 4 h */
function duracion(int $seg): string
{
    $seg = max(0, $seg);
    if ($seg < 60) return $seg . ' s';
    if ($seg < 3600) return intdiv($seg, 60) . ' min';
    if ($seg < 86400) { $m = intdiv($seg % 3600, 60); return intdiv($seg, 3600) . ' h' . ($m ? " $m min" : ''); }
    $h = intdiv($seg % 86400, 3600); return intdiv($seg, 86400) . ' d' . ($h ? " $h h" : '');
}

/** Navegador y sistema a partir del User-Agent: «Chrome · Windows» */
function navegador_corto(?string $ua): string
{
    $ua = (string) $ua; if ($ua === '') return '';
    $n = match (true) { str_contains($ua, 'Edg/') => 'Edge', str_contains($ua, 'OPR/') => 'Opera', str_contains($ua, 'Firefox/') => 'Firefox',
        str_contains($ua, 'Chrome/') => 'Chrome', str_contains($ua, 'Safari/') => 'Safari', str_starts_with($ua, 'curl/') => 'curl', default => 'Otro' };
    $s = match (true) { str_contains($ua, 'Windows') => 'Windows', str_contains($ua, 'Android') => 'Android', str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') => 'iOS',
        str_contains($ua, 'Mac OS') => 'macOS', str_contains($ua, 'Linux') => 'Linux', default => '' };
    return $n . ($s ? " · $s" : '');
}

/** url('servidores/ver', ['id'=>3]) -> /servidores/ver?id=3 */
function url(string $ruta = '', array $q = []): string
{
    $u = '/' . ltrim($ruta, '/');
    return $q ? $u . '?' . http_build_query($q) : $u;
}

/**
 * Suelta el candado de la sesión PHP antes de algo lento (gcloud, pruebas de red): si no, todas las demás
 * páginas del mismo navegador esperan a que termine. Se puede seguir LEYENDO $_SESSION; lo que se escriba después ya no se guarda.
 * El aviso (flash) pendiente se da por mostrado aquí, porque esta misma página lo pinta.
 */
function soltar_sesion(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    csrf_token();
    $fl = $_SESSION['flash'] ?? null; unset($_SESSION['flash']);
    session_write_close();
    if ($fl !== null) $_SESSION['flash'] = $fl;
}

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . csrf_token() . '">';
}

function flash(?string $msg = null, string $tipo = 'ok'): ?array
{
    if ($msg !== null) { $_SESSION['flash'][] = [$tipo, $msg]; return null; }
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

function fecha(?string $f, bool $hora = false): string
{
    if (!$f) return '—';
    $t = strtotime($f);
    return $t ? date($hora ? 'd/m/Y H:i' : 'd/m/Y', $t) : e($f);
}

function dias_hasta(?string $f): ?int
{
    if (!$f) return null;
    return (int) floor((strtotime($f) - strtotime('today')) / 86400);
}

function pct(?float $p): string
{
    return $p === null ? '—' : number_format($p, 1) . '%';
}

/** Clase de color para un porcentaje de cumplimiento */
function clase_pct(?float $p): string
{
    if ($p === null) return 'gris';
    return $p >= 90 ? 'verde' : ($p >= 75 ? 'ambar' : 'rojo');
}

function clase_sev(?string $s): string
{
    return match (strtolower((string) $s)) {
        'critical', 'critica', 'crítica' => 'rojo',
        'important', 'high', 'alta' => 'naranja',
        'moderate', 'medium', 'media' => 'ambar',
        'low', 'baja' => 'azul',
        default => 'gris',
    };
}

/** Normaliza severidad de Red Hat / Tenable a una escala única */
function normalizar_sev(?string $s): string
{
    $s = strtolower(trim((string) $s));
    $s = preg_replace('#/sec\.?$#', '', $s);
    return match (true) {
        str_starts_with($s, 'crit') => 'Critical',
        str_starts_with($s, 'imp'), $s === 'high', $s === 'alta' => 'Important',
        str_starts_with($s, 'mod'), $s === 'medium', $s === 'media' => 'Moderate',
        $s === 'low', $s === 'baja' => 'Low',
        default => 'Unknown',
    };
}

function rango_sev(string $s): int
{
    return ['Critical' => 4, 'Important' => 3, 'Moderate' => 2, 'Low' => 1][$s] ?? 0;
}

/** Hostname corto en mayúsculas para emparejar (quita dominio) */
function host_clave(string $h): string
{
    $h = trim($h);
    if (!filter_var($h, FILTER_VALIDATE_IP)) $h = explode('.', $h)[0];
    return strtoupper($h);
}

/** Markdown sencillo y seguro (escapa todo HTML): ```código```, # títulos, listas, tablas |a|b|, **negritas**, `código`, [[caso]] y [texto](http…) */
function md(?string $t): string
{
    $t = str_replace("\r\n", "\n", (string) $t);
    $out = '';
    foreach (preg_split('/^```[^\n]*\n(.*?)^```\s*$/ms', $t, -1, PREG_SPLIT_DELIM_CAPTURE) as $i => $parte) {
        $out .= $i % 2 ? '<pre class="md-code"><code>' . e(rtrim($parte, "\n")) . '</code></pre>' : md_bloques($parte);
    }
    return '<div class="md">' . $out . '</div>';
}

function md_bloques(string $t): string
{
    $html = ''; $par = []; $lista = []; $tabla = [];
    $cerrarPar = function () use (&$par, &$html) { if ($par) { $html .= '<p>' . implode('<br>', array_map('md_inline', $par)) . '</p>'; $par = []; } };
    $cerrarLista = function () use (&$lista, &$html) {
        if (!$lista) return;
        $html .= '<ul>';
        foreach ($lista as [$niv, $txt]) $html .= '<li style="margin-left:' . ($niv * 18) . 'px">' . md_inline($txt) . '</li>';
        $html .= '</ul>'; $lista = [];
    };
    $cerrarTabla = function () use (&$tabla, &$html) {
        if (!$tabla) return;
        $html .= '<div class="tabla-cont"><table class="md-tabla">';
        foreach ($tabla as $i => $f) {
            $tag = $i === 0 ? 'th' : 'td';
            $html .= '<tr>' . implode('', array_map(fn($c) => "<$tag>" . md_inline(trim($c)) . "</$tag>", $f)) . '</tr>';
        }
        $html .= '</table></div>'; $tabla = [];
    };
    foreach (explode("\n", $t) as $l) {
        if (preg_match('/^\s*\|(.+)\|\s*$/', $l, $m)) {
            $cerrarPar(); $cerrarLista();
            if (!preg_match('/^[\s|:-]+$/', $m[1])) $tabla[] = explode('|', $m[1]);
            continue;
        }
        $cerrarTabla();
        if (trim($l) === '') { $cerrarPar(); $cerrarLista(); continue; }
        if (preg_match('/^(#{1,4})\s+(.*)$/', $l, $m)) {
            $cerrarPar(); $cerrarLista();
            $n = min(5, strlen($m[1]) + 2);
            $html .= "<h$n>" . md_inline($m[2]) . "</h$n>"; continue;
        }
        if (preg_match('/^(\s*)(?:[-*+]|\d+[.)])\s+(.*)$/', $l, $m)) {
            $cerrarPar(); $lista[] = [intdiv(strlen(str_replace("\t", '  ', $m[1])), 2), $m[2]]; continue;
        }
        if ($lista && preg_match('/^\s{2,}\S/', $l)) { $lista[count($lista) - 1][1] .= ' ' . trim($l); continue; }
        $cerrarLista(); $par[] = $l;
    }
    $cerrarPar(); $cerrarLista(); $cerrarTabla();
    return $html;
}

function md_inline(string $t): string
{
    $codigos = [];
    $t = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$codigos) {
        $codigos[] = '<code>' . e($m[1]) . '</code>'; return "\x01" . (count($codigos) - 1) . "\x01";
    }, $t);
    $t = e($t);
    $t = preg_replace('/\*\*(.+?)\*\*/', '<b>$1</b>', $t);
    $t = preg_replace_callback('/\[\[([a-z0-9._-]+)(?:\|([^\]]+))?\]\]/i', fn($m) =>
        '<a href="/wiki/ver?slug=' . rawurlencode($m[1]) . '">' . ($m[2] ?? $m[1]) . '</a>', $t);
    $t = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/', '<a href="$2" target="_blank" rel="noopener">$1</a>', $t);
    return preg_replace_callback("/\x01(\d+)\x01/", fn($m) => $codigos[(int) $m[1]], $t);
}

/** ¿El usuario en sesión tiene al menos este rol? (admin > operador > consulta) */
function puede(string $rol): bool
{
    return App\Core\Auth::puede($rol);
}

/** Iniciales para el avatar */
function iniciales(string $nombre): string
{
    $p = preg_split('/\s+/', trim($nombre)) ?: [];
    $i = mb_substr($p[0] ?? '?', 0, 1) . (isset($p[1]) ? mb_substr($p[1], 0, 1) : '');
    return mb_strtoupper($i);
}

/** Avatar: foto si la tiene, si no iniciales. $u necesita id, nombre y foto */
function avatar(?array $u, string $clase = ''): string
{
    if (!$u) return '<span class="atl-avatar ' . e($clase) . '">?</span>';
    if (!empty($u['foto']))
        return '<img class="atl-avatar ' . e($clase) . '" src="/avatar?id=' . (int) $u['id'] . '&amp;v=' . e(substr((string) $u['foto'], 0, 12)) . '" alt="' . e($u['nombre']) . '">';
    return '<span class="atl-avatar ' . e($clase) . '">' . e(iniciales((string) $u['nombre'])) . '</span>';
}

/** Etiqueta de un cambio de VMware (nueva, apagada, renombrada…) con el antes → después en el tooltip */
function cambio_badge(string $tipo, ?string $antes = null, ?string $despues = null, bool $texto = true): string
{
    [$nom, $ico, $col] = App\Services\Barrido::TIPOS[$tipo] ?? [$tipo, 'dot', 'secondary'];
    $tip = trim(($antes !== null && $antes !== '' ? $antes : '') . ($despues !== null && $despues !== '' ? ' → ' . $despues : ''), ' →');
    return '<span class="badge text-bg-' . $col . ' atl-cambio" title="' . e($nom . ($tip ? ": $tip" : '')) . '"><i class="bi bi-' . $ico . '"></i>' . ($texto ? ' ' . e($nom) : '') . '</span>';
}

/**
 * Firma del pie («by …»). Por omisión la del proyecto; cada instalación la puede cambiar en config/config.php:
 * 'autor' => 'Nombre', 'autor_url' => 'https://…' (vacío = sin enlace).
 */
function autor_html(): string
{
    $n = (string) App\Core\Config::get('autor', 'bl4ckd34thz');
    $u = (string) App\Core\Config::get('autor_url', $n === 'bl4ckd34thz' ? 'https://x.com/bl4ckd34thz' : '');
    return $u !== '' ? '<a href="' . e($u) . '" target="_blank" rel="noopener noreferrer">' . e($n) . '</a>' : e($n);
}
