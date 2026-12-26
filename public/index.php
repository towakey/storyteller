<?php

declare(strict_types=1);

$pathFile = __DIR__ . '/bootstrap-path.php';
$production = is_file($pathFile);
$root = $production ? require $pathFile : dirname(__DIR__);
$release = '';
$codeRoot = $root;

if ($production) {
    $release = trim((string) @file_get_contents($root . '/storage/deployed-commit.txt'));
    $codeRoot = $root . '/releases/' . $release;
    if (!preg_match('/\A[0-9a-f]{40}\z/', $release) || !is_file($codeRoot . '/app/web.php')) {
        http_response_code(503);
        exit('配備されたバージョンが見つかりません。管理者にお問い合わせください。');
    }
    if (isset($_GET['asset'])) {
        $asset = $_GET['asset'];
        $version = $_GET['v'] ?? '';
        $types = ['style.css' => 'text/css', 'app.js' => 'text/javascript'];
        if (!is_string($asset) || !isset($types[$asset]) || !is_string($version) || !preg_match('/\A[0-9a-f]{40}\z/', $version)
            || !is_file($file = $root . '/releases/' . $version . '/public/' . $asset)) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $types[$asset] . '; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: public, max-age=31536000, immutable');
        readfile($file);
        exit;
    }
}

require $codeRoot . '/app/web.php';
