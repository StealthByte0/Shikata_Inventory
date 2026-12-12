#!/usr/bin/env python3
"""Shikata · PDF genérico de reportes (fpdf2). Uso: pdf_reporte.py entrada.json salida.pdf

entrada.json:
  {"titulo", "subtitulo", "cuenta", "generado", "logo": ruta png,
   "resumen": [[etiqueta, valor, color?], ...],            # tarjetas de arriba
   "secciones": [{"titulo", "nota", "columnas": [[nombre, ancho_relativo], ...],
                  "filas": [[celda, ...], ...],             # celda = texto o {"t": texto, "c": color}
                  "linea": {"series": [{"nombre", "pts": [["AAAA-MM-DD", valor, n], ...]}], "meta": 90}}]}   # gráfica opcional (%)
  color: danger | warning | success | info | primary | secondary

Reporte por capítulos (centro de reportes), opcional:
  "portada": {"titulo", "subtitulo", "lineas": [texto, ...], "kpis": [[etiqueta, valor, color], ...]}
  "indice": true                                            # índice clicable + marcadores del PDF
  "modulos": [{"titulo", "descripcion", "color", "kpis": [[etiqueta, valor, color, sub?]],
               "graficas": [{"tipo": dona|barras|columnas|medidor|linea, "titulo", ...}],
               "hallazgos": [[texto, color], ...], "secciones": [...como arriba...]}]
"""
import json
import os
import sys
from datetime import date
import math

from fpdf import FPDF
from fpdf.enums import XPos, YPos

BASE = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
FUENTES = os.path.join(BASE, "resources", "fuentes_pdf")   # DejaVu (licencia libre, ver LICENSE-DejaVu): van dentro del proyecto
# fondo suave / texto para cada color (equivalentes a los badges de la app)
COL = {
    "danger": ((248, 215, 218), (132, 32, 41)), "warning": ((255, 236, 181), (102, 77, 3)),
    "success": ((209, 231, 221), (15, 81, 50)), "info": ((207, 244, 252), (5, 81, 96)),
    "primary": ((207, 226, 255), (8, 66, 152)), "secondary": ((226, 227, 229), (43, 47, 50)),
    "serio": ((252, 222, 205), (125, 50, 10)),
}
TINTA = (33, 37, 41)
TENUE = (108, 117, 125)
LINEA = (222, 226, 230)
ACENTO = (37, 64, 97)


