<?php

declare(strict_types=1);

const UPDATE_REPO = 'towakey/storyteller';
const UPDATE_REQUIRED = [
    'app/store.php', 'app/ai.php', 'app/update.php', 'app/view.php', 'app/web.php',
    'bin/storyteller.php', 'public/style.css', 'public/app.js',
];

function validRelease(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[0-9a-f]{40}\z/', $value) === 1;
}

function githubDownload(string $url, int $maxBytes, int $timeout): string
{
    $body = '';
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_USERAGENT => 'Storyteller-Updater',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, $maxBytes): int {
            if (strlen($body) + strlen($chunk) > $maxBytes) {
                return 0;
            }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    if (curl_exec($curl) === false || curl_getinfo($curl, CURLINFO_RESPONSE_CODE) !== 200 || $body === '') {
        throw new UserError('GitHubから取得できませんでした。時間を置いて再度お試しください。');
    }
    return $body;
}

function latestCommit(?callable $download = null): string
{
    $response = json_decode(($download ?? 'githubDownload')(
        'https://api.github.com/repos/' . UPDATE_REPO . '/git/ref/heads/main', 65536, 8
    ), true);
    $sha = $response['object']['sha'] ?? null;
    if (($response['ref'] ?? null) !== 'refs/heads/main' || ($response['object']['type'] ?? null) !== 'commit' || !validRelease($sha)) {
        throw new UserError('GitHubの最新コミットを確認できませんでした。');
    }
    return $sha;
}

function withUpdateLock(string $root, callable $work): mixed
{
    $lock = @fopen($root . '/storage/update.lock', 'c');
    if ($lock === false) {
        throw new UserError('更新用のファイルを開けません。サーバーの書き込み権限を確認してください。');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new UserError('別の更新が実行中です。完了後に再度お試しください。');
        }
        return $work();
    } finally {
        fclose($lock);
    }
}

function validateReleaseFiles(string $directory): void
{
    foreach (UPDATE_REQUIRED as $relative) {
        $path = $directory . '/' . $relative;
        if (!is_file($path) || is_link($path) || !filesize($path)) {
            throw new UserError('更新に必要なファイルが不足しています。');
        }
    }
}

function publishRelease(string $root, string $stage, string $sha): void
{
    if (!validRelease($sha)) {
        throw new UserError('配備バージョンの形式が正しくありません。');
    }
    validateReleaseFiles($stage);
    $releasePath = $root . '/releases/' . $sha;
    if (is_dir($releasePath)) {
        validateReleaseFiles($releasePath);
    } elseif (!@rename($stage, $releasePath)) {
        throw new UserError('更新ファイルを配置できませんでした。');
    }
    $pointer = @tempnam($root . '/storage', '.deployed-');
    try {
        if ($pointer === false || realpath(dirname($pointer)) !== realpath($root . '/storage')
            || @file_put_contents($pointer, $sha . "\n") !== 41
            || !@rename($pointer, $root . '/storage/deployed-commit.txt')) {
            throw new UserError('稼働バージョンを切り替えられませんでした。');
        }
    } finally {
        if ($pointer !== false && is_file($pointer)) {
            @unlink($pointer);
        }
    }
}

function unpackRelease(string $archive, string $stage, string $sha): void
{
    $zip = new ZipArchive();
    if ($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
        throw new UserError('GitHubの更新アーカイブを読み込めませんでした。');
    }
    $seen = [];
    $remaining = 8 * 1024 * 1024;
    try {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            if (!$stat || !preg_match('~\Astoryteller-' . $sha . '/(app/(?:[a-z0-9_-]+/)*[a-z0-9_-]+\.php|bin/storyteller\.php|public/(?:style\.css|app\.js))\z~', $stat['name'], $match)) {
                continue;
            }
            $relative = $match[1];
            $size = $stat['size'];
            if (isset($seen[$relative]) || $size <= 0 || $size > min($remaining, 2 * 1024 * 1024)) {
                throw new UserError('更新アーカイブの構成またはサイズが正しくありません。');
            }
            $zip->getExternalAttributesIndex($index, $system, $attributes);
            if ($system === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                throw new UserError('更新アーカイブにリンクが含まれています。');
            }
            $data = $zip->getFromIndex($index, $size);
            if ($data === false || strlen($data) !== $size) {
                throw new UserError('更新ファイルを読み込めませんでした。');
            }
            if (str_ends_with($relative, '.php')) {
                try {
                    if (!str_starts_with($data, '<?php')) {
                        throw new ParseError();
                    }
                    token_get_all($data, TOKEN_PARSE);
                } catch (ParseError) {
                    throw new UserError('更新アーカイブに不正なPHPファイルが含まれています。');
                }
            }
            $destination = $stage . '/' . $relative;
            $directory = dirname($destination);
            if ((!is_dir($directory) && !@mkdir($directory, 0700, true)) || @file_put_contents($destination, $data) !== $size) {
                throw new UserError('更新ファイルを一時保存できませんでした。');
            }
            $seen[$relative] = true;
            $remaining -= $size;
        }
    } finally {
        $zip->close();
    }
}

function applyUpdate(string $root, mixed $requested, ?callable $download = null): string
{
    if (!class_exists(ZipArchive::class)) {
        throw new UserError('ワンクリック更新にはPHPのzip拡張が必要です。');
    }
    if (!validRelease($requested)) {
        throw new UserError('設定ページから最新コミットを確認してください。');
    }
    return withUpdateLock($root, static function () use ($root, $requested, $download): string {
        $latest = latestCommit($download);
        if ($requested !== $latest) {
            throw new UserError('最新コミットが変わりました。設定ページで確認してから再度実行してください。');
        }
        $current = trim((string) @file_get_contents($root . '/storage/deployed-commit.txt'));
        if ($current === $latest) {
            return $latest;
        }
        $stage = $root . '/releases/.update-' . bin2hex(random_bytes(8));
        if (!@mkdir($stage, 0700)) {
            throw new UserError('更新用のフォルダを作成できませんでした。');
        }
        $archive = $stage . '/source.zip';
        try {
            $body = ($download ?? 'githubDownload')('https://codeload.github.com/' . UPDATE_REPO . '/zip/' . $latest, 8 * 1024 * 1024, 25);
            if (@file_put_contents($archive, $body) !== strlen($body)) {
                throw new UserError('更新アーカイブを一時保存できませんでした。');
            }
            unpackRelease($archive, $stage, $latest);
            if (!@unlink($archive)) {
                throw new UserError('更新アーカイブの一時ファイルを消去できませんでした。');
            }
            publishRelease($root, $stage, $latest);
            return $latest;
        } finally {
            if (is_dir($stage)) {
                $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($entries as $entry) {
                    $entry->isDir() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
                }
                @rmdir($stage);
            }
        }
    });
}
