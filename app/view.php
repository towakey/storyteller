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

$steps = ['world' => '世界の歴史、文化、法則といった物語の土台。',
    'environment' => '舞台となる土地や暮らし、主人公を取り巻く環境。',
    'character' => '人物の背景、目的、関係性と物語での現在地。',
    'scene' => '本文にする描写を上から順番に並べます。連結時に見出しは含まれません。'];
?>
<!doctype html>
<html lang="ja">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title><?= $current ? h($current['title']) . ' · ' : '' ?>Storyteller</title>
    <link rel="stylesheet" href="<?= $production ? '?asset=style.css&amp;v=' . h($release) : 'style.css' ?>">
    <script src="<?= $production ? '?asset=app.js&amp;v=' . h($release) : 'app.js' ?>" defer></script>
</head>
<body>
<header class="site-header">
    <a href="./" class="brand"><span class="brand-mark" aria-hidden="true">✦</span><span>Storyteller<small>WRITING STUDIO</small></span></a>
    <?php if ($userId): ?>
    <nav class="account" aria-label="アカウント">
        <a class="button secondary" href="?settings=1"<?= $showSettings ? ' aria-current="page"' : '' ?>>OpenRouter 設定</a>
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
<?php else: ?>
<main class="layout">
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
        <?php if ($current && !$view): ?>
        <nav class="outline" aria-label="編集箇所">
            <p class="eyebrow">STORY LAYERS</p>
            <?php $step = 0; foreach (LAYERS as $key => $label): ?>
                <a href="#<?= $key ?>"><span>0<?= ++$step ?></span><?= h($label) ?></a>
            <?php endforeach; ?>
            <a href="#chat"><span>✦</span>AI チャット</a>
        </nav>
        <?php endif; ?>
    </aside>
    <div class="workspace<?= $current && !$view ? ' split' : '' ?>">
        <div class="workspace-main">
            <?php if ($error): ?><p class="alert error" role="alert"><?= h($error) ?></p><?php endif; ?>
            <?php if ($notice): ?><p class="alert" role="status"><?= h($notice) ?></p><?php endif; ?>
            <?php if ($showSettings): ?>
                <p class="eyebrow">STUDIO SETTINGS</p>
                <h1>OpenRouter 設定</h1>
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
                <?php $step = 0; foreach (LAYERS as $key => $label): ?>
                <section class="panel layer" id="<?= $key ?>">
                    <div class="layer-header">
                        <span class="index">0<?= ++$step ?></span><div><h2><?= h($label) ?></h2><p class="muted"><?= h($steps[$key]) ?></p></div>
                    </div>
                    <?php if (!$blocks[$key]): ?><p class="empty">まだ項目がありません。下から追加できます。</p><?php endif; ?>
                    <?php foreach ($blocks[$key] as $ordinal => $item): ?>
                    <article class="block" id="block-<?= $item['id'] ?>">
                        <div class="block-heading">
                            <h3><?= $key === 'scene' ? ($ordinal + 1) . '. ' : '' ?><?= h($item['title']) ?></h3>
                            <?php if ($key === 'scene'): ?>
                                <a class="button secondary compact" href="<?= novelUrl($id) ?>&amp;assist=<?= $item['id'] ?>#chat">AI執筆補助</a>
                            <?php endif; ?>
                        </div>
                        <form method="post" class="stack">
                            <?php fields('save_block', $id, (int) $item['id']); editor($item['title'], $item['body'], $key === 'scene'); ?>
                            <div><button class="secondary">保存</button></div>
                        </form>
                        <?php if ($key === 'scene'): ?>
                        <div class="actions move">
                            <form method="post"><?php fields('move_up', $id, (int) $item['id']); ?><button class="quiet compact"<?= $ordinal === 0 ? ' disabled' : '' ?>>↑ 上へ</button></form>
                            <form method="post"><?php fields('move_down', $id, (int) $item['id']); ?><button class="quiet compact"<?= $ordinal === count($blocks[$key]) - 1 ? ' disabled' : '' ?>>↓ 下へ</button></form>
                        </div>
                        <?php endif; ?>
                        <?php if ($key !== 'world'): ?>
                        <details class="remove"><summary>項目を削除</summary>
                            <form method="post" class="stack">
                                <?php fields('delete_block', $id, (int) $item['id']); ?>
                                <label class="check"><input type="checkbox" name="confirm" value="1" required> この項目を削除する</label>
                                <div><button class="danger compact">削除</button></div>
                            </form>
                        </details>
                        <?php endif; ?>
                    </article>
                    <?php endforeach; ?>
                    <?php if ($key !== 'world'): ?>
                    <details class="new-block">
                        <summary>＋ <?= $key === 'scene' ? '描写ブロック' : h($label) ?>を追加</summary>
                        <form method="post" class="stack">
                            <?php fields('add_block', $id); ?><input type="hidden" name="layer" value="<?= $key ?>">
                            <?php editor('', '', $key === 'scene'); ?>
                            <div><button>追加する</button></div>
                        </form>
                    </details>
                    <?php endif; ?>
                </section>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php if ($current && !$view): ?>
        <aside class="panel chat" id="chat" aria-labelledby="chat-title">
            <div class="chat-header">
                <div class="eyebrow">✦ WRITING PARTNER</div>
                <h2 id="chat-title">AI チャット</h2>
                <span class="badge"><?= $current['auto_apply'] ? '自動反映モード' : '確認して反映' ?></span>
            </div>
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
                            <div class="flow-text"><?= h($proposal['body']) ?></div>
                            <?php if ($proposal['applied_at'] === null): ?>
                            <form method="post">
                                <?php fields('apply', $id); ?><input type="hidden" name="proposal_id" value="<?= $proposal['id'] ?>">
                                <button class="compact"><?= $proposal['block_id'] === null ? '新規項目として反映' : '既存項目に反映' ?></button>
                            </form>
                            <details class="edit-proposal"><summary>編集して反映</summary>
                                <form method="post" class="stack">
                                    <?php fields('apply', $id); ?><input type="hidden" name="proposal_id" value="<?= $proposal['id'] ?>">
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
                <?php if ($chatError): ?><p class="alert error" role="alert"><?= h($chatError) ?></p><?php endif; ?>
                <?php if ($target): ?>
                    <input type="hidden" name="target_id" value="<?= $target['id'] ?>">
                    <div class="target">執筆補助: <?= h($target['title']) ?> <a href="<?= novelUrl($id, 'chat') ?>">解除</a></div>
                <?php endif; ?>
                <label>メッセージ<textarea name="message" rows="3" maxlength="6000" placeholder="<?= $target ? '例: 五感を使った描写に推敲して' : '例: この世界の魔法にはどんな制限がある？' ?>" required><?= "\n" . h($draft[0] === $id ? $draft[1] : '') ?></textarea></label>
                <button>送信する →</button>
            </form>
        </aside>
        <?php endif; ?>
    </div>
</main>
<?php endif; ?>
</body>
</html>
