<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/store.php';

function migrationCheck(bool $passed, string $context): void
{
    if (!$passed) {
        throw new RuntimeException($context);
    }
}

$path = tempnam(sys_get_temp_dir(), 'storyteller-v1-');
try {
    $legacy = new PDO('sqlite:' . $path);
    $legacy->exec(<<<'SQL'
        CREATE TABLE novels (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, title TEXT NOT NULL, auto_apply INTEGER NOT NULL DEFAULT 0);
        CREATE TABLE blocks (id INTEGER PRIMARY KEY AUTOINCREMENT, novel_id INTEGER NOT NULL REFERENCES novels(id) ON DELETE CASCADE,
            layer TEXT NOT NULL CHECK(layer IN ('world', 'environment', 'character', 'scene')),
            title TEXT NOT NULL, body TEXT NOT NULL, position INTEGER NOT NULL);
        CREATE UNIQUE INDEX one_world_per_novel ON blocks(novel_id) WHERE layer = 'world';
        CREATE INDEX blocks_in_order ON blocks(novel_id, layer, position);
        CREATE TABLE messages (id INTEGER PRIMARY KEY, novel_id INTEGER NOT NULL REFERENCES novels(id) ON DELETE CASCADE,
            role TEXT NOT NULL, content TEXT NOT NULL);
        CREATE TABLE proposals (id INTEGER PRIMARY KEY, message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
            layer TEXT NOT NULL, block_id INTEGER, base_hash TEXT, title TEXT NOT NULL, body TEXT NOT NULL, applied_at TEXT);
        CREATE TABLE llm_settings (user_id INTEGER PRIMARY KEY, api_key TEXT NOT NULL, model TEXT NOT NULL, fallback TEXT NOT NULL);
        INSERT INTO novels VALUES (1, 1, '旧作', 0), (2, 1, '描写なし', 0);
        INSERT INTO blocks VALUES
            (11, 1, 'world', '世界', '世界の本文。', 1),
            (12, 1, 'scene', '最後', '最後の本文。', 9),
            (13, 1, 'scene', '最初', '最初の本文。', 2),
            (14, 1, 'environment', '町', '小さな町。', 1),
            (15, 1, 'character', '主人公', '主人公の情報。', 1),
            (16, 2, 'world', '別世界', '別の小説。', 1);
        INSERT INTO messages VALUES (1, 1, 'assistant', '既存のチャット。');
        INSERT INTO proposals VALUES (4, 1, 'scene', NULL, NULL, '保留中', 'あとがき。', NULL);
        INSERT INTO llm_settings VALUES (1, 'ciphertext-fixture', 'provider/model', 'provider/fallback');
        PRAGMA user_version = 1;
        SQL);
    unset($legacy);

    $db = database($path);
    $points = timelinePoints($db, 1);
    $first = array_key_first($points);
    $last = array_key_last($points);
    migrationCheck((int) $db->query('PRAGMA user_version')->fetchColumn() === 2, 'schema was not upgraded');
    migrationCheck(count($points) === 2 && count(timelinePoints($db, 2)) === 1, 'legacy points were not created correctly');
    migrationCheck(manuscript($db, 1) === "最初の本文。\n\n最後の本文。", 'legacy manuscript changed');
    migrationCheck(block($db, 1, 11)['point_id'] === $first && block($db, 1, 14)['point_id'] === $first
        && block($db, 1, 15)['point_id'] === $first && block($db, 1, 12)['point_id'] === $last, 'legacy blocks were not placed correctly');
    migrationCheck(query($db, 'SELECT content FROM messages WHERE id = 1')->fetchColumn() === '既存のチャット。', 'chat was lost');
    migrationCheck(query($db, 'SELECT api_key FROM llm_settings WHERE user_id = 1')->fetchColumn() === 'ciphertext-fixture', 'encrypted key was changed');
    atomic($db, fn () => applyProposal($db, 1, 4));
    migrationCheck(str_ends_with(manuscript($db, 1), 'あとがき。'), 'pre-migration proposal no longer works');
    query($db, 'INSERT INTO blocks (novel_id, layer, title, body, position) VALUES (?, ?, ?, ?, ?)', [1, 'scene', '途中で更新', '追記。', 15]);
    migrationCheck(block($db, 1, (int) $db->lastInsertId())['point_id'] === $last, 'in-flight old release inserted an invisible scene');
    migrationCheck($db->query('PRAGMA foreign_key_check')->fetchAll() === [], 'migration broke foreign keys');
    unset($db);
    $db = database($path);
    migrationCheck(timelinePoints($db, 1) === $points, 'reopening migrated storage created duplicate points');
    echo "PASS: v1 DB migration preserves blocks, manuscript, chat, proposals and settings; safe to restart\n";
} finally {
    unset($legacy, $db);
    unlink($path);
}
