<?php

declare(strict_types=1);

// ============================================================
// EasyPodcast — Instalador automático
// Fichero único; no requiere dependencias externas.
// ============================================================

define('INSTALLER',  basename(__FILE__));
define('INSTALL_DIR', __DIR__);
define('GH_API',     'https://api.github.com/repos/educollado/EasyPodcast/releases/latest');
define('GH_RAW',     'https://raw.githubusercontent.com/educollado/EasyPodcast');
// La versión del agente identifica esta release al consultar GitHub.
define('INSTALLER_VERSION', '1.4.0');
define('UA', 'EasyPodcast-Installer/' . INSTALLER_VERSION);
define('DB_FILE',    'podcast.sqlite');
// La página de descarga personaliza esta huella sin insertar el secreto en el PHP.
define('DOWNLOAD_KEY_HASH', '');
define('TERMINAL_AUTH_FILE', '.easypodcast-installer.local.php');

set_time_limit(300);

// ── Helpers ──────────────────────────────────────────────────

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * El acceso por terminal acredita que el operador puede escribir en el
 * alojamiento. Guardamos una huella con caducidad y dejamos la clave en el
 * fragmento del enlace para que nunca viaje en una petición GET.
 */
function prepareTerminalAccess(string $url): string
{
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || $parts === false || ($parts['scheme'] ?? '') !== 'https'
        || !in_array($parts['path'] ?? '', ['', '/'], true)
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new RuntimeException('Indica la dirección HTTPS de la raíz del sitio, por ejemplo https://tu-dominio.com.');
    }

    $key = bin2hex(random_bytes(32));
    $record = "<?php http_response_code(404); exit;\n// "
        . hash('sha256', $key) . ' ' . (time() + 1800) . "\n";
    $target = INSTALL_DIR . '/' . TERMINAL_AUTH_FILE;
    $temporary = @tempnam(INSTALL_DIR, '.easypodcast-installer-');
    if ($temporary === false) {
        throw new RuntimeException('No se pudo preparar el acceso. Comprueba los permisos del directorio.');
    }
    try {
        if (dirname($temporary) !== INSTALL_DIR || @file_put_contents($temporary, $record) !== strlen($record)
            || !@chmod($temporary, 0644) || !@rename($temporary, $target)) {
            throw new RuntimeException('No se pudo preparar el acceso. Comprueba los permisos del directorio.');
        }
    } finally {
        if (is_file($temporary)) {
            unlink($temporary);
        }
    }

    return rtrim($url, '/') . '/' . rawurlencode(INSTALLER) . '#' . $key;
}

/** Lee el permiso de terminal sin ejecutar el archivo de autorización. */
function terminalAccessHash(): ?string
{
    $record = @file_get_contents(INSTALL_DIR . '/' . TERMINAL_AUTH_FILE);
    if ($record === false || preg_match('/^\/\/ ([a-f0-9]{64}) ([0-9]+)$/m', $record, $match) !== 1
        || time() >= (int) $match[2]) {
        return null;
    }
    return $match[1];
}

/**
 * Entrega el alta de una instalación existente a la sesión autorizada.
 * Comprueba la base en modo de solo lectura y conserva su contenido intacto.
 */
