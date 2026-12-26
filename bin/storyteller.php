<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$codeRoot = dirname(__DIR__);
$deployed = basename(dirname($codeRoot)) === 'releases';
$root = $deployed ? dirname($codeRoot, 2) : $codeRoot;
require $codeRoot . '/app/store.php';
require $codeRoot . '/app/update.php';

try {
    $command = $argv[1] ?? '';
    if ($command === 'activate' && $deployed) {
        $sha = $argv[2] ?? '';
        withUpdateLock($root, static function () use ($root, $codeRoot, $sha): void {
            database($root . '/storage/storyteller.sqlite');
            publishRelease($root, $codeRoot, $sha);
        });
        fwrite(STDOUT, "Version activated.\n");
        exit;
    }
    if (!in_array($command, ['init', 'create-admin'], true)) {
        fwrite(STDERR, "Usage: php bin/storyteller.php init | create-admin USERNAME < password-from-stdin\n");
        exit(1);
    }
    $db = database($root . '/storage/storyteller.sqlite');
    if ($command === 'init') {
        fwrite(STDOUT, "Database ready.\n");
        exit;
    }
    $username = $argv[2] ?? '';
    if (!preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $username)) {
        throw new UserError('ユーザー名は英数字と _ . - のみ、1〜64文字です。');
    }
    $password = rtrim((string) fgets(STDIN, 256), "\r\n");
    if (strlen($password) < 12 || strlen($password) > 72 || str_contains($password, "\0")) {
        throw new UserError('パスワードは12〜72バイトで入力してください。');
    }
    if (query($db, 'SELECT 1 FROM users WHERE username = ?', [$username])->fetchColumn()) {
        throw new UserError('このユーザー名はすでに登録されています。');
    }
    query($db, 'INSERT INTO users (username, password_hash) VALUES (?, ?)', [$username, password_hash($password, PASSWORD_DEFAULT)]);
    fwrite(STDOUT, "Admin created.\n");
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof UserError ? $error->getMessage() : '管理処理に失敗しました: ' . $error::class) . "\n");
    exit(1);
}
