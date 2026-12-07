#!/usr/bin/env python3
"""Shikata: convierte un script Python a ASCII puro para mandarlo como texto en «python -c» (sin archivos, sin base64).
- Cadenas con caracteres no ASCII: se escriben con escapes \\uXXXX y prefijo u'' (vale igual en Python 2.7 y 3.x).
- Comentarios: se quitan acentos y símbolos (no se ejecutan).
Uso: py_ascii.py origen.py destino.py"""
import io, sys, tokenize, unicodedata

SIMB = {'·': '-', '→': '->', '←': '<-', '…': '...', '«': '"', '»': '"', '“': '"', '”': '"', '‘': "'", '’': "'", '—': '-', '–': '-', '×': 'x', '≥': '>=', '≤': '<=', '●': '*'}


def plano(t):
    t = ''.join(SIMB.get(c, c) for c in t)
    t = unicodedata.normalize('NFKD', t).encode('ascii', 'ignore').decode()
    return t


def cadena(tok):
    if all(ord(c) < 128 for c in tok):
        return tok
    i = 0
    while tok[i] not in '\'"':
        i += 1
    pref, cuerpo = tok[:i].lower(), tok[i:]
    q = cuerpo[:3] if cuerpo[:3] in ('"""', "'''") else cuerpo[0]
    dentro = cuerpo[len(q):-len(q)]
    if 'b' in pref or 'f' in pref:
        raise SystemExit('cadena no convertible: ' + tok[:60])
    if 'r' in pref:   # raw → normal: duplicar las diagonales para que signifiquen lo mismo
        dentro = dentro.replace('\\', '\\\\')
    esc = ''.join(c if ord(c) < 128 else ('\\u%04x' % ord(c) if ord(c) < 0x10000 else '\\U%08x' % ord(c)) for c in dentro)
    return 'u' + q + esc + q


def main(src, dst):
    s = io.open(src, encoding='utf-8').read()
    out = []
    for t in tokenize.generate_tokens(io.StringIO(s).readline):
        if t.type == tokenize.STRING:
            t = t._replace(string=cadena(t.string))
        elif t.type == tokenize.COMMENT:
            t = t._replace(string=plano(t.string))
        out.append(t)
    r = tokenize.untokenize(out)
    r = '\n'.join(l for l in r.split('\n') if not l.startswith('# -*- coding'))
    if any(ord(c) > 127 for c in r):
        malas = [n + 1 for n, l in enumerate(r.split('\n')) if any(ord(c) > 127 for c in l)]
        raise SystemExit('quedaron caracteres no ASCII en las líneas %s' % malas[:10])
    compile(r, dst, 'exec')
    io.open(dst, 'w', encoding='ascii', newline='\n').write(r)


if __name__ == '__main__':
    main(sys.argv[1], sys.argv[2])