function recoverInitialSetup(string $authorizationHash): bool
{
    $lock = @fopen(__FILE__, 'rb');
    try {
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB) || terminalAccessHash() !== $authorizationHash) {
            throw new RuntimeException('El enlace ya no está disponible. Genera uno nuevo desde la terminal.');
        }

        $helper = INSTALL_DIR . '/lib/admin_setup_grant.php';
        $dbPath = INSTALL_DIR . '/' . DB_FILE;
        $configuredDb = getenv('PODCAST_DB_PATH');
        if (!is_file($helper) || !is_file($dbPath)
            || ($configuredDb !== false && $configuredDb !== '' && $configuredDb !== $dbPath)) {
            throw new RuntimeException('El alta desde la terminal requiere EasyPodcast 2.4.0 o posterior con la base predeterminada.');
        }
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
        ]);
        if ((int) $pdo->query('SELECT EXISTS (SELECT 1 FROM management)')->fetchColumn() === 1) {
            throw new RuntimeException('Ya hay un administrador. Abre admin.php para acceder con tu cuenta.');
        }

        require_once $helper;
        $grant = createAdminSetupGrant(INSTALL_DIR . '/lib');
        if (!@unlink(INSTALL_DIR . '/' . TERMINAL_AUTH_FILE)) {
            throw new RuntimeException('No se pudo consumir el enlace privado. Comprueba los permisos del directorio.');
        }
        $_SESSION[ADMIN_SETUP_GRANT_SESSION] = $grant;
        return @unlink(__FILE__);
    } finally {
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

/** Convierte el fragmento del enlace de terminal en un POST de un solo origen. */
function showTerminalActivation(): void
{
    header('Referrer-Policy: no-referrer');
    ?>
<!doctype html>
<html lang="es">
<head><meta charset="utf-8"><title>Abriendo EasyPodcast</title></head>
<body>
  <p>Abre el enlace privado que muestra la terminal para continuar con EasyPodcast.</p>
  <form method="post" action="?step=1" id="activation">
    <input type="hidden" name="download_key">
  </form>
  <script>
    // Retira la clave de la barra de direcciones antes de activar la sesión.
    const key = location.hash.slice(1);
    if (/^[a-f0-9]{64}$/.test(key)) {
      history.replaceState(null, '', location.pathname);
      const form = document.getElementById('activation');
      form.elements.download_key.value = key;
      form.submit();
    }
  </script>
</body>
</html>
    <?php
}

function deleteRecursive(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (is_dir($path)) {
        foreach (array_diff((array) scandir($path), ['.', '..']) as $child) {
            deleteRecursive($path . DIRECTORY_SEPARATOR . $child);
        }
        @rmdir($path);
    }
}

/**
 * Copia recursivamente el contenido extraído y detiene la instalación si un
 * directorio o fichero no puede escribirse. Evita informar de una instalación
 * correcta cuando el alojamiento ha aplicado permisos insuficientes.
 */
function copyDir(string $src, string $dst): void
{
    $items = @scandir($src);
    if ($items === false) {
        throw new RuntimeException('No se pudo leer el directorio extraído: ' . $src);
    }

    foreach (array_diff($items, ['.', '..']) as $item) {
        $s = $src . DIRECTORY_SEPARATOR . $item;
        $d = $dst . DIRECTORY_SEPARATOR . $item;
        if (is_dir($s)) {
            if (!is_dir($d) && !@mkdir($d, 0755, true) && !is_dir($d)) {
                throw new RuntimeException('No se pudo crear el directorio: ' . $d);
            }
            copyDir($s, $d);
        } elseif (!@copy($s, $d)) {
            throw new RuntimeException('No se pudo copiar el fichero: ' . $d);
        }
    }
}

/**
 * Extrae un .tar.gz sobre $destDir, eliminando el directorio raíz del archivo
 * (equivalente a --strip-components=1).
 *
 * Método primario:  PharData (PHP nativo, no requiere exec).
 * Método de reserva: exec(tar) si PharData falla.
 *
 * @param array<array{ok:bool,msg:string}> $log
 */
function extractTarGz(string $tmpFile, string $destDir, array &$log): bool
{
    // ── Método 1: PharData ─────────────────────────────────────
    if (class_exists('PharData')) {
        $tempDir = dirname($tmpFile) . '/phar';
        mkdir($tempDir, 0700);
        try {
            $phar = new PharData($tmpFile);
            $phar->extractTo($tempDir, null, true);

            // Identificar el directorio raíz dentro del tar (strip-components=1)
            $items = array_values(array_diff((array) scandir($tempDir), ['.', '..']));
            $srcDir = (count($items) === 1 && is_dir($tempDir . DIRECTORY_SEPARATOR . $items[0]))
                ? $tempDir . DIRECTORY_SEPARATOR . $items[0]
                : $tempDir;

            copyDir($srcDir, $destDir);
            $log[] = ['ok' => true, 'msg' => 'Archivos extraídos con PharData.'];
            return true;
        } catch (Throwable $ex) {
            $log[] = ['ok' => false, 'msg' => 'PharData: ' . $ex->getMessage() . '. Probando con exec()…'];
        } finally {
            deleteRecursive($tempDir);
        }
    }

    // ── Método 2: exec(tar) como reserva ──────────────────────
    if (function_exists('exec') && function_exists('escapeshellarg')) {
        $escapedTmp = escapeshellarg($tmpFile);
        $escapedDir = escapeshellarg($destDir);
        exec("tar -xzf {$escapedTmp} --strip-components=1 -C {$escapedDir} 2>&1", $out, $code);
        if ($code === 0) {
            $log[] = ['ok' => true, 'msg' => 'Archivos extraídos con tar (exec).'];
            return true;
        }
        $log[] = ['ok' => false, 'msg' => 'tar: ' . trim(implode(' ', $out))];
    }

    return false;
}

/**
 * Ejecuta el esquema completo para conservar los bloques BEGIN…END de SQLite.
 * La base temporal se descarta si falla cualquier sentencia.
 */
function createDatabase(string $schema, string $db): void
{
    $sql = @file_get_contents($schema);
    if ($sql === false || trim($sql) === '') {
        throw new RuntimeException('No se pudo leer schema.sql.');
    }

    $pdo = new PDO('sqlite:' . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec($sql);
}

/**
 * Revisa los directorios reales antes de autorizar su borrado. Los enlaces
 * se tratan como archivos para evitar recorrer ubicaciones ajenas.
 */
function assertSafeToDelete(string $path): void
{
    if (basename($path) === DB_FILE) {
        throw new RuntimeException('Se ha encontrado un podcast.sqlite. Elige otro directorio de instalación.');
    }
    if (!is_link($path) && is_dir($path)) {
        foreach (new FilesystemIterator($path) as $entry) {
            assertSafeToDelete($entry->getPathname());
        }
    }
}

function extraFiles(): array
{
    $files = @scandir(INSTALL_DIR);
    if ($files === false) {
        throw new RuntimeException('No se pudo leer el directorio de instalación.');
    }
    return array_values(array_diff($files, [INSTALLER, TERMINAL_AUTH_FILE, '.', '..']));
}

function fetchJson(string $url): ?array
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT      => UA,
            CURLOPT_HTTPHEADER     => ['Accept: application/vnd.github+json'],
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Los manejadores cURL son objetos desde PHP 8.0 y se liberan al
        // perder su referencia; curl_close() está obsoleta desde PHP 8.5.
        unset($ch);
        if (!$body || $code !== 200) {
            return null;
        }
    } else {
        $ctx  = stream_context_create(['http' => [
            'method'  => 'GET',
            'header'  => 'User-Agent: ' . UA . "\r\nAccept: application/vnd.github+json\r\n",
            'timeout' => 15,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if (!$body) {
            return null;
        }
    }
    $data = json_decode((string) $body, true);
    return is_array($data) ? $data : null;
}

function downloadFile(string $url, string $dest): bool
{
    if (function_exists('curl_init')) {
        $fp = @fopen($dest, 'wb');
        if (!$fp) {
            return false;
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE           => $fp,
            CURLOPT_TIMEOUT        => 180,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 10,
            CURLOPT_USERAGENT      => UA,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $downloaded = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // Evita curl_close(), obsoleta desde PHP 8.5 y sin efecto desde 8.0.
        unset($ch);
        fclose($fp);
        return $downloaded !== false && $code === 200 && filesize($dest) > 100;
    }
    $ctx  = stream_context_create(['http' => [
        'method'          => 'GET',
        'header'          => 'User-Agent: ' . UA . "\r\n",
        'timeout'         => 180,
        'follow_location' => 1,
    ]]);
    $data = @file_get_contents($url, false, $ctx);
    if (!$data || strlen($data) < 100) {
        return false;
    }
    return @file_put_contents($dest, $data) === strlen($data);
}

/**
 * Restaura un archivo imprescindible que no esté incluido en el paquete de
 * la release, descargándolo desde la misma etiqueta del repositorio.
 *
 * @param array<array{ok:bool,msg:string}> $log
 */
function restoreReleaseFile(string $tag, string $relativePath, string $directory, array &$log): bool
{
    $dest = $directory . DIRECTORY_SEPARATOR . $relativePath;
    if (is_file($dest)) {
        return true;
    }

    $url = GH_RAW . '/' . rawurlencode($tag) . '/' . str_replace('%2F', '/', rawurlencode($relativePath));
    if (!downloadFile($url, $dest)) {
        @unlink($dest);
        $log[] = ['ok' => false, 'msg' => $relativePath . ' no está en el paquete y no se pudo recuperar.'];
        return false;
    }

    $log[] = ['ok' => true, 'msg' => $relativePath . ' recuperado desde la etiqueta ' . $tag . '.'];
    return true;
}

// ── Comprobaciones del sistema ────────────────────────────────

function systemChecks(): array
{
    $checks = [];

    // PHP version
    $checks[] = [
        'group'    => 'PHP',
        'label'    => 'PHP ' . PHP_VERSION,
        'req'      => 'PHP 8.0 o posterior (compatible con PHP 8.6)',
        'ok'       => PHP_MAJOR_VERSION >= 8,
        'required' => true,
    ];

    // Extensiones obligatorias
    foreach (['pdo_sqlite', 'sqlite3', 'fileinfo', 'xmlwriter', 'zip', 'gd', 'curl', 'simplexml', 'exif'] as $ext) {
        $checks[] = [
            'group'    => 'Extensiones',
            'label'    => $ext,
            'req'      => 'extension_loaded',
            'ok'       => extension_loaded($ext),
            'required' => true,
        ];
    }

    // Apache mod_rewrite (heurística; null = no determinado)
    $mrOk = null;
    if (function_exists('apache_get_modules')) {
        $mrOk = in_array('mod_rewrite', apache_get_modules(), true);
    } elseif (!empty($_SERVER['HTTP_MOD_REWRITE'])) {
        $mrOk = strtolower($_SERVER['HTTP_MOD_REWRITE']) === 'on';
    }
    $checks[] = [
        'group'    => 'Servidor',
        'label'    => 'Apache mod_rewrite',
        'req'      => 'Rutas amigables de episodios',
        'ok'       => $mrOk,
        'required' => false,
    ];

    // PharData — extracción de .tar.gz sin exec() (recomendado)
    $pharOk = class_exists('PharData') && extension_loaded('phar');
    $checks[] = [
        'group'    => 'Servidor',
        'label'    => 'Extensión phar (PharData)',
        'req'      => 'Extracción del paquete sin exec()',
        'ok'       => $pharOk,
        'required' => false, // exec() es alternativa válida
    ];

    // exec() + escapeshellarg — alternativa de extracción si PharData no está disponible
    $disabled = array_map('trim', explode(',', (string)(ini_get('disable_functions') ?: '')));
    $execOk   = function_exists('exec') && function_exists('escapeshellarg')
                && !in_array('exec', $disabled, true)
                && !in_array('escapeshellarg', $disabled, true);
    $checks[] = [
        'group'    => 'Servidor',
        'label'    => 'Función exec() — alternativa',
        'req'      => 'Solo necesaria si PharData no está disponible',
        'ok'       => $execOk,
        'required' => false,
    ];

    // Al menos uno de los dos métodos de extracción debe estar disponible
    $checks[] = [
        'group'    => 'Servidor',
        'label'    => 'Método de extracción disponible',
        'req'      => 'PharData o exec(tar)',
        'ok'       => $pharOk || $execOk,
        'required' => true,
    ];

    // Directorio escribible
    $checks[] = [
        'group'    => 'Permisos',
        'label'    => 'Directorio escribible',
        'req'      => INSTALL_DIR,
        'ok'       => is_writable(INSTALL_DIR),
        'required' => true,
    ];

    return $checks;
}

function canProceed(array $checks): bool
{
    foreach ($checks as $c) {
        if ($c['required'] && $c['ok'] === false) {
            return false;
        }
    }
    return true;
}

// ── Lógica de instalación ─────────────────────────────────────

function runInstall(array $confirmedFiles, bool $personalized = false): array
{
    $log = [];
    $workspace = null;
    $lock = @fopen(__FILE__, 'rb');

    try {
        // Bloquea el instalador, incluso entre sesiones de navegador distintas.
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Ya hay una instalación en curso o no se pudo bloquear el instalador.');
        }

        $extras = extraFiles();
        if ($extras !== $confirmedFiles) {
            throw new RuntimeException('El directorio ha cambiado. Vuelve a revisarlo antes de instalar.');
        }
        foreach ($extras as $file) {
            assertSafeToDelete(INSTALL_DIR . '/' . $file);
        }

        $release = fetchJson(GH_API);
        $tag = $release['tag_name'] ?? '';
        if (!is_string($tag) || $tag === '') {
            throw new RuntimeException('No se pudo obtener la información de GitHub.');
        }

        $tarUrl = (string) ($release['tarball_url'] ?? '');
        foreach ($release['assets'] ?? [] as $asset) {
            if (str_ends_with((string) ($asset['name'] ?? ''), '.tar.gz')) {
                $tarUrl = (string) ($asset['browser_download_url'] ?? '');
                break;
            }
        }
        if ($tarUrl === '') {
            throw new RuntimeException('No se encontró el archivo .tar.gz en la release.');
        }
        $log[] = ['ok' => true, 'msg' => 'Release detectada: ' . $tag];

        // Prepara la release fuera del directorio web para que un fallo de
        // descarga, extracción o SQLite deje intactos los archivos existentes.
        $temporary = sys_get_temp_dir() . '/ep_' . bin2hex(random_bytes(16));
        if (!@mkdir($temporary, 0700)) {
            throw new RuntimeException('No se pudo crear el directorio temporal de instalación.');
        }
        $workspace = $temporary;
        $package = $workspace . '/package.tar.gz';
        $app = $workspace . '/app';
        if (!downloadFile($tarUrl, $package) || !mkdir($app, 0755)) {
            throw new RuntimeException('No se pudo preparar el paquete de instalación.');
        }
        if (!extractTarGz($package, $app, $log)) {
            throw new RuntimeException('No se pudo extraer el paquete de instalación.');
        }
        if (!is_file($app . '/admin.php') || !is_file($app . '/index.php')
            || file_exists($app . '/' . INSTALLER) || is_link($app . '/' . INSTALLER)
            || file_exists($app . '/' . DB_FILE) || is_link($app . '/' . DB_FILE)) {
            throw new RuntimeException('El contenido del paquete de instalación no es válido.');
        }
        if (!restoreReleaseFile($tag, '.htaccess', $app, $log)) {
            throw new RuntimeException('No se pudo instalar el archivo .htaccess.');
        }

        $db = $workspace . '/database';
        createDatabase($app . '/schema.sql', $db);

        // Una descarga personalizada solo publica paquetes que puedan entregar
        // el alta inicial al navegador autorizado.
        $setupGrant = null;
        if ($personalized) {
            $grantHelper = $app . '/lib/admin_setup_grant.php';
            if (!is_file($grantHelper)) {
                throw new RuntimeException('La versión de EasyPodcast disponible todavía no admite el alta automática.');
            }
            require_once $grantHelper;
            $setupGrant = createAdminSetupGrant($app . '/lib');
        }
        foreach (['audios', 'images', 'cache'] as $directory) {
            if (!is_dir($app . '/' . $directory) && !mkdir($app . '/' . $directory, 0755)) {
                throw new RuntimeException('No se pudo preparar el directorio ' . $directory . '.');
            }
        }

        // Repite la comprobación tras la descarga y antes del primer borrado.
        if (extraFiles() !== $extras) {
            throw new RuntimeException('El directorio ha cambiado. Vuelve a revisarlo antes de instalar.');
        }
        foreach ($extras as $file) {
            assertSafeToDelete(INSTALL_DIR . '/' . $file);
        }
        foreach ($extras as $file) {
            deleteRecursive(INSTALL_DIR . '/' . $file);
        }
        if (extraFiles() !== []) {
            throw new RuntimeException('No se pudieron eliminar todos los archivos previos.');
        }

        copyDir($app, INSTALL_DIR);

        // Publica la base completa mediante un enlace local. Si el destino
        // ya existe, link() falla sin abrirlo ni modificarlo.
        $temporaryDb = @tempnam(INSTALL_DIR, DB_FILE . '-install-');
        if ($temporaryDb === false) {
            throw new RuntimeException('No se pudo preparar la base de datos en destino.');
        }
        try {
            if (dirname($temporaryDb) !== INSTALL_DIR || !@copy($db, $temporaryDb)
                || !@link($temporaryDb, INSTALL_DIR . '/' . DB_FILE)) {
                throw new RuntimeException('No se pudo publicar la base de datos en destino.');
            }
        } finally {
            unlink($temporaryDb);
        }

        return ['ok' => true, 'error' => '', 'log' => $log, 'setupGrant' => $setupGrant];
    } catch (Throwable $ex) {
        return ['ok' => false, 'error' => $ex->getMessage(), 'log' => $log];
    } finally {
        if ($workspace !== null) {
            deleteRecursive($workspace);
        }
        if (is_resource($lock)) {
            fclose($lock);
        }
    }
}

// ── Despacho de pasos ─────────────────────────────────────────

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][1])) {
    try {
        if (count($_SERVER['argv']) !== 2 || DOWNLOAD_KEY_HASH !== '') {
            throw new RuntimeException('Usa el archivo genérico con php instalar.php https://tu-dominio.com.');
        }
        echo "Abre este enlace privado en el navegador (válido durante 30 minutos):\n"
            . prepareTerminalAccess($_SERVER['argv'][1]) . "\n";
        exit;
    } catch (RuntimeException $ex) {
        fwrite(STDERR, $ex->getMessage() . "\n");
        exit(1);
    }
}

