<p align="center">
  <a href="https://betterpmmp.github.io/Betterpmmp/"><img src="docs/assets/social-preview.png" alt="BetterPMMP: one server for Java and Bedrock players" width="820"></a>
</p>

<h1 align="center">BetterPMMP</h1>

<p align="center">
  <b>One Minecraft server for Java and Bedrock players, with vanilla survival and PocketMine plugins.</b><br>
  Free and open source, by <b>Leon Development</b>
</p>

<p align="center">
  <a href="https://github.com/BetterPMMP/Betterpmmp/raw/main/release/BetterPMMP-5.92.phar"><b>Download</b></a> ·
  <a href="https://betterpmmp.github.io/Betterpmmp/"><b>Website</b></a> ·
  <a href="https://betterpmmp.github.io/Betterpmmp/install.html">Installation</a> ·
  <a href="https://betterpmmp.github.io/Betterpmmp/hub.html">Plugins</a> ·
  <a href="https://betterpmmp.github.io/Betterpmmp/plugins.html">Plugin development</a>
</p>

| | Java Edition | Bedrock Edition |
|---|---|---|
| **Versions** | 1.7.2 to 26.4.1 | 1.26.50, 1.26.60, 1.26.70 |
| **Port** | 25565 (TCP) | 19132 (UDP) |
| **Needed on the client** | nothing | nothing |

Both editions play in the same world, with the same chests, mobs, chat and plugins. The bridge for Java players
is built in: on the first start the server downloads what it needs and runs it in the background.

BetterPMMP is based on PocketMine-MP 5. It keeps the network layer, the world storage and the plugin API
(5.51.0) and adds the game that was missing: 1.18+ terrain, villages and strongholds, redstone, mob AI, the
Nether and the End with their bosses.

> **PocketMine-MP was discontinued.** The official repository was archived on 9 July 2026. BetterPMMP keeps
> going, with the same plugin API and updates for new Minecraft versions.

> **Beta.** Much of BetterPMMP is checked in simulations and still needs time on real servers. Back up your
> worlds before you switch. [`VANILLA-PARITY.md`](VANILLA-PARITY.md) (German) lists the state of every system.

## Contents

