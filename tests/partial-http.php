<?php

declare(strict_types=1);

if (!function_exists('check')) {
    function check(bool $passed, string $context): void
    {
        if (!$passed) {
            throw new RuntimeException($context);
        }
    }
}

function partialCopyTree(string $source, string $destination): void
{
    check(mkdir($destination, 0777, true) || is_dir($destination), 'テスト用ディレクトリを作成できません');
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($entries as $entry) {
        $target = $destination . '/' . $entries->getSubPathName();
        if ($entry->isDir()) {
            check(mkdir($target, 0777, true) || is_dir($target), 'テスト用ディレクトリの複製に失敗しました');
        } else {
            check(copy($entry->getPathname(), $target), 'テスト用ファイルの複製に失敗しました: ' . $entries->getSubPathName());
        }
    }
}

function partialRemoveTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($entries as $entry) {
        $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
    }
    @rmdir($directory);
}

function partialRunCommand(array $command, string $input, string $cwd): array
{
    $process = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $cwd);
    check(is_resource($process), 'テスト用コマンドを起動できません');
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return [$exit, $stdout, $stderr];
}

function partialFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    check(is_resource($socket), 'テスト用ポートを確保できません: ' . $error);
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    return (int) substr((string) $name, (int) strrpos((string) $name, ':') + 1);
}

function partialStopServer(mixed $process): void
{
    if (!is_resource($process)) {
        return;
    }
    proc_terminate($process);
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        usleep(50000);
    }
    if (proc_get_status($process)['running']) {
        proc_terminate($process, 9);
    }
    proc_close($process);
}

function partialHttp(string $method, string $url, array $fields = [], array $headers = [], ?string $cookieFile = null): array
{
    $curl = curl_init($url);
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ': ' . $value;
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headerLines,
    ];
    if ($method === 'POST') {
        $options[CURLOPT_POSTFIELDS] = http_build_query($fields, '', '&');
    }
    if ($cookieFile !== null) {
        $options[CURLOPT_COOKIEFILE] = $cookieFile;
        $options[CURLOPT_COOKIEJAR] = $cookieFile;
    }
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    if ($response === false) {
        $message = curl_error($curl);
        unset($curl);
        throw new RuntimeException('HTTPリクエストに失敗しました: ' . $message);
    }
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $headerSize = curl_getinfo($curl, CURLINFO_HEADER_SIZE);
    $rawHeaders = substr((string) $response, 0, $headerSize);
    $body = substr((string) $response, $headerSize);
    unset($curl);

    $parsedHeaders = [];
    foreach (preg_split('/\r\n/', trim($rawHeaders)) ?: [] as $line) {
        if (!str_contains($line, ':')) {
            continue;
        }
        [$name, $value] = explode(':', $line, 2);
        $parsedHeaders[strtolower(trim($name))] = trim($value);
    }
    return ['status' => $status, 'headers' => $parsedHeaders, 'body' => $body];
}

function partialCsrf(string $html): string
{
    check(preg_match('/name="csrf" value="([0-9a-f]{64})"/', $html, $match) === 1, 'CSRFトークンがHTMLにありません');
    return $match[1];
}

function partialJson(array $response, string $context): array
{
    check(str_contains(strtolower($response['headers']['content-type'] ?? ''), 'application/json'), $context . ': JSONではありません');
    $data = json_decode($response['body'], true);
    check(is_array($data), $context . ': JSONをデコードできません');
    check(array_key_exists('ok', $data), $context . ': okキーがありません');
    return $data;
}

function partialCheckFragment(array $data, string $context): void
{
    foreach (['message', 'url', 'selected', 'timeline', 'editor'] as $key) {
        check(array_key_exists($key, $data), $context . ': ' . $key . 'キーがありません');
    }
    check(is_string($data['timeline']) && is_string($data['editor']), $context . ': フラグメントが文字列ではありません');
    check(str_starts_with(trim($data['timeline']), '<section') && str_contains($data['timeline'], 'id="timeline"'), $context . ': タイムライン断片の構造が不正です');
    check(str_contains($data['timeline'], '<table class="timeline-table"'), $context . ': タイムライン表がありません');
    check(str_starts_with(trim($data['editor']), '<section') && str_contains($data['editor'], 'id="node-editor"'), $context . ': エディタ断片の構造が不正です');
    check(str_contains($data['editor'], 'data-partial-status'), $context . ': ステータス表示領域がありません');
    check(!str_contains($data['timeline'] . $data['editor'], '<!doctype'), $context . ': 部分応答に全文HTMLが含まれています');
}

