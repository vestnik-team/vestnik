<?php
declare(strict_types=1);

use PKP\config\ConfigParser;

chdir('/var/www/html');
require_once 'lib/pkp/classes/config/ConfigParser.php';
require_once __DIR__ . '/migrations.php';

// Apply only the team's settings. Keep installed, app_key and journal settings.
function writeSettings(array $settings): void
{
    $path = 'config.inc.php';
    $lines = file($path);
    if ($lines === false) {
        throw new RuntimeException('Cannot read OJS configuration');
    }
    $output = '';
    $section = '';
    foreach ($lines as $line) {
        if (preg_match('/^\s*\[([\w]+)\]/', $line, $match)) {
            $section = $match[1];
            $output .= $line;
            foreach ($settings[$section] ?? [] as $key => $value) {
                if (strpbrk($value, "\r\n\0") !== false) {
                    throw new RuntimeException("Invalid multiline value for {$key}");
                }
                $output .= $key . ' = "' . addslashes($value) . '"' . "\n";
            }
        } elseif (preg_match('/^\s*(\w+)\s*=/', $line, $match) && isset($settings[$section][$match[1]])) {
            continue;
        } else {
            $output .= $line;
        }
    }
    if (file_put_contents($path, $output, LOCK_EX) !== strlen($output)) {
        throw new RuntimeException('Cannot save OJS configuration');
    }
}

function registerPlugins(mysqli $connection, array $plugins): void
{
    if (!$plugins) {
        return;
    }

    $registered = $connection->prepare('SELECT 1 FROM versions WHERE product_type = ? AND product = ? AND `current` = 1 LIMIT 1');
    foreach ($plugins as $path) {
        [$category, $name] = explode('/', $path, 2);
        $type = 'plugins.' . $category;
        $registered->execute([$type, $name]);
        if ($registered->get_result()->fetch_row()) {
            continue;
        }

        $descriptor = "plugins/{$path}/version.xml";
        $version = simplexml_load_file($descriptor, options: LIBXML_NONET);
        if (!$version || (string)$version->application !== $name || (string)$version->type !== $type) {
            throw new RuntimeException("Plugin name and category must match {$descriptor}");
        }

        $installer = proc_open(
            [PHP_BINARY, 'lib/pkp/tools/installPluginVersion.php', $descriptor],
            [STDIN, STDOUT, STDERR],
            $pipes,
        );
        if (!is_resource($installer) || proc_close($installer) !== 0) {
            throw new RuntimeException("Could not register OJS plugin {$path}");
        }
        $registered->execute([$type, $name]);
        if (!$registered->get_result()->fetch_row()) {
            throw new RuntimeException("OJS plugin {$path} has no registered version");
        }
        echo "Registered OJS plugin {$path}.\n";
    }
}

$plugins = preg_split('/\s+/', trim(getenv('VESTNIK_PLUGINS') ?: ''), -1, PREG_SPLIT_NO_EMPTY);

$url = getenv('OJS_BASE_URL');
$host = parse_url($url, PHP_URL_HOST);
if (!$host || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
    throw new RuntimeException('Set OJS_BASE_URL to an absolute HTTP(S) URL');
}

$computed = [
    'OJS_ALLOWED_HOSTS' => json_encode([$host], JSON_THROW_ON_ERROR),
];
$template = parse_ini_file(__DIR__ . '/config.inc.php.template', true, INI_SCANNER_RAW);
if ($template === false) {
    throw new RuntimeException('Cannot read the configuration template');
}
$settings = [];
foreach ($template as $section => $fields) {
    foreach ($fields as $key => $token) {
        if (array_key_exists($token, $computed)) {
            $value = $computed[$token];
        } elseif (preg_match('/^OJS_/', $token)) {
            $value = getenv($token);
            if ($value === false) {
                throw new RuntimeException("Missing environment variable {$token}");
            }
        } else {
            $value = $token;
        }
        $settings[$section][$key] = $value;
    }
}

$db = $settings['database'];
$connection = new mysqli($db['host'], $db['username'], $db['password'], $db['name'], (int)$db['port']);
$locked = $connection->query("SELECT GET_LOCK(CONCAT('vestnik:', LEFT(SHA2(DATABASE(), 256), 48)), 60)")->fetch_row()[0];
if ((int)$locked !== 1) {
    throw new RuntimeException('Another OJS installation is in progress');
}
$config = ConfigParser::readConfig('config.inc.php');
if (!$config) {
    throw new RuntimeException('Cannot read OJS configuration');
}
$installed = $config['general']['installed'] ?? false;
$admin = $connection->query("SELECT password FROM users WHERE username = 'admin'")->fetch_row();
$files = '/var/www/files';
$marker = $files . '/.vestnik-installed';
if (!$connection->query("SELECT 1 FROM journals WHERE path = 'vestnik-it'")->num_rows
    || ($installed && (!is_file($marker) || ($admin && $admin[0] === '')))) {
    throw new RuntimeException('Check the database, app and files volumes. No data was reset.');
}

if (!$installed) {
    // MariaDB imports the release snapshot only when its data volume is empty.
    if (!$admin || $admin[0] !== '' || is_file($marker)) {
        throw new RuntimeException('Expected a fresh journal snapshot. Check the app and data volumes.');
    }
    $password = getenv('OJS_ADMIN_PASSWORD');
    $testPassword = getenv('OJS_TEST_PASSWORD');
    if (strlen($password) < 12 || strlen($testPassword) < 12 || $password === $testPassword) {
        throw new RuntimeException('Set distinct OJS passwords of at least 12 characters in .env');
    }
    if ($connection->query('SELECT 1 FROM submissions')->num_rows !== 3 ||
        $connection->query('SELECT 1 FROM users')->num_rows !== 25) {
        throw new RuntimeException('Incomplete journal snapshot');
    }
    passthru('tar -xzkf /opt/vestnik/files.tar.gz -C /var/www/files', $status);
    if ($status !== 0) {
        throw new RuntimeException('Could not unpack the submission files into an empty volume');
    }
    foreach ($connection->query('SELECT path FROM files') as $row) {
        if (!is_readable($files . '/' . $row['path'])) {
            throw new RuntimeException('Missing submission file');
        }
    }

    $settings['general']['app_key'] = 'base64:' . base64_encode(random_bytes(32));
    $settings['general']['installed'] = 'On';
    $settings['security'] = ['salt' => bin2hex(random_bytes(32)), 'api_key_secret' => bin2hex(random_bytes(32))];

    $connection->begin_transaction();
    $update = $connection->prepare("UPDATE users SET password = IF(username = 'admin', ?, ?)");
    $update->execute([
        password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]),
        password_hash($testPassword, PASSWORD_BCRYPT, ['cost' => 12]),
    ]);
    $links = $connection->prepare("UPDATE journal_settings SET setting_value = REPLACE(setting_value, 'http://localhost:8080', ?)");
    $links->execute([$url]);
    if (!touch($marker)) {
        throw new RuntimeException('Could not mark the files volume as initialized');
    }
    writeSettings($settings);
    $connection->commit();
    echo "Initialized vestnik-it with three submissions.\n";
} else {
    writeSettings($settings);
}

registerPlugins($connection, $plugins);
applyPluginMigrations($connection, $plugins);
echo "OJS is ready.\n";