- [Why BetterPMMP](#why-betterpmmp)
- [Features](#features)
- [Installation](#installation)
- [Java Edition players](#java-edition-players)
- [Configuration](#configuration)
- [Custom items, blocks and creatures](#custom-items-blocks-and-creatures)
- [What's new](#whats-new)
- [Known issues](#known-issues)
- [Building from source](#building-from-source)
- [License](#license)

## Why BetterPMMP

- **Java and Bedrock together.** Friends on a phone, a console or a PC join the same world, without mods or a
  separate proxy to look after.
- **Vanilla gameplay.** Terrain, structures, redstone, mobs, bosses and commands follow the official game.
- **Your plugins keep working, even old ones.** PocketMine-MP 5 plugins run as they are; plugins for API 3 and 4
  load in a compatibility mode that adapts their code.
- **Work in worker threads.** World generation, chunk sending and mob path finding run beside the game tick.

## Features

**World generation**
- Terrain like 1.18+: height −64 to 319, deepslate, 50+ biomes from multi-noise, mountains, rivers, all ocean types
- Cheese, spaghetti and noodle caves, lush, dripstone, sulfur and ice caves, the deep dark, geodes, fossils
- Built from Mojang's own building plans (downloaded once from Mojang on the first start): villages in five
  styles, pillager outposts, bastions, ancient cities, trial chambers, mansions, shipwrecks, igloos and more
- Also mineshafts, strongholds, temples and ocean monuments
- Nether with five biomes, fortresses and bastions; the End with pillars, outer islands, end cities and ships

**Dimensions and bosses**
- Nether and End portals, eyes of ender, end gateways, elytra
- Ender dragon fight with crystals, flight phases and exit portal; the Wither

**Redstone**
- Dust, repeaters, comparators, torches, observers, pistons and sticky pistons, hoppers, dispensers, droppers
- Rails with real minecart physics, crafter, sculk sensors, target blocks, lightning rods

**Mobs**
- A* pathfinding, natural spawning with vanilla caps and biome tables
- Melee and ranged combat, creepers, witches, endermen that carry blocks, pillager patrols, the warden, the breeze
- Breeding, taming, riding (horses, pigs, striders, camels, the happy ghast), leads
- Villager professions and trading

**Commands like vanilla**
- Target selectors `@a @p @r @s @e @n` with filters, usable in plugin commands too
- `/execute`, `/scoreboard`, `/gamerule` (all 38 rules), `/setblock`, `/fill`, `/clone`, `/summon`,
  `/tellraw`, `/function`, `/structure`, `/camera`, `/schedule` and more

**Graphics**
- Vibrant Visuals for Bedrock players (shadows, water, lighting)
- Camera presets, fog and HUD control

The full list is in [`FEATURES.md`](FEATURES.md) (English and German).

## Installation

You need a 64-bit Windows, Linux or macOS machine.

**1. Get the PHP binary.** BetterPMMP runs on the same PHP build as PocketMine-MP, with the pmmp extensions.
Download the one for your system from
[pmmp/PHP-Binaries](https://github.com/pmmp/PHP-Binaries/releases) and unpack it into an empty folder.
You should end up with a `bin` folder.

**2. Get BetterPMMP.** Download
[BetterPMMP-5.92.phar](https://github.com/BetterPMMP/Betterpmmp/raw/main/release/BetterPMMP-5.92.phar) and put it next to the `bin` folder.

```
my-server/
├── bin/
└── BetterPMMP-5.92.phar
```

**3. Start it.**

Linux and macOS:

```bash
./bin/php7/bin/php BetterPMMP-5.92.phar
```

Windows (in the server folder):

```
bin\php\php.exe BetterPMMP-5.92.phar
```

The setup wizard asks for the language, server name and port, like PocketMine-MP does. After that the server
creates `server.properties`, `pocketmine.yml`, `betterpmmp.yml` and the `worlds` and `plugins` folders.

**4. Join.** Bedrock players connect to your IP on port **19132** (UDP). Java players use port **25565** (TCP),
see below.

### Moving from PocketMine-MP

Stop the server, back up the `worlds` folder, and replace the PocketMine phar with the BetterPMMP phar.
Plugins and worlds stay where they are. For the new terrain, structures and biomes, start with a new
world. Java/Anvil worlds are converted the first time they are loaded.

## Java Edition players

BetterPMMP ships a bridge based on [ViaProxy](https://github.com/ViaVersion/ViaProxy) and ViaBedrock. On the first
start it downloads Java and ViaProxy by itself and starts them in the background. Java players connect to
port 25565 and play on the same world as Bedrock players.

Open TCP **25565** (game) and TCP **25566** (resource packs) in your firewall or router. If you already have
Java installed, set `java-path` in `betterpmmp.yml`.

Java players can build, fight, craft, trade and use furnaces, brewing stands, hoppers, chests, the smithing table,
anvil, grindstone, enchanting table and more. The [Java page](https://betterpmmp.github.io/Betterpmmp/java.html)
lists settings and help.

## Configuration

Everything BetterPMMP adds is in `betterpmmp.yml`. The file explains every option. The important ones:

```yaml
graphics:
  vibrant-visuals: true      # let Bedrock players turn on Vibrant Visuals

java-bridge:
  enabled: true              # false = no Java players
  port: 25565
  auto-download: true        # download Java and ViaProxy automatically
  online-mode: true          # only real (bought) Java accounts
  name-prefix: "J_"          # Java players show up as J_Steve
  memory: "512M"             # memory for ViaProxy
  resource-pack-port: 25566  # 0 = don't send packs to Java players
  public-address: ""         # empty = detect the public IP
```

Game rules are set in game with `/gamerule` and are saved in each world's `level.dat`, so they behave like
on the official server.

## Custom items, blocks and creatures

You don't need a plugin to add content. On the first start BetterPMMP creates three files with commented
examples. Add your entries, drop the textures into the matching folder and restart. The textures and models
are packed into a resource pack and sent to Bedrock players automatically.

| File | Textures and models | What you can add |
|---|---|---|
| `custom_items.yml` | `custom_items/` | items, food, drinks, tools, armour, recipes |
| `custom_blocks.yml` | `custom_blocks/` | blocks with textures or Blockbench models, rotation, variants, drops, light |
| `custom_entities.yml` | `custom_entities/` | hostile, neutral, passive, flying and swimming mobs with models, spawn eggs and natural spawning |

```yaml
# custom_items.yml
items:
  myserver:ruby_sword:
    name: "Ruby Sword"
    tool:
      type: sword
      tier: diamond
      attack: 8
      durability: 2000
```

```yaml
# custom_blocks.yml
blocks:
  myserver:ruby_block:
    name: "Ruby Block"
    texture: ruby_block.png
    hardness: 5
    tool: pickaxe
```

Give or place them like any other item: `/give @s myserver:ruby_sword`, `/setblock ~ ~ ~ myserver:ruby_block`,
`/summon myserver:goblin`.

Don't rename or remove a block or creature that already exists in a world. It would turn into an unknown block
or be deleted.

## AI connection

An AI such as Claude can look at your running server and build on it through MCP (from version 5.93). It is off by
default: set `ai-connection` -> `enabled: true` in `betterpmmp.yml`, restart, and follow `ai-access.txt` in the server
folder. You choose what it may do (`read`, `build` or `full`), `/ai pause` stops it and `/ai undo` takes back its last
change. [How it works](https://betterpmmp.github.io/Betterpmmp/ai.html)

## What's new

**5.93** (in development)
- AI connection: Claude and other MCP clients can look at worlds, build, undo and, if you allow it, run commands.
  Plugins can add tools of their own

**5.92**
- New biomes in new areas: dappled forest with wide poplars, sulfur caves with geysers and sulfur cubes, ice caves
  with icicles and frostbites. `/locate biome <name>` finds them
- Sulfur cubes swallow blocks and turn into balls that bounce, slide, burn or explode, depending on the block
- Blocks that did nothing now work: dripstone from the ceiling, icicles, sulfur spikes, shelf mushrooms, sculk veins,
  moss carpets, allow, deny and border blocks, minecarts with command block
- Command blocks run where they stand: `~ ~ ~` and `@p` used to start at the world spawn
- Structures rebuilt after the game's measurements: nether fortresses with arched bridges and castles, strongholds,
  mineshafts with chest minecarts, ocean monuments, desert and jungle temples, witch huts with a black cat
- Ocean monuments have the game's kinds of rooms: large rooms of two and four units, sponge rooms, the core at the
  back, one closed and one open wing
- Woodland mansions with three storeys, branching corridors, secret rooms and a different floor plan every time
- Tripwires work: they set off redstone when something touches them; shears cut them without a signal
- Copper golem: sorts copper chests into your other chests, oxidises and turns into a statue with four poses
- Copper oxidises in the world; wax, axes and lightning work on every copper block, door and chest
- Recipes unlock when you find their ingredients, like in vanilla. `/gamerule recipesunlock false` shows all again,
  `/gamerule dolimitedcrafting true` allows only unlocked recipes, `/recipe` gives and takes them
- 55 achievements with a pop-up and `/achievements`; BetterPMMP's own, not Xbox achievements
- Players on 1.26.50 and 1.26.60 no longer freeze the server for most of a second when they join
- Pistons move blocks smoothly, slime and honey stick, chests and furnaces move with their contents
- Custom items, blocks and mobs rewritten: models, recipes, armour, flying, swimming and ranged mobs, boss bars,
  taming, breeding, riding, spawn eggs, and a plugin API for all of it
- New commands: `/loot`, `/replaceitem`, `/testfor`, `/testforblock`, `/testforblocks`, `/playanimation`,
  `/inputpermission`, `/clearspawnpoint`, `/titleraw`, `/camerashake`, `/controlscheme`, `/aimassist`,
  `/scriptevent`, `/event entity`, `/mobevent`, `/setmaxplayers`, `/reload`, `/allowlist`, `/changesetting`,
  `/permission`, `/packstack`
- `/place` builds structures, features and jigsaw pieces in an existing world, spread over many ticks
- `/music` plays, queues, fades and stops music
- NPCs talk: `/dialogue`, dialogue files of behavior packs, an editor for operators in creative mode;
  Java players see a form. Buttons only run commands that the server knows
- Creepers can be lit with flint and steel
- Wool muffles vibrations; in ominous trials potions, arrows and fire charges fall from the ceiling
- Less lag with many players: structure lookups are remembered (longest tick in a simulation with 20 players
  about 385 ms before, about 35 ms after)
- Port scanners on the Java port no longer fill the console with errors, they get one short line
- Fixed: geysers stopped after a restart, many blocks glowed too brightly, custom mobs with natural spawning
  crashed the server
- Checked offline, not yet on a live server

**5.91**
- The End and the Nether are shaped like vanilla: terrain, pillars, outer islands, gateways, lava seas, basalt deltas
- Ender dragon rewritten: flight, landing, breath, fireballs, death and the respawn ritual with four crystals
- Trees and huge mushrooms with vanilla proportions; lava lakes no longer hang in the ocean
- Animations, attacks, sizes and health of the mobs checked one by one against Mojang's data, including bows and
  crossbows. Mostly checked offline, with a first short look on a live server
- Existing worlds show an edge between old and new End and Nether chunks

**5.89**
- Real Minecraft structures: villages, outposts, bastions, ancient cities, trial chambers, mansions, shipwrecks,
  igloos and more are built from Mojang's plans, with their residents. Checked offline, not yet on a live server.
- Existing worlds get them only in new chunks

**5.86**
- Multi-API: plugins for API 3 and 4 load in compatibility mode (`plugins.legacy-api`). Their code is adapted on
  start (return types, `getLevel()`, `Item::get()` with numeric IDs, moved classes); see `plugin_cache/<Plugin>/changes.txt`

**5.85**
- 3D biomes in the Nether like vanilla: a cave can be a warped forest above a crimson forest
- Mob path finding runs in worker threads, in parallel with the world tick (`mob-ai.async-pathfinding`)

**5.84**
- Vanilla commands: target selectors, `/execute`, `/scoreboard`, all 38 game rules and 20 more commands
- Vibrant Visuals for Bedrock players
- Custom items, blocks and creatures from YAML files, with an automatic resource pack
- End cities built from the vanilla templates, with shulkers; elder guardians in monuments, witches in swamp huts
- Scheduled block ticks are saved with their chunks, so redstone and water continue after a restart
- Smithing table for Bedrock players: netherite upgrades and armour trims
- Endermen carry blocks, chicken jockeys, skeleton horse traps, beds explode in the Nether and End
- Skeletons aim and shoot like vanilla; mobs no longer ignore hits right after attacking
- Java players: furnaces, brewing stand, hoppers, dispensers, droppers, chest minecarts and boats, smithing table,
  fireworks, dyed leather armour, map and book copies
- Fixed a crash when water flowed into ungenerated terrain

Every version since the start is listed in [`VANILLA-PARITY.md`](VANILLA-PARITY.md).

## Known issues

- Worlds are not identical to the official server with the same seed
- Nether fortresses, mineshafts, strongholds, ocean monuments, desert and jungle temples and witch huts follow the
  game's measurements, but are our own code: some details differ
- In worlds from before 5.92, eyes of ender may miss a stronghold that was already generated
- New biomes only appear in areas nobody has visited yet; the border to old areas can be visible
- Achievements are kept on the server; the game does not let servers give Xbox achievements
- The AI connection is new and has only been tested in a simulation and with Claude Code
- How Java players see custom blocks, items and mobs has not been tested much

[`AUDIT-ITEMS-BLOCKS.md`](AUDIT-ITEMS-BLOCKS.md) lists the blocks and items that have no
behaviour of their own yet or only a part of it.

Found a bug? Open an [issue](https://github.com/BetterPMMP/Betterpmmp/issues) with the server log, your
BetterPMMP version and whether it happened on Bedrock or Java.

## Building from source

```bash
git clone https://github.com/BetterPMMP/Betterpmmp.git
cd Betterpmmp
php src/PocketMine.php
```

Use the PocketMine PHP binary from above. `vendor/` is committed on purpose, because several dependencies are
BetterPMMP libraries that are not on Packagist.

The Java bridge plugin lives in `tools/java-bridge-plugin` and is built with `build.sh <path to ViaProxy.jar>`.

More background on the bigger systems: [`BETTERPMMP-WORLDGEN.md`](BETTERPMMP-WORLDGEN.md) and
[`BETTERPMMP-REDSTONE.md`](BETTERPMMP-REDSTONE.md).

## License

BetterPMMP is developed by **Leon Development** and licensed under the LGPL-3.0-or-later, like PocketMine-MP, which it is based on.

BetterPMMP is not affiliated with Mojang Studios or Microsoft. Minecraft is a trademark of Mojang Studios.
