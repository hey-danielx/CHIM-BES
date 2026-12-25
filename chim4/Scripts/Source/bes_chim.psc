ScriptName bes_CHIM Hidden
{CHIM version of the CHIM-BES bridge: broken-gear events and after-battle turns through CHIM_API. Player and followers only.
Same script name and functions as the CHIM (Legacy) bes_chim, so the patched BES scripts call it unchanged.}

; True when CHIM is loaded and the chim-bes server plugin is enabled. The SKSE check comes first,
; so CHIM_API is never called without CHIM.
Bool Function IsCHIMLoaded() Global
	If SKSE.GetPluginVersion("CHIM") <= 0 || CHIM_API.GetApiVersion() < 1
		Return False
	EndIf
	Return CHIM_API.IsPluginEnabled("chim-bes", "")
EndFunction

String Function GetActorName(Actor akActor) Global
	If !akActor
		Return ""
	EndIf
	Form baseObj = akActor.GetBaseObject()
	If baseObj
		String actorName = baseObj.GetName()
		If actorName != ""
			Return actorName
		EndIf
	EndIf
	Return akActor.GetDisplayName()
EndFunction

String Function JoinItemNames(String[] names) Global
	Int n = names.Length
	If n == 0
		Return ""
	EndIf
	If n == 1
		Return names[0]
	EndIf
	String joined = names[0]
	Int i = 1
	While i < n
		If i == n - 1
			joined += " and " + names[i]
		Else
			joined += ", " + names[i]
		EndIf
		i += 1
	EndWhile
	Return joined
EndFunction

; Escapes backslashes and double quotes so an item or actor name is safe inside a JSON string.
String Function JsonText(String asText) Global
	String out = ""
	Int i = 0
	Int n = StringUtil.GetLength(asText)
	While i < n
		String c = StringUtil.GetNthChar(asText, i)
		If c == "\"" || c == "\\"
			out += "\\"
		EndIf
		out += c
		i += 1
	EndWhile
	Return out
EndFunction

; Sends one plugin.chim-bes.fight marker for akActor. The server half uses it to start or close the actor's broken-gear list.
; Each payload is one whole literal: Papyrus may return a bare "started" or "ended" in another script's letter case,
; and the server checks the phase case-sensitively.
Function SendFightMarker(Actor akActor, Bool abStarted) Global
	Actor[] actors = new Actor[1]
	actors[0] = akActor
	String[] roles = new String[1]
	roles[0] = "fighter"
	String payload = "{\"phase\":\"ended\"}"
	If abStarted
		payload = "{\"phase\":\"started\"}"
	EndIf
	CHIM_API.SendContextEvent("plugin.chim-bes.fight", actors, roles, payload)
EndFunction

Function RememberBrokenItem(Actor akActor, String asItemName) Global
	If !akActor || asItemName == ""
		Return
	EndIf
	If StorageUtil.StringListFind(akActor, "bes_ChimBrokenThisCombat", asItemName) < 0
		StorageUtil.StringListAdd(akActor, "bes_ChimBrokenThisCombat", asItemName)
	EndIf
EndFunction

Function NotifyEquipmentBroken(Actor akActor, Form akItem, String asItemName, Int aiBreakResult) Global
	If !akActor || !IsCHIMLoaded()
		Return
	EndIf

	String actorName = GetActorName(akActor)
	If actorName == ""
		Return
	EndIf

	String itemName = asItemName
	If itemName == "" && akItem
		itemName = akItem.GetName()
	EndIf
	If itemName == ""
		itemName = "equipment"
	EndIf

	RememberBrokenItem(akActor, itemName)
	; The server now holds a broken-gear list for this actor; the next fight start clears it.
	StorageUtil.SetIntValue(akActor, "bes_ChimServerState", 1)

	String line = actorName + "'s " + itemName + " has broken"
	String dropped = "false"
	If aiBreakResult == -1
		line += " and fallen to the ground"
		dropped = "true"
	EndIf
	line += "."

	; One context event NPCs see in their prompts; the server half also adds the item to the wearer's list.
	Actor[] actors = new Actor[1]
	actors[0] = akActor
	String[] roles = new String[1]
	roles[0] = "wearer"
	CHIM_API.SendContextEvent("plugin.chim-bes.gear_broken", actors, roles, "{\"text\":\"" + JsonText(line) + "\",\"item\":\"" + JsonText(itemName) + "\",\"dropped\":" + dropped + "}")
