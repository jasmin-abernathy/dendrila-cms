<?php
declare(strict_types=1);

// Filled by the offline release preparer. A distribution template cannot install a site.
const ACTIVATION_HASH = '@ACTIVATION_HASH@';
const ACTIVATION_EXPIRY = '@ACTIVATION_EXPIRY@';
const PACKAGE_HASH = '@PACKAGE_HASH@';
const PACKAGE_DATA = '@PACKAGE_DATA@';

final class DendrilaWebLauncher
{
    private array $created = [];

    public function __construct(private string $root, private string $private)
    {
    }

    public function prepare(): void
    {
        $entries = @scandir($this->root);
        $allowed = ['.', '..', basename(__FILE__), '.well-known'];
        $cgi = $this->root . '/cgi-bin';
        if (is_dir($cgi) && !is_link($cgi) && @scandir($cgi) === ['.', '..']) {
            $allowed[] = 'cgi-bin';
        }
        if ($entries === false || array_diff($entries, $allowed)
            || is_link($this->root . '/.well-known')) {
            throw new DomainException('La racine publique contient déjà des fichiers. Utilisez un domaine neuf.');
        }

        if (!@mkdir($this->private, 0700)) {
            throw new DomainException('PHP ne peut pas créer le dossier privé à côté de la racine publique, ou une préparation est déjà en cours. Vérifiez les droits de cet hébergement.');
        }
        $this->created[] = [$this->private, true];
        try {
            $files = $this->packageFiles();
            foreach ($files as $path => $encoded) {
                $this->write($this->private . '/' . $path, base64_decode($encoded, true), false);
            }
            foreach ($files as $path => $encoded) {
                if (!str_starts_with($path, 'public/')) {
                    continue;
                }
                $relative = substr($path, strlen('public/'));
                $contents = str_ends_with($relative, '.php')
                    ? $this->entryPoint($path)
                    : base64_decode($encoded, true);
                $this->write($this->root . '/' . $relative, $contents, true);
            }
            $this->write($this->private . '/.launcher-ready', ACTIVATION_HASH, false);
        } catch (Throwable $e) {
            foreach (array_reverse($this->created) as [$path, $directory]) {
                $directory ? @rmdir($path) : @unlink($path);
            }
            throw $e;
        }
    }

    public function preparedByThisLauncher(): bool
    {
        $marker = $this->private . '/.launcher-ready';
        return @realpath($this->private) === $this->private && !is_link($marker)
            && hash_equals(ACTIVATION_HASH, (string) @file_get_contents($marker, false, null, 0, 65));
    }

