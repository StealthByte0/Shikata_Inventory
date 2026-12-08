<?php
namespace App\Services;

use App\Core\{Database as DB, Secreto};

/**
 * Alertas de cambios: al terminar un barrido (VMware/GCP), avisa por Teams, webhook genérico o correo (SMTP)
 * los cambios sensibles de esa corrida. Un mensaje por canal y corrida, con el detalle de hasta 40 cambios.
 */
class Alertas
{
    public const CANALES = [
        'teams'   => ['Microsoft Teams (webhook de Workflows)', 'microsoft-teams'],
        'webhook' => ['Webhook genérico (JSON: {"text": …})', 'link-45deg'],
        'correo'  => ['Correo (SMTP)', 'envelope'],
    ];
    /** Tipos de cambio que avisan por defecto */
    public const DEFECTO = ['nueva', 'desaparecio', 'renombrada', 'apagada', 'migrada', 'efimera', 'plantilla'];
    private const MAX_LINEAS = 40;

    /** Cambios de una corrida (VMware + GCP) con su indicador de producción */
    public static function cambiosDe(int $cuenta, int $corrida): array
    {
        $ctx = Ambientes::contexto($cuenta);
        $filas = DB::all("SELECT 'VMware' origen, k.tipo, k.vm_nombre, k.antes, k.despues, k.usuario_vc usuario, k.fecha,
                    v.vcenter_id, v.datacenter, v.cluster, vc.nombre vcenter_nombre, s.hostname, s.entorno, s.sitio, s.ambiente, s.ambiente_por, s.ambiente_en,
                    NULL g_id, NULL g_proyecto, NULL g_ambiente
                  FROM cambios_vmware k LEFT JOIN vm_vmware v ON v.id = k.vm_id LEFT JOIN vcenters vc ON vc.id = k.vcenter_id LEFT JOIN servidores s ON s.vm_id = k.vm_id
                  WHERE k.cuenta_id = ? AND k.corrida_id = ?
                UNION ALL
                SELECT 'GCP', k.tipo, k.vm_nombre, k.antes, k.despues, NULL, k.fecha,
                    NULL, NULL, NULL, NULL, s.hostname, s.entorno, s.sitio, s.ambiente, s.ambiente_por, s.ambiente_en,
                    g.id, g.proyecto, g.ambiente
                  FROM cambios_gcp k LEFT JOIN vm_gcp g ON g.id = k.vm_id LEFT JOIN servidores s ON s.id = g.servidor_id
                  WHERE k.cuenta_id = ? AND k.corrida_id = ?", [$cuenta, $corrida, $cuenta, $corrida]);
        foreach ($filas as &$f) {
            $f['hostname'] = $f['hostname'] ?: $f['vm_nombre'];
            $f['sitio_ef'] = Plataforma::sitio($f['datacenter'], $f['sitio'], $f['g_id'] ? 'GCP' : 'VMware');
            $f['prod'] = Ambientes::resolver($f, $ctx)['protegido'];
        }
        return $filas;
    }

    /** Filtra los cambios que le tocan a un canal */
    public static function filtrar(array $canal, array $cambios): array
    {
        $tipos = json_decode((string) $canal['tipos'], true) ?: self::DEFECTO;
        return array_values(array_filter($cambios, fn($c) => in_array($c['tipo'], $tipos, true)
            && !($c['tipo'] === 'apagada' && $canal['apagadas_solo_prod'] && !$c['prod'])));
    }

    /** Al terminar un barrido: manda a cada canal activo lo que le toca. Nunca lanza excepción (el barrido ya terminó). */
    public static function despachar(int $cuenta, int $corrida, ?callable $log = null): void
    {
        $log ??= fn() => null;
        try {
            $canales = DB::all('SELECT * FROM alertas_canales WHERE cuenta_id = ? AND activo = 1', [$cuenta]);
            if (!$canales) return;
            $todos = self::cambiosDe($cuenta, $corrida);
            if (!$todos) return;
            foreach ($canales as $c) {
                $sel = self::filtrar($c, $todos);
                if (!$sel) continue;
                $err = null;
                try { self::enviar($c, self::armar($cuenta, $corrida, $sel)); }
                catch (\Throwable $e) { $err = mb_substr($e->getMessage(), 0, 300); }
                DB::insert('alertas_envios', ['canal_id' => $c['id'], 'cuenta_id' => $cuenta, 'corrida_id' => $corrida, 'n_cambios' => count($sel), 'ok' => $err ? 0 : 1, 'error' => $err]);
                DB::update('alertas_canales', (int) $c['id'], $err ? ['ultimo_error' => $err] : ['ultimo_envio' => date('Y-m-d H:i:s'), 'ultimo_error' => null]);
                $log($err ? "✖ Alerta «{$c['nombre']}»: $err" : "✔ Alerta «{$c['nombre']}»: " . count($sel) . ' cambio(s) avisados');
            }
        } catch (\Throwable $e) { $log('✖ Alertas: ' . $e->getMessage()); }
    }

    /** Mensaje: título, líneas y enlace */
    public static function armar(int $cuenta, ?int $corrida, array $sel): array
    {
        $cta = (string) DB::val('SELECT nombre FROM cuentas WHERE id = ?', [$cuenta]);
        $porTipo = array_count_values(array_column($sel, 'tipo'));
        $res = implode(' · ', array_map(fn($t, $n) => (Barrido::TIPOS[$t][0] ?? $t) . ": $n", array_keys($porTipo), $porTipo));
        $lineas = [];
        foreach (array_slice($sel, 0, self::MAX_LINEAS) as $c) {
            $det = trim(($c['antes'] !== null && $c['antes'] !== '' ? $c['antes'] . ' → ' : '') . (string) $c['despues'], ' →');
            $lineas[] = ($c['prod'] ? '[PROD] ' : '') . (Barrido::TIPOS[$c['tipo']][0] ?? $c['tipo']) . ': ' . $c['vm_nombre']
                . ($det !== '' ? " ($det)" : '') . ($c['usuario'] ? ' · por ' . $c['usuario'] : '') . ' · ' . $c['origen'];
        }
        if (count($sel) > self::MAX_LINEAS) $lineas[] = '… y ' . (count($sel) - self::MAX_LINEAS) . ' más (ver la página Cambios).';
        $url = rtrim((string) (\App\Core\Config::get('url_base') ?? ''), '/');
        return ['titulo' => "Shikata · $cta: " . count($sel) . ' cambio(s) en la infraestructura', 'resumen' => $res, 'lineas' => $lineas,
                'url' => $url !== '' ? "$url/cambios" : null, 'corrida' => $corrida];
    }

    public static function enviar(array $c, array $m): void
    {
        $cfg = json_decode((string) $c['config'], true) ?: [];
        $sec = Secreto::descifrar($c['secreto']);
        match ($c['tipo']) {
            'teams' => self::post((string) $sec, ['type' => 'message', 'attachments' => [['contentType' => 'application/vnd.microsoft.card.adaptive', 'content' => [
                '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4',
                'body' => array_merge([['type' => 'TextBlock', 'text' => $m['titulo'], 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true],
                    ['type' => 'TextBlock', 'text' => $m['resumen'], 'isSubtle' => true, 'wrap' => true]],
                    array_map(fn($l) => ['type' => 'TextBlock', 'text' => '- ' . $l, 'wrap' => true, 'spacing' => 'None'], $m['lineas'])),
                'actions' => $m['url'] ? [['type' => 'Action.OpenUrl', 'title' => 'Ver en Shikata', 'url' => $m['url']]] : []]]]], $cfg['proxy'] ?? null),
            'webhook' => self::post((string) $sec, ['text' => $m['titulo'] . "\n" . $m['resumen'] . "\n" . implode("\n", array_map(fn($l) => "• $l", $m['lineas'])) . ($m['url'] ? "\n" . $m['url'] : ''),
                'titulo' => $m['titulo'], 'resumen' => $m['resumen'], 'cambios' => $m['lineas'], 'url' => $m['url']], $cfg['proxy'] ?? null),
            'correo' => self::smtp($cfg, $sec, array_values(array_filter(array_map('trim', explode(',', (string) $c['destino'])))), $m['titulo'],
                $m['resumen'] . "\n\n" . implode("\n", array_map(fn($l) => "- $l", $m['lineas'])) . ($m['url'] ? "\n\n" . $m['url'] : '') . "\n\n-- \nShikata (aviso automático)"),
            default => throw new \RuntimeException('Canal desconocido'),
        };
    }

    private static function post(string $url, array $json, ?string $proxy): void
    {
        if (!preg_match('~^https?://~i', $url)) throw new \RuntimeException('URL del webhook inválida');
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($json, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_FOLLOWLOCATION => false]);
        if ($proxy) curl_setopt($h, CURLOPT_PROXY, $proxy);
        $out = curl_exec($h); $code = (int) curl_getinfo($h, CURLINFO_HTTP_CODE); $err = curl_error($h); curl_close($h);
        if ($out === false) throw new \RuntimeException("No se pudo conectar: $err");
        if ($code < 200 || $code >= 300) throw new \RuntimeException("El webhook respondió HTTP $code: " . mb_substr(trim(strip_tags((string) $out)), 0, 200));
    }