class Pdf(FPDF):
    def __init__(self, d):
        super().__init__(orientation="L", unit="mm", format="A4")
        self.d = d
        self.add_font("dv", "", os.path.join(FUENTES, "DejaVuSans.ttf"))
        self.add_font("dv", "B", os.path.join(FUENTES, "DejaVuSans-Bold.ttf"))
        self.set_auto_page_break(True, margin=14)
        self.set_margins(10, 10, 10)
        self.alias_nb_pages()
        self.cab = None  # encabezado de tabla a repetir al saltar de página

    def header(self):
        if getattr(self, "sin_marco", False) or self.page_no() in getattr(self, "paginas_sin_marco", ()):
            return
        logo = self.d.get("logo")
        if logo and os.path.exists(logo):
            self.image(logo, 10, 7, h=9)
        self.set_xy(21, 7)
        self.set_font("dv", "B", 11)
        self.set_text_color(*ACENTO)
        self.cell(0, 5, self.d.get("titulo", ""), new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        self.set_x(21)
        self.set_font("dv", "", 7.5)
        self.set_text_color(*TENUE)
        self.cell(0, 4, " · ".join(x for x in [self.d.get("cuenta"), self.d.get("subtitulo"), "Generado " + self.d.get("generado", "")] if x))
        self.set_draw_color(*LINEA)
        self.line(10, 18, self.w - 10, 18)
        self.set_y(21)
        if self.cab and self.page_no() > 1 and self.cab.get("pag") != self.page_no():
            self.encabezado_tabla(self.cab)

    def footer(self):
        if getattr(self, "sin_marco", False) or self.page_no() in getattr(self, "paginas_sin_marco", ()):
            return
        self.set_y(-10)
        self.set_font("dv", "", 7)
        self.set_text_color(*TENUE)
        self.cell(0, 4, "Información confidencial · uso interno", align="L")
        self.cell(0, 4, f"Página {self.page_no()} de {{nb}}", align="R")

    # ------------------------------------------------------------------ bloques
    def tarjetas(self, pares):
        if not pares:
            return
        por_fila = 6
        ancho = (self.w - 20 - (por_fila - 1) * 3) / por_fila
        for i, p in enumerate(pares):
            col = i % por_fila
            if col == 0 and i:
                self.ln(19)
            x = 10 + col * (ancho + 3)
            y = self.get_y()
            fondo, texto = COL.get(p[2] if len(p) > 2 and p[2] else "", ((245, 246, 248), TINTA))
            self.set_fill_color(*fondo)
            self.rect(x, y, ancho, 16, style="F", round_corners=True, corner_radius=1.5)
            self.set_xy(x + 3, y + 2)
            self.set_font("dv", "B", 13)
            self.set_text_color(*texto)
            self.cell(ancho - 6, 7, str(p[1]))
            self.set_xy(x + 3, y + 9.5)
            self.set_font("dv", "", 7)
            self.set_text_color(*TENUE)
            self.cell(ancho - 6, 4, str(p[0])[:48])
            self.set_y(y)
        self.ln(21)

    def encabezado_tabla(self, t):
        self.set_font("dv", "B", 7)
        lineas = max(len(self.multi_cell(w - 1.6, 3.4, n, dry_run=True, output="LINES")) for (n, _), w in zip(t["columnas"], t["anchos"]))
        alto = lineas * 3.4 + 2
        y = self.get_y()
        self.set_fill_color(*ACENTO)
        self.rect(10, y, self.w - 20, alto, style="F")
        self.set_text_color(255, 255, 255)
        x = 10
        for (nombre, _), w in zip(t["columnas"], t["anchos"]):
            self.set_xy(x + 0.8, y + 1)
            self.multi_cell(w - 1.6, 3.4, nombre, align="L")
            x += w
        self.set_y(y + alto)
        t["pag"] = self.page_no()

    def seccion(self, s):
        if self.get_y() > self.h - 40:
            self.add_page()
        self.set_font("dv", "B", 10)
        self.set_text_color(*ACENTO)
        self.cell(0, 6, s.get("titulo", ""), new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        if s.get("nota"):
            self.set_font("dv", "", 7.5)
            self.set_text_color(*TENUE)
            self.multi_cell(0, 3.8, s["nota"], align="L", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        self.ln(1)
        if s.get("linea"):
            self.linea(s["linea"])
        cols = s.get("columnas") or []
        filas = s.get("filas") or []
        if not cols:
            return
        if not filas:
            self.set_font("dv", "", 8)
            self.set_text_color(*TENUE)
            self.cell(0, 6, "Sin datos.", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
            self.ln(3)
            return
        total = sum(c[1] for c in cols) or 1
        anchos = [(self.w - 20) * c[1] / total for c in cols]
        t = {"columnas": cols, "anchos": anchos}
        self.encabezado_tabla(t)
        self.cab = t
        self.set_font("dv", "", 7)
        for n, fila in enumerate(filas):
            celdas = [(c if isinstance(c, dict) else {"t": "" if c is None else str(c)}) for c in fila]
            # alto de la fila: la celda con más líneas
            lineas = 1
            for c, w in zip(celdas, anchos):
                lineas = max(lineas, len(self.multi_cell(w - 1.6, 3.6, str(c.get("t", "")), dry_run=True, output="LINES")))
            alto = min(lineas, 12) * 3.6 + 1.6
            if self.get_y() + alto > self.h - 14:
                self.add_page()
            y = self.get_y()
            if n % 2:
                self.set_fill_color(248, 249, 250)
                self.rect(10, y, self.w - 20, alto, style="F")
            x = 10
            for c, w in zip(celdas, anchos):
                txt = str(c.get("t", ""))
                if c.get("c") in COL and txt:
                    fondo, tinta = COL[c["c"]]
                    tam = 6.5
                    self.set_font("dv", "B", tam)
                    while self.get_string_width(txt) + 3 > w - 1.6 and tam > 4.5:
                        tam -= 0.5
                        self.set_font("dv", "B", tam)
                    an = min(w - 1.6, self.get_string_width(txt) + 3)
                    self.set_fill_color(*fondo)
                    self.rect(x + 0.8, y + 0.9, an, 3.8, style="F", round_corners=True, corner_radius=0.9)
                    self.set_text_color(*tinta)
                    self.set_xy(x + 0.8, y + 0.9)
                    self.cell(an, 3.8, txt, align="C")
                    self.set_font("dv", "", 7)
                else:
                    self.set_text_color(*TINTA)
                    self.set_xy(x + 0.8, y + 0.8)
                    lns = self.multi_cell(w - 1.6, 3.6, txt, dry_run=True, output="LINES")
                    if len(lns) > 12:
                        txt = "\n".join(lns[:11] + [lns[11][: max(0, len(lns[11]) - 3)] + "…"])
                    self.multi_cell(w - 1.6, 3.6, txt, align="L")
                x += w
            self.set_draw_color(*LINEA)
            self.line(10, y + alto, self.w - 10, y + alto)
            self.set_y(y + alto)
        self.cab = None
        self.ln(5)

    SERIE = [(37, 99, 235), (234, 88, 12), (22, 163, 74), (147, 51, 234), (219, 39, 119)]

    def linea(self, g):
        """Gráfica de líneas de % por fecha (tendencia). Eje Y de un múltiplo de 10 bajo el mínimo hasta 100; línea punteada en la meta."""
        series = [x for x in (g.get("series") or []) if x.get("pts")]
        if not series:
            self.set_font("dv", "", 8)
            self.set_text_color(*TENUE)
            self.cell(0, 6, "Sin mediciones todavía.", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
            return
        alto, izq, abajo = 62, 12, 7
        if self.get_y() + alto + 12 > self.h - 14:
            self.add_page()
        x0, y0, w, h = 10 + izq, self.get_y() + 2, self.w - 20 - izq - 4, alto - abajo
        dia = lambda f: date.fromisoformat(f[:10]).toordinal()
        fechas = sorted({p[0][:10] for x in series for p in x["pts"]})
        vals = [float(p[1]) for x in series for p in x["pts"]] + ([float(g["meta"])] if g.get("meta") else [])
        lo = max(0, int((min(vals) - 5) // 10 * 10)); hi = 100
        t0, t1 = dia(fechas[0]), dia(fechas[-1])
        X = lambda f: x0 + w / 2 if t0 == t1 else x0 + (dia(f) - t0) / (t1 - t0) * w
        Y = lambda v: y0 + h - (float(v) - lo) / (hi - lo) * h
        self.set_font("dv", "", 6.5)
        for i in range(5):
            v = lo + (hi - lo) * i / 4
            self.set_draw_color(*(LINEA if i else TENUE))
            self.set_line_width(0.15)
            self.line(x0, Y(v), x0 + w, Y(v))
            self.set_text_color(*TENUE)
            self.set_xy(10, Y(v) - 1.8)
            self.cell(izq - 1, 3.6, f"{v:.0f} %", align="R")
        if g.get("meta"):
            self.set_draw_color(22, 163, 74)
            self.set_dash_pattern(dash=1.2, gap=1)
            self.line(x0, Y(g["meta"]), x0 + w, Y(g["meta"]))
            self.set_dash_pattern()
        for f in ([fechas[0]] + ([fechas[len(fechas) // 2]] if len(fechas) > 2 else []) + ([fechas[-1]] if len(fechas) > 1 else [])):
            self.set_xy(X(f) - 10, y0 + h + 1)
            self.cell(20, 3.5, f[8:10] + "/" + f[5:7] + "/" + f[2:4], align="C")
        for k, x in enumerate(series):
            c = self.SERIE[k % len(self.SERIE)]
            self.set_draw_color(*c)
            self.set_fill_color(*c)
            self.set_line_width(0.5)
            pts = sorted(x["pts"], key=lambda p: p[0])
            for a, b in zip(pts, pts[1:]):
                self.line(X(a[0][:10]), Y(a[1]), X(b[0][:10]), Y(b[1]))
            for p in pts if len(pts) <= 60 else pts[-1:]:
                self.ellipse(X(p[0][:10]) - 0.7, Y(p[1]) - 0.7, 1.4, 1.4, style="F")
            u = pts[-1]
            self.set_font("dv", "B", 6.5)
            self.set_text_color(*c)
            self.set_xy(min(X(u[0][:10]) + 1, x0 + w - 12), Y(u[1]) - 4.2)
            self.cell(12, 3.5, f"{float(u[1]):.1f} %")
        self.set_line_width(0.2)
        # leyenda
        self.set_xy(x0, y0 + alto - 1)
        for k, x in enumerate(series):
            c = self.SERIE[k % len(self.SERIE)]
            self.set_fill_color(*c)
            self.rect(self.get_x(), self.get_y() + 1, 2.5, 2.5, style="F")
            self.set_x(self.get_x() + 3.5)
            self.set_font("dv", "", 7)
            self.set_text_color(*TINTA)
            u = x["pts"][-1]
            txt = f"{x['nombre']}  {float(u[1]):.1f} % ({u[2]} servidor(es) medidos)"
            self.cell(self.get_string_width(txt) + 6, 4.5, txt)
        self.set_y(y0 + alto + 5)

    # ================================================================== reporte por capítulos
    ROJO = (200, 30, 45)
    NOCHE = (17, 19, 26)

    def rgb(self, c, i=1):
        """color de la paleta: nombre de COL (i=0 fondo suave, 1 tinta) o tripleta"""
        if isinstance(c, (list, tuple)):
            return tuple(c)
        return {"danger": ((248, 215, 218), (220, 53, 69)), "warning": ((255, 236, 181), (230, 150, 0)),
                "success": ((209, 231, 221), (25, 135, 84)), "info": ((207, 244, 252), (13, 150, 180)),
                "primary": ((207, 226, 255), (37, 99, 235)), "secondary": ((226, 227, 229), (108, 117, 125)),
                "dark": ((206, 212, 218), (52, 58, 64)), "serio": ((252, 222, 205), (234, 88, 12)),
                "rojo": ((250, 214, 218), self.ROJO)}.get(c or "secondary", ((226, 227, 229), (108, 117, 125)))[i]

    def portada(self, pt):
        self.sin_marco = True
        self.add_page()
        self.paginas_sin_marco = set(getattr(self, "paginas_sin_marco", ())) | {self.page_no()}
        self.set_auto_page_break(False)
        W, H = self.w, self.h
        self.set_fill_color(*self.NOCHE)
        self.rect(0, 0, W, H, style="F")
        # franjas diagonales tenues
        with self.local_context(fill_opacity=0.06):
            self.set_fill_color(255, 255, 255)
            for k in range(6):
                x = W * 0.48 + k * 26
                self.polygon([(x, 0), (x + 14, 0), (x - 60, H), (x - 74, H)], style="F")
        self.set_fill_color(*self.ROJO)
        self.rect(0, 0, 7, H, style="F")
        self.rect(0, H - 3, W, 3, style="F")
        logo = self.d.get("logo")
        if logo and os.path.exists(logo):
            self.image(logo, 22, 22, h=30)
        self.set_xy(22, 58)
        self.set_text_color(255, 255, 255)
        self.set_font("dv", "B", 30)
        self.multi_cell(W * 0.66, 13, pt.get("titulo", ""), align="L", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        self.set_x(22)
        self.set_text_color(*self.ROJO)
        self.set_font("dv", "B", 13)
        self.cell(0, 9, pt.get("subtitulo", ""), new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        self.ln(2)
        self.set_text_color(200, 205, 214)
        self.set_font("dv", "", 9.5)
        for ln_ in pt.get("lineas") or []:
            self.set_x(22)
            self.multi_cell(W - 50, 5.2, ln_, align="L", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        kp = pt.get("kpis") or []
        if kp:
            n = len(kp)
            ancho = min(44, (W - 44 - (n - 1) * 4) / n)
            y = H - 52
            for i, k in enumerate(kp):
                x = 22 + i * (ancho + 4)
                with self.local_context(fill_opacity=0.08):
                    self.set_fill_color(255, 255, 255)
                    self.rect(x, y, ancho, 28, style="F", round_corners=True, corner_radius=2)
                self.set_fill_color(*self.rgb(k[2] if len(k) > 2 else "secondary"))
                self.rect(x, y, 1.6, 28, style="F")
                self.set_xy(x + 5, y + 4)
                self.set_text_color(255, 255, 255)
                self.set_font("dv", "B", 17)
                self.cell(ancho - 7, 9, str(k[1]))
                self.set_xy(x + 5, y + 15)
                self.set_text_color(175, 182, 194)
                self.set_font("dv", "", 7.2)
                self.multi_cell(ancho - 7, 3.4, str(k[0])[:70], align="L")
        self.set_xy(22, H - 14)
        self.set_text_color(130, 138, 150)
        self.set_font("dv", "", 7.5)
        self.cell(0, 4, "Información confidencial · uso interno · generado " + self.d.get("generado", ""))
        self.sin_marco = False
        self.set_auto_page_break(True, margin=14)

    def pintar_indice(self, pdf, outline):
        pdf.set_xy(10, 24)
        pdf.set_font("dv", "B", 16)
        pdf.set_text_color(*ACENTO)
        pdf.cell(0, 10, "Contenido", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        pdf.ln(2)
        for s in outline:
            if s.level > 1:
                continue
            link = pdf.add_link(page=s.page_number)
            nivel0 = s.level == 0
            pdf.set_font("dv", "B" if nivel0 else "", 10 if nivel0 else 8.5)
            pdf.set_text_color(*(TINTA if nivel0 else TENUE))
            x0 = 14 if nivel0 else 22
            pdf.set_x(x0)
            nombre = s.name
            ancho_pag = 14
            ancho_nom = pdf.get_string_width(nombre)
            disp = pdf.w - 10 - x0 - ancho_pag
            pdf.cell(ancho_nom + 1, 5.6 if nivel0 else 4.2, nombre, link=link)
            # puntos guía
            pdf.set_text_color(*LINEA)
            puntos = max(0, int((disp - ancho_nom - 3) / pdf.get_string_width(".")))
            pdf.cell(disp - ancho_nom - 1, 5.6 if nivel0 else 4.2, "." * puntos, link=link)
            pdf.set_text_color(*(TINTA if nivel0 else TENUE))
            pdf.cell(ancho_pag, 5.6 if nivel0 else 4.2, str(s.page_number), align="R", link=link, new_x=XPos.LMARGIN, new_y=YPos.NEXT)
            if nivel0:
                pdf.ln(0.5)

    def capitulo(self, m, num):
        if not getattr(self, "fresca", False):
            self.add_page()
        self.fresca = False
        self.start_section(f"{num}. {m.get('titulo', '')}", level=0)
        c = self.rgb(m.get("color") or "primary")
        y = self.get_y()
        self.set_fill_color(*c)
        self.rect(10, y, self.w - 20, 17, style="F", round_corners=True, corner_radius=2)
        with self.local_context(fill_opacity=0.18):
            self.set_fill_color(255, 255, 255)
            self.rect(self.w - 70, y, 60, 17, style="F", round_corners=True, corner_radius=2)
        self.set_xy(15, y + 2.4)
        self.set_text_color(255, 255, 255)
        self.set_font("dv", "B", 15)
        self.cell(16, 8, f"{num:02d}")
        self.set_font("dv", "B", 14)
        self.cell(0, 8, m.get("titulo", ""))
        self.set_xy(31, y + 10)
        self.set_font("dv", "", 7.8)
        self.cell(self.w - 110, 4.5, (m.get("descripcion") or "")[:170])
        self.set_y(y + 21)
        if m.get("kpis"):
            self.tarjetas_mod(m["kpis"])
        if m.get("hallazgos"):
            self.hallazgos(m["hallazgos"])
        if m.get("graficas"):
            self.rejilla(m["graficas"])
        for s in m.get("secciones") or []:
            if s.get("pagina_nueva"):
                self.add_page()
            if s.get("titulo"):
                self.start_section(s["titulo"], level=1)
            self.seccion(s)

    def tarjetas_mod(self, kp):
        por_fila = min(6, max(4, len(kp)))
        ancho = (self.w - 20 - (por_fila - 1) * 3) / por_fila
        for i, k in enumerate(kp):
            col = i % por_fila
            if col == 0 and i:
                self.ln(20)
            x = 10 + col * (ancho + 3)
            y = self.get_y()
            tinta = self.rgb(k[2] if len(k) > 2 else "secondary")
            self.set_fill_color(248, 249, 251)
            self.set_draw_color(*LINEA)
            self.rect(x, y, ancho, 17, style="DF", round_corners=True, corner_radius=1.8)
            self.set_fill_color(*tinta)
            self.rect(x, y + 2, 1.3, 13, style="F")
            self.set_xy(x + 4, y + 1.6)
            tam = 13.5
            self.set_font("dv", "B", tam)
            while self.get_string_width(str(k[1])) > ancho - 7 and tam > 7:
                tam -= 0.5
                self.set_font("dv", "B", tam)
            self.set_text_color(*tinta)
            self.cell(ancho - 6, 7, str(k[1]))
            self.set_xy(x + 4, y + 9)
            self.set_font("dv", "B", 6.8)
            self.set_text_color(*TINTA)
            self.cell(ancho - 6, 3.5, str(k[0])[:46])
            if len(k) > 3 and k[3]:
                self.set_xy(x + 4, y + 12.5)
                self.set_font("dv", "", 6.2)
                self.set_text_color(*TENUE)
                self.cell(ancho - 6, 3.2, str(k[3])[:58])
            self.set_y(y)
        self.ln(21)

    def hallazgos(self, hs):
        alto = 7 + sum(max(1, len(self.multi_cell(self.w - 32, 3.9, str(h[0]), dry_run=True, output="LINES"))) * 3.9 + 1 for h in hs)
        if self.get_y() + alto > self.h - 16:
            self.add_page()
        y = self.get_y()
        self.set_fill_color(252, 248, 240)
        self.rect(10, y, self.w - 20, alto, style="F", round_corners=True, corner_radius=1.8)
        self.set_fill_color(*self.ROJO)
        self.rect(10, y, 1.4, alto, style="F")
        self.set_xy(14, y + 1.8)
        self.set_font("dv", "B", 8.5)
        self.set_text_color(*TINTA)
        self.cell(0, 4, "Hallazgos clave", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
        self.set_y(y + 6.6)
        for h in hs:
            yy = self.get_y()
            self.set_fill_color(*self.rgb(h[1] if len(h) > 1 else "secondary"))
            self.ellipse(15, yy + 1.2, 1.8, 1.8, style="F")
            self.set_xy(19, yy)
            self.set_font("dv", "", 7.6)
            self.set_text_color(*TINTA)
            self.multi_cell(self.w - 32, 3.9, str(h[0]), align="L", new_x=XPos.LMARGIN, new_y=YPos.NEXT)
            self.ln(1)
        self.set_y(y + alto + 4)

    # ------------------------------------------------------------------ gráficas en rejilla
    def rejilla(self, gs):
        por_fila = 3 if len(gs) >= 3 else max(1, len(gs))
        alto = 64
        i = 0
        while i < len(gs):
            fila = gs[i:i + por_fila]
            # una gráfica «ancha» ocupa toda la fila
            if any(g.get("ancho") for g in fila):
                fila = [gs[i]] if gs[i].get("ancho") else [g for g in fila if not g.get("ancho")]
            n = len(fila)
            if self.get_y() + alto > self.h - 14:
                self.add_page()
            y = self.get_y()
            w = (self.w - 20 - (n - 1) * 4) / n
            for k, g in enumerate(fila):
                x = 10 + k * (w + 4)
                self.set_draw_color(*LINEA)
                self.set_fill_color(255, 255, 255)
                self.rect(x, y, w, alto, style="DF", round_corners=True, corner_radius=1.8)
                self.set_xy(x + 3, y + 2)
                self.set_font("dv", "B", 8)
                self.set_text_color(*TINTA)
                self.cell(w - 6, 4, g.get("titulo", "")[:80])
                if g.get("sub"):
                    self.set_xy(x + 3, y + 6)
                    self.set_font("dv", "", 6.3)
                    self.set_text_color(*TENUE)
                    self.cell(w - 6, 3, g["sub"][:110])
                caja = (x + 3, y + 10, w - 6, alto - 13)
                getattr(self, "g_" + g.get("tipo", "barras"), self.g_barras)(g, caja)
            self.set_y(y + alto + 4)
            i += len(fila)

    PAL = [(37, 99, 235), (220, 53, 69), (25, 135, 84), (230, 150, 0), (13, 150, 180), (147, 51, 234), (219, 39, 119), (108, 117, 125)]

    def color_i(self, it, k):
        c = it[2] if len(it) > 2 and it[2] else None
        return self.rgb(c) if c else self.PAL[k % len(self.PAL)]

    def vacio(self, caja, txt="Sin datos todavía"):
        x, y, w, h = caja
        self.set_xy(x, y + h / 2 - 3)
        self.set_font("dv", "", 7.5)
        self.set_text_color(*TENUE)
        self.cell(w, 5, txt, align="C")

    def g_dona(self, g, caja):
        x, y, w, h = caja
        its = [it for it in g.get("items") or [] if float(it[1] or 0) > 0]
        total = sum(float(it[1]) for it in its)
        if not total:
            return self.vacio(caja, g.get("vacio", "Sin datos todavía"))
        r = min(h, w * 0.5) / 2 - 1
        cx, cy = x + r + 2, y + h / 2
        ang = 270.0
        for k, it in enumerate(its):
            a = 360.0 * float(it[1]) / total
            self.set_fill_color(*self.color_i(it, k))
            if a >= 359.9:
                self.ellipse(cx - r, cy - r, 2 * r, 2 * r, style="F")
            elif a > 0.05:
                self.solid_arc(cx - r, cy - r, 2 * r, ang, ang + a, clockwise=False, style="F")
            ang += a
        ri = r * 0.6
        self.set_fill_color(255, 255, 255)
        self.ellipse(cx - ri, cy - ri, 2 * ri, 2 * ri, style="F")
        cen = g.get("centro") or [f"{int(total):,}", "total"]
        self.set_xy(cx - ri, cy - 4.5)
        self.set_font("dv", "B", 11)
        self.set_text_color(*TINTA)
        self.cell(2 * ri, 5.5, str(cen[0]), align="C")
        self.set_xy(cx - ri, cy + 1)
        self.set_font("dv", "", 6)
        self.set_text_color(*TENUE)
        self.cell(2 * ri, 3, str(cen[1])[:18], align="C")
        # leyenda
        lx = cx + r + 5
        lw = x + w - lx
        ly = y + max(0, h / 2 - len(its[:9]) * 2.6)
        for k, it in enumerate(its[:9]):
            self.set_fill_color(*self.color_i(it, k))
            self.rect(lx, ly + 0.9, 2.4, 2.4, style="F")
            self.set_xy(lx + 3.4, ly)
            self.set_font("dv", "", 6.4)
            self.set_text_color(*TINTA)
            pct = 100.0 * float(it[1]) / total
            et = str(it[0])
            v = f"{float(it[1]):,.0f}  ({pct:.0f} %)"
            self.cell(lw - 3.4 - self.get_string_width(v) - 1, 4.2, et[:34])
            self.set_font("dv", "B", 6.4)
            self.cell(self.get_string_width(v) + 1, 4.2, v, align="R")
            ly += 5.2

    def g_medidor(self, g, caja):
        x, y, w, h = caja
        v = g.get("valor")
        if v is None:
            return self.vacio(caja, g.get("vacio", "Sin medición"))
        v = max(0.0, min(100.0, float(v)))
        r = min(w / 2 - 4, h - 12)
        cx, cy = x + w / 2, y + r + 3
        self.set_fill_color(233, 236, 239)
        self.solid_arc(cx - r, cy - r, 2 * r, 180, 360, clockwise=False, style="F")
        col = self.rgb(g.get("color") or ("success" if v >= 90 else "warning" if v >= 75 else "danger"))
        self.set_fill_color(*col)
        if v > 0:
            self.solid_arc(cx - r, cy - r, 2 * r, 180, 180 + 180 * v / 100, clockwise=False, style="F")
        ri = r * 0.68
        self.set_fill_color(255, 255, 255)
        self.solid_arc(cx - ri - 0.2, cy - ri - 0.2, 2 * ri + 0.4, 179, 361, clockwise=False, style="F")
        meta = g.get("meta")
        if meta:
            a = math.radians(180 + 180 * float(meta) / 100)
            self.set_draw_color(*TINTA)
            self.set_line_width(0.5)
            self.line(cx + (ri - 1) * math.cos(a), cy + (ri - 1) * math.sin(a), cx + (r + 1.5) * math.cos(a), cy + (r + 1.5) * math.sin(a))
            self.set_line_width(0.2)
        self.set_xy(cx - ri, cy - 8.5)
        self.set_font("dv", "B", 15)
        self.set_text_color(*col)
        self.cell(2 * ri, 7, f"{v:.1f} %", align="C")
        self.set_xy(x, cy + 2)
        self.set_font("dv", "", 6.5)
        self.set_text_color(*TENUE)
        self.multi_cell(w, 3.3, g.get("pie", ""), align="C")

    def g_barras(self, g, caja):
        x, y, w, h = caja
        its = g.get("items") or []
        if not its:
            return self.vacio(caja, g.get("vacio", "Sin datos todavía"))
        its = its[: max(1, int(h // 5.2))]
        suf = g.get("sufijo", "")
        mx = float(g.get("max") or max(float(it[1] or 0) for it in its) or 1)
        self.set_font("dv", "", 6.4)
        le = min(w * 0.42, max(self.get_string_width(str(it[0])[:30]) for it in its) + 2)
        bh = min(4.2, h / len(its) - 1.2)
        paso = h / len(its)
        meta = g.get("meta")
        for k, it in enumerate(its):
            yy = y + k * paso + (paso - bh) / 2
            self.set_xy(x, yy - 0.3)
            self.set_font("dv", "", 6.4)
            self.set_text_color(*TINTA)
            self.cell(le - 1, bh + 0.6, str(it[0])[:30], align="R")
            bw = (w - le - 14) * min(1.0, float(it[1] or 0) / mx)
            self.set_fill_color(241, 243, 245)
            self.rect(x + le, yy, w - le - 14, bh, style="F", round_corners=True, corner_radius=0.8)
            if float(it[1] or 0) > 0:
                bw = max(bw, 0.8)
                self.set_fill_color(*self.color_i(it, 0 if g.get("un_color", True) else k))
                if bw >= 2:
                    self.rect(x + le, yy, bw, bh, style="F", round_corners=True, corner_radius=0.8)
                else:
                    self.rect(x + le, yy, bw, bh, style="F")
            self.set_xy(x + le + (w - le - 14) + 0.8, yy - 0.3)
            self.set_font("dv", "B", 6.4)
            val = float(it[1] or 0)
            self.cell(13, bh + 0.6, (f"{val:.1f}" if suf == " %" else f"{val:,.0f}") + suf)
        if meta:
            mxp = x + le + (w - le - 14) * float(meta) / mx
            self.set_draw_color(22, 163, 74)
            self.set_dash_pattern(dash=0.8, gap=0.7)
            self.line(mxp, y - 1, mxp, y + h)
            self.set_dash_pattern()

    def g_columnas(self, g, caja):
        x, y, w, h = caja
        cats = g.get("x") or []
        series = g.get("series") or []
        if not cats or not series:
            return self.vacio(caja, g.get("vacio", "Sin datos todavía"))
        tot = [sum(float(s["vals"][i] or 0) for s in series) for i in range(len(cats))]
        mx = max(tot) or 1
        ley = 5 if len(series) > 1 else 0
        ab = 7
        y += 5
        h -= 5
        hh = h - ab - ley
        cw = w / len(cats)
        bw = min(12, cw * 0.62)
        for i, c in enumerate(cats):
            base = y + hh
            for k, s in enumerate(series):
                v = float(s["vals"][i] or 0)
                if v <= 0:
                    continue
                bh = hh * v / mx
                self.set_fill_color(*(self.rgb(s["color"]) if s.get("color") else self.PAL[k % len(self.PAL)]))
                self.rect(x + i * cw + (cw - bw) / 2, base - bh, bw, bh, style="F")
                base -= bh
            self.set_font("dv", "B", 5.8)
            self.set_text_color(*TINTA)
            self.set_xy(x + i * cw, base - 3.6)
            self.cell(cw, 3.3, f"{tot[i]:,.0f}", align="C")
            self.set_font("dv", "", 5.6)
            self.set_text_color(*TENUE)
            self.set_xy(x + i * cw, y + hh + 0.8)
            self.cell(cw, 3, str(c)[: max(4, int(cw / 1.3))], align="C")
        self.set_draw_color(*LINEA)
        self.line(x, y + hh, x + w, y + hh)
        if ley:
            lx = x
            for k, s in enumerate(series):
                self.set_fill_color(*(self.rgb(s["color"]) if s.get("color") else self.PAL[k % len(self.PAL)]))
                self.rect(lx, y + h - 3.2, 2.4, 2.4, style="F")
                self.set_xy(lx + 3.2, y + h - 4)
                self.set_font("dv", "", 6.2)
                self.set_text_color(*TINTA)
                tw = self.get_string_width(s["nombre"]) + 6
                self.cell(tw, 4, s["nombre"])
                lx += tw + 3.2

    def g_linea(self, g, caja):
        x, y, w, h = caja
        series = [s for s in (g.get("series") or []) if s.get("pts")]
        if not series:
            return self.vacio(caja, g.get("vacio", "Sin mediciones todavía"))
        izq, abajo = 9, 9
        x0, y0, ww, hh = x + izq, y + 1, w - izq - 10, h - abajo - 2
        dia = lambda f: date.fromisoformat(f[:10]).toordinal()
        fechas = sorted({p[0][:10] for s in series for p in s["pts"]})
        vals = [float(p[1]) for s in series for p in s["pts"]] + ([float(g["meta"])] if g.get("meta") else [])
        lo = max(0, int((min(vals) - 5) // 10 * 10)); hi = 100
        t0, t1 = dia(fechas[0]), dia(fechas[-1])
        X = lambda f: x0 + ww / 2 if t0 == t1 else x0 + (dia(f) - t0) / (t1 - t0) * ww
        Y = lambda v: y0 + hh - (float(v) - lo) / (hi - lo) * hh
        self.set_font("dv", "", 5.6)
        for i in range(5):
            v = lo + (hi - lo) * i / 4
            self.set_draw_color(*LINEA)
            self.set_line_width(0.12)
            self.line(x0, Y(v), x0 + ww, Y(v))
            self.set_text_color(*TENUE)
            self.set_xy(x, Y(v) - 1.5)
            self.cell(izq - 1, 3, f"{v:.0f}", align="R")
        if g.get("meta"):
            self.set_draw_color(22, 163, 74)
            self.set_dash_pattern(dash=1, gap=0.8)
            self.line(x0, Y(g["meta"]), x0 + ww, Y(g["meta"]))
            self.set_dash_pattern()
        for f in ([fechas[0]] + ([fechas[len(fechas) // 2]] if len(fechas) > 2 else []) + ([fechas[-1]] if len(fechas) > 1 else [])):
            self.set_xy(X(f) - 8, y0 + hh + 0.8)
            self.cell(16, 3, f[8:10] + "/" + f[5:7] + "/" + f[2:4], align="C")
        for k, s in enumerate(series):
            c = self.SERIE[k % len(self.SERIE)]
            self.set_draw_color(*c)
            self.set_fill_color(*c)
            self.set_line_width(0.45)
            pts = sorted(s["pts"], key=lambda p: p[0])
            for a, b in zip(pts, pts[1:]):
                self.line(X(a[0][:10]), Y(a[1]), X(b[0][:10]), Y(b[1]))
            if len(pts) <= 40:
                for p in pts:
                    self.ellipse(X(p[0][:10]) - 0.55, Y(p[1]) - 0.55, 1.1, 1.1, style="F")
            u = pts[-1]
            self.set_font("dv", "B", 5.8)
            self.set_text_color(*c)
            self.set_xy(min(X(u[0][:10]) + 0.8, x0 + ww), Y(u[1]) - 3.6)
            self.cell(10, 3, f"{float(u[1]):.1f}")
        self.set_line_width(0.2)
        lx = x0
        for k, s in enumerate(series[:4]):
            c = self.SERIE[k % len(self.SERIE)]
            self.set_fill_color(*c)
            self.rect(lx, y + h - 2.6, 2.2, 2.2, style="F")
            self.set_xy(lx + 3, y + h - 3.4)
            self.set_font("dv", "", 5.8)
            self.set_text_color(*TINTA)
            tw = self.get_string_width(s["nombre"][:30]) + 3
            self.cell(tw, 3.6, s["nombre"][:30])
            lx += tw + 3


def main():
    d = json.load(open(sys.argv[1], encoding="utf-8"))
    pdf = Pdf(d)
    pdf.set_title(d.get("titulo", "Reporte"))
    pdf.set_creator("Shikata")
    if d.get("portada"):
        pdf.portada(d["portada"])
    if d.get("indice"):
        pdf.add_page()
        mods = d.get("modulos") or []
        n0 = len(mods) + (1 if (d.get("resumen") or d.get("secciones")) else 0)
        n1 = sum(1 for m in mods for x in (m.get("secciones") or []) if x.get("titulo"))
        alto = 14 + n0 * 6.1 + n1 * 4.2
        pdf.insert_toc_placeholder(pdf.pintar_indice, pages=max(1, math.ceil(alto / (pdf.h - 24 - 16))))
        pdf.fresca = True
    if d.get("resumen") or d.get("secciones") or not d.get("modulos"):
        if not getattr(pdf, "fresca", False):
            pdf.add_page()
        pdf.fresca = False
        if d.get("modulos"):
            pdf.start_section(d.get("resumen_titulo", "Resumen ejecutivo"), level=0)
            if d.get("resumen_titulo"):
                pdf.set_font("dv", "B", 15)
                pdf.set_text_color(*ACENTO)
                pdf.cell(0, 9, d["resumen_titulo"], new_x=XPos.LMARGIN, new_y=YPos.NEXT)
                pdf.ln(1)
            pdf.tarjetas_mod(d.get("resumen") or [])
        else:
            pdf.tarjetas(d.get("resumen") or [])
        if d.get("graficas"):
            pdf.rejilla(d["graficas"])
        if d.get("hallazgos"):
            pdf.hallazgos(d["hallazgos"])
        for s in d.get("secciones") or []:
            if s.get("pagina_nueva"):
                pdf.add_page()
            pdf.seccion(s)
    for i, m in enumerate(d.get("modulos") or [], 1):
        pdf.capitulo(m, i)
    pdf.output(sys.argv[2])


if __name__ == "__main__":
    main()