$step = $_GET['step'] ?? '1';
$step = in_array($step, ['1', '2', '3'], true) ? $step : '1';
$checks = systemChecks();
$canGo = canProceed($checks);
$done = false;
$result = null;
$extras = [];
$terminalPath = INSTALL_DIR . '/' . TERMINAL_AUTH_FILE;
$fromTerminal = DOWNLOAD_KEY_HASH === '' && (is_file($terminalPath) || is_link($terminalPath));
$authorizationHash = $fromTerminal ? terminalAccessHash() : DOWNLOAD_KEY_HASH;
$personalized = $fromTerminal || DOWNLOAD_KEY_HASH !== '';
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if ($personalized) {
    // Las descargas personalizadas y la terminal autorizan sesiones HTTPS.
    // Ambas rutas verifican la huella antes de permitir cambios.
    header('Cache-Control: no-store');
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
    if (!$secure) {
        http_response_code(403);
        exit('Abre el instalador mediante HTTPS.');
    }
    if ($authorizationHash === null) {
        http_response_code(403);
        exit('El enlace ha caducado. Genera uno nuevo desde la terminal.');
    }
    session_start([
        'use_strict_mode' => 1,
        'use_only_cookies' => 1,
        'cookie_secure' => 1,
        'cookie_httponly' => 1,
        'cookie_samesite' => 'Lax',
    ]);

    $downloadKey = $_POST['download_key'] ?? null;
    if ($isPost && $step === '1' && is_string($downloadKey) && strlen($downloadKey) === 64
        && hash_equals($authorizationHash, hash('sha256', $downloadKey))) {
        // La clave aleatoria autoriza el POST inicial y regeneramos la sesión.
        session_regenerate_id(true);
        if ($fromTerminal && is_file(INSTALL_DIR . '/' . DB_FILE)) {
            try {
                $removed = recoverInitialSetup($authorizationHash);
            } catch (Throwable $ex) {
                http_response_code(409);
                exit(e($ex->getMessage()));
            }
            session_write_close();
            if ($removed) {
                header('Location: admin.php', true, 303);
            } else {
                echo '<p>Elimina <code>' . e(INSTALLER) . '</code> del servidor y '
                    . '<a href="admin.php">abre el panel para crear el administrador</a>.</p>';
            }
            exit;
        }
        $_SESSION['installer_download_hash'] = $authorizationHash;
        unset($_SESSION['installer_csrf'], $_SESSION['installer_files']);
        session_write_close();
        header('Location: ?step=1', true, 303);
        exit;
    }

    if (($_SESSION['installer_download_hash'] ?? null) !== $authorizationHash) {
        if ($fromTerminal && !$isPost && $step === '1') {
            showTerminalActivation();
            exit;
        }
        http_response_code(403);
        exit('Abre el instalador desde la página donde preparaste esta descarga.');
    }
}

