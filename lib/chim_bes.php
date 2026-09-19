<?php

function chimBesJsonEncode($value): string
{
    $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return is_string($json) && $json !== '' ? $json : '{}';
}

function chimBesToBool($value): bool
{
    if (is_bool($value)) {
        return $value;
    }
    $value = strtolower(trim((string) $value));
    return in_array($value, ['1', 't', 'true', 'yes', 'y', 'on', 'enabled'], true);
}

function chimBesTableExists(string $tableName): bool
{
    global $db;
    if (!isset($db)) {
        return false;
    }

    try {
        $escaped = $db->escape($tableName);
        $row = $db->fetchOne("SELECT to_regclass('{$escaped}') AS table_name");
        return is_array($row) && !empty($row['table_name']);
    } catch (Throwable $e) {
        return false;
    }
}

function chimBesDbReady(): bool
{
    return chimBesTableExists('plugins.chim_bes_settings');
}

function chimBesStateDbReady(): bool
{
    return chimBesTableExists('plugins.chim_bes_actor_state');
}

function chimBesDefaultSettings(): array
{
    return [
        'enabled' => true,
        'combat_banter' => true,
        'after_battle' => true,
    ];
}

function chimBesGetSettings(): array
{
    $settings = chimBesDefaultSettings();
    if (!chimBesDbReady()) {
        return $settings;
    }

    global $db;
    try {
        $rows = $db->fetchAll("SELECT setting_key, setting_value FROM plugins.chim_bes_settings");
        if (!is_array($rows)) {
            return $settings;
        }
        foreach ($rows as $row) {
            $key = (string) ($row['setting_key'] ?? '');
            if ($key === '' || !array_key_exists($key, $settings)) {
                continue;
            }
            $settings[$key] = chimBesToBool($row['setting_value'] ?? '');
        }
    } catch (Throwable $e) {
        return $settings;
    }

    return $settings;
}

