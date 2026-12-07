#!/usr/bin/env python3
"""Shikata · PDF genérico de reportes (fpdf2). Uso: pdf_reporte.py entrada.json salida.pdf

entrada.json:
  {"titulo", "subtitulo", "cuenta", "generado", "logo": ruta png,
   "resumen": [[etiqueta, valor, color?], ...],            # tarjetas de arriba
   "secciones": [{"titulo", "nota", "columnas": [[nombre, ancho_relativo], ...],
                  "filas": [[celda, ...], ...]}]}           # celda = texto o {"t": texto, "c": color}
  color: danger | warning | success | info | primary | secondary
"""
import json
import os
import sys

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


def main():
    d = json.load(open(sys.argv[1], encoding="utf-8"))
    pdf = Pdf(d)
    pdf.set_title(d.get("titulo", "Reporte"))
    pdf.set_creator("Shikata")
    pdf.add_page()
    pdf.tarjetas(d.get("resumen") or [])
    for s in d.get("secciones") or []:
        if s.get("pagina_nueva"):
            pdf.add_page()
        pdf.seccion(s)
    pdf.output(sys.argv[2])


if __name__ == "__main__":
    main()
