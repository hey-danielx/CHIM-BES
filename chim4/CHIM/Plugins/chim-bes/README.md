# CHIM-BES for CHIM

The CHIM version of the CHIM-BES server plugin. Followers and the player tell CHIM when Breakable
Equipment System breaks their gear. Enemies are ignored.

- **Combat banter** — NPCs can mention their own ruined piece (and the player's, if it broke) during fight chatter.
- **After battle** — a follower can make one short line when combat ends, like "We won... but my boots were destroyed!"

## How it works

1. `bes_chim.psc` (in `Scripts/Source/` of this mod) sends `plugin.chim-bes.gear_broken` when gear breaks.
   NPCs see it as "Lydia's Iron Armor has broken." in their recent events.
2. The server half keeps each actor's broken gear for the current fight in the save-aware store, so
   loading an older save rewinds it. Events are recorded a few seconds later in the background. A late
   or retried event of gear that broke before the list was cleared is not added back.
3. While someone's gear is broken this fight, every NPC prompt gets a `broken_gear` section: the
   equipment rules, who broke what this fight, and, for a combat shout, idle line or companion comment
   of an NPC whose gear broke, a hint that it may mention it. With no broken gear the section is left out.
4. When a follower with broken gear leaves combat, the game waits about 37 seconds (BES waits 2, then
   `bes_chim` waits 35) and then asks for an after-battle turn. The server half answers with one short
   line and clears that follower's list once the line is spoken. A new fight clears it too, and cancels
   a turn still waiting.
5. The wait lets CHIM's own post-combat comment go first. CHIM skips a plugin turn while that comment is
   coming (`comment_owned`), and the server keeps a gap between unprompted lines (30 seconds by
   default, setting "Gap between unprompted lines"). CHIM also skips the turn while the player is
   fighting or someone talks, so a follower does not complain mid-battle. A skipped turn leaves that
   follower's list until the next fight starts or it is two game hours old. CHIM's own post-combat
   comment already sees the list.

## Settings

CHIM menu > **Plugins**, or **Server Plugins** in the CHIM server.

| Setting | Default | What it does |
|---|---|---|
| Add Broken-Gear Comments To Combat Banter | On | NPCs may mention broken gear in fight chatter. Off tells them not to. |
| Comment After Battle Ends | On | A follower whose gear broke speaks once after the fight. |
| Show Broken Gear Lines In Prompts | On | NPCs see the "has broken" lines in their recent events. |

Turning the plugin off on Server Plugins replaces the old **Enable CHIM-BES** switch.

## Differences from the CHIM (Legacy) version

- Settings live in the manifest, not on a plugin page, and no `plugins.chim_bes_*` tables are made.
- Actors are tracked by CHIM character id instead of by name.
- A broken-gear list older than two game hours is no longer shown. As before, a fight start does not
  clear the player's list, because the BES patch reports combat state only for NPCs; the two-hour limit
  now ends it.
- `scripts/build-release.ps1` does not package this folder yet, and there is no `bes_chim.pex` for it in
  the repository. Compile it from `Scripts/Source/bes_chim.psc`.
