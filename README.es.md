<p align="center">
  <a href="https://pocketmine-fenix.github.io/PocketMine-Fenix/es/">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="branding/banner-dark.svg">
      <img src="branding/banner-light.svg" alt="PocketMine-Fenix" width="760">
    </picture>
  </a>
</p>

<h3 align="center">Clientes viejos. Clientes nuevos. Un solo servidor.</h3>

<p align="center">
  El <b>PocketMine multiversión</b> fácil y siempre al día para <b>Minecraft: Bedrock Edition</b>.<br>
  Libre y de código abierto, construido sobre el PocketMine-MP multiprotocolo de NetherGames.
</p>

<p align="center">
  <a href="https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest"><img alt="Última versión" src="https://img.shields.io/github/v/release/PocketMine-Fenix/PocketMine-Fenix?label=versi%C3%B3n&sort=semver&color=FF6B1A"></a>
  <a href="https://github.com/PocketMine-Fenix/PocketMine-Fenix/actions/workflows/main.yml"><img alt="Estado de CI" src="https://github.com/PocketMine-Fenix/PocketMine-Fenix/actions/workflows/main.yml/badge.svg"></a>
  <a href="https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases"><img alt="Descargas" src="https://img.shields.io/github/downloads/PocketMine-Fenix/PocketMine-Fenix/total?label=descargas&color=D62E1F"></a>
  <a href="#versiones-de-minecraft-soportadas"><img alt="Versiones de cliente" src="https://img.shields.io/badge/clientes-1.20.0%20%E2%86%92%20la%20m%C3%A1s%20reciente-FFB627"></a>
  <a href="LICENSE"><img alt="Licencia: LGPL-3.0" src="https://img.shields.io/badge/licencia-LGPL--3.0-8C7B72"></a>
</p>

<p align="center">
  <a href="README.md">English</a> · <b>Español</b>
  &nbsp;|&nbsp;
  <a href="https://pocketmine-fenix.github.io/PocketMine-Fenix/es/">Sitio web</a> ·
  <a href="#inicio-rápido">Inicio rápido</a> ·
  <a href="#documentación">Documentación</a> ·
  <a href="#preguntas-frecuentes">Preguntas</a>
</p>

---

