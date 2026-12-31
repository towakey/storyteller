<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/store.php';
require dirname(__DIR__) . '/app/ai.php';

function check(bool $passed, string $context): void
{
    if (!$passed) {
        throw new RuntimeException($context);
    }
}

function rejects(callable $work, string $context): void
{
    try {
        $work();
    } catch (UserError) {
        return;
    }
    throw new RuntimeException($context);
}

$db = database(':memory:');
$password = ' admin-password ';
query($db, 'INSERT INTO users (username, password_hash) VALUES (?, ?), (?, ?)',
    ['admin', password_hash($password, PASSWORD_DEFAULT), 'other', password_hash('another-password', PASSWORD_DEFAULT)]);
check(login($db, 'ADMIN', $password, '127.0.0.1', 100) === 1, 'login rejected valid credentials');
for ($attempt = 0; $attempt < 10; $attempt++) {
    rejects(fn () => login($db, 'admin', 'bad', '127.0.0.1', 101), 'invalid password accepted');
}
rejects(fn () => login($db, 'admin', $password, '127.0.0.1', 102), 'login rate limit not enforced');
check(login($db, 'admin', $password, '127.0.0.1', 401) === 1, 'rate limit never resets');
echo "PASS: authentication and rate limiting\n";

$newPassword = ' replacement-password ';
changePassword($db, 2, 'another-password', $newPassword, $newPassword);
check(login($db, 'other', $newPassword, '10.0.0.1', 500) === 2, 'login rejected the changed password');
rejects(fn () => login($db, 'other', 'another-password', '10.0.0.2', 500), 'old password still accepted after change');
validatePassword(str_repeat('a', 8));
validatePassword(str_repeat('a', 72));
rejects(fn () => changePassword($db, 2, 'wrong-password', 'valid-new-password', 'valid-new-password'), 'wrong current password accepted');
rejects(fn () => changePassword($db, 2, $newPassword, 'short', 'short'), 'password under 8 bytes accepted');
rejects(fn () => changePassword($db, 2, $newPassword, 'valid-new-password', 'different-new-password'), 'mismatched password confirmation accepted');
rejects(fn () => changePassword($db, 2, $newPassword, "nul\0password", "nul\0password"), 'password containing NUL accepted');
rejects(fn () => changePassword($db, 2, $newPassword, str_repeat('a', 73), str_repeat('a', 73)), 'password over 72 bytes accepted');
check(login($db, 'other', $newPassword, '10.0.0.1', 501) === 2, 'rejected password changes modified credentials');
echo "PASS: password change validation and credential rotation\n";

$id = createNovel($db, 1, '小説A');
$other = createNovel($db, 2, '小説B');
rejects(fn () => novel($db, 1, $other), 'novel accessible by other owner');
$world = query($db, "SELECT * FROM blocks WHERE layer = 'world' AND novel_id = ?", [$id])->fetch();
check((bool) $world, 'world layer missing');
addBlock($db, $id, 'scene', '見出し', '朝になった。');
addBlock($db, $id, 'scene', '別の見出し', '雨が降った。');
$sceneId = (int) $db->lastInsertId();
addBlock($db, $other, 'scene', '他の小説の描写', '別の小説。');
$outsideId = (int) $db->lastInsertId();
moveScene($db, $id, $sceneId, true);
check(manuscript($db, $id) === "雨が降った。\n\n朝になった。", 'manuscript is not ordered or includes headings');
rejects(fn () => moveScene($db, $other, $sceneId, true), 'cross-novel scene moved');
echo "PASS: novels, ownership, timeline ordering and manuscript composition\n";

$key = random_bytes(32);
$wrapped = sealKey('sk-or-v1-dummy', $key, 1);
check($wrapped !== 'sk-or-v1-dummy' && openKey($wrapped, $key, 1) === 'sk-or-v1-dummy', 'key encryption round trip failed');
check(sealKey('sk-or-v1-dummy', $key, 1) !== $wrapped, 'fresh key encryption must use a fresh IV');
rejects(fn () => openKey($wrapped, $key, 2), 'cross-user encrypted key accepted');
echo "PASS: OpenRouter key encryption and user binding\n";