EndFunction

Function NotifyAfterBattle(Actor akActor) Global
	If !akActor || akActor.IsDead() || !IsCHIMLoaded()
		Return
	EndIf

	String actorName = GetActorName(akActor)
	If actorName == ""
		Return
	EndIf

	String[] names = StorageUtil.StringListToArray(akActor, "bes_ChimBrokenThisCombat")
	StorageUtil.StringListClear(akActor, "bes_ChimBrokenThisCombat")
	If names.Length == 0
		Return
	EndIf

	Float now = Utility.GetCurrentRealTime()
	Float last = StorageUtil.GetFloatValue(akActor, "bes_ChimAfterBattleTime")
	; GetCurrentRealTime restarts at 0 with the game, but the stored time stays in the co-save. A stored time later than
	; now is from an earlier session and does not throttle.
	If last > 0.0 && now >= last && now - last < 20.0
		Return
	EndIf
	StorageUtil.SetFloatValue(akActor, "bes_ChimAfterBattleTime", now)

	String itemList = JoinItemNames(names)
	SendFightMarker(akActor, False)

	If !CHIM_API.GetPluginSettingBool("chim-bes", "after_battle", True)
		Return
	EndIf
	; CHIM skips a turn asked for without inCombat while its own post-combat comment is coming (comment_owned): until the
	; player and the followers have been out of combat for 3 seconds, and then while that comment is written and played.
	; The server then refuses another unprompted line for dialogue.unprompted.min_gap_seconds (30 by default). This global
	; script has no form to hear CHIM_PluginTurnResult and retry, so it waits 35 seconds and asks once, and only if the
	; actor is alive, out of combat and has not started a new fight (ClearBrokenThisCombat drops the wait mark).
	; inCombat stays False, so a follower never complains mid-battle. The game and the server can still skip the turn
	; (someone talks, the unprompted-line cap, Comment After Battle Ends off); the server list then stays until the next
	; fight starts or it is two game hours old. The wait holds BES's OnCombatStateChanged, so BES's 5-second clean-up
	; timer for this follower starts 35 seconds later.
	StorageUtil.SetFloatValue(akActor, "bes_ChimAfterBattleWait", now)
	Utility.Wait(35.0)
	If StorageUtil.GetFloatValue(akActor, "bes_ChimAfterBattleWait") != now
		Return
	EndIf
	StorageUtil.UnsetFloatValue(akActor, "bes_ChimAfterBattleWait")
	If akActor.IsDead() || akActor.IsInCombat()
		Return
	EndIf
	CHIM_API.RequestTurn(akActor, "plugin.chim-bes.fight", "{\"phase\":\"ended\",\"items\":\"" + JsonText(itemList) + "\"}", False)
EndFunction

Function ClearBrokenThisCombat(Actor akActor) Global
	If !akActor
		Return
	EndIf
	StorageUtil.StringListClear(akActor, "bes_ChimBrokenThisCombat")
	; A new fight cancels an after-battle turn still waiting in NotifyAfterBattle.
	StorageUtil.UnsetFloatValue(akActor, "bes_ChimAfterBattleWait")
	; Only actors whose gear broke have a server list to clear, so enemies send nothing.
	If StorageUtil.GetIntValue(akActor, "bes_ChimServerState") == 0 || !IsCHIMLoaded()
		Return
	EndIf
	StorageUtil.UnsetIntValue(akActor, "bes_ChimServerState")
	SendFightMarker(akActor, True)
EndFunction
