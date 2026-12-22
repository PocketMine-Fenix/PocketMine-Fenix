<p align="center">
  <a href="https://pocketmine-fenix.github.io/PocketMine-Fenix/">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="branding/banner-dark.svg">
      <img src="branding/banner-light.svg" alt="PocketMine-Fenix" width="760">
    </picture>
  </a>
</p>

<h3 align="center">Old clients. New clients. One server.</h3>

<p align="center">
  The easy, always-up-to-date <b>multiversion PocketMine</b> for <b>Minecraft: Bedrock Edition</b>.<br>
  Free and open source, built on the multi-protocol PocketMine-MP by NetherGames.
</p>

<p align="center">
  <a href="https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest"><img alt="Latest release" src="https://img.shields.io/github/v/release/PocketMine-Fenix/PocketMine-Fenix?label=release&sort=semver&color=FF6B1A"></a>
  <a href="https://github.com/PocketMine-Fenix/PocketMine-Fenix/actions/workflows/main.yml"><img alt="CI status" src="https://github.com/PocketMine-Fenix/PocketMine-Fenix/actions/workflows/main.yml/badge.svg"></a>
  <a href="https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases"><img alt="Downloads" src="https://img.shields.io/github/downloads/PocketMine-Fenix/PocketMine-Fenix/total?label=downloads&color=D62E1F"></a>
  <a href="#supported-minecraft-versions"><img alt="Client versions" src="https://img.shields.io/badge/clients-1.20.0%20%E2%86%92%20latest-FFB627"></a>
  <a href="LICENSE"><img alt="License: LGPL-3.0" src="https://img.shields.io/badge/license-LGPL--3.0-8C7B72"></a>
</p>

<p align="center">
  <b>English</b> · <a href="README.es.md">Español</a>
  &nbsp;|&nbsp;
  <a href="https://pocketmine-fenix.github.io/PocketMine-Fenix/">Website</a> ·
  <a href="#quick-start">Quick start</a> ·
  <a href="#documentation">Docs</a> ·
  <a href="#faq">FAQ</a>
</p>

---