    private function packageFiles(): array
    {
        $compressed = base64_decode(PACKAGE_DATA, true);
        if ($compressed === false || !hash_equals(PACKAGE_HASH, hash('sha256', $compressed))) {
            throw new RuntimeException('Invalid package digest.');
        }
        $json = gzdecode($compressed, 32 * 1024 * 1024);
        if ($json === false) {
            throw new RuntimeException('Invalid compressed package.');
        }
        $files = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($files) || !isset($files['bootstrap.php'], $files['public/.htaccess'], $files['public/install.php'])) {
            throw new RuntimeException('Incomplete package.');
        }
        foreach ($files as $path => $contents) {
            if (!is_string($path) || !is_string($contents)
                || !preg_match('~\A[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*\z~', $path)
                || array_intersect(['.', '..'], explode('/', $path))) {
                throw new RuntimeException('Invalid package entry.');
            }
        }
        return $files;
    }

    private function ensureDirectory(string $path, bool $public): void
    {
        if ($path === $this->root || $path === $this->private) {
            return;
        }
        if (is_dir($path) && realpath($path) === $path) {
            return;
        }
        $this->ensureDirectory(dirname($path), $public);
        if (!@mkdir($path, $public ? 0755 : 0700)) {
            throw new RuntimeException('Unable to create a package directory.');
        }
        $this->created[] = [$path, true];
    }

    private function write(string $path, string|false $contents, bool $public): void
    {
        if ($contents === false) {
            throw new RuntimeException('Invalid package file.');
        }
        $this->ensureDirectory(dirname($path), $public);
        $mask = umask($public ? 0022 : 0077);
        try {
            $stream = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if ($stream === false) {
            throw new RuntimeException('Unable to create a package file.');
        }
        $this->created[] = [$path, false];
        try {
            if (fwrite($stream, $contents) !== strlen($contents)) {
                throw new RuntimeException('Incomplete package write.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function entryPoint(string $path): string
    {
        $root = var_export($this->root, true);
        $ready = var_export($this->private . '/.launcher-ready', true);
        $target = var_export($this->private . '/' . $path, true);
        $hash = var_export(ACTIVATION_HASH, true);
        return "<?php\nif (!is_file($ready)) { http_response_code(503); exit; }\n"
            . "if (!defined('DENDRILA_PUBLIC_ROOT')) {\n    define('DENDRILA_PUBLIC_ROOT', $root);\n"
            . "    define('DENDRILA_LAUNCHER_ID', $hash);\n}\n"
            . "return require $target;\n";
    }
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function launcherPage(string $body, int $status = 200): never
{
    http_response_code($status);
    echo '<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
        . '<title>Installer Dendrila CMS</title><main><h1>Installer Dendrila CMS</h1>' . $body . '</main></html>';
    exit;
}

$secure = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '';
$local = PHP_SAPI === 'cli-server' && getenv('APP_ENV') === 'local'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!$secure && !$local) {
    launcherPage('<p>Ouvrez cette page avec l’adresse HTTPS du site.</p>', 403);
}
$root = realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''));
if ($root !== __DIR__ || dirname($root) === $root || basename(__FILE__) !== 'installer.php') {
    launcherPage('<p>Déposez le fichier à la racine publique du domaine que vous souhaitez installer.</p>', 422);
}
if (PHP_VERSION_ID < 80500 || !function_exists('gzdecode')) {
    launcherPage('<p>Activez PHP 8.5 et la compression zlib dans le panneau de l’hébergement, puis rechargez cette page.</p>', 503);
}
$required = ['json', 'mbstring', 'pdo', 'pdo_sqlite', 'gd', 'fileinfo', 'sodium', 'ctype'];
$missing = array_filter($required, static fn(string $extension): bool => !extension_loaded($extension));
if ($missing !== []) {
    launcherPage('<p>Activez ces extensions PHP dans le panneau de l’hébergement : ' . implode(', ', $missing) . '.</p>', 503);
}
$accountRoot = null;
for ($directory = $root; $directory !== dirname($directory); $directory = dirname($directory)) {
    if (basename($directory) === 'public_html') {
        $accountRoot = dirname($directory);
    }
}
if ($accountRoot === null || $accountRoot === DIRECTORY_SEPARATOR) {
    launcherPage('<p>Ce lanceur est prévu pour un domaine hébergé dans public_html. Pour une autre racine, utilisez l’archive ZIP avec le dossier public/ configuré dans le panneau d’hébergement.</p>', 422);
}
$private = $accountRoot . '/.dendrila-' . substr(hash('sha256', $root), 0, 24);
if (@is_file($private . '/config/local.php') || getenv('DENDRILA_SITE_ID')) {
    launcherPage('<p>Installation terminée. <a href="/admin/">Ouvrir l’administration</a></p>', 410);
}
$launcher = new DendrilaWebLauncher($root, $private);
$prepared = $launcher->preparedByThisLauncher();
if (!preg_match('/\A[a-f0-9]{64}\z/', ACTIVATION_HASH) || (!$prepared && (int) ACTIVATION_EXPIRY < time())) {
    launcherPage('<p>Ce fichier n’est pas préparé ou son code a expiré. Préparez un nouveau fichier pour un site neuf.</p>', 410);
}
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('dendrila_session');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
session_start();

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $csrf = $_POST['csrf'] ?? null;
    $code = $_POST['code'] ?? null;
    if (!is_string($csrf) || !isset($_SESSION['launcher_csrf']) || !hash_equals($_SESSION['launcher_csrf'], $csrf)
        || !is_string($code) || !preg_match('/\A[a-f0-9]{48}\z/', trim($code))
        || !hash_equals(ACTIVATION_HASH, hash('sha256', trim($code)))) {
        launcherPage('<p>Code ou formulaire invalide. Rechargez la page de l’installateur pour réessayer.</p>', 403);
    }
    try {
        if (!$launcher->preparedByThisLauncher()) {
            $launcher->prepare();
        }
    } catch (DomainException $e) {
        launcherPage('<p>' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>', 422);
    } catch (Throwable $e) {
        error_log('Dendrila package preparation: ' . $e::class);
        launcherPage('<p>La préparation des fichiers a échoué. Vérifiez les droits et l’espace disponible, puis réessayez.</p>', 500);
    }
    session_regenerate_id(true);
    unset($_SESSION['launcher_csrf']);
    $state = $_SESSION['install'] ?? [];
    if (($state['launcher_id'] ?? null) !== ACTIVATION_HASH || ($state['step'] ?? 0) < 1
        || ($state['authorized_until'] ?? 0) < time()) {
        $state = [
            'step' => 1,
            'launcher_id' => ACTIVATION_HASH,
            'theme' => 'quiet-elegant',
            'addons' => ['media'],
            'authorized_until' => time() + 3600,
        ];
    }
    $_SESSION['install'] = $state;
    header('Location: /install.php', true, 303);
    exit;
}

$_SESSION['launcher_csrf'] ??= bin2hex(random_bytes(32));
launcherPage('<p>Le code affiché à la préparation du téléchargement déverrouille cet assistant.</p>'
    . '<form method="post"><input type="hidden" name="csrf" value="' . $_SESSION['launcher_csrf'] . '">'
    . '<label>Code d’activation <input required name="code" type="password" maxlength="48" autocomplete="off"></label> '
    . '<button>Continuer</button></form>');
