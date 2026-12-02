# Le pupitre en impression 3D

La boîte complète du pupitre, à faire imprimer (JLC3DP ou un autre service), à la place du
contreplaqué. Mêmes cotes que la notice (`console/README.md`, § 4) : les façades de mission et
le gabarit restent valables.

![Le pupitre assemblé](apercus/1-assemble.png)

## Les pièces

| Fichier (STL et STEP) | Taille (mm) | Volume | Ce que c'est |
|---|---|---|---|
| `couvercle` | 380 × 262 × 56 | 360 cm³ | Le dessus (4 mm), toutes ses découpes, le puits de la fente (52 mm de profondeur) et les deux entretoises de la plaque C |
| `caisse` | 380 × 260 × 76 | 239 cm³ | Les quatre parois (3 mm), dessus en pente, avec les colonnes des vis, l'ouverture du tiroir et les avant-trous de la prise USB-C et de l'interrupteur |
| `fond` | 373 × 253 × 3 | 283 cm³ | Il se glisse entre les parois et se visse par-dessous |
| `fourreau-tiroir` | 117 × 102 × 27 | 80 cm³ | Le fourreau du tiroir secret, avec sa patte collée à la face arrière |
| `butee-tiroir` | 15 × 76 × 20 | 22 cm³ | Le bout du fourreau : il porte le ressort (et le microrupteur) |
| `tiroir` | 103 × 81 × 25 | 28 cm³ | Le tiroir et sa façade, qui ferme l'ouverture de la paroi gauche |

`pupitre-assemble.step` montre tout en place, pour vérifier dans un logiciel 3D. Au total,
environ **1 000 cm³** de matière.

**La taille compte.** Le couvercle, la caisse et le fond font 380 mm de long : ils demandent
une machine qui les accepte d'un seul tenant. Vérifiez la taille maximale du procédé choisi
dans le [guide de JLC3DP](https://jlc3dp.com/help/article/3d-printing-design-guideline) avant
de commander. Les grandes machines à **résine (SLA)** les prennent en général ; en **nylon
(MJF)**, la limite tourne souvent autour de 370 mm et ne suffit pas. Dans ce cas, il faut
découper ces trois pièces en deux, avec des assemblages à coller : le script peut être adapté pour le faire.

## Le procédé conseillé

- **Résine (SLA), opaque** (noire ou grise) : précise, lisse, et les voyants cachés ne
  transparaissent pas. Une résine blanche ou translucide laisserait passer la lumière des
  LED à travers le couvercle.
- Le **nylon (MJF)** est plus solide aux chocs, mais plus limité en taille.
- Le **PLA (FDM)** est le moins cher, mais les grandes plaques plates se voilent souvent.

## Ce qui change par rapport au bois

- **Le couvercle se dévisse** : 8 vis M3, tête fraisée, au ras du dessus (la façade de
  mission les cache). Plus besoin de colle : tout ce qui est sous le couvercle reste
  accessible.
- **Le fond se visse** sur 6 colonnes (les 4 coins et 2 au milieu), par 6 vis M3 fraisées
  par-dessous.
- **Le lecteur à plat** est logé dans une encoche par-dessous : il ne lit plus qu'à travers
  2 mm de couvercle (au lieu de 5), donc mieux. L'œil et le capteur de couleur ont aussi leur
  encoche, à 2 mm du dessus.
- **Le clavier** a un logement de 1 mm : sa membrane arrive au ras du dessus.
- **Le puits de la fente** fait partie du couvercle, avec la niche de la LED de la fente et une
  tablette où poser le RC522 de la fente, debout contre sa paroi arrière.
- **Le tiroir** n'a plus besoin de taquet : le bras du servomoteur descend par la fente du
  fourreau **dans le tiroir**, juste devant sa paroi arrière. Un ergot sous le tiroir court dans
  une rainure du fourreau : le tiroir sort de 75 mm, pas plus.

## Ce qui reste à adapter au montage

- **La prise USB-C et l'interrupteur général** (paroi droite) : la caisse n'a que des
  avant-trous Ø 3 à leur centre (Y = 175 et 200 mm, à 30 mm du bas). Agrandissez-les au foret
  étagé, à la taille de vos embases.
- **Le gros bouton** : le trou fait Ø 22,5 (un champignon à visser). Pour un autre bouton,
  agrandissez-le, ou changez `GROS_BOUTON` dans le script et régénérez le couvercle.
- **Les plaques A, B et D** : percez la face arrière à la demande (Ø 3,2 fraisé), en vous servant
  de chaque plaque comme gabarit, aux positions du plan de câblage.
- **L'écran et le haut-parleur** se collent sous le couvercle (ou se vissent, avec des vis à
  plastique courtes), comme dans la version en bois.

## Le montage

1. **Les vis** : 14 vis **M3 × 12 à tête fraisée**, autotaraudeuses pour le plastique (ou des
   vis M3 normales dans des inserts filetés à chaud Ø 4 : agrandissez alors les avant-trous).
2. **Le tiroir** : glissez le tiroir dans le fourreau **par l'arrière**, l'ergot dans la
   rainure ; collez ensuite la butée au bout du fourreau, le ressort dans son trou.
3. **Le fourreau** : collez-le contre la paroi gauche, autour de l'ouverture, et sa patte contre
   la face arrière, **tiroir en place** (une feuille de papier de chaque côté pour le jeu). Colle
   époxy ou cyanoacrylate en gel.
4. **Le servomoteur** se colle couché sur le fourreau, son bras dans la fente ; la LED du tiroir
   sous le dessus, ses fils par le petit trou.
5. **Le couvercle** : les modules d'abord (comme la notice, § 4.2 à 4.5), puis vissez-le.
6. **Le fond** en dernier, avec ses patins.

Les aimants Ø 10 × 3 se collent dans leurs 6 logements du dessus, au ras (cyanoacrylate).

## Régénérer les pièces

Le modèle est paramétrique : `outils/boitier3d/pupitre3d.py` (épaisseurs, jeux, diamètres en
tête du fichier). Il faut CadQuery (`pip install cadquery`), puis :

    python3 outils/boitier3d/pupitre3d.py boitier-3d