**PocketMine-Fenix** is a ready-to-run PocketMine server for *Minecraft: Bedrock Edition* where
players on <!--v:count-->33<!--/v--> client versions, from <!--v:oldest-->1.20.0<!--/v--> up to <!--v:latest-->26.71<!--/v-->, join the **same server at the same time**:
no forced updates, no proxy in front. The multiversion engine is
[NetherGames' multi-protocol PocketMine-MP](https://github.com/NetherGamesMC/PocketMine-MP), which follows
[Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP), the active continuation of PocketMine-MP.
Fenix packages it with a one-command installer, a self-updater and docs in English and Spanish,
and keeps up with upstream so you don't have to. Most PocketMine-MP 5 plugins run unchanged.

> [!NOTE]
> **The story.** Fenix started as a kid's dream of running a Minecraft server, back when the choice was
> PocketMine (rock-solid, but only for the newest game version) or Lifeboat's Steadfast2 (multiversion, but limited).
> Today the pieces exist: Axolotl-PM carries PocketMine-MP on after its July 2026 archive, and NetherGames maintains a
> multi-protocol fork on top of it. Fenix puts them together in one easy package that stays up to date.

## Highlights

| | |
|---|---|
| 🌉 **Native multiversion** | <!--v:count-->33<!--/v--> client protocols in one server, powered by NetherGames' multi-protocol engine. Packets, block palettes and item tables are translated per player. |
| 🔌 **PocketMine-MP 5 plugins** | Same plugin API. Put them in `plugins/`; most run unchanged, some need an update ([details](#faq)). |
| 🔄 **Updates with one command** | `updatepm` downloads the newest release and swaps it in, `whatsnew` shows what changed, and ops are told on join when an update is out. |
| 🎛️ **You choose who joins** | Limit accepted versions with `network.accepted-protocols`; an optional `[MV]` tag in the server list shows multiversion is on. |
| 🗺️ **Your worlds** | Multiple worlds per server (LevelDB and Anvil). Old Java Edition worlds (1.12.2 and older) are converted on load; importing 1.18+ Java worlds is experimental. |
| 📡 **NetherNet and RakNet** | Current clients connect over NetherNet (WebRTC), older ones over RakNet; both run side by side on port 19132. |
| ⚡ **Modern PHP** | Tested on PHP 8.1 to 8.5, with asynchronous compression and multi-threaded world generation. |

## Where Fenix comes from

| Project | Role |
|---------|------|
| [PocketMine-MP](https://github.com/pmmp/PocketMine-MP) | The original server software and plugin API, by the PocketMine team. Archived in July 2026. |
| [Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP) | The active continuation of PocketMine-MP (single protocol). Also maintains NetherNet, PHP-Binaries, BedrockProtocol, BedrockData and the upgrade schemas. |
| [NetherGames](https://github.com/NetherGamesMC/PocketMine-MP) | Axolotl-PM plus **multi-version support**: one server, many client protocols. Merges every Axolotl-PM release. |
| **PocketMine-Fenix** | NetherGames' `stable` plus a small set of Fenix changes: installer, self-updater (`updatepm`, `whatsnew`, update checks), experimental Java 1.18+ world import, friendlier console and bilingual docs. Upstream syncs are prepared automatically and reviewed before they are merged. |

New Minecraft versions reach Fenix through upstream: when NetherGames supports a version, the next sync brings it in.
The details, including which files are Fenix's own, are in [UPSTREAM.md](UPSTREAM.md).

## Quick start

<!--
  QUICK START SLOT
  The one-command installer is documented in INSTALL.md (maintained separately).
  Keep this pointer and the manual steps below in sync with README.es.md.
-->

> [!TIP]
> **Easiest way:** follow **[INSTALL.md](INSTALL.md)**. One command sets up a ready-to-run server folder.

> [!IMPORTANT]
> **PHP needs the `webrtc` extension.** Current Minecraft clients connect over NetherNet, not RakNet, and NetherNet
> needs `webrtc`. Use a build from [axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases)
> and open port **19132 for both UDP and TCP**. Without `webrtc` the server still shows up in the list, but players on
> current versions can't join.

<details>
<summary><b>Manual install (Windows, Linux, macOS)</b></summary>

1. Make an empty folder for your server.
2. From the [latest release](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest), download
   **`PocketMine-Fenix.phar`** and the start script for your system:
   `start.cmd` (Windows), `start.sh` (Linux/macOS).
3. Get a PHP 8 build that includes the **`webrtc` extension**: the `PHP-8.4` archive for your system from
   [axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases) (tested: `php-build-42`, PHP 8.4.28).
   Extract it into the same folder so you get `bin/php/php.exe` (Windows) or `bin/php7/bin/php` (Linux/macOS).
   On Windows, also install the [Microsoft Visual C++ Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe);
   on Linux/macOS, point `extension_dir` in `bin/php7/bin/php.ini` at the extracted folder (the exact command is in [INSTALL.md](INSTALL.md)).
   > Current Minecraft clients connect over NetherNet, which needs `webrtc`. Builds without it, such as the archived
   > pmmp/PHP-Binaries, only serve RakNet: the server shows up in the list, but players on current versions can't join.
4. Start the server: double-click `start.cmd`, or run `./start.sh`. The first run asks a few setup questions.
   The log should show `Started HTTP signaling on …`; if it shows an error about NetherNet instead, your PHP lacks `webrtc`.
5. Allow port **19132** for both **UDP** (RakNet) and **TCP** (NetherNet signaling) in your firewall, and forward both
   on your router if players join from outside your network.
6. In Minecraft, add a server with your computer's IP address and port **19132**.

To update later, type `updatepm` in the console and restart. More in [UPDATING.md](UPDATING.md).
Servers on **5.48.0 or older** must replace `PocketMine-Fenix.phar` by hand once: the self-updater in releases 5.45–5.48 never replaced the installed file. `updatepm` works from Fenix release 5.49.0 onward.
</details>

## Supported Minecraft versions

Players on any of these versions can join. Older clients get a clear "outdated client" message instead of a broken session.

<!-- BEGIN GENERATED: versions -->
<!-- Generated from ProtocolInfo.php by website/sync-versions.php. Do not edit by hand. -->

| Game version | Protocol | Status |
|---|---|---|
| **26.70 – 26.71** | 2259 | 🔥 Latest |
| 26.60 – 26.66 | 2225 | ✅ Supported |
| 26.50 – 26.52 | 2193 | ✅ Supported |
| 26.40 – 26.45 | 2168 – 2169 | ✅ Supported |
| 26.30 | 1001 | ✅ Supported |
| 26.20 | 975 | ✅ Supported |
| 26.10 | 944 | ✅ Supported |
| 26.0 | 924 | ✅ Supported |
| 1.21.0 – 1.21.130 (16 versions) | 685 – 898 | ✅ Supported |
| 1.20.0 – 1.20.80 (8 versions) | 589 – 671 | ✅ Oldest supported |

<details>
<summary>All 33 versions and protocol numbers</summary>

| Game version | Protocol |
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

This table describes the current code. A version added after the newest release arrives with the next one; the
[release notes](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest) say what the newest release accepts.

Starting with 26.0, the game shows year-based version numbers; on the network they are reported as 1.26.x.
One protocol number often covers several releases: 26.60 to 26.66, for example, all speak protocol 2225.
To allow only some versions, list their protocol numbers in `network.accepted-protocols` in `pocketmine.yml`.
Players on older versions may see a few newer blocks or items as placeholders, because their game doesn't know them yet.

## Server commands

| Command | Where | What it does |
|---------|-------|--------------|
| `updatepm` | Console or OP in-game | Downloads and installs the newest release (restart to apply). On 5.48.0 or older, replace the `.phar` by hand once instead |
| `whatsnew` | Console or in-game | Shows the release notes from GitHub |
| `status` | Console or in-game | TPS, memory, connected client versions and worlds |
| `version` | Console or in-game | Server version and supported protocols |

**Two version numbers.** The Fenix release number (5.49.0 and up) is what releases and `updatepm` use; the upstream PocketMine-MP version it is based on (5.53.x) is what plugin API compatibility follows. `/version` shows both, for example `PocketMine-Fenix release 5.50.0, based on NetherGamesMC/PocketMine-MP 5.53.1`.

## Good to know

PocketMine-Fenix, like PocketMine-MP, is **not a vanilla server**: vanilla world generation, redstone and mob AI are
largely missing, and plugins fill the gaps. If you want plain vanilla survival, use the
[official Bedrock Dedicated Server](https://www.minecraft.net/download/server/bedrock).

Current clients need NetherNet, so use a PHP build with the `webrtc` extension (see the quick start). If players can't
join, the [NetherNet troubleshooting list](UPSTREAM.md#nethernet-raknet-and-php-binaries) covers VPN and virtual network
adapters, advertised addresses and debug logging.

## Documentation

| Document | For | What's inside |
|----------|-----|---------------|
| [INSTALL.md](INSTALL.md) | Server owners | One-command install |
| [UPDATING.md](UPDATING.md) | Owners and developers | Updating your server, and how new game versions are added |
| [UPSTREAM.md](UPSTREAM.md) | Developers | Where the code comes from, Fenix's own files, syncing upstream, NetherNet |
| [TESTING.md](TESTING.md) | Testers | Manual checklist after an update (Spanish) |
| [BUILDING.md](BUILDING.md) | Developers | Building the `.phar` and running from source (Composer) |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Contributors | Repository layout, branches, code style, pull requests |
| [SECURITY.md](SECURITY.md) | Everyone | Reporting a vulnerability privately |
| [branding/](branding/README.md) | Everyone | Logo files, colours and usage |

## FAQ

<details>
<summary><b>Do my PocketMine-MP plugins work?</b></summary>

Most of them. PocketMine-Fenix keeps the PocketMine-MP 5 plugin API: put the `.phar` (or the plugin folder) in
`plugins/` and restart.

In December 2026 we checked the code of the 675 API 5 plugins archived from Poggit: 502 of them (74 %) use nothing
that is missing here. That check reads the code and does not run it, so try your plugins on a copy of your server first.
The ones that fail usually build network packets themselves or work directly on chunk data, which changed after
PocketMine-MP 5.0. Plugins for API 4 or older have to be ported.

If an error in a plugin stops the server, the console names the plugin: update it, or move it out of `plugins/`.
Poggit no longer publishes plugins. Its approved releases are kept in
[poggit/release-archive](https://github.com/poggit/release-archive), and [poggit-archive.github.io](https://poggit-archive.github.io/)
is an independent page to browse them.
</details>

<details>
<summary><b>When is Fenix the wrong choice?</b></summary>

- You want vanilla survival with redstone, mobs and vanilla terrain. Use the
  [official Bedrock Dedicated Server](https://www.minecraft.net/download/server/bedrock).
- All your players are on the newest Minecraft and you want the closest continuation of PocketMine-MP. Use
  [Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP): one game version, and much of Fenix's engine comes from there.
- Your server depends on a plugin that fails here and nobody updates it any more.
</details>

<details>
<summary><b>How is Fenix different from NetherGames' PocketMine-MP?</b></summary>

Same multiversion engine: Fenix follows [NetherGames' fork](https://github.com/NetherGamesMC/PocketMine-MP) closely.
Fenix is NetherGames' `stable` plus a small set of changes that make it easy to run: ready-made releases, a one-command
installer, the `updatepm` self-updater and update checks, experimental Java 1.18+ world import, a friendlier console and docs in English and Spanish.
[UPSTREAM.md](UPSTREAM.md) lists every file Fenix adds or changes.
</details>

<details>
<summary><b>Can players on older Minecraft versions join?</b></summary>

Yes, that's the main feature. Clients from <!--v:oldest-->1.20.0<!--/v--> to <!--v:latest-->26.71<!--/v--> play in the same world at the same time.
Translation of packets, block palettes and item tables is handled per player, automatically.
</details>

<details>
<summary><b>Players on the newest Minecraft can't join, but the server shows up. Why?</b></summary>

Almost always the PHP build: current clients connect over NetherNet, which needs the `webrtc` extension. Use a build from
[axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases) and check that the log shows
`Started HTTP signaling on …`. Also make sure TCP port 19132 is open, not only UDP.
More in [UPSTREAM.md](UPSTREAM.md#nethernet-raknet-and-php-binaries).
</details>

<details>
<summary><b>A new Minecraft version just came out. What do I do?</b></summary>

Wait for a Fenix release that supports it, then type `updatepm` in the console (or in-game as an OP) and restart.
New versions arrive through upstream: once NetherGames supports a version, the next Fenix release brings it in.
Until then, players on the brand-new version see "outdated server" while everyone else keeps playing.
Servers on **5.48.0 or older** must replace `PocketMine-Fenix.phar` by hand once: the self-updater in releases 5.45–5.48 never replaced the installed file. `updatepm` works from Fenix release 5.49.0 onward. See [UPDATING.md](UPDATING.md).
</details>

<details>
<summary><b>Can I import Java Edition worlds?</b></summary>

Old Java worlds, yes: worlds from Java 1.12.2 or older are converted to the Bedrock format the first time they load (the original files are backed up). Importing modern Java worlds (1.18+) is **experimental** and off by default (`level-settings.experimental-java-import` in `pocketmine.yml`). Blocks and biomes of the Overworld are converted, but not yet anything stored in a block entity or entity: beds lose their colour, flower pots come out empty, chests are there but empty and cannot be used, signs and banners are blank. Players' inventories and positions (`playerdata`), the Nether and the End are not imported. Only try it on a copy of a world you don't mind losing.

Before any old-format world is converted (Java or not), Fenix refuses it if the world folder, a `<world>_converted` folder next to it or its backup destination contains a symbolic link, a junction or a special file, because the converter would follow them. The log says what to remove.
</details>

<details>
<summary><b>Windows or Linux?</b></summary>

Both, and macOS too. Use `start.cmd` / `start.ps1` on Windows and `start.sh` on Linux and macOS.
</details>

<details>
<summary><b>Is it free?</b></summary>

Yes. It's free software under the LGPL-3.0, like PocketMine-MP. No ads, no paid tiers.
</details>

## Contributing

Bug reports, translations, docs and code are all welcome. Start with [CONTRIBUTING.md](CONTRIBUTING.md),
check the [issues](https://github.com/PocketMine-Fenix/PocketMine-Fenix/issues), or ask in
[Discussions](https://github.com/PocketMine-Fenix/PocketMine-Fenix/discussions).

## Credits

Fenix exists thanks to the people who did the hard parts. Thank you to:

- **The [PocketMine-MP](https://github.com/pmmp/PocketMine-MP) team and contributors**, for more than a decade of server software and the plugin API.
- **[Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP)**, for keeping PocketMine-MP alive and current, and for
  [NetherNet](https://github.com/axolotl-pm/NetherNet), [PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries) and the protocol and data libraries.
- **[NetherGames](https://github.com/NetherGamesMC/PocketMine-MP)**, for the multi-version support and its
  [BedrockProtocol](https://github.com/NetherGamesMC/BedrockProtocol) and [BedrockData](https://github.com/NetherGamesMC/BedrockData) libraries.

PocketMine-Fenix is a community distribution and is not an official project of any of them.
Licensed under the **LGPL-3.0**, like the projects it builds on: see [LICENSE](LICENSE). The logo and brand files in
[`branding/`](branding/) are original work released under the same license.

PocketMine-Fenix is not affiliated with Mojang or Microsoft. "Minecraft" is a trademark of Mojang Synergies AB.
This software is not approved by or associated with Mojang.