// Solo el formulario del paso de revisión puede iniciar la instalación.
if ($step === '2' || $step === '3') {
    if (!$personalized) {
        session_start();
    }
    $_SESSION['installer_csrf'] ??= bin2hex(random_bytes(32));
    $csrf = $_SESSION['installer_csrf'];

    if ($step === '2' && $canGo) {
        try {
            $extras = extraFiles();
            $_SESSION['installer_files'] = $extras;
        } catch (RuntimeException $ex) {
            $result = ['ok' => false, 'error' => $ex->getMessage(), 'log' => []];
        }
    }

    $confirmed = $_SESSION['installer_files'] ?? null;
    if (!$personalized) {
        session_write_close();
    }
    if ($step === '3' && $isPost && ($_POST['action'] ?? '') === 'install') {
        $token = $_POST['csrf_token'] ?? '';
        if (!$canGo || !is_array($confirmed) || !is_string($token) || !hash_equals($csrf, $token)
            || ($confirmed !== [] && ($_POST['confirm_delete'] ?? '') !== '1')) {
            http_response_code(400);
            $result = ['ok' => false, 'error' => 'Revisa la compatibilidad y confirma la instalación desde el asistente.', 'log' => []];
        } else {
            $result = runInstall($confirmed, $personalized);
            $done = $result['ok'];
            if ($done && $personalized) {
                if ($fromTerminal) {
                    @unlink($terminalPath);
                }
                $_SESSION[ADMIN_SETUP_GRANT_SESSION] = $result['setupGrant'];
                unset($_SESSION['installer_download_hash'], $_SESSION['installer_csrf'], $_SESSION['installer_files']);
            }
        }
    }
}
if ($personalized) {
    session_write_close();
}

