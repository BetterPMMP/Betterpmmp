![BetterPMMP](https://raw.githubusercontent.com/BetterPMMP/Betterpmmp/v5.91-vanilla-beta.1/release/banner-5.84.png)

## BetterPMMP 5.91-vanilla-beta.1

PocketMine-MP 5 (API 5.51.0) based server for Minecraft: Bedrock Edition 1.26.70 (also 1.26.60 and 1.26.50), with Java Edition players up to 26.4.1 through the built-in bridge. Download `BetterPMMP-5.91.phar` below and start it like PocketMine-MP.

**Beta:** the changes below were simulated, measured and rendered offline, but not yet played on a live server. Back up your worlds first.

### The End

- Terrain with the vanilla shape, small floating islands, chorus growth, pillars with fire and cages, the complete exit portal
- Fixed: with some seeds the outer islands, and with them the end cities, were missing completely
- **Ender dragon rewritten:** circling, strafing with fireballs, landing on the portal, breath, charge, take-off and the flight back to die
- Four end crystals on the portal bring the dragon back, and the pillars are rebuilt
- Fixed: a second dragon appeared while the first one was still dying

### The Nether

- Terrain and lava seas with the vanilla shape, surfaces on ceilings too, dense fungus forests, vines, basalt deltas, lava springs, glowstone

### Mobs

- All 91 mobs were played through one by one, and the signals for their animations were corrected: warden, breeze, evoker with fangs, witch, wither, phantom, guardians, fox, panda, goat, frog, armadillo, sniffer, pufferfish, slimes, sheep and more
- **Bows and crossbows:** skeletons draw their bow, pillagers and piglins visibly load, hold and fire
- Cats and ocelots stalk, sprint, leap and bite; wild ones keep away from players
- **Sizes from Mojang's data:** rabbits, cats, wither skeletons, tropical fish, pufferfish, three salmon sizes, and babies such as turtles and pandas
- **Health from Mojang's data:** cow 10, pig 10, sheep 8, chicken 4 (all were 20)
- Fixed: two mobs at exactly the same spot could crash the server
- Fixed: an armour stand with an empty slot crashed the server when its chunk was saved

### Good to know

- **Existing worlds:** explored End and Nether chunks stay as they are. New chunks have the new shape, so there are visible edges, and the outer End islands are at other places. For the full result, create a new End and Nether.
- The models and animations themselves are part of the Minecraft client; the server tells the client when to play them.

### Known issues

- Copper golems do not sort chests or oxidise yet
- Redstone repeater problem reported, still being investigated
- Bundles, nautilus armour and pottery sherd patterns on pots are not implemented

Details for every version: `VANILLA-PARITY.md`.
