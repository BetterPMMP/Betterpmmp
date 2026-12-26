![BetterPMMP](https://raw.githubusercontent.com/BetterPMMP/Betterpmmp/v5.89-vanilla-beta.1/release/banner-5.84.png)

## BetterPMMP 5.89-vanilla-beta.1

PocketMine-MP 5 (API 5.51.0) based server for Minecraft: Bedrock Edition 1.26.70 (also 1.26.60 and 1.26.50), with Java Edition players up to 26.4.1 through the built-in bridge. Download `BetterPMMP-5.89.phar` below and start it like PocketMine-MP.

**Beta:** the new structures were generated, measured and rendered offline, but not yet played on a live server. Back up your worlds first.

### New: the real Minecraft structures

- **Villages** in all five styles (plains, desert, savanna, taiga, snowy) with the original houses, streets, farms and decorations, including abandoned zombie villages. They look for level ground instead of hanging on a slope.
- **Pillager outposts** with the original watchtower, tents, cages and targets
- **Bastions, ancient cities, trail ruins and trial chambers** built from the original rooms
- **Woodland mansions** with the original rooms on a floor plan of our own
- **Igloos, shipwrecks, ocean ruins, ruined portals, fossils, desert wells and abandoned camps** from the original plans
- **Residents**: villagers, zombie villagers, iron golems, cats, farm animals, camels, piglins, brutes, hoglins, drowned, vindicators, evokers and allays appear at the places the plans give them

### Improved

- Ocean monument rebuilt: stepped body, two wings, columns, rooms, gold core and sponge rooms
- Strongholds always have an end portal and at least 30 rooms
- Desert pyramids and jungle temples stand on level ground; the jungle temple's lower floor is closed
- More dungeons in the upper caves
- `/locate` knows abandoned camps and the village styles (`village_desert`, `village_snowy` …)

### Good to know

- **The plans come from Mojang and are not part of this download.** On the first start the server downloads Mojang's official server file once (about 61 MB) and takes the building plans out of it. Without internet, or with `structures: vanilla-templates: false` in `betterpmmp.yml`, the previous BetterPMMP structures are used.
- **Existing worlds get the new structures only in new chunks.** A building at the edge of explored land can be cut off. For the full result, create a new world.
- Structures are not at the same coordinates as in vanilla with the same seed.

### Known issues

- Redstone repeater problem reported, still being investigated
- Bundles, nautilus armour and pottery sherd patterns on pots are not implemented

Details for every version: `VANILLA-PARITY.md`.
