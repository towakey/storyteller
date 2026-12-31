<?php

declare(strict_types=1);

require __DIR__ . '/store.php';
require __DIR__ . '/ai.php';
require __DIR__ . '/update.php';

header('Content-Security-Policy: default-src \'none\'; style-src \'self\'; script-src \'self\'; connect-src \'self\'; form-action \'self\'; base-uri \'none\'; frame-ancestors \'none\'');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');

$secure = $production || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/';
session_name('storyteller_session');
session_start([
    'use_strict_mode' => 1, 'use_only_cookies' => 1, 'cookie_path' => $cookiePath,
    'cookie_secure' => $secure, 'cookie_httponly' => true, 'cookie_samesite' => 'Lax',
]);
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));

function redirect(string $where = './'): never
{
    header('Location: ' . $where, true, 303);
    exit;
}

function novelUrl(int $id, string $anchor = ''): string
{
    return '?novel=' . $id . ($anchor !== '' ? '#' . $anchor : '');
}

function nodeUrl(int $novelId, int $blockId): string
{
    return novelUrl($novelId) . '&edit=' . $blockId . '#node-editor';
}

function chatTargetQuery(array $target): string
{
    if ($target['mode'] === 'block') {
        return '&assist=' . $target['id'];
    }
    if ($target['mode'] === 'new') {
        return '&assist=new'
            . (($target['layer'] ?? null) !== null ? '&new_layer=' . $target['layer'] : '')
            . (($target['point_id'] ?? null) !== null ? '&new_point=' . $target['point_id'] : '');
    }
    return '';
}

function workspaceUrl(int $novelId, ?int $selectedId, ?array $slot, array $target, bool $chat): string
{
    $url = novelUrl($novelId);
    if ($selectedId) {
        $url .= '&edit=' . $selectedId;
    } elseif ($slot) {
        $url .= '&point=' . (int) $slot['point_id'] . '&layer=' . $slot['layer'];
    }
    return $url . chatTargetQuery($target) . ($chat ? '&chat=1' : '');
}

function postedEditorState(PDO $db, int $novelId): array
{
    $editId = number($_POST['edit'] ?? null);
    if ($editId) {
        try {
            block($db, $novelId, $editId);
            return [$editId, null];
        } catch (UserError) {
        }
    }
    $pointId = number($_POST['point'] ?? null);
    $layer = $_POST['layer'] ?? null;
    if ($pointId && is_string($layer) && isset(LAYERS[$layer])) {
        try {
            timelinePoint($db, $novelId, $pointId);
            return [null, ['point_id' => $pointId, 'layer' => $layer]];
        } catch (UserError) {
        }
    }
    return [null, null];
}

function submittedBlock(): array
{
    return [text($_POST['title'] ?? null, 100, '見出し'), text($_POST['body'] ?? null, 12000, '内容', false)];
}

function partialRequested(): bool
{
    $requestedWith = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    return $requestedWith === 'xmlhttprequest' || str_contains($accept, 'application/json');
}

