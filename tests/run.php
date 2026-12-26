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

[$outbound, $context] = chatContext($db, novel($db, 1, $id), '次の描写を提案して', 0);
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
check(parseChat('ただの返答', $context, 0) === ['ただの返答', []], 'plain-text reply should not produce changes');
check(parseChat($result['choices'][0]['message']['content'], $context, $sceneId)[1] === [], 'targeted request can mutate outside target');
$parsed = parseChat($result['choices'][0]['message']['content'], $context, 0);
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
