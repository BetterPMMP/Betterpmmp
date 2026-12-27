![BetterPMMP](https://betterpmmp.github.io/Betterpmmp/assets/social-preview.png)

## BetterPMMP 5.92-vanilla-beta.1

One server for Java players (1.7.2 to 26.4.1) and Bedrock players (1.26.50 to 1.26.70), based on PocketMine-MP 5 (API 5.51.0). Download `BetterPMMP-5.92.phar` below and start it like PocketMine-MP.

**Beta:** the changes below were checked in simulations, not on a live server. Back up your worlds first.

### What's new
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
  `/inputpermission`, `/clearspawnpoint`
- Wool muffles vibrations; in ominous trials potions, arrows and fire charges fall from the ceiling
- Less lag with many players: structure lookups are remembered (longest tick in a simulation with 20 players
  about 385 ms before, about 35 ms after)
- Fixed: custom mobs with natural spawning crashed the server
