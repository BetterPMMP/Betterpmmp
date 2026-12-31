## BetterPMMP 5.93-vanilla-beta.1

**Not released yet.** This text grows until the release.

### AI connection
Connect an AI such as Claude to your running server through MCP. It can look at your worlds as text and as pictures,
build houses and shapes, copy areas, save and load structures and undo its changes. If you allow it, it can also run
commands and create worlds.

- Off by default. Turn it on in `betterpmmp.yml` (`ai-connection`), restart and follow `ai-access.txt`
- Three levels: `read`, `build`, `full`
- Only reachable from the same computer and only with a secret key
- `/ai pause` stops it at once, `/ai undo` takes back its last change
- Plugins can add tools of their own (`pocketmine\ai\AiTools`)

It has been tested in a simulation and with Claude Code, not on a public server. Try it on a test world first.
