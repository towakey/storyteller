<?php

declare(strict_types=1);

function h(string|int $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function fields(string $action, ?int $novelId = null, ?int $blockId = null): void
{
    ?>
    <input type="hidden" name="csrf" value="<?= h($_SESSION['csrf']) ?>">
    <input type="hidden" name="action" value="<?= h($action) ?>">
    <?php if ($novelId !== null): ?><input type="hidden" name="novel_id" value="<?= $novelId ?>"><?php endif; ?>
    <?php if ($blockId !== null): ?><input type="hidden" name="block_id" value="<?= $blockId ?>"><?php endif; ?>
    <?php
}

function editor(string $title, string $body, bool $scene): void
{
    ?>
    <label>見出し<input name="title" maxlength="100" value="<?= h($title) ?>" required></label>
    <label><?= $scene ? '小説本文' : '内容' ?><textarea name="body" maxlength="12000" rows="<?= $scene ? 6 : 4 ?>"><?= "\n" . h($body) ?></textarea></label>
    <?php
}

function editorStateFields(?array $selected, ?array $slot): void
{
    if ($selected): ?>
    <input type="hidden" name="edit" value="<?= (int) $selected['id'] ?>">
    <?php elseif ($slot): ?>
    <input type="hidden" name="point" value="<?= (int) $slot['point_id'] ?>">
    <input type="hidden" name="layer" value="<?= h($slot['layer']) ?>">
    <?php endif;
}

function targetFields(array $chatTarget, ?array $selected = null, ?array $slot = null): void
{
    editorStateFields($selected, $slot);
    if ($chatTarget['mode'] === 'block'): ?>
    <input type="hidden" name="target" value="<?= $chatTarget['id'] ?>">
    <?php elseif ($chatTarget['mode'] === 'new'): ?>
    <input type="hidden" name="target" value="new">
    <?php if (($chatTarget['layer'] ?? null) !== null): ?><input type="hidden" name="new_layer" value="<?= h($chatTarget['layer']) ?>"><?php endif; ?>
    <?php if (($chatTarget['point_id'] ?? null) !== null): ?><input type="hidden" name="new_point" value="<?= $chatTarget['point_id'] ?>"><?php endif; ?>
    <?php endif;
}

function modelSelect(array $models, string $field, string $selected, string $label, bool $optional = false): void
{
    ?>
    <label><?= h($label) ?>
        <select name="<?= h($field) ?>" data-model-select<?= $optional ? '' : ' required' ?>>
            <?php if ($optional): ?>
                <option value=""<?= $selected === '' ? ' selected' : '' ?>>使用しない</option>
            <?php endif; ?>
            <?php if (!isset($models[DEFAULT_MODEL])): ?>
                <option value="<?= DEFAULT_MODEL ?>" data-provider="openrouter"<?= $selected === DEFAULT_MODEL ? ' selected' : '' ?>>OpenRouter 自動選択 (<?= DEFAULT_MODEL ?>) — 変動</option>
            <?php endif; ?>
            <?php if ($selected !== '' && $selected !== DEFAULT_MODEL && !isset($models[$selected])): ?>
                <option value="<?= h($selected) ?>" data-provider="<?= h(explode('/', $selected, 2)[0]) ?>" selected><?= h($selected) ?>（保存済み・一覧未掲載）</option>
            <?php endif; ?>
            <?php foreach ($models as $id => $model): ?>
                <?php $prices = array_map(static fn (?float $value): string => $value === null ? '—' : '$' . $value, [$model['input'], $model['output']]); ?>
                <option value="<?= h($id) ?>" data-provider="<?= h(explode('/', $id, 2)[0]) ?>"
                    data-input="<?= h((string) $model['input']) ?>" data-output="<?= h((string) $model['output']) ?>"<?= $selected === $id ? ' selected' : '' ?>>
                    <?= h($model['name'] === $id ? $id : $model['name'] . ' (' . $id . ')') ?> — 入力 <?= h($prices[0]) ?> / 出力 <?= h($prices[1]) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </label>
    <?php
}

function pointCaption(array $point): string
{
    return '時点' . $point['position'] . ($point['label'] !== '' ? ' · ' . $point['label'] : '');
}

function renderTimeline(int $id, array $points, array $cells, ?array $selected, ?array $slot): void
{
    ?>
    <section class="panel" id="timeline" aria-labelledby="timeline-title">
                    <p class="eyebrow">STORY TIMELINE</p>
                    <h2 id="timeline-title">タイムライン</h2>
                    <p class="muted small">時間は左から右へ。各レーンの「＋」でノードを追加し、下のエディタで編集します。横スクロールで先の時点を表示できます。</p>
                    <form method="post" class="point-create">
                        <?php fields('add_point', $id); ?>
                        <label>時間ラベル（任意）<input name="label" maxlength="80" placeholder="例：第1章 朝、3年後"></label>
                        <button>＋ 時点を追加</button>
                    </form>
                    <div class="timeline-scroll" tabindex="0" role="region" aria-label="横スクロールできるタイムライン">
                        <table class="timeline-table" aria-label="時点とレーン">
                            <thead><tr>
                                <th scope="col" class="lane-axis">時間軸 →</th>
                                <?php foreach ($points as $pointId => $point): ?>
                                <th scope="col" class="time-point" id="point-<?= $pointId ?>">
                                    <span class="eyebrow">時点<?= $point['position'] ?></span>
                                    <?php if ($point['label'] !== ''): ?><span class="point-label" title="<?= h($point['label']) ?>"><?= h($point['label']) ?></span><?php endif; ?>
                                    <form method="post" class="actions point-move">
                                        <?php fields('move_point', $id); ?><input type="hidden" name="point_id" value="<?= $pointId ?>">
                                        <button class="quiet compact" name="direction" value="left" aria-label="<?= h(pointCaption($point) . 'を左へ移動') ?>"<?= $pointId === array_key_first($points) ? ' disabled' : '' ?>>←</button>
                                        <button class="quiet compact" name="direction" value="right" aria-label="<?= h(pointCaption($point) . 'を右へ移動') ?>"<?= $pointId === array_key_last($points) ? ' disabled' : '' ?>>→</button>
                                    </form>
                                    <details class="point-edit"><summary>ラベルを編集</summary>
                                        <form method="post" class="stack">
                                            <?php fields('rename_point', $id); ?><input type="hidden" name="point_id" value="<?= $pointId ?>">
                                            <label>時間ラベル<input name="label" maxlength="80" value="<?= h($point['label']) ?>"></label>
                                            <button class="secondary compact">保存</button>
                                        </form>
                                    </details>
                                </th>
                                <?php endforeach; ?>
                            </tr></thead>
                            <tbody>
                                <?php foreach (LAYERS as $layer => $label): ?>
                                <tr class="lane-<?= $layer ?>">
                                    <th scope="row" class="lane-axis"><span class="lane-dot" aria-hidden="true"></span><?= h($label) ?></th>
                                    <?php foreach ($points as $pointId => $point): ?>
                                    <td><div class="timeline-cell">
                                        <?php foreach ($cells[$layer][$pointId] ?? [] as $item): ?>
                                        <a class="node" href="<?= h(nodeUrl($id, (int) $item['id'])) ?>" title="<?= h($item['title']) ?>"<?= ($selected['id'] ?? null) === $item['id'] ? ' aria-current="true"' : '' ?>>
                                            <span><?= h($item['title']) ?></span>
                                        </a>
                                        <?php endforeach; ?>
                                        <a class="node node-add" href="<?= h(novelUrl($id) . '&point=' . $pointId . '&layer=' . $layer . '#node-editor') ?>"
                                            aria-label="<?= h(pointCaption($point) . 'に' . $label . 'を追加') ?>"
                                            <?= ($slot['point_id'] ?? null) === $pointId && $slot['layer'] === $layer ? 'aria-current="true"' : '' ?>>＋</a>
                                    </div></td>
                                    <?php endforeach; ?>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
    </section>
    <?php
}

function renderNodeEditor(int $id, array $points, array $cells, ?array $selected, ?array $slot, bool $hidden = false): void
{
    ?>
                <section class="panel" id="node-editor" data-tab-panel="editor" aria-labelledby="node-editor-title"<?= $hidden ? ' hidden' : '' ?>>
                    <?php $active = $selected ?? $slot; ?>
                    <div class="actions editor-heading">
                        <h2 id="node-editor-title"><?= !$active ? 'ノードエディタ' : ($selected ? h($selected['title']) : 'ノードを追加') ?></h2>
                        <?php if ($selected): ?>
                            <a class="button secondary compact" data-assist-node="<?= (int) $selected['id'] ?>" href="<?= novelUrl($id) ?>&amp;edit=<?= (int) $selected['id'] ?>&amp;assist=<?= (int) $selected['id'] ?>&amp;chat=1">AI執筆補助</a>
                        <?php endif; ?>
                    </div>
                    <p class="alert small" role="status" data-partial-status hidden></p>
                    <?php if (!$active): ?>
                        <p class="muted">タイムラインのノードを選択するか、レーンの「＋」でノードを追加してください。</p>
                    <?php else: ?>
                        <p class="muted small"><?= h(LAYERS[$active['layer']]) ?> ・ <?= h(pointCaption($points[$active['point_id']])) ?></p>
                        <form method="post" class="stack">
                            <?php fields($selected ? 'save_block' : 'add_block', $id, $selected['id'] ?? null); ?>
                            <?php if ($selected): ?>
                                <label>配置先の時点<select name="point_id">
                                    <?php foreach ($points as $pointId => $point): ?>
                                        <option value="<?= $pointId ?>"<?= $selected['point_id'] === $pointId ? ' selected' : '' ?>><?= h(pointCaption($point)) ?></option>
                                    <?php endforeach; ?>
                                </select></label>
                            <?php else: ?>
                                <input type="hidden" name="point_id" value="<?= $slot['point_id'] ?>">
                                <input type="hidden" name="layer" value="<?= h($slot['layer']) ?>">
                            <?php endif; ?>
                            <?php editor($selected['title'] ?? '', $selected['body'] ?? '', $active['layer'] === 'scene'); ?>
                            <div><button><?= $selected ? 'ノードを保存' : 'ノードを追加' ?></button></div>
                        </form>
                        <?php if ($selected): ?>
                            <?php if ($selected['layer'] === 'scene'): ?>
                                <?php $cell = $cells['scene'][$selected['point_id']] ?? []; ?>
                                <div class="actions node-order">
                                    <form method="post"><?php fields('move_up', $id, (int) $selected['id']); ?><button class="secondary compact"<?= $selected['id'] === array_key_first($cell) ? ' disabled' : '' ?>>同じ時点で ↑ 前へ</button></form>
                                    <form method="post"><?php fields('move_down', $id, (int) $selected['id']); ?><button class="secondary compact"<?= $selected['id'] === array_key_last($cell) ? ' disabled' : '' ?>>同じ時点で ↓ 後へ</button></form>
                                </div>
                            <?php endif; ?>
                            <details class="remove"><summary>ノードを削除</summary>
                                <form method="post" class="stack">
                                    <?php fields('delete_block', $id, (int) $selected['id']); ?>
                                    <label class="check"><input type="checkbox" name="confirm" value="1" required> このノードを削除する</label>
                                    <div><button class="danger compact">削除</button></div>
                                </form>
                            </details>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
    <?php
}

function captureFragment(callable $render): string
{
    ob_start();
    try {
        $render();
        return (string) ob_get_clean();
    } catch (Throwable $error) {
        ob_end_clean();
        throw $error;
    }
}

function renderChat(int $id, array $current, array $points, array $cells, array $messages, array $proposals, array $chatTarget, array $draft, string $chatError, ?array $selected = null, ?array $slot = null, bool $hidden = false): void
{
    ?>
        <aside class="panel chat" id="chat" data-tab-panel="chat" aria-labelledby="chat-title"<?= $hidden ? ' hidden' : '' ?>>
            <div class="chat-header">
                <div class="eyebrow">✦ WRITING PARTNER</div>
                <h2 id="chat-title">AI チャット</h2>
                <span class="badge"><?= $current['auto_apply'] ? '自動反映モード' : '確認して反映' ?></span>
            </div>
            <p class="alert small" role="status" data-partial-status hidden></p>
            <div class="chat-log" tabindex="0" aria-label="会話履歴">
                <?php if (!$messages): ?>
                    <p class="empty">物語について相談してみましょう。AIの提案はここに表示されます。</p>
                <?php endif; ?>
                <?php foreach ($messages as $message): ?>
                    <div class="message <?= $message['role'] === 'user' ? 'author' : 'assistant' ?>">
                        <b><?= $message['role'] === 'user' ? 'あなた' : '✦ 執筆アシスタント' ?></b>
                        <div class="flow-text"><?= h($message['content']) ?></div>
                        <?php foreach ($proposals[$message['id']] ?? [] as $proposal): ?>
                        <details class="proposal"<?= $proposal['applied_at'] === null ? ' open' : '' ?>>
                            <summary><?= h(LAYERS[$proposal['layer']]) ?> · <?= h($proposal['title']) ?>
                                <?= $proposal['applied_at'] === null ? '' : '（反映済み）' ?></summary>
                            <?php
                            $proposalPoint = $proposal['display_point'];
                            if ($proposalPoint === null && $proposal['block_id'] === null) {
                                $proposalPoint = $proposal['layer'] === 'scene' ? array_key_last($points) : array_key_first($points);
                            }
                            ?>
                            <?php if (isset($points[$proposalPoint])): ?><p class="muted small"><?= h(pointCaption($points[$proposalPoint])) ?></p><?php endif; ?>
                            <div class="flow-text"><?= h($proposal['body']) ?></div>
                            <?php if ($proposal['applied_at'] === null): ?>
                            <form method="post">
                                <?php fields('apply', $id); ?><input type="hidden" name="proposal_id" value="<?= $proposal['id'] ?>"><?php targetFields($chatTarget, $selected, $slot); ?>
                                <button class="compact"><?= $proposal['block_id'] === null ? '新規項目として反映' : '既存項目に反映' ?></button>
                            </form>
                            <details class="edit-proposal"><summary>編集して反映</summary>
                                <form method="post" class="stack">
                                    <?php fields('apply', $id); ?><input type="hidden" name="proposal_id" value="<?= $proposal['id'] ?>"><?php targetFields($chatTarget, $selected, $slot); ?>
                                    <?php editor($proposal['title'], $proposal['body'], $proposal['layer'] === 'scene'); ?>
                                    <div><button class="compact">編集内容で反映</button></div>
                                </form>
                            </details>
                            <?php endif; ?>
                        </details>
                        <?php endforeach; ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <form method="post" class="stack composer">
                <?php fields('chat', $id); ?>
                <?php editorStateFields($selected, $slot); ?>
                <?php if ($chatError): ?><p class="alert error" role="alert"><?= h($chatError) ?></p><?php endif; ?>
                <label>対象ノード（任意）
                    <select name="target" data-chat-target>
                        <option value="">指定なし（自由に相談）</option>
                        <option value="new"<?= $chatTarget['mode'] === 'new' ? ' selected' : '' ?>>＋ 新規ノードを作成</option>
                        <?php foreach (LAYERS as $layerKey => $layerLabel): ?>
                            <?php
                            $layerNodes = [];
                            foreach ($points as $pointId => $point) {
                                foreach ($cells[$layerKey][$pointId] ?? [] as $item) {
                                    $layerNodes[] = [$item, $point];
                                }
                            }
                            if (!$layerNodes) {
                                continue;
                            }
                            ?>
                            <optgroup label="<?= h($layerLabel) ?>">
                                <?php foreach ($layerNodes as [$item, $point]): ?>
                                    <option value="<?= $item['id'] ?>"<?= $chatTarget['mode'] === 'block' && $chatTarget['id'] === $item['id'] ? ' selected' : '' ?>><?= h($item['title']) ?>（<?= h(pointCaption($point)) ?>）</option>
                                <?php endforeach; ?>
                            </optgroup>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="chat-new-target" data-chat-new-target>
                    <label>レーン<select name="new_layer">
                        <option value="">AIに任せる</option>
                        <?php foreach (LAYERS as $layerKey => $layerLabel): ?>
                            <option value="<?= $layerKey ?>"<?= ($chatTarget['layer'] ?? null) === $layerKey ? ' selected' : '' ?>><?= h($layerLabel) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>配置先の時点<select name="new_point">
                        <option value="">AIに任せる</option>
                        <?php foreach ($points as $pointId => $point): ?>
                            <option value="<?= $pointId ?>"<?= ($chatTarget['point_id'] ?? null) === $pointId ? ' selected' : '' ?>><?= h(pointCaption($point)) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <?php
                $placeholder = match ($chatTarget['mode']) {
                    'block' => '例: 五感を使った描写に推敲して',
                    'new' => '例: この時点で起きる出来事を書いて',
                    default => '例: この世界の魔法にはどんな制限がある？',
                };
                ?>
                <label>メッセージ<textarea name="message" rows="3" maxlength="6000" placeholder="<?= h($placeholder) ?>" required><?= "\n" . h($draft[0] === $id ? $draft[1] : '') ?></textarea></label>
                <button>送信する →</button>
            </form>
        </aside>
    <?php
}

if (!defined('STORYTELLER_VIEW_FUNCTIONS_ONLY')):
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= $current ? h($current['title']) . ' · ' : '' ?>Storyteller</title>
    <?php $assetVersion = $production ? h($release) : (string) @filemtime(dirname(__DIR__) . '/public/style.css'); ?>
    <link rel="stylesheet" href="<?= $production ? '?asset=style.css&amp;v=' . $assetVersion : 'style.css?v=' . $assetVersion ?>">
    <script src="<?= $production ? '?asset=app.js&amp;v=' . h($release) : 'app.js?v=' . (string) @filemtime(dirname(__DIR__) . '/public/app.js') ?>" defer></script>
</head>
<body>
<header class="site-header">
    <a href="./" class="brand"><span class="brand-mark" aria-hidden="true">✦</span><span>Storyteller<small>WRITING STUDIO</small></span></a>
    <?php if ($userId): ?>
    <nav class="account" aria-label="アカウント">
        <a class="button secondary" href="?settings=1"<?= $showSettings ? ' aria-current="page"' : '' ?>>設定</a>
        <form method="post"><?php fields('logout'); ?><button class="quiet">ログアウト</button></form>
    </nav>
    <?php endif; ?>
</header>
<?php if (!$userId): ?>
    <main class="login-shell">
        <section class="panel login">
            <p class="eyebrow">PRIVATE WRITING STUDIO</p>
            <h1>物語を書きはじめよう。</h1>
            <p class="muted">世界の輪郭から、一行目の描写まで。</p>
            <?php if ($error): ?><p class="alert error" role="alert"><?= h($error) ?></p><?php endif; ?>
            <form method="post" class="stack">
                <?php fields('login'); ?>
                <label>ユーザー名<input name="username" autocomplete="username" maxlength="64" required></label>
                <label>パスワード<input type="password" name="password" autocomplete="current-password" maxlength="72" required></label>
                <button>ログイン</button>
            </form>
        </section>
    </main>
<?php else: $editingTimeline = $current && !$view && !$showSettings; ?>
<main class="layout<?= $editingTimeline ? ' timeline-layout' : '' ?>">
    <aside class="library" aria-label="小説一覧">
        <p class="eyebrow">LIBRARY</p>
        <h2>小説一覧 <span class="count"><?= count($novels) ?></span></h2>
        <nav class="novels" aria-label="プロジェクト">
            <?php foreach ($novels as $entry): ?>
                <a href="<?= novelUrl((int) $entry['id']) ?>"<?= $current && !$showSettings && $entry['id'] === $current['id'] ? ' aria-current="page"' : '' ?>>
                    <span aria-hidden="true">◇</span> <?= h($entry['title']) ?>
                </a>
            <?php endforeach; ?>
        </nav>
        <details class="create"<?= $novels ? '' : ' open' ?>>
            <summary>＋ 新しい小説</summary>
            <form method="post" class="stack">
                <?php fields('create_novel'); ?>
                <label>小説名<input name="title" maxlength="100" placeholder="はじまりの題名" required></label>
                <button>作成する</button>
            </form>
        </details>
        <?php if ($editingTimeline): ?>
        <nav class="outline" aria-label="編集箇所">
            <p class="eyebrow">WORKSPACE</p>
            <a href="#timeline"><span>→</span>タイムライン</a>
            <a data-open-chat href="<?= h(workspaceUrl((int) $id, $selected['id'] ?? null, $slot, $chatTarget, true)) ?>"><span>✦</span>AI チャット</a>
        </nav>
        <?php endif; ?>
    </aside>
    <div class="workspace">
        <div class="workspace-main">
            <?php if ($error): ?><p class="alert error" role="alert"><?= h($error) ?></p><?php endif; ?>
            <?php if ($notice): ?><p class="alert" role="status"><?= h($notice) ?></p><?php endif; ?>
            <?php if ($showSettings): ?>
                <p class="eyebrow">STUDIO SETTINGS</p>
                <h1>設定</h1>
                <section class="panel" id="app-update">
                    <h2>アプリのアップデート</h2>
                    <?php if (!$production): ?>
                        <p class="muted">ワンクリック更新はさくらサーバー上の本番環境で利用できます。</p>
                    <?php else: ?>
                        <p class="muted">現在のバージョン: <code><?= h(substr($release, 0, 12)) ?></code></p>
                        <?php if ($updateError !== ''): ?>
                            <p role="status"><?= h($updateError) ?></p>
                        <?php elseif ($latest === $release): ?>
                            <p role="status">最新バージョンです。</p>
                        <?php elseif ($latest !== null): ?>
                            <p>新しいバージョン: <a href="https://github.com/<?= UPDATE_REPO ?>/commit/<?= h($latest) ?>"><code><?= h(substr($latest, 0, 12)) ?></code> を確認</a></p>
                            <?php if (!class_exists(ZipArchive::class)): ?>
                                <p role="status">更新にはサーバーでPHPのzip拡張を有効にする必要があります。</p>
                            <?php endif; ?>
                        <?php endif; ?>
                        <div class="actions">
                            <a class="button secondary" href="?settings=1&amp;check_update=1#app-update">最新情報を確認</a>
                            <?php if ($latest !== null && $latest !== $release && class_exists(ZipArchive::class)): ?>
                            <form method="post">
                                <?php fields('apply_update'); ?>
                                <input type="hidden" name="update_commit" value="<?= h($latest) ?>">
                                <button>最新バージョンに更新</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>
                <section class="panel settings">
                    <h2>APIキーとモデル</h2>
                    <p class="muted">チャットで送信した依頼と、該当する小説の設定・描写・直近の会話がOpenRouterへ送信されます。</p>
                    <form method="post" class="stack">
                        <?php fields('settings'); ?>
                        <label>APIキー <span class="badge"><?= $settings['api_key'] !== '' ? '登録済み' : '未登録' ?></span>
                            <input type="password" name="api_key" maxlength="300" autocomplete="new-password" placeholder="<?= $settings['api_key'] !== '' ? '空欄のままなら変更しません' : 'sk-or-v1-…' ?>">
                        </label>
                        <?php if ($settings['api_key'] !== ''): ?>
                        <label class="check"><input type="checkbox" name="remove_key" value="1"> 空欄で保存するときに登録済みのキーを削除</label>
                        <?php endif; ?>
                        <fieldset class="stack model-picker" data-model-picker>
                            <legend>モデル選択</legend>
                            <?php if ($catalog['stale']): ?>
                                <p class="alert error" role="status"><?= $catalog['models'] ? 'モデル一覧を更新できないため、前回取得した一覧を表示しています。' : 'モデル一覧を取得できませんでした。保存済みのモデルはそのまま使えます。' ?></p>
                            <?php endif; ?>
                            <div class="model-filters" data-model-filters hidden>
                                <label>フリーワード検索<input type="search" data-model-search placeholder="モデル名・ID・提供元"></label>
                                <label>並べ替え<select data-model-sort>
                                    <option value="provider">提供元（A–Z）</option>
                                    <option value="input">入力単価が安い順</option>
                                    <option value="output">出力単価が安い順</option>
                                </select></label>
                                <p class="muted small" data-model-count role="status"></p>
                            </div>
                            <?php modelSelect($catalog['models'], 'model', $settings['model'], '使うモデル'); ?>
                            <?php modelSelect($catalog['models'], 'fallback', $settings['fallback'], 'フォールバックモデル（任意）', true); ?>
                            <p class="muted small">単価は100万トークンあたりの米ドルです（— は変動または不明）。提供元はモデルIDの先頭部分です。通信障害や混雑時などに代替モデルを1回試します。</p>
                        </fieldset>
                        <div><button>設定を保存</button></div>
                    </form>
                </section>
                <section class="panel" id="password-settings">
                    <h2>パスワード変更</h2>
                    <p class="muted">新しいパスワードは8〜72バイトで入力してください。確認のため2回入力します。</p>
                    <form method="post" class="stack">
                        <?php fields('change_password'); ?>
                        <label>現在のパスワード<input type="password" name="current_password" autocomplete="current-password" maxlength="72" required></label>
                        <label>新しいパスワード<input type="password" name="new_password" autocomplete="new-password" maxlength="72" required></label>
                        <label>新しいパスワード（確認）<input type="password" name="new_password_confirm" autocomplete="new-password" maxlength="72" required></label>
                        <div><button>パスワードを変更</button></div>
                    </form>
                </section>
                <section class="panel">
                    <h2>利用履歴 <span class="muted small">最新25件・UTC</span></h2>
                    <?php if (!$usage): ?>
                        <p class="muted">まだ利用履歴はありません。</p>
                    <?php else: ?>
                        <div class="table-wrap"><table>
                            <thead><tr><th>日時</th><th>指定モデル</th><th>実モデル</th><th>入力 / 出力</th><th>費用 (USD)</th></tr></thead>
                            <tbody><?php foreach ($usage as $row): ?><tr>
                                <td><?= h($row['used_at']) ?></td>
                                <td><?= h($row['requested_model']) ?></td>
                                <td><?= h($row['actual_model']) ?></td>
                                <td><?= h($row['prompt_tokens'] ?? '–') ?> / <?= h($row['completion_tokens'] ?? '–') ?></td>
                                <td><?= $row['cost'] === null ? '–' : h((string) $row['cost']) ?></td>
                            </tr><?php endforeach; ?></tbody>
                        </table></div>
                    <?php endif; ?>
                </section>
            <?php elseif (!$current): ?>
                <section class="panel welcome">
                    <p class="eyebrow">A STORY STARTS HERE</p>
                    <h1>あなただけの物語を、ここから。</h1>
                    <p class="muted">小説一覧で新しい小説を作成し、世界設定から少しずつ組み立てましょう。</p>
                </section>
            <?php elseif ($view): ?>
                <p class="eyebrow">MANUSCRIPT</p>
                <h1><?= h($current['title']) ?></h1>
                <div class="actions">
                    <a class="button secondary" href="<?= novelUrl($id) ?>">編集に戻る</a>
                    <a class="button" href="<?= novelUrl($id) ?>&amp;export=1">TXTで書き出す</a>
                </div>
                <article class="panel manuscript"><?= $manuscript === '' ? 'タイムラインの描写を保存すると、ここに本文が表示されます。' : h($manuscript) ?></article>
            <?php else: ?>
                <div class="workspace-heading">
                    <p class="eyebrow">THE STORY WORKSPACE</p>
                    <h1><?= h($current['title']) ?></h1>
                    <p class="muted">世界から描写へ。層を重ねてひとつの物語に。</p>
                    <div class="actions">
                        <a class="button" href="<?= novelUrl($id) ?>&amp;manuscript=1">本文プレビュー</a>
                        <a class="button secondary" href="<?= novelUrl($id) ?>&amp;export=1">TXT書き出し</a>
                        <a class="button secondary" data-open-chat href="<?= h(workspaceUrl((int) $id, $selected['id'] ?? null, $slot, $chatTarget, true)) ?>">✦ AIチャット</a>
                    </div>
                    <details class="project-settings">
                        <summary>小説の設定</summary>
                        <form method="post" class="stack">
                            <?php fields('novel_settings', $id); ?>
                            <label>小説名<input name="title" maxlength="100" value="<?= h($current['title']) ?>" required></label>
                            <label class="check"><input type="checkbox" name="auto_apply" value="1"<?= $current['auto_apply'] ? ' checked' : '' ?>> AIの提案を自動で反映する</label>
                            <p class="muted small">初期設定では確認してから反映します。自動反映を有効にすると、この小説の項目や本文をAIが更新できます。</p>
                            <div><button class="secondary">保存</button></div>
                        </form>
                        <details class="remove">
                            <summary>小説を削除</summary>
                            <form method="post" class="stack">
                                <?php fields('delete_novel', $id); ?>
                                <label class="check"><input type="checkbox" name="confirm" value="1" required> この小説の設定・本文・チャット履歴を完全に削除する</label>
                                <div><button class="danger">完全に削除</button></div>
                            </form>
                        </details>
                    </details>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($editingTimeline): ?>
    <?php renderTimeline((int) $id, $points, $cells, $selected, $slot); ?>
    <dialog id="workspace-modal" data-active-tab="<?= h($activeTab) ?>"<?= $modalOpen ? ' open' : '' ?> aria-labelledby="modal-title">
        <div class="modal-head">
            <div class="modal-tabs" role="tablist">
                <span id="modal-title" hidden>ノード編集とAIチャット</span>
                <a role="tab" class="modal-tab" data-modal-tab="editor" aria-selected="<?= $activeTab === 'editor' ? 'true' : 'false' ?>" href="<?= h(workspaceUrl((int) $id, $selected['id'] ?? null, $slot, $chatTarget, false)) ?>">ノード編集</a>
                <a role="tab" class="modal-tab" data-modal-tab="chat" aria-selected="<?= $activeTab === 'chat' ? 'true' : 'false' ?>" href="<?= h(workspaceUrl((int) $id, $selected['id'] ?? null, $slot, $chatTarget, true)) ?>">AIチャット</a>
            </div>
            <a class="modal-close quiet compact" data-modal-close href="<?= novelUrl((int) $id) ?>" aria-label="閉じる">×</a>
        </div>
        <div class="modal-body">
            <?php renderNodeEditor((int) $id, $points, $cells, $selected, $slot, $activeTab !== 'editor'); ?>
            <?php renderChat((int) $id, $current, $points, $cells, $messages, $proposals, $chatTarget, $draft, $chatError, $selected, $slot, $activeTab !== 'chat'); ?>
        </div>
    </dialog>
    <?php endif; ?>
</main>
<?php endif; ?>
</body>
</html>
<?php endif; ?>
