# Le pupitre en impression 3D : la boîte complète, d'après les cotes de la notice
# (console/README.md, § 4) et du gabarit de façade. Génère une pièce STEP et STL par élément.
#
#   python3 pupitre3d.py [dossier de sortie]      (il faut CadQuery : pip install cadquery)
#
# Repère de la boîte : X de gauche à droite (0 à 380), Y de l'avant vers l'arrière (0 à 260),
# Z vers le haut (0 = le dessous). Le dessus est incliné : 50 mm de haut à l'avant, 80 à
# l'arrière. Les cotes des éléments du dessus sont prises SUR le dessus, depuis le coin avant
# gauche (comme sur le gabarit) : u le long de X, v le long de la pente.
#
# Les pièces : le couvercle (avec le puits de la fente), la caisse (les quatre parois), le fond,
# le fourreau du tiroir, la butée du fourreau et le tiroir.
import math
import sys
from pathlib import Path

import cadquery as cq

# ------------------------------------------------------------------ les grandes cotes
L, P = 380.0, 260.0          # largeur (X) et profondeur (Y) hors tout
H_AV, H_AR = 50.0, 80.0      # hauteur hors tout à l'avant et à l'arrière
TETA = math.atan((H_AR - H_AV) / P)
PENTE = P / math.cos(TETA)   # longueur du dessus le long de la pente (≈ 261,7 mm)
E = 3.0                      # épaisseur des parois
T = 4.0                      # épaisseur du couvercle
F = 3.0                      # épaisseur du fond
JEU = 0.4                    # jeu d'emboîtement (résine ou nylon : ±0,3 mm)
PILOTE = 2.5                 # avant-trou d'une vis M3 autotaraudeuse dans le plastique
GROS_BOUTON = 22.5           # Ø du gros bouton : 22,5 pour un champignon à visser ; à mesurer


def vers_boite(forme):
    """Du repère du dessus (u, v, w ; w = 0 sur le dessus) au repère de la boîte."""
    return forme.rotate((0, 0, 0), (1, 0, 0), math.degrees(TETA)).translate((0, 0, H_AV))


def cyl(r, h, x, y, z0=0.0):
    return cq.Workplane("XY").circle(r).extrude(h).translate((x, y, z0))


def bloc(x0, x1, y0, y1, z0, z1):
    return cq.Workplane("XY").box(x1 - x0, y1 - y0, z1 - z0, centered=False).translate((x0, y0, z0))


# Les vis du couvercle (u, v) : trois à l'avant, trois à l'arrière, une sur chaque côté. Elles
# évitent les aimants, les boutons et les fenêtres.
VIS_COUVERCLE = [(60, 7.0), (200, 7.0), (330, 7.0), (60, PENTE - 7.0), (200, PENTE - 7.0), (330, PENTE - 7.0),
                 (7.0, 130), (L - 7.0, 130)]
# Les vis du fond (x, y) : les quatre coins et deux au milieu.
VIS_FOND = [(E + 5, E + 5), (L - E - 5, E + 5), (E + 5, P - E - 5), (L - E - 5, P - E - 5), (190, E + 5), (200, P - E - 5)]

# Le tiroir (repère de la boîte) : l'ouverture dans la paroi gauche.
TIR_Y, TIR_Z0, TIR_Z1 = 196.5, 13.0, 39.0       # centre en Y, bas et haut de l'ouverture
TIR_LARGE = 82.0                                 # largeur de l'ouverture (en Y)
FOUR_INT_Y, FOUR_INT_Z0, FOUR_INT_Z1 = 77.0, 16.0, 37.0   # l'intérieur du fourreau
FOUR_X1 = 120.0                                  # le bout du fourreau