function chimBesSaveSettings(array $settings): void
{
    if (!chimBesDbReady()) {
        return;
    }

    global $db;
    $defaults = chimBesDefaultSettings();
    foreach ($defaults as $key => $defaultValue) {
        $value = !empty($settings[$key]) ? 'true' : 'false';
        $escapedKey = $db->escape($key);
        $escapedValue = $db->escape($value);
        $db->execQuery("
            INSERT INTO plugins.chim_bes_settings (setting_key, setting_value, updated_at)
            VALUES ('{$escapedKey}', '{$escapedValue}', CURRENT_TIMESTAMP)
            ON CONFLICT (setting_key) DO UPDATE
            SET setting_value = EXCLUDED.setting_value,
                updated_at = CURRENT_TIMESTAMP
        ");
    }
}

function chimBesIsEnabled(): bool
{
    $settings = chimBesGetSettings();
    return !empty($settings['enabled']);
}

function chimBesRequestType(): string
{
    $gameRequest = $GLOBALS['gameRequest'] ?? null;
    if (is_array($gameRequest)) {
        return strtolower(trim((string) ($gameRequest[0] ?? '')));
    }
    if (is_string($gameRequest) && $gameRequest !== '') {
        $parts = explode('|', $gameRequest, 2);
        return strtolower(trim($parts[0]));
    }
    return '';
}

function chimBesRequestData(): string
{
    $gameRequest = $GLOBALS['gameRequest'] ?? null;
    if (is_array($gameRequest)) {
        return trim((string) ($gameRequest[3] ?? ''));
    }
    return is_string($gameRequest) ? $gameRequest : '';
}

function chimBesCurrentNpcName(): string
{
    $name = trim((string) ($GLOBALS['HERIKA_NAME'] ?? ''));
    if ($name !== '' && strcasecmp($name, 'The Narrator') !== 0) {
        return $name;
    }
    return '';
}

function chimBesIsCombatRequest(string $type): bool
{
    if ($type === '') {
        return false;
    }
    if (strpos($type, 'combat') !== false) {
        return true;
    }
    return $type === 'bored';
}

function chimBesIsAfterBattleRequest(string $type): bool
{
    return $type === 'bes_after_battle' || strpos($type, 'bes_after_battle') === 0;
}

function chimBesParseItemList(string $items): array
{
    $items = trim($items);
    if ($items === '') {
        return [];
    }
    $decoded = json_decode($items, true);
    if (is_array($decoded)) {
        $clean = [];
        foreach ($decoded as $item) {
            $item = trim((string) $item);
            if ($item !== '' && !in_array($item, $clean, true)) {
                $clean[] = $item;
            }
        }
        return $clean;
    }
    $clean = [];
    foreach (preg_split('/\s*,\s*/', $items) as $item) {
        $item = trim((string) $item);
        if ($item !== '' && !in_array($item, $clean, true)) {
            $clean[] = $item;
        }
    }
    return $clean;
}

function chimBesFormatItems(array $items): string
{
    $items = array_values(array_filter(array_map('trim', $items)));
    $n = count($items);
    if ($n === 0) {
        return '';
    }
    if ($n === 1) {
        return $items[0];
    }
    $last = array_pop($items);
    return implode(', ', $items) . ' and ' . $last;
}

function chimBesEmptyState(): array
{
    return [
        'items' => [],
        'pending_after_battle' => false,
        'in_combat' => false,
    ];
}

function chimBesGetActorState(string $actorName): array
{
    $empty = chimBesEmptyState();
    $actorName = trim($actorName);
    if ($actorName === '' || !chimBesStateDbReady()) {
        return $empty;
    }

    global $db;
    try {
        $nameSql = $db->escape($actorName);
        $row = $db->fetchOne("SELECT items, pending_after_battle, in_combat FROM plugins.chim_bes_actor_state WHERE actor_name = '{$nameSql}'");
        if (!is_array($row)) {
            return $empty;
        }
        return [
            'items' => chimBesParseItemList((string) ($row['items'] ?? '')),
            'pending_after_battle' => chimBesToBool($row['pending_after_battle'] ?? false),
            'in_combat' => chimBesToBool($row['in_combat'] ?? false),
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}

// Copy persisted state to an existing NPC; the plugin table remains the live cache.
function chimBesStoreNpcPluginState(string $actorName): void
{
    global $db;
    static $supported = null;
    try {
        if ($supported === null) {
            $supported = false;
            $enginePath = (string) ($GLOBALS['ENGINE_PATH'] ?? '');
            $classFile = rtrim($enginePath, '/\\') . '/lib/core/npc_master.class.php';
            if (!class_exists('NpcMaster', false) && $enginePath !== '' && is_file($classFile)) {
                require_once $classFile;
            }
            if (method_exists('NpcMaster', 'setPluginData')) {
                $column = $db->fetchOne("SELECT 1 AS supported FROM information_schema.columns
                    WHERE table_schema = 'public' AND table_name = 'core_npc_master'
                    AND column_name = 'plugin_extended_data'");
                $supported = !empty($column['supported']);
            }
        }
        if (!$supported) return;
        // Events carry names, not FormIDs. Never choose between ambiguous profiles.
        $match = $db->fetchOne("SELECT min(id) AS id, count(*) AS matches FROM
            (SELECT id FROM core_npc_master WHERE npc_name = $1 LIMIT 2) candidates", [$actorName]);
        if ((int) ($match['matches'] ?? 0) !== 1) return;
        $row = $db->fetchOne("SELECT to_jsonb(state) - 'actor_name' - 'updated_at' AS data
            FROM plugins.chim_bes_actor_state state WHERE actor_name = $1", [$actorName]);
        if (empty($row['data'])) return;
        $state = json_decode($row['data'], true, 512, JSON_THROW_ON_ERROR);
        $state['items'] = chimBesParseItemList((string) ($state['items'] ?? ''));
        if (!(new NpcMaster())->setPluginData((int) $match['id'], 'chim_bes', [
            'actor_name' => $actorName, 'state' => (object) $state, 'updated_at' => gmdate('c'),
        ])) {
            throw new RuntimeException('npc_plugin_state_not_saved');
        }
    } catch (Throwable $e) {
        error_log('[CHIM-BES] Could not store NPC plugin state; live cache retained.');
    }
}

function chimBesUpsertBrokenItem(string $actorName, string $itemName): void
{
    $actorName = trim($actorName);
    $itemName = trim($itemName);
    if ($actorName === '' || $itemName === '' || !chimBesStateDbReady()) {
        return;
    }

    $state = chimBesGetActorState($actorName);
    $items = $state['items'];
    if (!in_array($itemName, $items, true)) {
        $items[] = $itemName;
    }

    global $db;
    $nameSql = $db->escape($actorName);
    $itemsSql = $db->escape(chimBesJsonEncode($items));
    $db->execQuery("
        INSERT INTO plugins.chim_bes_actor_state (actor_name, items, pending_after_battle, in_combat, updated_at)
        VALUES ('{$nameSql}', '{$itemsSql}', TRUE, TRUE, CURRENT_TIMESTAMP)
        ON CONFLICT (actor_name) DO UPDATE
        SET items = EXCLUDED.items,
            pending_after_battle = TRUE,
            in_combat = TRUE,
            updated_at = CURRENT_TIMESTAMP
    ");
    chimBesStoreNpcPluginState($actorName);
}

function chimBesMarkCombatEnded(string $actorName): void
{
    $actorName = trim($actorName);
    if ($actorName === '' || !chimBesStateDbReady()) {
        return;
    }

    global $db;
    $nameSql = $db->escape($actorName);
    $db->execQuery("
        UPDATE plugins.chim_bes_actor_state
        SET in_combat = FALSE,
            pending_after_battle = TRUE,
            updated_at = CURRENT_TIMESTAMP
        WHERE actor_name = '{$nameSql}'
    ");
    chimBesStoreNpcPluginState($actorName);
}

function chimBesClearActorState(string $actorName): void
{
    $actorName = trim($actorName);
    if ($actorName === '' || !chimBesStateDbReady()) {
        return;
    }

    global $db;
    $nameSql = $db->escape($actorName);
    $db->execQuery("
        UPDATE plugins.chim_bes_actor_state
        SET items = '[]',
            pending_after_battle = FALSE,
            in_combat = FALSE,
            updated_at = CURRENT_TIMESTAMP
        WHERE actor_name = '{$nameSql}'
    ");
    chimBesStoreNpcPluginState($actorName);
}

function chimBesParsePayload(string $data): void
{
    $data = trim($data);
    if ($data === '') {
        return;
    }

    if (preg_match('/bes_broken@([^@]+)@([^@]+)@(0|1)/i', $data, $match)) {
        chimBesUpsertBrokenItem($match[1], $match[2]);
        return;
    }

    if (preg_match('/bes_combat_start@(.+)/i', $data, $match)) {
        chimBesClearActorState($match[1]);
        return;
    }

    if (preg_match('/bes_combat_end@(.+)/i', $data, $match)) {
        chimBesMarkCombatEnded($match[1]);
        return;
    }

    if (preg_match("/^(.+?)'s (.+?) has broken(?: and fallen to the ground)?\.?$/i", $data, $match)) {
        chimBesUpsertBrokenItem($match[1], $match[2]);
    }
}

function chimBesIngestCurrentRequest(): void
{
    if (!chimBesIsEnabled()) {
        return;
    }

    $type = chimBesRequestType();
    $data = chimBesRequestData();
    if ($type === 'infoaction' || strpos($data, 'bes_broken@') !== false || strpos($data, 'bes_combat_end@') !== false || strpos($data, 'bes_combat_start@') !== false || stripos($data, 'has broken') !== false) {
        chimBesParsePayload($data);
    }

    if (chimBesIsAfterBattleRequest($type)) {
        $npc = chimBesCurrentNpcName();
        if ($npc !== '') {
            chimBesMarkCombatEnded($npc);
        }
    }
}

function chimBesSuppressAfterBattleRequest(): void
{
    $settings = chimBesGetSettings();
    if (!empty($settings['after_battle'])) {
        return;
    }
    if (!chimBesIsAfterBattleRequest(chimBesRequestType())) {
        return;
    }

    if (is_array($GLOBALS['gameRequest'])) {
        $GLOBALS['gameRequest'][0] = 'infoaction';
    }
}

function chimBesPromptInstructions(): string
{
    $settings = chimBesGetSettings();
    if (empty($settings['enabled'])) {
        return '';
    }

    $lines = [];
    if (!empty($settings['combat_banter'])) {
        $lines[] = 'If plugin state or recent events say this NPC\'s armor or weapon broke in the current fight, they may mention that in combat banter. Keep it short, in character, and first person. If the player\'s gear also broke, they may remark on that too.';
    } else {
        $lines[] = 'Do not comment on broken, shattered, or destroyed equipment during combat banter.';
    }

    if (!empty($settings['after_battle'])) {
        $lines[] = 'If the fight just ended and this NPC\'s gear was destroyed, they may make one short after-battle comment (victory mixed with complaining about the ruined piece).';
    }

    $lines[] = 'Never mention Breakable Equipment System, BES, meters, or other game mechanics.';
    return implode("\n", $lines);
}

function chimBesActorProfileLine($actorName, $actorType = '', array $context = [])
{
    if (!chimBesIsEnabled()) {
        return '';
    }

    $actorName = trim((string) $actorName);
    if ($actorName === '') {
        return '';
    }

    $state = chimBesGetActorState($actorName);
    $itemList = chimBesFormatItems($state['items']);
    if ($itemList === '') {
        return '';
    }

    if (!empty($state['pending_after_battle']) && empty($state['in_combat'])) {
        return 'Broken this fight: ' . $itemList . ' (fight just ended).';
    }
    return 'Broken this fight: ' . $itemList;
}

function chimBesTurnInstruction(): string
{
    if (!chimBesIsEnabled()) {
        return '';
    }

    $npc = chimBesCurrentNpcName();
    if ($npc === '') {
        return '';
    }

    $settings = chimBesGetSettings();
    $type = chimBesRequestType();
    $state = chimBesGetActorState($npc);
    $itemList = chimBesFormatItems($state['items']);
    if ($itemList === '') {
        return '';
    }

    if (chimBesIsAfterBattleRequest($type)) {
        if (empty($settings['after_battle'])) {
            return 'After-battle equipment comments are disabled. Do not mention broken equipment. Stay silent.';
        }
        chimBesClearActorState($npc);
        return "The fight just ended. Your {$itemList} did not survive that fight. Make one short in-character comment about winning or surviving while complaining about that ruined gear. Do not mention mods, meters, or game menus.";
    }

    if (!empty($settings['combat_banter']) && chimBesIsCombatRequest($type)) {
        $extra = '';
        $playerState = [];
        $playerName = trim((string) ($GLOBALS['PLAYER_NAME'] ?? $GLOBALS['PLAYER_NAME_PRINT'] ?? ''));
        if ($playerName !== '' && strcasecmp($playerName, $npc) !== 0) {
            $playerState = chimBesGetActorState($playerName);
        }
        $playerItems = chimBesFormatItems($playerState['items'] ?? []);
        if ($playerItems !== '') {
            $extra = " The player's {$playerItems} also broke; you may mention that briefly.";
        }
        return "Your {$itemList} broke during this fight. In this combat line, you may mention your ruined gear in character.{$extra} Keep it short. Do not mention mods, meters, or game menus.";
    }

    return '';
}

function chimBesRegisterPromptHooks(): void
{
    if (!chimBesIsEnabled()) {
        return;
    }

    $instructions = chimBesPromptInstructions();
    if ($instructions !== '' && function_exists('chimRegisterPromptInjection')) {
        chimRegisterPromptInjection('prompt_bottom', 'chim_bes.equipment_instructions', $instructions, 85);
    }

    if (function_exists('chimRegisterActorProfileEnricher')) {
        chimRegisterActorProfileEnricher('chim_bes.actor_broken_gear', 'chimBesActorProfileLine', 65);
    }
}