    /** Cliente SMTP mínimo: STARTTLS (587), TLS directo (465) o sin cifrar (25, solo relevo interno); AUTH LOGIN si hay usuario */
    private static function smtp(array $cfg, ?string $pass, array $para, string $asunto, string $cuerpo): void
    {
        if (!$para) throw new \RuntimeException('Sin destinatarios');
        $host = (string) ($cfg['smtp_host'] ?? ''); $port = (int) ($cfg['smtp_puerto'] ?? 587); $tls = (string) ($cfg['smtp_tls'] ?? 'starttls');
        $de = (string) ($cfg['remitente'] ?? ''); if ($host === '' || $de === '') throw new \RuntimeException('Falta servidor SMTP o remitente');
        foreach ([$de, ...$para] as $a) if (!filter_var($a, FILTER_VALIDATE_EMAIL)) throw new \RuntimeException("Correo inválido: $a");
        $ctx = stream_context_create(['ssl' => ['verify_peer' => empty($cfg['smtp_sin_verificar']), 'verify_peer_name' => empty($cfg['smtp_sin_verificar'])]]);
        $s = @stream_socket_client(($tls === 'ssl' ? 'ssl://' : 'tcp://') . "$host:$port", $no, $er, 20, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new \RuntimeException("SMTP $host:$port: $er");
        stream_set_timeout($s, 30);
        $leer = function (array $ok) use ($s) {
            $r = ''; while (($l = fgets($s, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
            if (!in_array((int) substr($r, 0, 3), $ok, true)) throw new \RuntimeException('SMTP: ' . trim($r ?: 'sin respuesta'));
            return $r;
        };
        $cmd = function (string $c, array $ok) use ($s, $leer) { fwrite($s, "$c\r\n"); return $leer($ok); };
        try {
            $leer([220]);
            $yo = gethostname() ?: 'shikata';
            $ehlo = $cmd("EHLO $yo", [250]);
            if ($tls === 'starttls') {
                $cmd('STARTTLS', [220]);
                if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) throw new \RuntimeException('STARTTLS falló');
                $cmd("EHLO $yo", [250]);
            }
            if (!empty($cfg['smtp_usuario'])) {
                $cmd('AUTH LOGIN', [334]); $cmd(base64_encode((string) $cfg['smtp_usuario']), [334]); $cmd(base64_encode((string) $pass), [235]);
            }
            $cmd("MAIL FROM:<$de>", [250]);
            foreach ($para as $a) $cmd("RCPT TO:<$a>", [250, 251]);
            $cmd('DATA', [354]);
            $hdr = 'From: Shikata <' . $de . ">\r\nTo: " . implode(', ', $para) . "\r\nSubject: =?UTF-8?B?" . base64_encode($asunto) . "?=\r\nDate: " . date('r')
                 . "\r\nMessage-ID: <" . bin2hex(random_bytes(8)) . "@$yo>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
            fwrite($s, $hdr . "\r\n" . chunk_split(base64_encode($cuerpo)) . ".\r\n");
            $leer([250]);
            $cmd('QUIT', [221]);
        } finally { fclose($s); }
    }
}
