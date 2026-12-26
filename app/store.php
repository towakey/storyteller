<?php

declare(strict_types=1);

const LAYERS = ['world' => '世界設定', 'environment' => '周辺環境', 'character' => '登場人物', 'scene' => 'タイムライン'];

final class UserError extends RuntimeException
{
}

function query(PDO $db, string $sql, array $args = []): PDOStatement
{
    $statement = $db->prepare($sql);
    $statement->execute($args);
    return $statement;
}

function atomic(PDO $db, callable $work): mixed
{
    $db->exec('BEGIN IMMEDIATE');
    try {
        $result = $work();
        $db->exec('COMMIT');
        return $result;
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }
}

function database(string $path): PDO
{
    $mask = umask(0077);
    try {
        $db = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    } finally {
        umask($mask);
    }
    $db->exec('PRAGMA foreign_keys = ON; PRAGMA busy_timeout = 5000');
    if ((int) $db->query('PRAGMA user_version')->fetchColumn() === 0) {
        atomic($db, static function () use ($db): void {
            $db->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS users (
                    id INTEGER PRIMARY KEY, username TEXT NOT NULL UNIQUE COLLATE NOCASE, password_hash TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS login_attempts (
                    address TEXT PRIMARY KEY, first_at INTEGER NOT NULL, attempts INTEGER NOT NULL
                );
                CREATE TABLE IF NOT EXISTS novels (
                    id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    title TEXT NOT NULL, auto_apply INTEGER NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS blocks (
                    id INTEGER PRIMARY KEY AUTOINCREMENT, novel_id INTEGER NOT NULL REFERENCES novels(id) ON DELETE CASCADE,
                    layer TEXT NOT NULL CHECK(layer IN ('world', 'environment', 'character', 'scene')),
                    title TEXT NOT NULL, body TEXT NOT NULL, position INTEGER NOT NULL
                );
                CREATE UNIQUE INDEX IF NOT EXISTS one_world_per_novel ON blocks(novel_id) WHERE layer = 'world';
                CREATE INDEX IF NOT EXISTS blocks_in_order ON blocks(novel_id, layer, position);
                CREATE TABLE IF NOT EXISTS messages (
                    id INTEGER PRIMARY KEY, novel_id INTEGER NOT NULL REFERENCES novels(id) ON DELETE CASCADE,
                    role TEXT NOT NULL CHECK(role IN ('user', 'assistant')), content TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS novel_messages ON messages(novel_id, id);
                CREATE TABLE IF NOT EXISTS proposals (
                    id INTEGER PRIMARY KEY, message_id INTEGER NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                    layer TEXT NOT NULL, block_id INTEGER, base_hash TEXT, title TEXT NOT NULL,
                    body TEXT NOT NULL, applied_at TEXT
                );
                CREATE INDEX IF NOT EXISTS message_proposals ON proposals(message_id);
                CREATE TABLE IF NOT EXISTS llm_settings (
                    user_id INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
                    api_key TEXT NOT NULL, model TEXT NOT NULL, fallback TEXT NOT NULL
                );
                CREATE TABLE IF NOT EXISTS llm_usage (
                    id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
                    requested_model TEXT NOT NULL, actual_model TEXT NOT NULL, prompt_tokens INTEGER,
                    completion_tokens INTEGER, cost REAL, used_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS user_usage ON llm_usage(user_id, id);
                PRAGMA user_version = 1;
                SQL);
        });
    }
    return $db;
}

function text(mixed $value, int $limit, string $label, bool $required = true): string
{
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')) {
        throw new UserError($label . 'の形式が正しくありません。');
    }
    $value = trim($value);
    if (($required && $value === '') || mb_strlen($value, 'UTF-8') > $limit) {
        throw new UserError($label . 'は' . ($required ? '必須、' : '') . $limit . '文字以内です。');
    }
    return $value;
}

function number(mixed $value): int
{
    if (!is_int($value) && !is_string($value)) {
        return 0;
    }
    return filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
}

function login(PDO $db, string $username, string $password, string $address, int $now): int
{
    $allowed = atomic($db, static function () use ($db, $address, $now): bool {
        query($db, 'DELETE FROM login_attempts WHERE first_at <= ?', [$now - 300]);
        query($db, 'INSERT INTO login_attempts VALUES (?, ?, 1) ON CONFLICT(address) DO UPDATE SET attempts = attempts + 1', [$address, $now]);
        return (int) query($db, 'SELECT attempts FROM login_attempts WHERE address = ?', [$address])->fetchColumn() <= 10;
    });
    if (!$allowed) {
        throw new UserError('試行回数の上限に達しました。5分後にお試しください。');
    }
    $user = query($db, 'SELECT id, password_hash FROM users WHERE username = ?', [$username])->fetch();
    $hash = $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';
    if (strlen($password) <= 72 && password_verify($password, $hash) && $user) {
        query($db, 'DELETE FROM login_attempts WHERE address = ?', [$address]);
        return (int) $user['id'];
    }
    throw new UserError('ユーザー名またはパスワードが違います。');
}

function createNovel(PDO $db, int $userId, string $title): int
{
    return atomic($db, static function () use ($db, $userId, $title): int {
        query($db, 'INSERT INTO novels (user_id, title) VALUES (?, ?)', [$userId, $title]);
        $id = (int) $db->lastInsertId();
        addBlock($db, $id, 'world', '世界の土台', '');
        return $id;
    });
}

function novel(PDO $db, int $userId, int $id): array
{
    $row = query($db, 'SELECT * FROM novels WHERE id = ? AND user_id = ?', [$id, $userId])->fetch();
    if (!$row) {
        throw new UserError('小説が見つかりません。');
    }
    return $row;
}

function block(PDO $db, int $novelId, int $id): array
{
    $row = query($db, 'SELECT * FROM blocks WHERE novel_id = ? AND id = ?', [$novelId, $id])->fetch();
    if (!$row) {
        throw new UserError('設定または描写が見つかりません。');
    }
    return $row;
}

function addBlock(PDO $db, int $novelId, string $layer, string $title, string $body): void
{
    query($db, 'INSERT INTO blocks (novel_id, layer, title, body, position)
        SELECT ?, ?, ?, ?, COALESCE(MAX(position), 0) + 1 FROM blocks WHERE novel_id = ? AND layer = ?',
        [$novelId, $layer, $title, $body, $novelId, $layer]);
}

function moveScene(PDO $db, int $novelId, int $id, bool $up): void
{
    atomic($db, static function () use ($db, $novelId, $id, $up): void {
        $scene = block($db, $novelId, $id);
        if ($scene['layer'] !== 'scene') {
            throw new UserError('並べ替えられるのはタイムラインの描写だけです。');
        }
        $neighbor = query(
            $db,
            "SELECT id, position FROM blocks WHERE novel_id = ? AND layer = 'scene' AND position "
                . ($up ? '< ? ORDER BY position DESC' : '> ? ORDER BY position ASC') . ' LIMIT 1',
            [$novelId, $scene['position']]
        )->fetch();
        if ($neighbor) {
            query($db, 'UPDATE blocks SET position = ? WHERE id = ?', [$neighbor['position'], $id]);
            query($db, 'UPDATE blocks SET position = ? WHERE id = ?', [$scene['position'], $neighbor['id']]);
        }
    });
}

function manuscript(PDO $db, int $novelId): string
{
    $bodies = query($db, "SELECT body FROM blocks WHERE novel_id = ? AND layer = 'scene' AND body <> '' ORDER BY position, id", [$novelId])
        ->fetchAll(PDO::FETCH_COLUMN);
    return implode("\n\n", $bodies);
}

function blockHash(array $block): string
{
    return hash('sha256', json_encode([$block['title'], $block['body']], JSON_THROW_ON_ERROR));
}

function applyProposal(PDO $db, int $novelId, int $id, ?array $edit = null): void
{
    $proposal = query($db, 'SELECT p.* FROM proposals p JOIN messages m ON m.id = p.message_id
        WHERE p.id = ? AND m.novel_id = ? AND p.applied_at IS NULL', [$id, $novelId])->fetch();
    if (!$proposal) {
        throw new UserError('提案はすでに反映されたか、見つかりません。');
    }
    [$title, $body] = $edit ?? [$proposal['title'], $proposal['body']];
    if ($proposal['block_id'] === null) {
        addBlock($db, $novelId, $proposal['layer'], $title, $body);
    } else {
        $current = block($db, $novelId, (int) $proposal['block_id']);
        if ($current['layer'] !== $proposal['layer'] || blockHash($current) !== $proposal['base_hash']) {
            throw new UserError('提案後に対象が変更されたため反映できません。最新の内容で再提案を依頼してください。');
        }
        query($db, 'UPDATE blocks SET title = ?, body = ? WHERE id = ?', [$title, $body, $current['id']]);
    }
    query($db, 'UPDATE proposals SET applied_at = CURRENT_TIMESTAMP WHERE id = ?', [$id]);
}
