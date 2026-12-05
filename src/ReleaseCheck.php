<?php

declare(strict_types=1);

namespace LaravelReleaseCheck;

use JsonException;

final class ReleaseCheck
{
    /** @return list<array{id: string, status: 'pass'|'warn'|'fail', message: string}> */
    public function run(string $project, string $webRoot, ?string $manifest): array
    {
        $checks = [];
        foreach (['artisan', 'bootstrap/app.php', 'vendor/autoload.php'] as $file) {
            $checks[] = $this->checkFile($file, $project . '/' . $file, $file);
        }

        foreach (['storage', 'bootstrap/cache'] as $directory) {
            $checks[] = $this->checkWritableDirectory($project, $directory);
        }

        array_push($checks, ...$this->checkComposerRequirements($project));
        array_push($checks, ...$this->checkWebRoot($project, $webRoot));

        if ($manifest !== null) {
            $checks[] = $this->checkManifest($manifest);
        }

        return $checks;
    }

    private function checkFile(string $id, string $path, string $label): array
    {
        if (is_file($path) && is_readable($path)) {
            return ['id' => $id, 'status' => 'pass', 'message' => "$label is readable."];
        }

        return ['id' => $id, 'status' => 'fail', 'message' => "$label is missing or unreadable."];
    }

    private function checkWritableDirectory(string $project, string $directory): array
    {
        $path = $project . '/' . $directory;

        if (!is_dir($path)) {
            return ['id' => $directory, 'status' => 'fail', 'message' => "$directory is missing."];
        }

        if (!is_writable($path)) {
            return ['id' => $directory, 'status' => 'warn', 'message' => "$directory is not writable by the CLI user. Check the PHP worker's permissions."];
        }

        return ['id' => $directory, 'status' => 'pass', 'message' => "$directory is writable by the CLI user."];
    }

    private function checkComposerRequirements(string $project): array
    {
        $composer = $this->readJsonObject($project . '/composer.json');
        $requirements = $composer['require'] ?? null;

        if (!is_array($requirements) || !is_string($requirements['laravel/framework'] ?? null)) {
            return [[
                'id' => 'composer.json', 'status' => 'fail',
                'message' => 'composer.json must be readable JSON and declare laravel/framework in require.',
            ]];
        }

        $checks = [['id' => 'composer.json', 'status' => 'pass', 'message' => 'composer.json declares laravel/framework.']];
        $loadedExtensions = array_map(
            static fn (string $name): string => strtolower(str_replace(' ', '-', $name)),
            get_loaded_extensions(),
        );

        foreach (array_keys($requirements) as $package) {
            if (!is_string($package) || preg_match('/^ext-([a-z0-9_-]+)$/iD', $package, $matches) !== 1) {
                continue;
            }

            $extension = $matches[1];
            if (in_array(strtolower($extension), $loadedExtensions, true)) {
                $checks[] = ['id' => $package, 'status' => 'pass', 'message' => "The CLI loads the declared PHP extension $extension."];
            } else {
                $checks[] = ['id' => $package, 'status' => 'fail', 'message' => "The CLI does not load the declared PHP extension $extension."];
            }
        }

        return $checks;
    }

