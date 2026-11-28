# PocketMine-Fenix brand kit

<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="lockup-dark.svg">
    <img src="lockup-light.svg" alt="PocketMine-Fenix" width="440">
  </picture>
</p>

*Español más abajo.*

## The idea

A phoenix rises out of a cradle of flame while the old ash falls away below it.
That is the project's story: PocketMine-MP was archived, its community carried it on, and Fenix makes it easy for anyone to run.
The bird is drawn as pixel art because Bedrock servers live in a blocky world, but
every pixel here is original: no game textures, fonts, characters or logos, and
nothing taken from the PocketMine-MP logo.

Two details carry the meaning:

- **The head is turned forward**, towards the newest clients, while the wings stay
  open to every older version.
- **The "I" in FENIX is a lit matchstick**, the one spot of fire in the name.

## Files

| File | Use |
|------|-----|
| [`mark.svg`](mark.svg) | The phoenix alone, transparent. Works on light and dark backgrounds. |
| [`favicon.svg`](favicon.svg) | 16 × 16 redraw of the mark (no ash) for browser tabs and tiny sizes. |
| [`avatar.svg`](avatar.svg) / [`avatar.png`](avatar.png) | Mark on a dark tile, 512 × 512. GitHub organization avatar, Discord, social profiles. |
| [`wordmark-light.svg`](wordmark-light.svg) / [`wordmark-dark.svg`](wordmark-dark.svg) | Name only, for light and dark backgrounds. |
| [`lockup-light.svg`](lockup-light.svg) / [`lockup-dark.svg`](lockup-dark.svg) | Mark + name side by side. The default logo. |
| [`banner-light.svg`](banner-light.svg) / [`banner-dark.svg`](banner-dark.svg) | README header, one per GitHub theme (transparent background). |
| [`social-preview.svg`](social-preview.svg) / [`social-preview.png`](social-preview.png) | 1280 × 640 card for the repository's social preview and link unfurls. |
| [`org-profile/README.md`](org-profile/README.md) | Profile README for the `PocketMine-Fenix/.github` repository. |
| [`palette.svg`](palette.svg) | The colour swatches below. |
| [`build.php`](build.php) | Generates every SVG above from plain-text pixel grids. |

"Light" and "dark" describe the **background** the file is meant for.

## Palette

![Palette: Spark, Gold, Flame, Ember, Cinder, Ash, Ink, Paper, Night](palette.svg)

| Name | Hex | Role |
|------|-----|------|
| Spark | `#FFE7A3` | Hottest highlight, used sparingly |
| Gold | `#FFB627` | Accents and links on dark backgrounds |
| Flame | `#FF6B1A` | Primary brand colour, buttons |
| Ember | `#D62E1F` | Outlines, links on light backgrounds |
| Cinder | `#8E1B1B` | Shadows inside the mark |
| Ash | `#8C7B72` | Falling ash, secondary details |
| Ink | `#1A1411` | Text on light backgrounds |
| Paper | `#FFF6EC` | Light background, text on dark |
| Night | `#15100D` | Dark background |

Text on Paper uses Ink; text on Night uses Paper. Flame is a brand colour, not a
text colour on light backgrounds (contrast is too low): use Ember (or a darker
shade, `#B3261A`, as the website does) for links on light backgrounds and Gold on dark ones.

## Type

- **Logo lettering** is a custom heavy pixel alphabet drawn in `build.php`
  (two-pixel strokes, 8 rows tall). It exists only as artwork; there is no font file
  to install, so the logo looks the same everywhere.
- **Interface and documents** use the system font stack, so nothing has to download:
  `system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif`.
- **Code and commands** use `ui-monospace, "Cascadia Code", Consolas, Menlo, monospace`.

## Using the logo

- Keep clear space around the lockup of at least the height of the word POCKETMINE.
- Don't recolour, stretch, rotate, outline or add effects to the mark.
- Show the pixel art at whole multiples of its grid when you can (24, 48, 96 px…),
  or large enough that it reads crisply.
- The mark is fine on Paper, Night, white or GitHub dark. Avoid busy photos and
  saturated orange or red backgrounds.

## Editing the artwork

Everything is drawn as text grids in [`build.php`](build.php): each letter is a
palette colour and `.` is transparent. Change a grid, then run from the repository
root:

```
php branding/build.php
```

It rewrites the SVGs here and the copies in `website/assets/`. To refresh the PNGs,
open the SVG in a Chromium browser at its natural size and screenshot it, or run
headless (Edge on Windows shown):

```
msedge --headless --hide-scrollbars --screenshot=branding/social-preview.png --window-size=1280,640 branding/social-preview.svg
msedge --headless --hide-scrollbars --screenshot=branding/avatar.png --window-size=512,512 branding/avatar.svg
```

## License

The artwork is part of PocketMine-Fenix and is released under the repository's
license (LGPL-3.0). "Minecraft" is a trademark of Mojang Synergies AB; this project
is not affiliated with Mojang or Microsoft.

---

## En español

**La idea:** un fénix se eleva desde una cuna de fuego mientras la ceniza vieja cae
debajo. Es la historia del proyecto: PocketMine-MP se archivó, su comunidad lo continuó y Fenix hace que cualquiera pueda usarlo fácilmente.
El ave es pixel art porque los servidores de Bedrock viven en un mundo de bloques,
pero cada píxel es original: nada de texturas, fuentes, personajes ni logos del
juego, ni nada tomado del logo de PocketMine-MP. La cabeza mira hacia adelante (los
clientes nuevos) con las alas abiertas a las versiones anteriores, y la "I" de FENIX
es un cerillo encendido.

**Archivos:** `lockup-*` es el logo principal; `mark.svg` es solo el fénix;
`favicon.svg` es la versión de 16 × 16; `avatar.png` es para la organización en
GitHub; `banner-*` es la cabecera del README; `social-preview.png` es la imagen para
compartir enlaces (1280 × 640). "light" y "dark" indican el **fondo** para el que
está pensado cada archivo.

**Colores:** Chispa `#FFE7A3`, Oro `#FFB627`, Llama `#FF6B1A` (color principal),
Brasa `#D62E1F`, Rescoldo `#8E1B1B`, Ceniza `#8C7B72`, Tinta `#1A1411`, Papel
`#FFF6EC`, Noche `#15100D`.

**Tipografía:** las letras del logo son un alfabeto pixelado propio dibujado en
`build.php`; la web y los documentos usan la fuente del sistema, sin descargas.

**Editar:** cambia las cuadrículas de texto en `build.php` y ejecuta
`php branding/build.php` desde la raíz del repositorio.
