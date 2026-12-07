# Shikata: guarda por host si quedó inalcanzable o falló, en el JSON que indique ATALAYA_RESULTADO.
import json, os
from ansible.plugins.callback import CallbackBase

DOCUMENTATION = '''
name: atalaya
type: aggregate
short_description: resultado por host para Shikata
description: Guarda por host si quedó inalcanzable o falló.
'''


class CallbackModule(CallbackBase):
    CALLBACK_VERSION = 2.0
    CALLBACK_TYPE = 'aggregate'
    CALLBACK_NAME = 'atalaya'
    CALLBACK_NEEDS_ENABLED = True

    def __init__(self):
        super().__init__()
        self.r = {}

    def _msg(self, res):
        d = res._result or {}
        m = str(d.get('msg') or d.get('stderr') or d.get('module_stderr') or '')
        lineas = [l for l in m.splitlines() if l.strip() and not any(c in l for c in '═║╔╚╗╝│─')]
        return '\n'.join(lineas)[-600:]

    def _hecho(self, host, como):
        # Progreso en vivo: una línea por host que termina (ATALAYA_PROGRESO)
        f = os.environ.get('ATALAYA_PROGRESO')
        if f:
            try:
                with open(f, 'a') as fh:
                    fh.write(f'{host} {como}\n')
            except OSError:
                pass

    def v2_runner_on_ok(self, result):
        if result._task.get_name() == 'Entregar a Shikata':
            self._hecho(result._host.get_name(), 'ok')

    def v2_runner_on_unreachable(self, result):
        self.r.setdefault(result._host.get_name(), {'tipo': 'unreachable', 'msg': self._msg(result)})
        self._hecho(result._host.get_name(), 'unreachable')

    def v2_runner_on_failed(self, result, ignore_errors=False):
        if ignore_errors:
            return
        self.r.setdefault(result._host.get_name(), {'tipo': 'failed', 'msg': self._msg(result)})
        self._hecho(result._host.get_name(), 'failed')

    def v2_playbook_on_stats(self, stats):
        f = os.environ.get('ATALAYA_RESULTADO')
        if f:
            with open(os.open(f, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, 0o600), 'w') as fh:
                json.dump(self.r, fh)