    private function checkWebRoot(string $project, string $webRoot): array
    {
        $path = realpath($webRoot);
        if ($path === false || !is_dir($path) || !is_readable($path)) {
            return [['id' => 'web-root', 'status' => 'fail', 'message' => 'The configured document root does not exist or is unreadable.']];
        }

        if ($this->containsPath($path, $project)) {
            return [[
                'id' => 'web-root', 'status' => 'fail',
                'message' => 'The document root contains the Laravel application directory. Point the host to public/ or a separate public directory.',
            ]];
        }

        $checks = [$this->checkFile('web-index', $path . '/index.php', 'index.php in the document root')];
        $entries = @scandir($path);
        if ($entries === false) {
            $checks[] = ['id' => 'web-root-files', 'status' => 'fail', 'message' => 'Could not list the document root.'];
            return $checks;
        }

        // Only inspect a small list of release files. In particular, never open an environment file.
        $names = array_map('strtolower', $entries);
        $unexpected = array_intersect(['.env', '.git', 'artisan', 'composer.json', 'composer.lock'], $names);
        if (array_filter($names, static fn (string $name): bool => str_starts_with($name, '.env.')) !== []) {
            $unexpected[] = '.env.*';
        }
        $privateFiles = ['bootstrap/app.php', 'config/app.php', 'vendor/autoload.php'];
        foreach ($privateFiles as $file) {
            if (is_file($path . '/' . $file) || is_link($path . '/' . $file)) {
                $unexpected[] = $file;
            }
        }

        $checks[] = $unexpected === []
            ? ['id' => 'web-root-files', 'status' => 'pass', 'message' => 'No private release files on the document-root checklist were found.']
            : ['id' => 'web-root-files', 'status' => 'fail', 'message' => 'Review these private release paths under the document root (' . implode(', ', $unexpected) . ').'];

        if ($path !== realpath($project . '/public')) {
            $checks[] = [
                'id' => 'custom-web-root', 'status' => 'warn',
                'message' => 'A separate document root is configured. Verify how its index.php loads the Laravel application.',
            ];
        }

        return $checks;
    }

    private function containsPath(string $parent, string $child): bool
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $parent = strtolower(str_replace('\\', '/', $parent));
            $child = strtolower(str_replace('\\', '/', $child));
        }

        return $child === $parent || str_starts_with($child, rtrim($parent, '/') . '/');
    }

    private function checkManifest(string $path): array
    {
        $manifest = $this->readJsonObject($path);
        if ($manifest === null || $manifest === []) {
            return ['id' => 'vite-manifest', 'status' => 'fail', 'message' => 'The Vite manifest is missing, empty, or invalid JSON.'];
        }

        $output = dirname($path);
        foreach ($manifest as $entry) {
            if (!is_array($entry) || !is_string($entry['file'] ?? null)) {
                return ['id' => 'vite-manifest', 'status' => 'fail', 'message' => 'A Vite manifest entry has no valid output file.'];
            }

            $styles = $entry['css'] ?? [];
            $assets = $entry['assets'] ?? [];
            if (!is_array($styles) || !is_array($assets) || !array_is_list($styles) || !array_is_list($assets)) {
                return ['id' => 'vite-manifest', 'status' => 'fail', 'message' => 'A Vite manifest entry has an invalid list of styles or assets.'];
            }

            foreach ([$entry['file'], ...$styles, ...$assets] as $file) {
                if (!$this->isRelativeAssetPath($file) || !is_file($output . '/' . $file) || !is_readable($output . '/' . $file)) {
                    return ['id' => 'vite-manifest', 'status' => 'fail', 'message' => 'A Vite output file is missing, unreadable, or has an invalid path.'];
                }
            }
        }

        return ['id' => 'vite-manifest', 'status' => 'pass', 'message' => 'The Vite manifest and its referenced output files are readable.'];
    }

    private function isRelativeAssetPath(mixed $path): bool
    {
        if (!is_string($path) || $path === '' || strpbrk($path, "\0\\:") !== false) {
            return false;
        }

        return array_intersect(explode('/', $path), ['', '.', '..']) === [];
    }

    private function readJsonObject(string $file): ?array
    {
        $resolved = realpath($file);
        if ($resolved === false || !is_file($resolved)) {
            return null;
        }

        foreach ([$file, $resolved] as $path) {
            $name = strtolower(basename($path));
            if ($name === '.env' || str_starts_with($name, '.env.')) {
                return null;
            }
        }

        $contents = @file_get_contents($resolved);
        if ($contents === false || !str_starts_with(ltrim($contents), '{')) {
            return null;
        }

        try {
            return json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }
}