[$outbound, $context, $contextPoints] = chatContext($db, novel($db, 1, $id), '次の描写を提案して', ['mode' => 'none']);
check(!str_contains(json_encode($outbound, JSON_UNESCAPED_UNICODE), '別の小説。'), 'cross-novel context sent');
$generated = [
    'reply' => '提案があります。',
    'proposals' => [
        ['layer' => 'world', 'block_id' => $world['id'], 'title' => '世界', 'body' => '魔法がある。'],
        ['layer' => 'scene', 'block_id' => null, 'title' => '夜', 'body' => '夜になった。'],
        ['layer' => 'scene', 'block_id' => -1, 'title' => '無効', 'body' => '無効'],
        ['layer' => 'character', 'block_id' => $sceneId, 'title' => '分類不一致', 'body' => '無効'],
        ['layer' => 'scene', 'block_id' => $outsideId, 'title' => '別の小説', 'body' => '無効'],
    ],
];
$payloads = [];
$providerResult = ['model' => 'provider/actual', 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4, 'cost' => .001],
    'choices' => [['message' => ['content' => "```json\n" . json_encode($generated, JSON_UNESCAPED_UNICODE) . "\n```"]]]];
[$candidate, $result] = completeChat($outbound, 'provider/primary', 'provider/backup', 'dummy',
    static function (array $payload) use (&$payloads, $providerResult): array {
        $payloads[] = $payload['model'];
        return $payload['model'] === 'provider/primary' ? [429, null] : [200, $providerResult];
    });