# ------------------------------------------------------------------ le couvercle
def couvercle():
    w = cq.Workplane("XY").box(L, PENTE, T, centered=False).translate((0, 0, -T))

    def trou(u, v, d, prof=None):
        """Un trou rond depuis le dessus, traversant ou de profondeur prof."""
        h = T + 1 if prof is None else prof
        return cyl(d / 2, h + 0.01, u, v, -h)

    def fenetre(u, v, lu, lv, prof=None, z_haut=0.0):
        h = T + 1 if prof is None else prof
        return bloc(u - lu / 2, u + lu / 2, v - lv / 2, v + lv / 2, z_haut - h, z_haut + 0.01)

    def encoche(u, v, lu, lv, prof):
        """Une encoche creusée par-dessous (un module logé au plus près du dessus)."""
        return bloc(u - lu / 2, u + lu / 2, v - lv / 2, v + lv / 2, -T - 0.01, -T + prof)

    trous = []
    # Clavier 4×4 : un logement de 1 mm (la membrane au ras du dessus) et la fente de sa nappe.
    trous.append(fenetre(58, 200, 71, 79, prof=1.0))
    trous.append(fenetre(58, 200 - 39 + 4, 25, 3))
    # Haut-parleur : une grille de trous Ø 3 dans un cercle Ø 40 (pas de 5 mm, en quinconce).
    for i in range(-5, 6):
        for j in range(-5, 6):
            du, dv = i * 5.0 + (2.5 if j % 2 else 0), j * 4.33
            if du * du + dv * dv <= 18.5 ** 2:
                trous.append(trou(133 + du, 200 + dv, 3.0))
    trous.append(trou(190, 200, 38))                         # l'anneau de 12 LED (disque de plexiglas)
    trous.append(fenetre(285, 200, 75, 50))                   # l'écran (zone visible ≈ 74 × 49)
    for x in (46.7, 63.3, 80.0, 96.7, 113.3):                 # les 10 voyants
        trous.append(trou(x, 146, 6))
        trous.append(trou(x, 114, 6))
    trous.append(fenetre(190, 130, 68, 5))                    # la fente à cartes
    trous.append(encoche(295, 125, 61, 41, 2.0))              # le lecteur à plat : 2 mm de matière au-dessus
    trous.append(trou(325, 95, 4))                            # la LED du lecteur à plat
    trous.append(trou(358, 155, 12))                          # le capteur de couleur…
    trous.append(encoche(358, 155, 21, 21, 2.0))              # … logé à 2 mm du dessus
    trous.append(trou(358, 95, 6))                            # la prise jack…
    trous.append(trou(358, 95, 14, prof=2.0))                 # … et le lamage de son écrou
    trous.append(trou(358, 220, 12))                          # l'interrupteur à clé
    trous.append(trou(60, 79, 2))                             # la forge : 9 trous Ø 2 dans Ø 14
    for k in range(8):
        a = k * math.pi / 4
        trous.append(trou(60 + 5 * math.cos(a), 79 + 5 * math.sin(a), 2))
    trous.append(fenetre(175, 82, 50.5, 19.5))                # l'horloge (le boîtier de l'afficheur)
    trous.append(trou(235, 82, 10))                           # l'œil…
    trous.append(encoche(235, 82, 21, 16, 2.0))               # … logé à 2 mm du dessus
    for x in (35, 75, 115, 155):                              # les 4 boutons d'arcade
        trous.append(trou(x, 40, 30))
    trous.append(trou(190, 40, 7))                            # la molette
    trous.append(trou(295, 40, GROS_BOUTON))                  # le gros bouton
    for u in (15, 190, 365):                                  # les aimants Ø 10 × 3, encastrés
        for v in (15, 247):
            trous.append(trou(u, v, 10.2, prof=3.0))
    for u, v in VIS_COUVERCLE:                                # les vis M3 à tête fraisée
        trous.append(trou(u, v, 3.4))
        trous.append(cq.Workplane("XY").circle(1.7).workplane(offset=1.81).circle(3.4).loft()
                     .translate((u, v, -1.8)))

    # Sous le couvercle : le puits de la fente, ses appuis, et les deux entretoises de la plaque C.
    ip_u, ip_v, prof = 70.0, 5.6, 52.0                        # intérieur du puits, et sa profondeur
    puits = bloc(190 - ip_u / 2 - 2, 190 + ip_u / 2 + 2, 130 - ip_v / 2 - 2, 130 + ip_v / 2 + 2, -T - prof, -T)
    puits = puits.cut(bloc(190 - ip_u / 2, 190 + ip_u / 2, 130 - ip_v / 2, 130 + ip_v / 2, -T - prof + 2, -T + 0.01))
    # La niche de la LED de la fente, sur la paroi avant du puits, juste sous la fente.
    niche = bloc(184, 196, 130 - ip_v / 2 - 6, 130 - ip_v / 2, -T - 12, -T)
    niche = niche.cut(bloc(185.5, 194.5, 130 - ip_v / 2 - 4.5, 130 - ip_v / 2 + 0.01, -T - 10.5, -T + 0.01))
    # La tablette du RC522 de la fente, collé debout contre la paroi arrière du puits.
    tablette = bloc(190 - 31, 190 + 31, 130 + ip_v / 2 + 2, 130 + ip_v / 2 + 6, -T - prof, -T - prof + 2)
    w = w.union(puits).union(niche).union(tablette)
    for u in (128, 202):                                      # la plaque C (bus I2C), 10 mm sous le couvercle
        w = w.union(cyl(3.5, 10, u, 160, -T - 10)).cut(cyl(PILOTE / 2, 9, u, 160, -T - 9.01))
    for t in trous:
        w = w.cut(t)
    # Le bord avant de la fenêtre de l'écran, chanfreiné pour ne pas masquer le bas de l'image.
    chanfrein = (cq.Workplane("YZ").polyline([(175 - 0.01, 0.01), (175 - 3, 0.01), (175 - 0.01, -T + 0.5)]).close()
                 .extrude(75).translate((285 - 37.5, 0, 0)))
    return w.cut(chanfrein)