// ── HTML ──────────────────────────────────────────────────────

$currentStep = $done ? 4 : (int)$step;

?><!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>EasyPodcast — Instalador</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap" rel="stylesheet">
  <style>
    /* ── Variables del tema predeterminado EasyPodcast ── */
    :root {
      color-scheme: light;
      --bg:          #f4f7fa;
      --card:        #ffffff;
      --text:        #102033;
      --muted:       #607087;
      --accent:      #0c7c72;
      --accent-d:    #075f58;
      --danger:      #b4232f;
      --ok:          #0c7c72;
      --warn:        #8a5a00;
      --border:      #dce4ec;
      --f-display:   'Avenir Next', 'Segoe UI', system-ui, sans-serif;
      --f-body:      'Inter', ui-sans-serif, system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
      --radius:      14px;
    }
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body {
      font-family: var(--f-body);
      background-color: var(--bg);
      background-image:
        radial-gradient(circle at 10% 8%, rgba(12,124,114,.15), transparent 27%),
        radial-gradient(circle at 90% 12%, rgba(58,116,193,.13), transparent 25%),
        linear-gradient(180deg, #fbfdff 0%, #edf3f7 100%);
      color: var(--text);
      min-height: 100vh;
      padding: 2.5rem 1rem 3rem;
    }
    /* ── Layout ── */
    .wrap {
      max-width: 680px;
      margin: 0 auto;
    }
    /* ── Brand ── */
    .brand {
      text-align: center;
      margin-bottom: 2rem;
    }
    .brand-title {
      font-family: var(--f-display);
      font-size: 2.1rem;
      font-weight: 700;
      color: var(--accent);
      letter-spacing: -.035em;
      display: block;
      margin-bottom: .2rem;
    }
    .brand-sub {
      color: var(--muted);
      font-size: .9rem;
    }
    /* ── Stepper ── */
    .stepper {
      display: flex;
      align-items: center;
      justify-content: center;
      gap: 0;
      margin-bottom: 1.75rem;
    }
    .step-item {
      display: flex;
      align-items: center;
      gap: .45rem;
      font-size: .82rem;
      font-weight: 600;
      color: var(--muted);
    }
    .step-item.active { color: var(--accent); }
    .step-item.done   { color: var(--ok); }
    .step-dot {
      width: 1.7rem;
      height: 1.7rem;
      border-radius: 50%;
      background: var(--border);
      color: var(--muted);
      font-size: .72rem;
      font-weight: 700;
      display: inline-flex;
      align-items: center;
      justify-content: center;
      flex-shrink: 0;
      transition: background .15s, color .15s;
    }
    .step-item.active .step-dot { background: var(--accent); color: #fff; }
    .step-item.done   .step-dot { background: var(--ok);     color: #fff; }
    .step-sep {
      width: 2.5rem;
      height: 1px;
      background: var(--border);
      margin: 0 .1rem;
      flex-shrink: 0;
    }
    /* ── Card ── */
    .card {
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: var(--radius);
      padding: 1.75rem;
      box-shadow: 0 12px 36px rgba(16,32,51,.08);
      margin-bottom: 1rem;
    }
    .card-title {
      font-family: var(--f-display);
      font-size: 1.2rem;
      font-weight: 600;
      letter-spacing: -.015em;
      margin-bottom: 1.1rem;
      display: flex;
      align-items: center;
      gap: .5rem;
    }
    /* ── Check list ── */
    .check-list {
      list-style: none;
      display: grid;
      gap: .4rem;
    }
    .check-item {
      display: grid;
      grid-template-columns: 1.4rem 1fr auto;
      align-items: center;
      gap: .5rem;
      padding: .5rem .8rem;
      border-radius: 8px;
      border: 1px solid var(--border);
      background: var(--bg);
      font-size: .875rem;
    }
    .ci-icon {
      font-size: 1rem;
      line-height: 1;
      font-style: normal;
    }
    .ci-ok   { color: var(--ok);     }
    .ci-fail { color: var(--danger); }
    .ci-warn { color: #b45309;       }
    .ci-label { flex: 1; font-weight: 500; }
    .ci-req   { font-size: .78rem; color: var(--muted); text-align: right; }
    /* ── Group label ── */
    .group-label {
      font-size: .73rem;
      text-transform: uppercase;
      letter-spacing: .08em;
      color: var(--muted);
      font-weight: 700;
      margin: .9rem 0 .35rem;
    }
    .group-label:first-child { margin-top: 0; }
    /* ── Alert boxes ── */
    .box {
      border-radius: 8px;
      padding: .75rem 1rem;
      font-size: .9rem;
      margin-bottom: 1rem;
      border: 1px solid;
    }
    .box.ok   { background: #f0fdf4; color: #166534; border-color: #86efac; }
    .box.fail { background: #fff0f0; color: #9b1c1c; border-color: #fca5a5; }
    .box.warn { background: #fffbeb; color: var(--warn); border-color: #fcd34d; }
    /* ── File list ── */
    .file-list {
      list-style: none;
      display: grid;
      gap: .3rem;
      margin: .75rem 0 1rem;
    }
    .file-list li {
      padding: .38rem .75rem;
      background: var(--bg);
      border: 1px solid var(--border);
      border-radius: 6px;
      font-family: monospace;
      font-size: .85rem;
      color: var(--muted);
    }
    .file-list .is-dir { color: var(--accent); }
    /* ── Install log ── */
    .install-log {
      list-style: none;
      display: grid;
      gap: .35rem;
      margin: .5rem 0 1rem;
    }
    .log-item {
      display: flex;
      align-items: center;
      gap: .55rem;
      padding: .45rem .8rem;
      border-radius: 7px;
      border: 1px solid var(--border);
      background: var(--bg);
      font-size: .875rem;
    }
    .log-icon { font-style: normal; font-size: .95rem; flex-shrink: 0; }
    /* ── Buttons ── */
    .actions { display: flex; gap: .65rem; flex-wrap: wrap; margin-top: 1.25rem; }
    .btn {
      display: inline-flex;
      align-items: center;
      gap: .4rem;
      background: var(--accent);
      color: #fff;
      border: 0;
      border-radius: 8px;
      padding: .65rem 1.3rem;
      font-size: .9rem;
      font-weight: 600;
      font-family: inherit;
      cursor: pointer;
      text-decoration: none;
      transition: background .12s;
      line-height: 1;
    }
    .btn:hover { background: var(--accent-d); }
    .btn.danger { background: var(--danger); }
    .btn.danger:hover { background: #8b1c27; }
    .btn.success { background: var(--ok); }
    .btn.success:hover { background: var(--accent-d); }
    .btn.ghost {
      background: transparent;
      color: var(--muted);
      border: 1px solid var(--border);
    }
    .btn.ghost:hover { background: rgba(0,0,0,.04); color: var(--text); }
    /* ── Success hero ── */
    .success-hero {
      text-align: center;
      padding: .75rem 0 1.25rem;
    }
    .hero-icon { font-size: 3.5rem; display: block; margin-bottom: .6rem; line-height: 1; }
    .hero-title {
      font-family: var(--f-display);
      font-size: 1.55rem;
      font-weight: 600;
      color: var(--ok);
      margin-bottom: .35rem;
    }
    .hero-sub { color: var(--muted); font-size: .92rem; }
    /* ── Footer ── */
    .foot {
      text-align: center;
      color: var(--muted);
      font-size: .8rem;
      margin-top: .75rem;
    }
    @media (max-width: 520px) {
      body { padding: 1.25rem .75rem 2rem; }
      .card { padding: 1.1rem; }
      .stepper { gap: 0; }
      .step-sep { width: 1.5rem; }
      .step-item span:last-child { display: none; }
    }
  </style>
</head>
<body>
<div class="wrap">

  <!-- Brand -->
  <div class="brand">
    <span class="brand-title">EasyPodcast</span>
    <span class="brand-sub">Instalador automático · GitHub Releases</span>
  </div>

  <!-- Stepper -->
  <?php
  $steps = ['Compatibilidad', 'Directorio', 'Instalación'];
  echo '<div class="stepper">';
  foreach ($steps as $i => $label) {
      $n = $i + 1;
      if ($n > 1) echo '<div class="step-sep"></div>';
      $cls = '';
      if ($done || ($currentStep > $n)) {
          $cls  = 'done';
          $icon = '✓';
      } elseif ($currentStep === $n) {
          $cls  = 'active';
          $icon = (string)$n;
      } else {
          $icon = (string)$n;
      }
      echo '<div class="step-item ' . $cls . '">'
          . '<span class="step-dot">' . $icon . '</span>'
          . '<span>' . e($label) . '</span>'
          . '</div>';
  }
  echo '</div>';
  ?>

  <?php if ($done):
      // Intentar borrar el propio instalador (funciona en Linux aunque el script esté en ejecución)
      $selfDeleted = @unlink(__FILE__);
  ?>
  <!-- ══════════════════════════════════════════ -->
  <!-- ÉXITO                                     -->
  <!-- ══════════════════════════════════════════ -->
  <div class="card">
    <div class="success-hero">
      <span class="hero-icon">🎙️</span>
      <div class="hero-title">¡Instalación completada!</div>
      <p class="hero-sub">EasyPodcast se ha instalado correctamente.</p>
      <?php if ($personalized): ?>
        <p>Continúa al panel desde este navegador para elegir el usuario y la contraseña.</p>
      <?php else: ?>
        <p>Para crear el primer administrador, configura <code>PODCAST_SETUP_TOKEN</code> en el entorno de PHP e introduce ese código en el panel.</p>
      <?php endif; ?>
    </div>
    <?php if ($selfDeleted): ?>
      <div class="box ok">
        El archivo <code><?= e(INSTALLER) ?></code> ha sido eliminado automáticamente.
      </div>
    <?php else: ?>
      <div class="box warn">
        No se pudo eliminar <code><?= e(INSTALLER) ?></code> automáticamente.
        Bórralo manualmente del servidor por seguridad.
      </div>
    <?php endif; ?>
    <div class="actions" style="justify-content: center;">
      <a class="btn success" href="admin.php">Ir al panel de administración →</a>
    </div>
  </div>

  <?php elseif ($result !== null && !$result['ok']): ?>
  <!-- ══════════════════════════════════════════ -->
  <!-- ERROR DE INSTALACIÓN                      -->
  <!-- ══════════════════════════════════════════ -->
  <div class="card">
    <div class="card-title">Instalación</div>
    <div class="box fail"><?= e($result['error']) ?></div>
    <?php if (!empty($result['log'])): ?>
      <ul class="install-log">
        <?php foreach ($result['log'] as $entry): ?>
          <li class="log-item">
            <i class="log-icon <?= $entry['ok'] ? 'ci-ok' : 'ci-fail' ?>"><?= $entry['ok'] ? '✓' : '✗' ?></i>
            <?= e($entry['msg']) ?>
          </li>
        <?php endforeach; ?>
      </ul>
    <?php endif; ?>
    <div class="actions">
      <a class="btn ghost" href="?step=2">← Volver</a>
    </div>
  </div>

  <?php elseif ($step === '2' && $canGo): ?>
  <!-- ══════════════════════════════════════════ -->
  <!-- PASO 2: DIRECTORIO                        -->
  <!-- ══════════════════════════════════════════ -->
  <div class="card">
    <div class="card-title">Directorio de instalación</div>

    <?php if (empty($extras)): ?>
      <div class="box ok">El directorio está vacío. Listo para instalar.</div>
      <form method="post" action="?step=3">
        <input type="hidden" name="action" value="install">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <div class="actions">
          <button class="btn" type="submit">Instalar EasyPodcast →</button>
        </div>
      </form>

    <?php else: ?>
      <div class="box warn">
        Se encontraron <strong><?= count($extras) ?></strong> elemento(s) en el directorio.
        Deben eliminarse antes de continuar.
      </div>
      <ul class="file-list">
        <?php foreach ($extras as $f): ?>
          <li class="<?= is_dir(INSTALL_DIR . DIRECTORY_SEPARATOR . $f) ? 'is-dir' : '' ?>">
            <?= e($f) ?><?= is_dir(INSTALL_DIR . DIRECTORY_SEPARATOR . $f) ? '/' : '' ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <form method="post" action="?step=3"
            onsubmit="return confirm('Se eliminarán todos los archivos listados.\n¿Confirmas la instalación?');">
        <input type="hidden" name="action" value="install">
        <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
        <input type="hidden" name="confirm_delete" value="1">
        <div class="actions">
          <button class="btn danger" type="submit">Borrar todo e instalar →</button>
          <a class="btn ghost" href="?step=1">Cancelar</a>
        </div>
      </form>
    <?php endif; ?>
  </div>

  <?php else: ?>
  <!-- ══════════════════════════════════════════ -->
  <!-- PASO 1: COMPROBACIONES DEL SISTEMA        -->
  <!-- ══════════════════════════════════════════ -->
  <div class="card">
    <div class="card-title">Compatibilidad del sistema</div>

    <?php
    $lastGroup = '';
    foreach ($checks as $c) {
        if ($c['group'] !== $lastGroup) {
            echo '<p class="group-label">' . e($c['group']) . '</p>';
            $lastGroup = $c['group'];
        }

        if ($c['ok'] === true) {
            $iconClass = 'ci-ok';
            $icon      = '✓';
        } elseif ($c['ok'] === false) {
            $iconClass = 'ci-fail';
            $icon      = '✗';
        } else {
            // null → no determinado (mod_rewrite)
            $iconClass = 'ci-warn';
            $icon      = '?';
        }
        echo '<ul class="check-list" style="margin-bottom:.4rem;">'
            . '<li class="check-item">'
            . '<i class="ci-icon ' . $iconClass . '">' . $icon . '</i>'
            . '<span class="ci-label">' . e($c['label']) . '</span>'
            . '<span class="ci-req">'  . e($c['req'])   . '</span>'
            . '</li></ul>';
    }
    ?>

    <?php if ($canGo): ?>
      <div class="box ok" style="margin-top:1rem;">
        Todas las comprobaciones obligatorias han pasado.
      </div>
      <div class="actions">
        <a class="btn" href="?step=2">Continuar →</a>
      </div>
    <?php else: ?>
      <div class="box fail" style="margin-top:1rem;">
        Resuelve los errores marcados en rojo antes de continuar.
      </div>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <p class="foot">EasyPodcast &mdash; instalador automático</p>
</div>
</body>
</html>