$projectRoot = dirname(__DIR__);
$testRoot = sys_get_temp_dir() . '/storyteller-partial-' . bin2hex(random_bytes(6));
$server = null;

try {
    mkdir($testRoot . '/storage', 0777, true);
    foreach (['app', 'bin', 'public'] as $directory) {
        partialCopyTree($projectRoot . '/' . $directory, $testRoot . '/' . $directory);
    }

    [$exit, $stdout, $stderr] = partialRunCommand(
        [PHP_BINARY, $testRoot . '/bin/storyteller.php', 'create-admin', 'admin'],
        "test-password\n",
        $testRoot
    );
    check($exit === 0, 'テスト用管理者を作成できません: ' . $stderr . $stdout);

    $port = partialFreePort();
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $testRoot . '/public'],
        [
            0 => ['pipe', 'r'],
            1 => ['file', $testRoot . '/server-out.log', 'a'],
            2 => ['file', $testRoot . '/server-err.log', 'a'],
        ],
        $serverPipes,
        $testRoot
    );
    check(is_resource($server), 'テスト用PHPサーバーを起動できません');
    fclose($serverPipes[0]);

    $ready = false;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $connection = @fsockopen('127.0.0.1', $port, $errno, $error, 0.2);
        if (is_resource($connection)) {
            fclose($connection);
            $ready = true;
            break;
        }
        if (!proc_get_status($server)['running']) {
            break;
        }
        usleep(100000);
    }
    check($ready, 'テスト用PHPサーバーが応答しません: ' . (string) @file_get_contents($testRoot . '/server-err.log'));

    $base = 'http://127.0.0.1:' . $port . '/';
    $cookieFile = $testRoot . '/cookies.txt';
    touch($cookieFile);
    $ajax = ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'];

    $response = partialHttp('GET', $base, [], [], $cookieFile);
    check($response['status'] === 200, 'ログイン画面を取得できません');
    check(str_contains($response['headers']['content-security-policy'] ?? '', "connect-src 'self'"), 'CSPにconnect-src \'self\'がありません');
    $csrf = partialCsrf($response['body']);

    $response = partialHttp('GET', $base . '?novel=1&edit=1', [], $ajax, $cookieFile);
    check($response['status'] === 403, '未ログインの部分応答が403ではありません');
    check(partialJson($response, '未ログインの部分応答')['ok'] === false, '未ログインの部分応答が拒否されていません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'login',
        'username' => 'admin',
        'password' => 'test-password',
    ], [], $cookieFile);
    check($response['status'] === 303, '管理者ログインに失敗しました');

    $response = partialHttp('GET', $base, [], [], $cookieFile);
    check($response['status'] === 200 && str_contains($response['body'], 'ログアウト'), 'ログイン後の画面を取得できません');
    $csrf = partialCsrf($response['body']);

    $novelIds = [];
    foreach (['部分テスト小説', '他人用の小説'] as $title) {
        $response = partialHttp('POST', $base, [
            'csrf' => $csrf,
            'action' => 'create_novel',
            'title' => $title,
        ], [], $cookieFile);
        check($response['status'] === 303, '小説を作成できません: ' . $title);
        check(preg_match('/\?novel=(\d+)/', $response['headers']['location'] ?? '', $match) === 1, '作成後の遷移先が不正です');
        $novelIds[] = (int) $match[1];
    }
    [$novelId, $foreignNovelId] = $novelIds;

    $response = partialHttp('GET', $base . '?novel=' . $novelId, [], [], $cookieFile);
    check($response['status'] === 200 && str_contains($response['body'], '<!doctype html>'), '小説の全文HTMLを取得できません');
    $csrf = partialCsrf($response['body']);

    $checkDb = new PDO('sqlite:' . $testRoot . '/storage/storyteller.sqlite', null, null, [
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $world = $checkDb->query("SELECT * FROM blocks WHERE novel_id = " . $novelId . " AND layer = 'world'")->fetch();
    check(is_array($world), '初期世界ノードがありません');
    $worldId = (int) $world['id'];
    $firstPointId = (int) $world['point_id'];

    $response = partialHttp('GET', $base . '?novel=' . $novelId . '&edit=' . $worldId, [], $ajax, $cookieFile);
    check($response['status'] === 200, 'ノード選択の部分応答が200ではありません');
    $data = partialJson($response, 'ノード選択');
    check($data['ok'] === true, 'ノード選択が失敗しました');
    partialCheckFragment($data, 'ノード選択');
    check($data['selected'] === $worldId && str_contains($data['url'], 'edit=' . $worldId), '選択ノードまたは正規URLが不正です');
    check(str_contains($data['editor'], '世界の土台'), '選択ノードがエディタに表示されていません');

    $response = partialHttp('GET', $base . '?novel=' . $novelId . '&edit=' . $worldId, [], [], $cookieFile);
    check($response['status'] === 200 && str_contains($response['body'], '<!doctype html>') && str_contains($response['body'], '世界の土台'),
        'Ajaxヘッダなしのノード選択が従来の全文HTMLではありません');

    $response = partialHttp('GET', $base . '?novel=' . $novelId . '&point=' . $firstPointId . '&layer=scene', [], $ajax, $cookieFile);
    check($response['status'] === 200, '追加スロットの部分応答が200ではありません');
    $data = partialJson($response, '追加スロット');
    partialCheckFragment($data, '追加スロット');
    check($data['selected'] === null && str_contains($data['editor'], 'value="add_block"'), '追加フォームが返っていません');
    check(str_contains($data['editor'], 'name="layer" value="scene"'), '追加先レーンがフォームにありません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'add_point',
        'novel_id' => $novelId,
        'label' => '夕方',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, '時点追加の部分応答が200ではありません');
    $data = partialJson($response, '時点追加');
    check($data['ok'] === true, '時点追加が失敗しました');
    partialCheckFragment($data, '時点追加');
    check(str_contains($data['timeline'], '夕方'), '追加した時点ラベルがタイムラインにありません');
    $secondPointId = (int) $checkDb->query("SELECT id FROM timeline_points WHERE novel_id = " . $novelId . " AND label = '夕方'")->fetchColumn();
    check($secondPointId > 0, '追加した時点がDBにありません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'add_block',
        'novel_id' => $novelId,
        'point_id' => $secondPointId,
        'layer' => 'scene',
        'title' => '夕立',
        'body' => '雨が降り始めた。',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, 'ノード追加の部分応答が200ではありません');
    $data = partialJson($response, 'ノード追加');
    check($data['ok'] === true && is_int($data['selected']), 'ノード追加結果が不正です');
    partialCheckFragment($data, 'ノード追加');
    $sceneId = $data['selected'];
    check(str_contains($data['timeline'], '夕立') && str_contains($data['editor'], '夕立'), '追加ノードが断片にありません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'save_block',
        'novel_id' => $novelId,
        'block_id' => $sceneId,
        'point_id' => $firstPointId,
        'title' => '夕立の前',
        'body' => '雲が低くなった。',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, 'ノード保存の部分応答が200ではありません');
    $data = partialJson($response, 'ノード保存');
    check($data['ok'] === true && $data['selected'] === $sceneId, 'ノード保存結果が不正です');
    partialCheckFragment($data, 'ノード保存');
    $saved = $checkDb->query("SELECT point_id, body FROM blocks WHERE id = " . $sceneId)->fetch();
    check((int) $saved['point_id'] === $firstPointId && $saved['body'] === '雲が低くなった。', '配置先または本文がDBに保存されていません');
    check(str_contains($data['editor'], '夕立の前'), '保存内容がエディタ断片にありません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'rename_point',
        'novel_id' => $novelId,
        'point_id' => $secondPointId,
        'label' => '夜',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, '時点ラベル編集の部分応答が200ではありません');
    $data = partialJson($response, '時点ラベル編集');
    check($data['ok'] === true && str_contains($data['timeline'], '夜'), '時点ラベルが断片に反映されていません');

    $beforeMove = (int) $checkDb->query('SELECT position FROM timeline_points WHERE id = ' . $secondPointId)->fetchColumn();
    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'move_point',
        'novel_id' => $novelId,
        'point_id' => $secondPointId,
        'direction' => 'left',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, '時点移動の部分応答が200ではありません');
    $data = partialJson($response, '時点移動');
    $afterMove = (int) $checkDb->query('SELECT position FROM timeline_points WHERE id = ' . $secondPointId)->fetchColumn();
    check($data['ok'] === true && $afterMove < $beforeMove, '時点移動が反映されていません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'add_block',
        'novel_id' => $novelId,
        'point_id' => $firstPointId,
        'layer' => 'scene',
        'title' => '後の場面',
        'body' => '市場がにぎわう。',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, '並べ替え用ノード追加の部分応答が200ではありません');
    $laterSceneId = partialJson($response, '並べ替え用ノード追加')['selected'] ?? 0;
    check(is_int($laterSceneId) && $laterSceneId > 0, '並べ替え用ノードIDが不正です');
    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'move_up',
        'novel_id' => $novelId,
        'block_id' => $laterSceneId,
    ], $ajax, $cookieFile);
    check($response['status'] === 200, '描写並べ替えの部分応答が200ではありません');
    $data = partialJson($response, '描写並べ替え');
    check($data['ok'] === true && $data['selected'] === $laterSceneId, '描写並べ替え結果が不正です');
    partialCheckFragment($data, '描写並べ替え');
    $positions = $checkDb->query('SELECT id, position FROM blocks WHERE id IN (' . $sceneId . ', ' . $laterSceneId . ') ORDER BY id')
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    check((int) $positions[$laterSceneId] < (int) $positions[$sceneId], '描写の並び順がDBに反映されていません');

    $response = partialHttp('POST', $base, [
        'csrf' => 'invalid-token',
        'action' => 'save_block',
        'novel_id' => $novelId,
        'block_id' => $worldId,
        'point_id' => $firstPointId,
        'title' => '改ざん',
        'body' => '不正な更新。',
    ], $ajax, $cookieFile);
    check($response['status'] === 403, '不正CSRFが403ではありません');
    $data = partialJson($response, '不正CSRF');
    check($data['ok'] === false && is_string($data['error']) && $data['error'] !== '', '不正CSRFのJSON構造が不正です');
    check($checkDb->query("SELECT title FROM blocks WHERE id = " . $worldId)->fetchColumn() === '世界の土台', '不正CSRFでDBが更新されました');

    $checkDb->exec("INSERT INTO users (username, password_hash) VALUES ('other', 'x')");
    $otherUserId = (int) $checkDb->lastInsertId();
    $checkDb->exec('UPDATE novels SET user_id = ' . $otherUserId . ' WHERE id = ' . $foreignNovelId);
    $foreignCountBefore = (int) $checkDb->query('SELECT COUNT(*) FROM timeline_points WHERE novel_id = ' . $foreignNovelId)->fetchColumn();

    $response = partialHttp('GET', $base . '?novel=' . $foreignNovelId, [], $ajax, $cookieFile);
    check($response['status'] === 404, '他人の小説取得が404ではありません');
    $data = partialJson($response, '他人の小説取得');
    check($data['ok'] === false && is_string($data['error']), '他人の小説取得のJSON構造が不正です');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'add_point',
        'novel_id' => $foreignNovelId,
        'label' => '侵入',
    ], $ajax, $cookieFile);
    check($response['status'] === 404, '他人の小説へのPOSTが404ではありません');
    $data = partialJson($response, '他人の小説へのPOST');
    check($data['ok'] === false, '他人の小説へのPOSTが拒否されていません');
    check((int) $checkDb->query('SELECT COUNT(*) FROM timeline_points WHERE novel_id = ' . $foreignNovelId)->fetchColumn() === $foreignCountBefore,
        '他人の小説に時点が追加されました');

    $foreignBlockId = (int) $checkDb->query('SELECT id FROM blocks WHERE novel_id = ' . $foreignNovelId . ' LIMIT 1')->fetchColumn();
    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'save_block',
        'novel_id' => $novelId,
        'block_id' => $foreignBlockId,
        'point_id' => $firstPointId,
        'title' => '跨ぎ更新',
        'body' => '拒否されるべき内容。',
    ], $ajax, $cookieFile);
    check($response['status'] === 404, '小説を跨ぐノード保存が404ではありません');
    check(partialJson($response, '小説を跨ぐノード保存')['ok'] === false, '小説を跨ぐノード保存が拒否されていません');

    $checkDb->exec("INSERT INTO messages (novel_id, role, content) VALUES (" . $novelId . ", 'user', 'テスト'), (" . $novelId . ", 'assistant', '提案があります')");
    $messageId = (int) $checkDb->lastInsertId();
    $checkDb->exec("INSERT INTO proposals (message_id, layer, block_id, base_hash, title, body, point_id) VALUES (" . $messageId . ", 'scene', NULL, NULL, '提案シーン', '提案された本文。', " . $firstPointId . ")");
    $proposalId = (int) $checkDb->lastInsertId();
    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'apply',
        'novel_id' => $novelId,
        'proposal_id' => $proposalId,
    ], $ajax, $cookieFile);
    check($response['status'] === 200, '提案反映の部分応答が200ではありません');
    $data = partialJson($response, '提案反映');
    check($data['ok'] === true && $data['message'] === '提案を反映しました。', '提案反映が失敗しました');
    check(isset($data['chat']) && str_contains($data['chat'], 'id="chat"'), 'チャット断片が返っていません');
    check(str_contains($data['chat'], '反映済み'), '反映済み表示がチャット断片にありません');
    check(str_contains($data['chat'], 'data-chat-target'), '対象選択がチャット断片にありません');
    check(($data['modal']['open'] ?? null) === true && ($data['modal']['tab'] ?? null) === 'chat', 'モーダル状態が不正です');
    check(str_contains($data['timeline'], '提案シーン'), '反映されたノードがタイムライン断片にありません');
    check(str_contains($data['url'], 'chat=1'), 'URLにチャット状態がありません');
    check($checkDb->query("SELECT applied_at FROM proposals WHERE id = " . $proposalId)->fetchColumn() !== null, '提案がDBで反映済みになっていません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'delete_block',
        'novel_id' => $novelId,
        'block_id' => $sceneId,
        'confirm' => '1',
    ], $ajax, $cookieFile);
    check($response['status'] === 200, 'ノード削除の部分応答が200ではありません');
    $data = partialJson($response, 'ノード削除');
    check($data['ok'] === true && $data['selected'] === null, 'ノード削除結果が不正です');
    partialCheckFragment($data, 'ノード削除');
    check(str_contains($data['editor'], 'タイムラインのノードを選択するか'), '削除後に空のエディタが返っていません');
    check(!$checkDb->query('SELECT id FROM blocks WHERE id = ' . $sceneId)->fetchColumn(), 'ノードがDBから削除されていません');

    $response = partialHttp('POST', $base, [
        'csrf' => $csrf,
        'action' => 'add_point',
        'novel_id' => $novelId,
        'label' => '従来フォーム',
    ], [], $cookieFile);
    check($response['status'] === 303 && str_contains($response['headers']['location'] ?? '', '?novel=' . $novelId),
        'AjaxヘッダなしPOSTが従来の303遷移ではありません');
    check(!str_contains(strtolower($response['headers']['content-type'] ?? ''), 'application/json'), '従来POSTがJSONになっています');

    echo "PASS: partial JSON fragments, CSRF rejection, ownership isolation and progressive POST fallback\n";
} finally {
    if (is_resource($server)) {
        partialStopServer($server);
    }
    if (isset($checkDb)) {
        $checkDb = null;
    }
    partialRemoveTree($testRoot);
}
