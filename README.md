# CHIM-BES

CHIM server plugin plus a Skyrim patch for Breakable Equipment System.

Followers and the player send an `infoaction` when their gear breaks. Enemies are ignored.

- **Combat banter** — NPCs can mention their own ruined piece (and the player's, if it broke) during fight chatter.
- **After battle** — a follower can make one short line when combat ends, like "We won... but my boots were destroyed!"

## What players install

1. **Skyrim patch** (`BES-CHIM-Patch.zip`) — Papyrus overrides plus a bundled server plugin under `CHIM/server-plugins/CHIM-BES/`.
2. **CHIM server plugin** (`CHIM-BES.tar.gz`) — for the CHIM plugin manager, or auto-installed from the Skyrim zip on game start.

Load the Skyrim patch **below** Breakable Equipment System and `AIAgent`.

Open the CHIM-BES plugin page and leave both comment toggles on (default).

## Build release archives

```powershell
.\scripts\build-release.ps1
```

Output in `release/`:

- `CHIM-BES.tar.gz` / `CHIM-BES.tar`
- `BES-CHIM-Patch.zip`
- `CHIM-BES/<version>.dwpkg` (bundled inside the Skyrim zip)

## GitHub release

1. Update the version in `manifest.json` and `dwemer-package.json`, then push.
2. Create a GitHub release whose tag matches that version, such as `1.0.0`.
3. The package workflow attaches `CHIM-BES.tar.gz`, `CHIM-BES.tar`, and `BES-CHIM-Patch.zip`.

Asset names must match exactly. The installer looks for `CHIM-BES.tar.gz`.

## Requirements

Breakable Equipment System, SKSE, CHIM (`AIAgent.esp`).

## CHIM

The steps above are for CHIM (Legacy). `chim4/` holds an optional CHIM version of the same plugin. It does not change the CHIM (Legacy) files.

- `chim4/CHIM/Plugins/chim-bes/` — the CHIM server plugin (`plugin.json` and PHP). See its [README](chim4/CHIM/Plugins/chim-bes/README.md).
- `chim4/Scripts/Source/bes_chim.psc` — a CHIM version of `bes_chim` that talks to `CHIM_API` instead of `AIAgentFunctions`.

There is no CHIM release zip yet, so CHIM players install from the `chim4/` folder of this repository:

1. Install the Skyrim patch (`BES-CHIM-Patch.zip`) as before, below Breakable Equipment System. It holds the patched BES scripts.
2. Compile `chim4/Scripts/Source/bes_chim.psc` into `chim4/Scripts/bes_chim.pex`. Import CHIM's `CHIM_API.psc`, PapyrusUtil and the SKSE sources. Do not ship `CHIM_API.pex`.
3. Install the contents of `chim4/` (`CHIM/Plugins/chim-bes/` and `Scripts/`) as one mod, loaded **below** the Skyrim patch so its `bes_chim.pex` wins.
4. Start the game. CHIM uploads and enables the plugin on connect. Settings are in the CHIM menu > **Plugins**, or on **Server Plugins** in the CHIM server.

Install for CHIM (Legacy): unchanged, as above.

Requirements for CHIM: Breakable Equipment System, SKSE, PapyrusUtil, CHIM. `AIAgent.esp` is not needed.