function sendJson(array $payload, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function loadViewFunctions(): void
{
    if (!function_exists('captureFragment')) {
        if (!defined('STORYTELLER_VIEW_FUNCTIONS_ONLY')) {
            define('STORYTELLER_VIEW_FUNCTIONS_ONLY', true);
        }
        require __DIR__ . '/view.php';
    }
}

function captureTimelineFragments(int $id, array $points, array $cells, ?array $selected, ?array $slot): array
{
    loadViewFunctions();
    return [
        'timeline' => captureFragment(static fn () => renderTimeline($id, $points, $cells, $selected, $slot)),
        'editor' => captureFragment(static fn () => renderNodeEditor($id, $points, $cells, $selected, $slot)),
    ];
}

function timelineSnapshot(PDO $db, int $novelId, ?int $selectedId = null, ?array $slot = null): array
{
    $points = timelinePoints($db, $novelId);
    $cells = [];
    foreach (query($db, 'SELECT * FROM blocks WHERE novel_id = ? ORDER BY position, id', [$novelId])->fetchAll() as $item) {
        $cells[$item['layer']][$item['point_id']][$item['id']] = $item;
    }
    $selected = $selectedId ? block($db, $novelId, $selectedId) : null;
    if ($slot !== null && (!isset($points[$slot['point_id']]) || !isset(LAYERS[$slot['layer'] ?? '']))) {
        throw new UserError('追加先の時点またはレーンが見つかりません。');
    }
    return captureTimelineFragments($novelId, $points, $cells, $selected, $slot);
}

function chatSnapshot(PDO $db, array $current, array $target, ?int $selectedId = null, ?array $slot = null): string
{
    loadViewFunctions();
    $novelId = (int) $current['id'];
    $points = timelinePoints($db, $novelId);
    $cells = [];
    foreach (query($db, 'SELECT * FROM blocks WHERE novel_id = ? ORDER BY position, id', [$novelId])->fetchAll() as $item) {
        $cells[$item['layer']][$item['point_id']][$item['id']] = $item;
    }
    $selected = $selectedId ? block($db, $novelId, $selectedId) : null;
    $messages = array_reverse(query($db, 'SELECT * FROM messages WHERE novel_id = ? ORDER BY id DESC LIMIT 30', [$novelId])->fetchAll());
    $proposals = [];
    if ($messages) {
        foreach (query($db, 'SELECT p.*, COALESCE(b.point_id, p.point_id) AS display_point
            FROM proposals p JOIN messages m ON m.id = p.message_id LEFT JOIN blocks b ON b.id = p.block_id AND b.novel_id = m.novel_id
            WHERE m.novel_id = ? AND p.message_id >= ? ORDER BY p.id', [$novelId, $messages[0]['id']])->fetchAll() as $proposal) {
            $proposals[$proposal['message_id']][] = $proposal;
        }
    }
    return captureFragment(static fn () => renderChat($novelId, $current, $points, $cells, $messages, $proposals, $target, [0, ''], '', $selected, $slot));
}

function timelinePartialAction(string $action): bool
{
    return in_array($action, ['add_point', 'rename_point', 'move_point', 'add_block', 'save_block', 'delete_block', 'move_up', 'move_down', 'chat', 'apply'], true);
}

function partialErrorStatus(UserError $error): int
{
    $message = $error->getMessage();
    if ($message === '先にログインしてください。') {
        return 403;
    }
    return str_contains($message, '見つかりません') ? 404 : 400;
}

try {
    $db = database($root . '/storage/storyteller.sqlite');
} catch (Throwable $error) {
    error_log('Storyteller storage initialization failed: ' . $error::class);
    http_response_code(503);
    exit('データベースを開けません。管理者にお問い合わせください。');
}
$keyPath = $root . '/storage/app.key';
$userId = (int) ($_SESSION['user_id'] ?? 0);
if ($userId && !query($db, 'SELECT id FROM users WHERE id = ?', [$userId])->fetchColumn()) {
    unset($_SESSION['user_id']);
    $userId = 0;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf'] ?? null;
    if (!is_string($token) || !hash_equals($_SESSION['csrf'], $token)) {
        if (partialRequested()) {
            sendJson(['ok' => false, 'error' => 'フォームの有効期限切れです。ページを開き直してください。'], 403);
        }
        http_response_code(403);
        exit('フォームの有効期限切れです。ページを開き直してください。');
    }
    $partial = partialRequested();
    $action = $_POST['action'] ?? '';
    $novelId = number($_POST['novel_id'] ?? null);
    $location = './';
    try {
        if (!$userId) {
            if ($action !== 'login') {
                throw new UserError('先にログインしてください。');
            }
            $password = $_POST['password'] ?? '';
            $user = login($db, text($_POST['username'] ?? null, 64, 'ユーザー名'),
                is_string($password) ? $password : '', $_SERVER['REMOTE_ADDR'] ?? '', time());
            session_regenerate_id(true);
            $_SESSION = ['user_id' => $user, 'csrf' => bin2hex(random_bytes(32))];
            redirect();
        }
        if ($action === 'logout') {
            $_SESSION = [];
            setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $cookiePath, 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
            session_destroy();
            redirect();
        }
        if ($action === 'apply_update') {
            $location = '?settings=1#app-update';
            if (!$production) {
                throw new UserError('ワンクリック更新は本番環境でのみ実行できます。');
            }
            if (function_exists('set_time_limit')) {
                set_time_limit(50);
            }
            $updated = applyUpdate($root, $_POST['update_commit'] ?? null);
            $_SESSION['update_status'] = ['latest' => $updated, 'error' => '', 'until' => time() + 300];
            $_SESSION['notice'] = 'アプリを更新しました。';
            redirect($location);
        }
        if ($action === 'create_novel') {
            $id = createNovel($db, $userId, text($_POST['title'] ?? null, 100, '小説名'));
            redirect(novelUrl($id));
        }
        if ($action === 'change_password') {
            $location = '?settings=1';
            $currentPassword = $_POST['current_password'] ?? '';
            $newPassword = $_POST['new_password'] ?? '';
            $confirmPassword = $_POST['new_password_confirm'] ?? '';
            changePassword($db, $userId,
                is_string($currentPassword) ? $currentPassword : '',
                is_string($newPassword) ? $newPassword : '',
                is_string($confirmPassword) ? $confirmPassword : '');
            $_SESSION['notice'] = 'パスワードを変更しました。';
            redirect($location);
        }
        if ($action === 'settings') {
            $location = '?settings=1';
            $model = modelId($_POST['model'] ?? null, true);
            $fallback = modelId($_POST['fallback'] ?? null, false);
            $secret = text($_POST['api_key'] ?? null, 300, 'APIキー', false);
            $encrypted = llmSettings($db, $userId)['api_key'];
            if ($secret !== '') {
                if (!preg_match('/\A[A-Za-z0-9_-]+\z/', $secret)) {
                    throw new UserError('APIキーの形式が正しくありません。');
                }
                $encrypted = sealKey($secret, appKey($keyPath, true), $userId);
            } elseif (($_POST['remove_key'] ?? '') === '1') {
                $encrypted = '';
            }
            query($db, 'INSERT INTO llm_settings VALUES (?, ?, ?, ?) ON CONFLICT(user_id) DO UPDATE
                SET api_key = excluded.api_key, model = excluded.model, fallback = excluded.fallback',
                [$userId, $encrypted, $model, $fallback]);
            $_SESSION['notice'] = 'OpenRouterの設定を保存しました。';
            redirect($location);
        }

        $current = novel($db, $userId, $novelId);
        $location = novelUrl($novelId);
        $partialUrl = $location;
        $partialSelectedId = null;
        $partialSlot = null;
        $partialTarget = ['mode' => 'none'];
        $blockId = number($_POST['block_id'] ?? null);
        $pointId = number($_POST['point_id'] ?? null);
        switch ($action) {
            case 'novel_settings':
                query($db, 'UPDATE novels SET title = ?, auto_apply = ? WHERE id = ? AND user_id = ?',
                    [text($_POST['title'] ?? null, 100, '小説名'), ($_POST['auto_apply'] ?? '') === '1' ? 1 : 0, $novelId, $userId]);
                break;
            case 'delete_novel':
                if (($_POST['confirm'] ?? '') !== '1') {
                    throw new UserError('完全に削除するには確認欄にチェックしてください。');
                }
                query($db, 'DELETE FROM novels WHERE id = ? AND user_id = ?', [$novelId, $userId]);
                $_SESSION['notice'] = '小説を削除しました。';
                redirect();
            case 'add_point':
                $pointId = addPoint($db, $novelId, text($_POST['label'] ?? '', 80, '時間ラベル', false));
                $location = novelUrl($novelId, 'point-' . $pointId);
                $partialUrl = $location;
                break;
            case 'rename_point':
                $location = novelUrl($novelId, 'point-' . $pointId);
                $partialUrl = $location;
                timelinePoint($db, $novelId, $pointId);
                query($db, 'UPDATE timeline_points SET label = ? WHERE novel_id = ? AND id = ?',
                    [text($_POST['label'] ?? '', 80, '時間ラベル', false), $novelId, $pointId]);
                break;
            case 'move_point':
                $location = novelUrl($novelId, 'point-' . $pointId);
                $partialUrl = $location;
                $direction = $_POST['direction'] ?? '';
                if (!in_array($direction, ['left', 'right'], true)) {
                    throw new UserError('移動方向が正しくありません。');
                }
                movePoint($db, $novelId, $pointId, $direction === 'left');
                if (!$partial) {
                    redirect($location);
                }
                break;
            case 'add_block':
                $layer = $_POST['layer'] ?? null;
                if (!is_string($layer) || !isset(LAYERS[$layer])) {
                    throw new UserError('追加先が正しくありません。');
                }
                $location = novelUrl($novelId) . '&point=' . $pointId . '&layer=' . $layer . '#node-editor';
                [$title, $body] = submittedBlock();
                $blockId = addBlock($db, $novelId, $layer, $title, $body, isset($_POST['point_id']) ? $pointId : null);
                $location = nodeUrl($novelId, $blockId);
                $partialUrl = $location;
                $partialSelectedId = $blockId;
                break;
            case 'save_block':
                $location = nodeUrl($novelId, $blockId);
                $partialUrl = $location;
                $partialSelectedId = $blockId;
                [$title, $body] = submittedBlock();
                $destination = isset($_POST['point_id']) ? $pointId : (int) block($db, $novelId, $blockId)['point_id'];
                saveBlock($db, $novelId, $blockId, $destination, $title, $body);
                break;
            case 'delete_block':
                $item = block($db, $novelId, $blockId);
                if (($_POST['confirm'] ?? '') !== '1') {
                    $location = nodeUrl($novelId, $blockId);
                    throw new UserError('削除の確認欄にチェックがありません。');
                }
                $location = novelUrl($novelId, 'point-' . $item['point_id']);
                $partialUrl = $location;
                query($db, 'DELETE FROM blocks WHERE novel_id = ? AND id = ?', [$novelId, $blockId]);
                break;
            case 'move_up':
            case 'move_down':
                $location = nodeUrl($novelId, $blockId);
                $partialUrl = $location;
                $partialSelectedId = $blockId;
                moveScene($db, $novelId, $blockId, $action === 'move_up');
                if (!$partial) {
                    redirect($location);
                }
                break;
            case 'apply':
                try {
                    $target = chatTargetSpec($db, $novelId, $_POST['target'] ?? '', $_POST['new_layer'] ?? null, $_POST['new_point'] ?? null);
                } catch (UserError) {
                    $target = ['mode' => 'none'];
                }
                [$stateSelectedId, $stateSlot] = postedEditorState($db, $novelId);
                $location = workspaceUrl($novelId, $stateSelectedId, $stateSlot, $target, true);
                $id = number($_POST['proposal_id'] ?? null);
                $edit = isset($_POST['title'], $_POST['body']) ? submittedBlock() : null;
                atomic($db, static fn () => applyProposal($db, $novelId, $id, $edit));
                if (!$partial) {
                    $_SESSION['notice'] = '提案を反映しました。';
                    redirect($location);
                }
                $partialUrl = $location;
                $partialSelectedId = $stateSelectedId;
                $partialSlot = $stateSlot;
                $partialTarget = $target;
                break;
            case 'chat':
                $target = chatTargetSpec($db, $novelId, $_POST['target'] ?? '', $_POST['new_layer'] ?? null, $_POST['new_point'] ?? null);
                [$stateSelectedId, $stateSlot] = postedEditorState($db, $novelId);
                $location = workspaceUrl($novelId, $stateSelectedId, $stateSlot, $target, true);
                $message = text($_POST['message'] ?? null, 6000, 'メッセージ');
                $settings = llmSettings($db, $userId);
                if ($settings['api_key'] === '') {
                    throw new UserError('設定ページでOpenRouter APIキーを登録してください。');
                }
                $secret = openKey($settings['api_key'], appKey($keyPath, false), $userId);
                [$messages, $context, $contextPoints] = chatContext($db, $current, $message, $target);
                set_time_limit(55);
                [$candidate, $result] = completeChat($messages, $settings['model'], $settings['fallback'], $secret);
                $parsed = parseChat($result['choices'][0]['message']['content'], $context, $target, $contextPoints);
                saveChat($db, $userId, $novelId, $message, $parsed, $settings['model'], $candidate, $result);
                if (!$partial) {
                    redirect($location);
                }
                $partialUrl = $location;
                $partialSelectedId = $stateSelectedId;
                $partialSlot = $stateSlot;
                $partialTarget = $target;
                break;
            default:
                throw new UserError('操作が見つかりません。');
        }
        if ($partial && timelinePartialAction($action)) {
            $isChat = in_array($action, ['chat', 'apply'], true);
            $modalOpen = $isChat || $partialSelectedId !== null || $partialSlot !== null;
            sendJson(array_merge([
                'ok' => true,
                'message' => $action === 'apply' ? '提案を反映しました。' : ($action === 'chat' ? '' : '保存しました。'),
                'url' => $partialUrl,
                'selected' => $partialSelectedId,
                'modal' => ['open' => $modalOpen, 'tab' => $isChat ? 'chat' : 'editor'],
            ], timelineSnapshot($db, $novelId, $partialSelectedId, $partialSlot),
                $isChat ? ['chat' => chatSnapshot($db, $current, $partialTarget, $partialSelectedId, $partialSlot)] : []));
        }
        $_SESSION['notice'] = '保存しました。';
    } catch (UserError $error) {
        if ($partial) {
            sendJson(['ok' => false, 'error' => $error->getMessage()], partialErrorStatus($error));
        }
        $_SESSION['error'] = $error->getMessage();
        if ($action === 'chat' && isset($message)) {
            $_SESSION['chat_draft'] = [$novelId, $message];
        }
    } catch (Throwable $error) {
        error_log('Storyteller operation failed: ' . $error::class);
        if ($partial) {
            sendJson(['ok' => false, 'error' => '保存または通信に失敗しました。入力を確認して再度お試しください。'], 500);
        }
        $_SESSION['error'] = '保存または通信に失敗しました。入力を確認して再度お試しください。';
        if ($action === 'chat' && isset($message)) {
            $_SESSION['chat_draft'] = [$novelId, $message];
        }
    }
    redirect($location);
}

$notice = $_SESSION['notice'] ?? '';
$error = $_SESSION['error'] ?? '';
$draft = $_SESSION['chat_draft'] ?? [0, ''];
$chatError = '';
unset($_SESSION['notice'], $_SESSION['error'], $_SESSION['chat_draft']);

$current = null;
$showSettings = $userId && isset($_GET['settings']);
$novels = $userId ? query($db, 'SELECT id, title FROM novels WHERE user_id = ? ORDER BY id DESC', [$userId])->fetchAll() : [];
$points = $cells = [];
$selected = $slot = null;
$messages = $proposals = $usage = [];
$chatTarget = ['mode' => 'none'];
$modalOpen = false;
$activeTab = 'editor';
$settings = [];
$manuscript = '';
$view = false;
if ($userId && $showSettings) {
    $settings = llmSettings($db, $userId);
    $_SESSION['model_catalog'] ??= [];
    $catalog = modelCatalog($_SESSION['model_catalog'], time());
    $usage = query($db, 'SELECT * FROM llm_usage WHERE user_id = ? ORDER BY id DESC LIMIT 25', [$userId])->fetchAll();
    $latest = null;
    $updateError = '';
    if ($production) {
        $check = $_SESSION['update_status'] ?? [];
        if (isset($_GET['check_update']) || ($check['until'] ?? 0) <= time()) {
            try {
                $check = ['latest' => latestCommit(), 'error' => '', 'until' => time() + 300];
            } catch (UserError $failure) {
                $check = ['latest' => null, 'error' => $failure->getMessage(), 'until' => time() + 60];
            }
            $_SESSION['update_status'] = $check;
        }
        $latest = $check['latest'];
        $updateError = $check['error'];
    }
} elseif ($userId && $novels) {
    try {
        $id = array_key_exists('novel', $_GET) ? number($_GET['novel']) : (int) $novels[0]['id'];
        $current = novel($db, $userId, $id);
        if ($draft[0] === $id && !isset($_GET['export']) && !isset($_GET['manuscript'])) {
            $chatError = $error;
            $error = '';
        }
        if (isset($_GET['export']) || isset($_GET['manuscript'])) {
            $manuscript = manuscript($db, $id);
            if (isset($_GET['export'])) {
                $filename = preg_replace('~[\p{Cc}\\\\/:*?"<>|]+~u', '_', $current['title']);
                header('Content-Type: text/plain; charset=UTF-8');
                header("Content-Disposition: attachment; filename=\"manuscript.txt\"; filename*=UTF-8''" . rawurlencode($filename . '.txt'));
                exit($manuscript);
            }
            $view = true;
        } else {
            $points = timelinePoints($db, $id);
            foreach (query($db, 'SELECT * FROM blocks WHERE novel_id = ? ORDER BY position, id', [$id])->fetchAll() as $item) {
                $cells[$item['layer']][$item['point_id']][$item['id']] = $item;
            }
            $messages = array_reverse(query($db, 'SELECT * FROM messages WHERE novel_id = ? ORDER BY id DESC LIMIT 30', [$id])->fetchAll());
            if ($messages) {
                foreach (query($db, 'SELECT p.*, COALESCE(b.point_id, p.point_id) AS display_point
                    FROM proposals p JOIN messages m ON m.id = p.message_id LEFT JOIN blocks b ON b.id = p.block_id AND b.novel_id = m.novel_id
                    WHERE m.novel_id = ? AND p.message_id >= ? ORDER BY p.id', [$id, $messages[0]['id']])->fetchAll() as $proposal) {
                    $proposals[$proposal['message_id']][] = $proposal;
                }
            }
            if (isset($_GET['assist'])) {
                $chatTarget = chatTargetSpec($db, $id, $_GET['assist'], $_GET['new_layer'] ?? null, $_GET['new_point'] ?? null);
            }
            $assistId = $chatTarget['mode'] === 'block' ? $chatTarget['id'] : 0;
            if ($editId = number($_GET['edit'] ?? $assistId)) {
                $selected = block($db, $id, $editId);
            } elseif (isset($_GET['point'])) {
                $pointId = number($_GET['point']);
                $layer = $_GET['layer'] ?? null;
                if (!isset($points[$pointId]) || !is_string($layer) || !isset(LAYERS[$layer])) {
                    throw new UserError('追加先の時点またはレーンが見つかりません。');
                }
                $slot = ['point_id' => $pointId, 'layer' => $layer];
            }
            $modalOpen = $selected !== null || $slot !== null || isset($_GET['chat']) || isset($_GET['assist']);
            $activeTab = isset($_GET['chat']) || (isset($_GET['assist']) && !isset($_GET['edit'])) ? 'chat' : 'editor';
        }
    } catch (UserError $failure) {
        if (partialRequested()) {
            sendJson(['ok' => false, 'error' => $failure->getMessage()], 404);
        }
        http_response_code(404);
        $error = $failure->getMessage();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'GET' && partialRequested()) {
    if (!$userId) {
        sendJson(['ok' => false, 'error' => '先にログインしてください。'], 403);
    }
    if (!$current || $showSettings || $view) {
        sendJson(['ok' => false, 'error' => '編集対象が見つかりません。'], 404);
    }
    $id = (int) $current['id'];
    $chat = isset($_GET['chat']);
    $url = workspaceUrl($id, $selected ? (int) $selected['id'] : null, $slot, $chatTarget, $chat);
    sendJson(array_merge([
        'ok' => true,
        'message' => '',
        'url' => $url,
        'selected' => $selected ? (int) $selected['id'] : null,
        'modal' => ['open' => $selected !== null || $slot !== null || $chat || isset($_GET['assist']), 'tab' => $chat ? 'chat' : 'editor'],
    ], captureTimelineFragments($id, $points, $cells, $selected, $slot)));
}

require __DIR__ . '/view.php';
