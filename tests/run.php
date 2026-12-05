<?php

declare(strict_types=1);

function runCli(string $workingDirectory, string ...$arguments): array
{
    $command = [PHP_BINARY, dirname(__DIR__) . '/bin/laravel-release-check', ...$arguments];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the CLI.');
    }

    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output, $error];
}

function expect(bool $success, string $description): void
{
    if (!$success) {
        throw new RuntimeException($description);
    }

    fwrite(STDOUT, "PASS  $description\n");
}

function checkStatuses(string $json): array
{
    $report = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
    return array_column($report['checks'], 'status', 'id');
}

$temp = realpath(sys_get_temp_dir());
if ($temp === false) {
    throw new RuntimeException('Could not locate the temporary directory.');
}

$fixture = $temp . DIRECTORY_SEPARATOR . 'laravel release check ' . bin2hex(random_bytes(8));
if (!mkdir($fixture)) {
    throw new RuntimeException('Could not create the test fixture.');
}

try {
    $project = $fixture . '/app';
    $alternativeRoot = $fixture . '/app-public';
    foreach (['app/bootstrap/cache', 'app/storage', 'app/vendor', 'app/public/build/assets', 'app-public'] as $directory) {
        mkdir($fixture . '/' . $directory, recursive: true);
    }

    $neverRun = '<?php throw new RuntimeException("The CLI must never execute app files.");';
    foreach (['artisan', 'bootstrap/app.php', 'vendor/autoload.php', 'public/index.php'] as $file) {
        file_put_contents($project . '/' . $file, $neverRun);
    }
    file_put_contents($alternativeRoot . '/index.php', $neverRun);

    $requirements = ['laravel/framework' => '^12.0', 'ext-json' => '*'];
    file_put_contents($project . '/composer.json', json_encode(['require' => $requirements], JSON_THROW_ON_ERROR));

    [$exit, $output, $error] = runCli($project, '--json');
    $statuses = checkStatuses($output);
    expect($exit === 0 && $error === '' && $statuses['ext-json'] === 'pass', 'A prepared release passes when run from the app directory.');

    [$exit, $output] = runCli($fixture, '--project', $project, '--web-root', $alternativeRoot, '--json');
    expect($exit === 0 && checkStatuses($output)['custom-web-root'] === 'warn', 'A separate document root is supported and flagged for review.');

    foreach (['the project itself' => $project, 'a parent directory' => $fixture] as $label => $badRoot) {
        [$exit, $output] = runCli($project, '--web-root', $badRoot, '--json');
        expect($exit === 1 && checkStatuses($output)['web-root'] === 'fail', "The document-root check rejects $label.");
    }

    $environment = 'APP_KEY=fake-value-for-regression-test';
    file_put_contents($alternativeRoot . '/.env.backup', $environment);
    [$exit, $output] = runCli($project, '--web-root', $alternativeRoot, '--json');
    expect($exit === 1 && checkStatuses($output)['web-root-files'] === 'fail' && !str_contains($output, $environment), 'An environment backup in the document root fails without exposing its contents.');

    $manifest = $project . '/public/build/manifest.json';
    $entry = ['file' => 'assets/app.js', 'css' => ['assets/app.css']];
    file_put_contents($manifest, json_encode(['resources/js/app.js' => $entry], JSON_THROW_ON_ERROR));
    file_put_contents($project . '/public/build/assets/app.js', '');
    [$exit, $output] = runCli($project, '--manifest', $manifest, '--json');
    expect($exit === 1 && checkStatuses($output)['vite-manifest'] === 'fail', 'The Vite check fails when the referenced stylesheet is missing.');

    file_put_contents($project . '/public/build/assets/app.css', '');
    [$exit, $output] = runCli($project, '--manifest', 'public/build/manifest.json', '--json');
    expect($exit === 0 && checkStatuses($output)['vite-manifest'] === 'pass', 'A complete Vite build passes with a relative manifest path.');

    file_put_contents($manifest, json_encode(['app' => ['file' => '../index.php']], JSON_THROW_ON_ERROR));
    [$exit, $output] = runCli($project, '--manifest', $manifest, '--json');
    expect($exit === 1 && checkStatuses($output)['vite-manifest'] === 'fail', 'Vite entries with parent-directory paths are rejected.');

    $requirements['ext-release-check-test-missing'] = '*';
    file_put_contents($project . '/composer.json', json_encode(['require' => $requirements], JSON_THROW_ON_ERROR));
    [$exit, $output] = runCli($project, '--json');
    expect($exit === 1 && checkStatuses($output)['ext-release-check-test-missing'] === 'fail', 'A missing declared PHP extension fails the check.');

    [$exit, $output, $error] = runCli($project, '--web-root');
    expect($exit === 2 && $output === '' && str_contains($error, '--web-root'), 'Invalid arguments use stderr and exit code 2.');
} finally {
    if (realpath($fixture) === $fixture && dirname($fixture) === $temp) {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($fixture);
    }
}