# ------------------------------------------------------------------ la caisse
def plan_coupe():
    """Tout ce qui est au-dessus du dessous du couvercle (pour araser les parois en pente)."""
    return vers_boite(cq.Workplane("XY").box(L + 100, PENTE + 100, 200, centered=False).translate((-50, -50, -T)))


def caisse():
    c = bloc(0, L, 0, P, 0, H_AR + 10).cut(bloc(E, L - E, E, P - E, -1, H_AR + 20))
    # Les colonnes du fond, dans les coins et au milieu, de 3 à 15 mm.
    for x, y in VIS_FOND:
        c = c.union(bloc(x - 5, x + 5, y - 5, y + 5, F, 15))
    # Les colonnes du couvercle : perpendiculaires au dessus, reliées à leur paroi.
    for u, v in VIS_COUVERCLE:
        col = cyl(4, 16, u, v, -T - 16)
        if v < 20:
            col = col.union(bloc(u - 4, u + 4, v - 6, v, -T - 16, -T))
        elif v > PENTE - 20:
            col = col.union(bloc(u - 4, u + 4, v, v + 6, -T - 16, -T))
        elif u < 20:
            col = col.union(bloc(u - 6, u, v - 4, v + 4, -T - 16, -T))
        else:
            col = col.union(bloc(u, u + 6, v - 4, v + 4, -T - 16, -T))
        col = col.cut(cyl(PILOTE / 2, 13, u, v, -T - 13))
        c = c.union(vers_boite(col).intersect(bloc(0, L, 0, P, 0, H_AR + 1)))
    c = c.cut(plan_coupe())
    for x, y in VIS_FOND:                                     # avant-trous des vis du fond
        c = c.cut(cyl(PILOTE / 2, 11, x, y, F - 0.01))
    # L'ouverture du tiroir, dans la paroi gauche.
    c = c.cut(bloc(-1, E + 1, TIR_Y - TIR_LARGE / 2, TIR_Y + TIR_LARGE / 2, TIR_Z0, TIR_Z1))
    # La paroi droite : avant-trous de la prise USB-C (Y = 175) et de l'interrupteur (Y = 200), à
    # agrandir au foret étagé selon les embases.
    for y in (175, 200):
        c = c.cut(cq.Workplane("YZ").circle(1.5).extrude(E + 2).translate((L - E - 1, y, 30)))
    return c


# ------------------------------------------------------------------ le fond
def fond():
    f = bloc(E + JEU, L - E - JEU, E + JEU, P - E - JEU, 0, F)
    for x, y in VIS_FOND:
        f = f.cut(cyl(1.7, F + 1, x, y, -0.5))
        f = f.cut(cq.Workplane("XY").circle(3.4).workplane(offset=1.8).circle(1.7).loft().translate((x, y, -0.01)))
    return f.cut(cyl(3, F + 1, 190, 25, -0.5))                # le passage des fils du ruban de LED