check($payloads === ['provider/primary', 'provider/backup'] && $candidate === 'provider/backup', 'eligible failure did not trigger fallback');
$noFallback = 0;
$rejectRequest = static function () use (&$noFallback): array {
    $noFallback++;
    return [401, null];
};
rejects(fn () => completeChat($outbound, 'provider/primary', 'provider/backup', 'dummy', $rejectRequest), 'authentication errors must fail');
check($noFallback === 1, 'authentication error incorrectly triggers fallback');
check(parseChat('ただの返答', $context, ['mode' => 'none'], $contextPoints) === ['ただの返答', []], 'plain-text reply should not produce changes');
check(count(parseChat($result['choices'][0]['message']['content'], $context, ['mode' => 'block', 'id' => $sceneId], $contextPoints)[1]) === 2, 'block-targeted request must still allow related proposals');
$parsed = parseChat($result['choices'][0]['message']['content'], $context, ['mode' => 'none'], $contextPoints);
check(count($parsed[1]) === 2, 'proposal validation discarded valid proposals or accepted invalid ones');
saveChat($db, 1, $id, '次の描写を提案して', $parsed, 'provider/primary', $candidate, $result);
check(manuscript($db, $id) === "雨が降った。\n\n朝になった。", 'manual mode unexpectedly changed manuscript');
$ids = query($db, 'SELECT id FROM proposals ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
rejects(fn () => atomic($db, fn () => applyProposal($db, $other, (int) $ids[1])), 'cross-novel proposal applied');
atomic($db, fn () => applyProposal($db, $id, (int) $ids[1], ['夜のシーン', '星が輝いた。']));
check(manuscript($db, $id) === "雨が降った。\n\n朝になった。\n\n星が輝いた。", 'proposal edits not applied');
rejects(fn () => atomic($db, fn () => applyProposal($db, $id, (int) $ids[1])), 'proposal applied twice');
query($db, 'UPDATE blocks SET body = ? WHERE id = ?', ['作者が手で変更。', $world['id']]);
rejects(fn () => atomic($db, fn () => applyProposal($db, $id, (int) $ids[0])), 'proposal overwrote newer author edits');
query($db, 'UPDATE novels SET auto_apply = 1 WHERE id = ?', [$id]);
saveChat($db, 1, $id, '新しい描写を追加して', $parsed, 'provider/primary', $candidate, $result);
check(str_ends_with(manuscript($db, $id), "\n\n夜になった。"), 'automatic mode did not apply valid change');
check(block($db, $id, (int) $world['id'])['body'] === '作者が手で変更。', 'automatic mode overwrote newer author edits');
$usage = query($db, 'SELECT * FROM llm_usage WHERE user_id = ? ORDER BY id DESC LIMIT 1', [1])->fetch();
check($usage['actual_model'] === 'provider/actual' && $usage['completion_tokens'] === 4 && $usage['cost'] === .001, 'actual usage missing');
echo "PASS: chat transport fallback, proposal isolation, review, stale edit protection, auto-apply and usage\n";

$firstPoint = array_key_first($contextPoints);
$laterPoint = addPoint($db, $id, '3年後');
$foreignPoint = array_key_first(timelinePoints($db, $other));
rejects(fn () => addBlock($db, $id, 'world', '外部', '', $foreignPoint), 'cross-novel point used to add a block');
rejects(fn () => movePoint($db, $id, $foreignPoint, true), 'cross-novel point moved');
addBlock($db, $id, 'scene', '続き', 'あれから3年。', $laterPoint);
addBlock($db, $id, 'character', '後年の人物像', '作家になった。', $laterPoint);
check(str_ends_with(manuscript($db, $id), 'あれから3年。'), 'manuscript does not append later time points');
movePoint($db, $id, $laterPoint, true);
check(str_starts_with(manuscript($db, $id), "あれから3年。\n\n雨が降った。"), 'moving a point must reorder the manuscript');
check(timelinePoints($db, $id)[$laterPoint]['label'] === '3年後', 'moving a point must preserve its label');
rejects(fn () => saveBlock($db, $id, $sceneId, $foreignPoint, '描写', '変更'), 'cross-novel point used to move a block');
saveBlock($db, $id, $sceneId, $laterPoint, '雨', 'また雨が降った。');
check(str_starts_with(manuscript($db, $id), "あれから3年。\n\nまた雨が降った。"), 'moved scene was not appended inside its destination');

[$outbound, $context, $contextPoints] = chatContext($db, novel($db, 1, $id), '時点を指定して設定を追加', ['mode' => 'none']);
check(array_key_first($contextPoints) === $laterPoint && array_key_last($contextPoints) === $firstPoint, 'AI context points are not chronological');
$placement = parseChat(json_encode(['reply' => '世界設定を整理しました', 'proposals' => [
    ['layer' => 'world', 'block_id' => null, 'point_id' => $laterPoint, 'title' => '3年後の世界', 'body' => '季節が変わった。'],
    ['layer' => 'scene', 'block_id' => null, 'point_id' => $foreignPoint, 'title' => '却下', 'body' => '別の小説の時点'],
]], JSON_THROW_ON_ERROR), $context, ['mode' => 'none'], $contextPoints);
check(count($placement[1]) === 1, 'AI proposal did not validate its destination point');
saveChat($db, 1, $id, '時点を指定して設定を追加', $placement, 'provider/primary', $candidate, $result);
check(query($db, "SELECT point_id FROM blocks WHERE title = '3年後の世界'")->fetchColumn() === $laterPoint, 'AI proposal was not applied to its selected lane and point');
$newOnly = parseChat(json_encode(['reply' => 'r', 'proposals' => [
    ['layer' => 'scene', 'block_id' => null, 'title' => '新規シーン', 'body' => '書いた。'],
    ['layer' => 'world', 'block_id' => $world['id'], 'title' => '更新は却下', 'body' => 'ダメ'],
]], JSON_THROW_ON_ERROR), $context, ['mode' => 'new', 'layer' => null, 'point_id' => null], $contextPoints);
check(count($newOnly[1]) === 1 && $newOnly[1][0][1] === null, 'new-node target must reject updates to existing blocks');
$laneOnly = parseChat(json_encode(['reply' => 'r', 'proposals' => [
    ['layer' => 'scene', 'block_id' => null, 'title' => '描写', 'body' => '許可'],
    ['layer' => 'world', 'block_id' => null, 'title' => '世界は却下', 'body' => 'ダメ'],
]], JSON_THROW_ON_ERROR), $context, ['mode' => 'new', 'layer' => 'scene', 'point_id' => null], $contextPoints);
check(count($laneOnly[1]) === 1 && $laneOnly[1][0][0] === 'scene', 'lane constraint must reject other lanes');
$pointOnly = parseChat(json_encode(['reply' => 'r', 'proposals' => [
    ['layer' => 'scene', 'block_id' => null, 'title' => 'A', 'body' => 'a'],
    ['layer' => 'scene', 'block_id' => null, 'point_id' => $laterPoint, 'title' => 'B', 'body' => 'b'],
]], JSON_THROW_ON_ERROR), $context, ['mode' => 'new', 'layer' => null, 'point_id' => $firstPoint], $contextPoints);
check(count($pointOnly[1]) === 1 && $pointOnly[1][0][5] === $firstPoint, 'point constraint must reject other points and default to the target point');
rejects(fn () => chatTargetSpec($db, $id, 'new', null, $foreignPoint), 'cross-novel point accepted as new-node target');
check(chatTargetSpec($db, $id, 'new', 'scene', null) === ['mode' => 'new', 'layer' => 'scene', 'point_id' => null], 'unconstrained new-node target rejected');
check(chatTargetSpec($db, $id, (string) $world['id'], null, null) === ['mode' => 'block', 'id' => (int) $world['id']], 'existing node target rejected');
query($db, 'DELETE FROM novels WHERE id = ?', [$id]);
check(!timelinePoints($db, $id) && !query($db, 'SELECT id FROM blocks WHERE novel_id = ?', [$id])->fetchColumn(), 'novel deletion must cascade to timeline data');
echo "PASS: timeline point ownership, node movement, manuscript chronology and AI placement\n";

$cache = [];
$catalogCalls = 0;
$requestCatalog = static function () use (&$catalogCalls): ?array {
    if ($catalogCalls++ > 0) {
        return null;
    }
    return ['data' => [
        ['id' => 'zed/model:free', 'name' => 'Free', 'pricing' => ['prompt' => '0', 'completion' => '0.000002']],
        ['id' => 'acme/model', 'pricing' => ['prompt' => '-1', 'completion' => 'unknown']],
        ['id' => 'invalid'],
    ]];
};
$catalog = modelCatalog($cache, 100, $requestCatalog);
check(!$catalog['stale'] && array_keys($catalog['models']) === ['acme/model', 'zed/model:free'], 'catalog should sort by provider and skip unusable IDs');
check($catalog['models']['zed/model:free'] === ['name' => 'Free', 'input' => 0.0, 'output' => 2.0], 'catalog prices must use USD per million tokens, including zero');
check($catalog['models']['acme/model'] === ['name' => 'acme/model', 'input' => null, 'output' => null], 'dynamic or invalid prices must not appear as free');
check(modelCatalog($cache, 101, $requestCatalog) === $catalog && $catalogCalls === 1, 'fresh catalog should not be downloaded again');
$stale = modelCatalog($cache, 3700, $requestCatalog);
check($stale['stale'] && $stale['models'] === $catalog['models'], 'catalog outage should preserve previous results');
check(modelCatalog($cache, 3701, $requestCatalog) === $stale && $catalogCalls === 2, 'catalog outage should use a short retry delay');
echo "PASS: model catalog, price conversion and cache on outage\n";

require __DIR__ . '/partial-http.php';
