<?php

declare(strict_types=1);

require dirname(__DIR__) . '/app/store.php';
require dirname(__DIR__) . '/app/update.php';

function verify(bool $passed, string $context): void
{
    if (!$passed) {
        throw new RuntimeException($context);
    }
}

function expectUpdateError(callable $operation, string $context): void
{
    try {
        $operation();
    } catch (UserError) {
        return;
    }
    throw new RuntimeException($context);
}

if (!class_exists(ZipArchive::class)) {
    fwrite(STDERR, "Enable ext-zip to run the update tests.\n");
    exit(1);
}

$root = sys_get_temp_dir() . '/storyteller-update-' . bin2hex(random_bytes(8));
mkdir($root . '/storage', 0700, true);
mkdir($root . '/releases', 0700);
$old = str_repeat('a', 40);
$new = str_repeat('b', 40);
$pointer = $root . '/storage/deployed-commit.txt';
file_put_contents($pointer, $old . "\n");
file_put_contents($root . '/storage/storyteller.sqlite', 'fixture database');
file_put_contents($root . '/storage/app.key', 'fixture key');

try {
    $calls = [];
    $makeArchive = static function (array $entries) use ($root, $new): string {
        $archive = $root . '/fixture.zip';
        $zip = new ZipArchive();
        verify($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'unable to create fixture archive');
        foreach ($entries as $name => $body) {
            verify($zip->addFromString("storyteller-$new/$name", $body), 'unable to add fixture file');
        }
        verify($zip->close(), 'unable to close fixture archive');
        return (string) file_get_contents($archive);
    };
    $files = [];
    foreach (UPDATE_REQUIRED as $file) {
        $files[$file] = str_ends_with($file, '.php') ? "<?php\n// fixture\n" : '/* fixture */';
    }
    $malformed = $files;
    $malformed['app/view.php'] = '<?php function {';
    $archive = $makeArchive($malformed);
    $mock = static function (string $url) use (&$calls, &$archive, $new): string {
        $calls[] = $url;
        return str_starts_with($url, 'https://api.github.com/')
            ? json_encode(['ref' => 'refs/heads/main', 'object' => ['type' => 'commit', 'sha' => $new]], JSON_THROW_ON_ERROR)
            : $archive;
    };
    expectUpdateError(fn () => applyUpdate($root, $old, $mock), 'stale update request must not download a release');
    verify($calls === ['https://api.github.com/repos/towakey/storyteller/git/ref/heads/main'], 'updates are not pinned to GitHub main');
    expectUpdateError(fn () => withUpdateLock($root, fn () => applyUpdate($root, $new, $mock)), 'concurrent update did not stop');
    expectUpdateError(fn () => applyUpdate($root, $new, $mock), 'invalid PHP was activated');
    verify(file_get_contents($pointer) === $old . "\n" && !is_dir($root . '/releases/' . $new), 'failed release modified active version');

    $archive = $makeArchive($files + [
        'public/index.php' => '<?php // stable launcher must not be imported',
        'storage/storyteller.sqlite' => 'do not import',
        'storage/app.key' => 'do not import',
        '../outside.php' => '<?php // not a release file',
    ]);
    verify(applyUpdate($root, $new, $mock) === $new, 'successful update did not return the release');
    verify(file_get_contents($pointer) === $new . "\n", 'deployed commit was not advanced');
    $releasePath = $root . '/releases/' . $new;
    verify(is_file($releasePath . '/app/web.php') && is_file($releasePath . '/public/app.js'), 'release files were not published');
    verify(!file_exists($releasePath . '/storage') && !file_exists($releasePath . '/public/index.php') && !file_exists($root . '/releases/outside.php'), 'archive copied non-release files');
    verify(file_get_contents($root . '/storage/storyteller.sqlite') === 'fixture database'
        && file_get_contents($root . '/storage/app.key') === 'fixture key', 'existing database or key was overwritten');
    verify(glob($root . '/releases/.update-*') === [], 'temporary stages were not removed');
    verify(end($calls) === 'https://codeload.github.com/towakey/storyteller/zip/' . $new, 'archive URL is not pinned by SHA');
    echo "PASS: pinned, serialized updates; invalid release leaves deployed version unchanged; data files preserved\n";
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