# ------------------------------------------------------------------ le tiroir et son fourreau
def fourreau():
    y0, y1 = TIR_Y - FOUR_INT_Y / 2, TIR_Y + FOUR_INT_Y / 2
    ext = bloc(E, FOUR_X1, y0 - E, y1 + E, FOUR_INT_Z0 - E, FOUR_INT_Z1 + E)
    f = ext.cut(bloc(E - 1, FOUR_X1 + 1, y0, y1, FOUR_INT_Z0, FOUR_INT_Z1))
    # La rainure du plancher : un ergot sous le tiroir y court ; elle s'arrête à 20 mm de la paroi
    # (le tiroir sort de 75 mm, pas plus).
    f = f.cut(bloc(20, FOUR_X1 + 1, TIR_Y - 3.2, TIR_Y + 3.2, FOUR_INT_Z0 - 1.5, FOUR_INT_Z0 + 0.01))
    # La fente du bras du servomoteur, en travers, 2 mm devant la paroi arrière du tiroir.
    f = f.cut(bloc(95, 103, TIR_Y - 12.5, TIR_Y + 12.5, FOUR_INT_Z1 - 0.01, FOUR_INT_Z1 + E + 0.01))
    # Le passage des fils de la LED du tiroir, juste derrière la paroi.
    f = f.cut(cyl(2, E + 1, 12, TIR_Y, FOUR_INT_Z1 - 0.5))
    # La patte arrière, collée contre la face arrière (elle remplace la cale de bois).
    f = f.union(bloc(20, 110, y1 + E, P - E - 0.2, FOUR_INT_Z1, FOUR_INT_Z1 + E))
    f = f.union(bloc(20, 110, P - E - 3.2, P - E - 0.2, FOUR_INT_Z1 - 12, FOUR_INT_Z1 + E))
    return f


def butee():
    """Le bloc du bout du fourreau : il porte le ressort (et, à côté, le microrupteur)."""
    b = bloc(105, FOUR_X1, TIR_Y - FOUR_INT_Y / 2 + JEU, TIR_Y + FOUR_INT_Y / 2 - JEU, FOUR_INT_Z0 + JEU, FOUR_INT_Z1 - JEU)
    zc = (FOUR_INT_Z0 + FOUR_INT_Z1) / 2
    return b.cut(cq.Workplane("YZ").circle(5.2).extrude(10.01).translate((104.99, TIR_Y, zc)))


def tiroir():
    j = 0.5
    y0, y1 = TIR_Y - 38, TIR_Y + 38
    corps = bloc(E, E + 100, y0, y1, FOUR_INT_Z0, FOUR_INT_Z0 + 20)
    corps = corps.cut(bloc(E + 1.6, E + 100 - 1.6, y0 + 1.6, y1 - 1.6, FOUR_INT_Z0 + 1.6, FOUR_INT_Z0 + 21))
    facade = bloc(0, E, TIR_Y - TIR_LARGE / 2 + j, TIR_Y + TIR_LARGE / 2 - j, TIR_Z0 + j, TIR_Z1 - j)
    ergot = bloc(E + 92, E + 96, TIR_Y - 2.5, TIR_Y + 2.5, FOUR_INT_Z0 - 1.2, FOUR_INT_Z0 + 0.01)
    return corps.union(facade).union(ergot)


PIECES = {
    "couvercle": couvercle,
    "caisse": caisse,
    "fond": fond,
    "fourreau-tiroir": fourreau,
    "butee-tiroir": butee,
    "tiroir": tiroir,
}


def main():
    sortie = Path(sys.argv[1] if len(sys.argv) > 1 else Path(__file__).resolve().parents[2] / "boitier-3d")
    sortie.mkdir(parents=True, exist_ok=True)
    formes = {}
    for nom, fabrique in PIECES.items():
        forme = fabrique()
        formes[nom] = forme
        cq.exporters.export(forme, str(sortie / f"{nom}.step"))
        cq.exporters.export(forme, str(sortie / f"{nom}.stl"), tolerance=0.05, angularTolerance=0.2)
        bb = forme.val().BoundingBox()
        vol = forme.val().Volume() / 1000
        print(f"✓ {nom:16s} {bb.xlen:6.1f} × {bb.ylen:6.1f} × {bb.zlen:5.1f} mm · {vol:6.0f} cm³")
    # L'assemblage, pour vérifier que tout s'emboîte (le couvercle posé sur la caisse).
    ass = cq.Assembly()
    ass.add(vers_boite(formes["couvercle"]), name="couvercle", color=cq.Color(0.85, 0.8, 0.7))
    for nom in ("caisse", "fond", "fourreau-tiroir", "butee-tiroir", "tiroir"):
        ass.add(formes[nom], name=nom, color=cq.Color(0.55, 0.6, 0.65))
    ass.save(str(sortie / "pupitre-assemble.step"))
    print(f"✓ pupitre-assemble.step")


if __name__ == "__main__":
    main()