**PocketMine-Fenix** es un servidor PocketMine listo para usar en *Minecraft: Bedrock Edition* donde
jugadores en <!--v:count-->33<!--/v--> versiones del cliente, desde la <!--v:oldest-->1.20.0<!--/v--> hasta la <!--v:latest-->26.71<!--/v-->, entran al **mismo servidor al mismo tiempo**:
sin obligar a nadie a actualizar y sin proxy delante. El motor multiversión es el
[PocketMine-MP multiprotocolo de NetherGames](https://github.com/NetherGamesMC/PocketMine-MP), que sigue a
[Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP), la continuación activa de PocketMine-MP.
Fenix lo empaqueta con un instalador de un solo comando, un actualizador y
documentación en inglés y español, y se mantiene al día con ellos para que tú no tengas que hacerlo. La mayoría de los plugins de PocketMine-MP 5 funcionan sin cambios.

> [!NOTE]
> **La historia.** Fenix nació del sueño de un niño que quería tener su propio servidor de Minecraft, cuando las opciones eran
> PocketMine (muy estable, pero solo para la versión más nueva del juego) o Steadfast2 de Lifeboat (multiversión, pero limitado).
> Hoy las piezas existen: Axolotl-PM continúa PocketMine-MP después de que se archivara en julio de 2026, y NetherGames mantiene
> un fork multiprotocolo encima. Fenix las junta en un paquete fácil que se mantiene al día.

## Lo más destacado

| | |
|---|---|
| 🌉 **Multiversión nativa** | <!--v:count-->33<!--/v--> protocolos de cliente en un mismo servidor, gracias al motor multiprotocolo de NetherGames. Paquetes, paletas de bloques y tablas de ítems se traducen por jugador. |
| 🔌 **Plugins de PocketMine-MP 5** | La misma API de plugins. Van en `plugins/`; la mayoría funcionan sin cambios y algunos necesitan una actualización ([detalles](#preguntas-frecuentes)). |
| 🔄 **Se actualiza con un comando** | `updatepm` descarga la versión más reciente y la instala, `whatsnew` muestra qué cambió y los OP reciben un aviso al entrar cuando hay una nueva. |
| 🎛️ **Tú decides quién entra** | Limita las versiones aceptadas con `network.accepted-protocols`; una etiqueta opcional `[MV]` en la lista de servidores indica que la multiversión está activa. |
| 🗺️ **Tus mundos** | Varios mundos por servidor (LevelDB y Anvil). Los mundos antiguos de Java Edition (1.12.2 y anteriores) se convierten al cargarlos; importar mundos de Java 1.18+ es experimental. |
| 📡 **NetherNet y RakNet** | Los clientes actuales se conectan por NetherNet (WebRTC) y los antiguos por RakNet; ambos funcionan a la vez en el puerto 19132. |
| ⚡ **PHP moderno** | Probado en PHP 8.1 a 8.5, con compresión asíncrona y generación de mundos en varios hilos. |

## De dónde viene Fenix

| Proyecto | Papel |
|----------|-------|
| [PocketMine-MP](https://github.com/pmmp/PocketMine-MP) | El software de servidor original y la API de plugins, del equipo de PocketMine. Archivado en julio de 2026. |
| [Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP) | La continuación activa de PocketMine-MP (un solo protocolo). También mantiene NetherNet, PHP-Binaries, BedrockProtocol, BedrockData y los esquemas de actualización. |
| [NetherGames](https://github.com/NetherGamesMC/PocketMine-MP) | Axolotl-PM más **soporte multiversión**: un servidor, muchos protocolos de cliente. Integra cada versión de Axolotl-PM. |
| **PocketMine-Fenix** | El `stable` de NetherGames más un conjunto pequeño de cambios de Fenix: instalador, actualizador (`updatepm`, `whatsnew`, avisos), importación experimental de mundos de Java 1.18+, consola más amigable y documentación bilingüe. Las sincronizaciones con upstream se preparan automáticamente y se revisan antes de integrarse. |

Las versiones nuevas de Minecraft llegan a Fenix a través de upstream: cuando NetherGames soporta una versión, la siguiente
sincronización la trae. Los detalles, incluido qué archivos son propios de Fenix, están en [UPSTREAM.md](UPSTREAM.md) (en inglés).

## Inicio rápido

<!--
  ESPACIO DE INICIO RÁPIDO
  El instalador de un solo comando está documentado en INSTALL.md (se mantiene aparte).
  Mantén este enlace y los pasos manuales de abajo sincronizados con README.md.
-->

> [!TIP]
> **La forma más fácil:** sigue **[INSTALL.md](INSTALL.md)**. Un solo comando prepara una carpeta de servidor lista para usar.

> [!IMPORTANT]
> **PHP necesita la extensión `webrtc`.** Los clientes actuales de Minecraft se conectan por NetherNet, no por RakNet, y
> NetherNet necesita `webrtc`. Usa una compilación de [axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases)
> y abre el puerto **19132 en UDP y en TCP**. Sin `webrtc` el servidor aparece en la lista, pero los jugadores con versiones
> actuales no pueden entrar.

<details>
<summary><b>Instalación manual (Windows, Linux, macOS)</b></summary>

1. Crea una carpeta vacía para tu servidor.
2. Desde la [última versión](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest), descarga
   **`PocketMine-Fenix.phar`** y el script de inicio de tu sistema:
   `start.cmd` (Windows), `start.sh` (Linux/macOS).
3. Consigue un PHP 8 que incluya la **extensión `webrtc`**: el archivo `PHP-8.4` de tu sistema en
   [axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases) (probado: `php-build-42`, PHP 8.4.28).
   Extráelo en la misma carpeta para que quede `bin/php/php.exe` (Windows) o `bin/php7/bin/php` (Linux/macOS).
   En Windows, instala también el [Microsoft Visual C++ Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe);
   en Linux/macOS, apunta `extension_dir` en `bin/php7/bin/php.ini` a la carpeta extraída (el comando exacto está en [INSTALL.md](INSTALL.md)).
   > Los clientes actuales de Minecraft se conectan por NetherNet, que necesita `webrtc`. Las compilaciones sin ella, como
   > las del archivado pmmp/PHP-Binaries, solo ofrecen RakNet: el servidor aparece en la lista, pero los jugadores con
   > versiones actuales no pueden entrar.
4. Inicia el servidor: haz doble clic en `start.cmd` o ejecuta `./start.sh`. La primera vez te hará unas preguntas de configuración.
   El registro debe mostrar `Started HTTP signaling on …`; si en su lugar muestra un error sobre NetherNet, tu PHP no tiene `webrtc`.
5. Permite el puerto **19132** en **UDP** (RakNet) y en **TCP** (señalización de NetherNet) en tu firewall, y redirige ambos
   en tu router si los jugadores entran desde fuera de tu red.
6. En Minecraft, agrega un servidor con la dirección IP de tu computadora y el puerto **19132**.

Para actualizar más adelante, escribe `updatepm` en la consola y reinicia. Más detalles en [UPDATING.md](UPDATING.md).
Los servidores en **5.48.0 o anterior** deben reemplazar `PocketMine-Fenix.phar` a mano una vez: el actualizador de las versiones 5.45–5.48 nunca reemplazaba el archivo instalado. `updatepm` funciona a partir de la versión 5.49.0 de Fenix.
</details>

## Versiones de Minecraft soportadas

Los jugadores con cualquiera de estas versiones pueden entrar. Los clientes más antiguos reciben un mensaje claro de "cliente desactualizado" en lugar de una sesión rota.

<!-- BEGIN GENERATED: versions -->
<!-- Generado desde ProtocolInfo.php con website/sync-versions.php. No editar a mano. -->

| Versión del juego | Protocolo | Estado |
|---|---|---|
| **26.70 – 26.71** | 2259 | 🔥 Más reciente |
| 26.60 – 26.66 | 2225 | ✅ Compatible |
| 26.50 – 26.52 | 2193 | ✅ Compatible |
| 26.40 – 26.45 | 2168 – 2169 | ✅ Compatible |
| 26.30 | 1001 | ✅ Compatible |
| 26.20 | 975 | ✅ Compatible |
| 26.10 | 944 | ✅ Compatible |
| 26.0 | 924 | ✅ Compatible |
| 1.21.0 – 1.21.130 (16 versiones) | 685 – 898 | ✅ Compatible |
| 1.20.0 – 1.20.80 (8 versiones) | 589 – 671 | ✅ Compatible (la más antigua) |

<details>
<summary>Las 33 versiones y sus números de protocolo</summary>

| Versión del juego | Protocolo |
|---|---|
| 26.70 – 26.71 | 2259 |
| 26.60 – 26.66 | 2225 |
| 26.50 – 26.52 | 2193 |
| 26.45 | 2169 |
| 26.40 – 26.44 | 2168 |
| 26.30 | 1001 |
| 26.20 | 975 |
| 26.10 | 944 |
| 26.0 | 924 |
| 1.21.130 | 898 |
| 1.21.124 | 860 |
| 1.21.120 | 859 |
| 1.21.111 | 844 |
| 1.21.100 | 827 |
| 1.21.93 | 819 |
| 1.21.90 | 818 |
| 1.21.80 | 800 |
| 1.21.70 | 786 |
| 1.21.60 | 776 |
| 1.21.50 | 766 |
| 1.21.40 | 748 |
| 1.21.30 | 729 |
| 1.21.20 | 712 |
| 1.21.2 | 686 |
| 1.21.0 | 685 |
| 1.20.80 | 671 |
| 1.20.70 | 662 |
| 1.20.60 | 649 |
| 1.20.50 | 630 |
| 1.20.40 | 622 |
| 1.20.30 | 618 |
| 1.20.10 | 594 |
| 1.20.0 | 589 |

</details>

<!-- END GENERATED: versions -->

Esta tabla describe el código actual. Una versión añadida después de la última publicación llega con la siguiente; las
[notas de la versión](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest) dicen qué acepta la última publicada.

Desde la 26.0, el juego muestra números de versión basados en el año; en la red se reportan como 1.26.x.
Un mismo número de protocolo suele cubrir varias versiones: de la 26.60 a la 26.66, por ejemplo, todas usan el protocolo 2225.
Para permitir solo algunas versiones, pon sus números de protocolo en `network.accepted-protocols` dentro de `pocketmine.yml`.
Los jugadores en versiones anteriores pueden ver algunos bloques o ítems nuevos como sustitutos, porque su juego todavía no los conoce.

## Comandos del servidor

| Comando | Dónde | Qué hace |
|---------|-------|----------|
| `updatepm` | Consola u OP en el juego | Descarga e instala la versión más reciente (reinicia para aplicarla). En 5.48.0 o anterior, reemplaza el `.phar` a mano una vez |
| `whatsnew` | Consola o en el juego | Muestra las notas de la versión desde GitHub |
| `status` | Consola o en el juego | TPS, memoria, versiones de cliente conectadas y mundos |
| `version` | Consola o en el juego | Versión del servidor y protocolos soportados |

**Dos números de versión.** El número de versión de Fenix (5.49.0 en adelante) es el que usan las versiones publicadas y `updatepm`; la versión de PocketMine-MP de upstream en la que se basa (5.53.x) es la que sigue la compatibilidad con la API de plugins. `/version` muestra ambos, por ejemplo `PocketMine-Fenix release 5.50.0, based on NetherGamesMC/PocketMine-MP 5.53.1`.

## Bueno saberlo

PocketMine-Fenix, igual que PocketMine-MP, **no es un servidor vanilla**: faltan en gran parte la generación de mundos
vanilla, la redstone y la IA de los mobs, y los plugins cubren esos huecos. Si quieres supervivencia vanilla pura, usa el
[Bedrock Dedicated Server oficial](https://www.minecraft.net/download/server/bedrock).

Los clientes actuales necesitan NetherNet, así que usa un PHP con la extensión `webrtc` (ver el inicio rápido). Si los jugadores
no pueden entrar, la [lista de solución de problemas de NetherNet](UPSTREAM.md#nethernet-raknet-and-php-binaries) (en inglés)
cubre VPN y adaptadores de red virtuales, direcciones anunciadas y registros de depuración.

## Documentación

| Documento | Para | Contenido |
|-----------|------|-----------|
| [INSTALL.md](INSTALL.md) | Dueños de servidores | Instalación con un solo comando |
| [UPDATING.md](UPDATING.md) | Dueños y desarrolladores | Actualizar tu servidor y cómo se agregan nuevas versiones del juego (incluye resumen en español) |
| [UPSTREAM.md](UPSTREAM.md) | Desarrolladores | De dónde viene el código, archivos propios de Fenix, sincronizar con upstream, NetherNet (en inglés) |
| [TESTING.md](TESTING.md) | Testers | Lista de pruebas manuales después de actualizar |
| [BUILDING.md](BUILDING.md) | Desarrolladores | Compilar el `.phar` y ejecutar desde el código fuente con Composer (en inglés) |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Colaboradores | Estructura del repositorio, ramas, estilo de código y pull requests (en inglés) |
| [SECURITY.md](SECURITY.md) | Todos | Reportar una vulnerabilidad en privado (en inglés) |
| [branding/](branding/README.md) | Todos | Archivos del logo, colores y uso |

## Preguntas frecuentes

<details>
<summary><b>¿Funcionan mis plugins de PocketMine-MP?</b></summary>

La mayoría. PocketMine-Fenix mantiene la API de plugins de PocketMine-MP 5: pon el `.phar` (o la carpeta del plugin) en
`plugins/` y reinicia.

En diciembre de 2026 revisamos el código de los 675 plugins de API 5 archivados de Poggit: 502 (el 74 %) no usan nada
que falte aquí. Esa revisión lee el código, no lo ejecuta, así que prueba primero tus plugins en una copia de tu servidor.
Los que fallan suelen construir paquetes de red por su cuenta o trabajar directamente con los datos de los chunks, que
cambiaron después de PocketMine-MP 5.0. Los plugins de API 4 o anterior hay que adaptarlos.

Si un error de un plugin detiene el servidor, la consola dice cuál fue: actualízalo o sácalo de `plugins/`.
Poggit ya no publica plugins. Sus versiones aprobadas se conservan en
[poggit/release-archive](https://github.com/poggit/release-archive), y [poggit-archive.github.io](https://poggit-archive.github.io/)
es una página independiente para explorarlas.
</details>

<details>
<summary><b>¿Cuándo no te conviene Fenix?</b></summary>

- Quieres supervivencia vanilla con redstone, mobs y terreno vanilla. Usa el
  [Bedrock Dedicated Server oficial](https://www.minecraft.net/download/server/bedrock).
- Todos tus jugadores usan el Minecraft más nuevo y buscas la continuación más fiel de PocketMine-MP. Usa
  [Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP): una sola versión del juego, y de ahí viene gran parte del motor de Fenix.
- Tu servidor depende de un plugin que falla aquí y que ya nadie actualiza.
</details>

<details>
<summary><b>¿En qué se diferencia Fenix del PocketMine-MP de NetherGames?</b></summary>

Usa el mismo motor multiversión: Fenix sigue de cerca el [fork de NetherGames](https://github.com/NetherGamesMC/PocketMine-MP).
Fenix es el `stable` de NetherGames más un conjunto pequeño de cambios que lo hacen fácil de usar: versiones listas para descargar,
un instalador de un solo comando, el actualizador `updatepm` y los avisos de actualización, la importación experimental de mundos de Java 1.18+,
una consola más amigable y documentación en inglés y español. [UPSTREAM.md](UPSTREAM.md) lista cada archivo que Fenix agrega o cambia.
</details>

<details>
<summary><b>¿Pueden entrar jugadores con versiones antiguas de Minecraft?</b></summary>

Sí, es la función principal. Clientes desde la <!--v:oldest-->1.20.0<!--/v--> hasta la <!--v:latest-->26.71<!--/v--> juegan en el mismo mundo al mismo tiempo.
La traducción de paquetes, paletas de bloques y tablas de ítems se hace por jugador, automáticamente.
</details>

<details>
<summary><b>El servidor aparece, pero los jugadores con el Minecraft más nuevo no pueden entrar. ¿Por qué?</b></summary>

Casi siempre es el PHP: los clientes actuales se conectan por NetherNet, que necesita la extensión `webrtc`. Usa una compilación de
[axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases) y revisa que el registro muestre
`Started HTTP signaling on …`. Asegúrate también de que el puerto TCP 19132 esté abierto, no solo el UDP.
Más en [UPSTREAM.md](UPSTREAM.md#nethernet-raknet-and-php-binaries) (en inglés).
</details>

<details>
<summary><b>Salió una versión nueva de Minecraft. ¿Qué hago?</b></summary>

Espera una versión de Fenix que la soporte, escribe `updatepm` en la consola (o en el juego como OP) y reinicia.
Las versiones nuevas llegan desde upstream: cuando NetherGames soporta una versión, la siguiente publicación de Fenix la trae.
Mientras tanto, los jugadores con la versión recién salida verán "servidor desactualizado" y todos los demás seguirán jugando.
Los servidores en **5.48.0 o anterior** deben reemplazar `PocketMine-Fenix.phar` a mano una vez: el actualizador de las versiones 5.45–5.48 nunca reemplazaba el archivo instalado. `updatepm` funciona a partir de la versión 5.49.0 de Fenix. Consulta [UPDATING.md](UPDATING.md).
</details>

<details>
<summary><b>¿Puedo importar mundos de Java Edition?</b></summary>

Los mundos antiguos de Java, sí: los de Java 1.12.2 o anteriores se convierten al formato Bedrock la primera vez que se cargan (se guarda una copia de los archivos originales). Importar mundos modernos de Java (1.18+) es **experimental** y está desactivado por defecto (`level-settings.experimental-java-import` en `pocketmine.yml`). Se convierten los bloques y biomas del Overworld, pero todavía no nada de lo que se guarda en una entidad de bloque o en una entidad: las camas pierden su color, las macetas quedan vacías, los cofres están pero vacíos y no se pueden usar, los carteles y estandartes quedan en blanco. No se importan los inventarios ni las posiciones de los jugadores (`playerdata`), ni el Nether ni el End. Pruébalo solo con una copia de un mundo que no te importe perder.

Antes de convertir cualquier mundo en un formato antiguo (de Java o no), Fenix lo rechaza si la carpeta del mundo, una carpeta `<mundo>_converted` junto a ella o su destino de copia de seguridad contiene un enlace simbólico, una unión (junction) o un archivo especial, porque el conversor los seguiría. El registro dice qué hay que quitar.
</details>

<details>
<summary><b>¿Windows o Linux?</b></summary>

Ambos, y también macOS. Usa `start.cmd` / `start.ps1` en Windows y `start.sh` en Linux y macOS.
</details>

<details>
<summary><b>¿Es gratis?</b></summary>

Sí. Es software libre bajo la licencia LGPL-3.0, igual que PocketMine-MP. Sin anuncios ni planes de pago.
</details>

## Contribuir

Reportes de errores, traducciones, documentación y código: todo es bienvenido. Empieza por [CONTRIBUTING.md](CONTRIBUTING.md),
revisa los [issues](https://github.com/PocketMine-Fenix/PocketMine-Fenix/issues) o pregunta en
[Discussions](https://github.com/PocketMine-Fenix/PocketMine-Fenix/discussions).

## Créditos

Fenix existe gracias a quienes hicieron la parte difícil. Gracias a:

- **El equipo de [PocketMine-MP](https://github.com/pmmp/PocketMine-MP) y sus colaboradores**, por más de una década de software de servidor y la API de plugins.
- **[Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP)**, por mantener vivo y al día PocketMine-MP, y por
  [NetherNet](https://github.com/axolotl-pm/NetherNet), [PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries) y las bibliotecas de protocolo y datos.
- **[NetherGames](https://github.com/NetherGamesMC/PocketMine-MP)**, por el soporte multiversión y sus bibliotecas
  [BedrockProtocol](https://github.com/NetherGamesMC/BedrockProtocol) y [BedrockData](https://github.com/NetherGamesMC/BedrockData).

PocketMine-Fenix es una distribución comunitaria y no es un proyecto oficial de ninguno de ellos.
Con licencia **LGPL-3.0**, igual que los proyectos en los que se basa: consulta [LICENSE](LICENSE). El logo y los archivos
de marca en [`branding/`](branding/) son obra original publicada bajo la misma licencia.

PocketMine-Fenix no está afiliado a Mojang ni a Microsoft. "Minecraft" es una marca registrada de Mojang Synergies AB.
Este software no está aprobado por Mojang ni asociado con ella.
