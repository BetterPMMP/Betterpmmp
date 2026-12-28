![BetterPMMP](https://betterpmmp.github.io/Betterpmmp/assets/social-preview.png)

## BetterPMMP 5.92-vanilla-beta.1

One server for Java players (1.7.2 to 26.4.1) and Bedrock players (1.26.50 to 1.26.70), based on PocketMine-MP 5 (API 5.51.0). Download `BetterPMMP-5.92.phar` below and start it like PocketMine-MP.

**Beta:** the changes below were checked in simulations, not on a live server. Back up your worlds first.

### What's new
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

### Existing worlds
New structures and biomes appear only in areas nobody has visited yet; the border to old areas can be visible. In worlds from older versions an unfinished structure can
be cut off at the border to new chunks, and eyes of ender lead to where the end portal would be in a new world, which
may differ from a stronghold that already stands.
