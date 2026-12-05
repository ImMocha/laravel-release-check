# Laravel Release Check

A standalone PHP command that checks a Laravel release before you switch a shared-hosting site to it. Use it on a local staging copy or over SSH against the files you uploaded. It reports missing release files, document-root mistakes, and incomplete Vite builds in one run.

## Requirements

PHP CLI 8.2 or later. Download a [release archive](https://github.com/ImMocha/laravel-release-check/releases) or clone this project and run the script with PHP. There are no packages to install. Keep the checker outside the web document root.

## Usage

From the checker directory, point it at a prepared Laravel release:

```sh
php bin/laravel-release-check --project /home/account/apps/shop
```

The default document root is the application's `public/`. If the hosting panel points the domain at a separate directory, supply the actual directory. Run over SSH to inspect deployed files directly:

```sh
php bin/laravel-release-check --project /home/account/apps/shop --web-root /home/account/public_html/shop
```

For an application built with Laravel's Vite integration, pass the manifest located in the deployed build directory:

```sh
php bin/laravel-release-check --project /home/account/apps/shop --web-root /home/account/public_html/shop --manifest /home/account/public_html/shop/build/manifest.json --json
```

Run `php bin/laravel-release-check --help` for all options. Paths may be absolute or relative to the directory where you run the command. Quote paths that contain spaces. Running without `--project` checks your current directory.

## What it checks

| Check | What it looks for |
| --- | --- |
| Laravel files | Readable `artisan`, `bootstrap/app.php`, `vendor/autoload.php`, and a `composer.json` that requires `laravel/framework` |
| Runtime directories | `storage/` and `bootstrap/cache/` exist. The report warns when the current CLI user cannot write to them. |
| PHP extensions | The current CLI loads the `ext-*` extensions listed directly in the application's Composer `require` section. |
| Document root | Readable `index.php`, a root that does not contain the application directory, and a short checklist for misplaced files such as `.env` and `vendor/autoload.php` |
| Vite assets | If `--manifest` is provided, the manifest is readable and its `file`, `css`, and `assets` entries point to readable files alongside it or in its subdirectories. |

The checker reads release metadata and checks file paths. It checks for environment files by name without opening them. It runs without booting Laravel, making HTTP requests, or changing application files. The document-root check covers a fixed list of paths. For a separate document root, review the paths used by its `index.php` and compare the PHP web worker's configuration with the CLI. Use `composer check-platform-reqs --no-dev` from the application directory to verify dependency constraints. See the [Laravel deployment guide](https://laravel.com/docs/12.x/deployment) for web server configuration.

## Exit codes

| Code | Meaning |
| --- | --- |
| `0` | No checks failed. Warnings may be present. |
| `1` | One or more checks failed. |
| `2` | Invalid arguments or inaccessible application directory. Usage errors go to stderr. |

With `--json`, the report includes the PHP CLI version, a summary, and a list of checks with `id`, `status`, and `message` fields. The tool returns the same exit codes in both formats.

## Development

Run the CLI smoke tests with `php tests/run.php`. [GitHub Actions](https://github.com/ImMocha/laravel-release-check/actions) runs the same tests on Linux and Windows with PHP 8.2 through 8.5.

If you have tried the checker on your own deployment, [share what worked or what it missed](https://github.com/ImMocha/laravel-release-check/issues/new). Include the layout of the relevant directories, the command you ran, and your PHP CLI version. Omit secrets and environment-file contents.

Distributed under the [MIT License](LICENSE).
