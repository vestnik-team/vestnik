<?php
declare(strict_types=1);

use APP\core\Application;
use PKP\cliTool\CommandLineTool;
use PKP\plugins\LazyLoadPlugin;
use PKP\plugins\PluginRegistry;

function pluginPaths(string $file): array
{
    $lines = file(__DIR__ . '/' . $file, FILE_IGNORE_NEW_LINES);
    if ($lines === false) {
        throw new RuntimeException("Cannot read {$file}");
    }

    $paths = [];
    foreach ($lines as $line) {
        $path = trim($line);
        if ($path === '' || str_starts_with($path, '#')) {
            continue;
        }
        if (!preg_match('~^[a-zA-Z0-9]+/[a-zA-Z0-9]+$~D', $path)) {
            throw new RuntimeException("Invalid plugin path in {$file}: {$path}");
        }
        $paths[$path] = true;
    }

    return $paths;
}

chdir('/var/www/html');
require 'tools/bootstrap.php';
new CommandLineTool($argv);

$context = Application::getContextDAO()->getByPath('vestnik-it');
if (!$context) {
    throw new RuntimeException('Cannot find the reference journal vestnik-it');
}
$contextId = (int) $context->getId();
$declared = pluginPaths('plugins.list');
$enabled = pluginPaths('seed-plugins.list');

foreach (array_diff_key($enabled, $declared) as $path => $_) {
    throw new RuntimeException("Seed plugin must be declared in docker/plugins.list: {$path}");
}

$journalPlugins = [];
foreach ($declared as $path => $_) {
    [$category, $name] = explode('/', $path, 2);
    $plugin = PluginRegistry::loadPlugin($category, $name, $contextId);
    if (!$plugin) {
        throw new RuntimeException("Cannot load declared plugin: {$path}");
    }
    if ($plugin instanceof LazyLoadPlugin && !$plugin->isSitePlugin() && $plugin->getCanEnable()) {
        $journalPlugins[$path] = $plugin;
    } elseif (isset($enabled[$path])) {
        throw new RuntimeException("Plugin cannot be enabled per journal: {$path}");
    }
}

foreach ($journalPlugins as $path => $plugin) {
    $isEnabled = isset($enabled[$path]);
    $plugin->updateSetting($contextId, 'enabled', $isEnabled, 'bool');
    $state = $isEnabled ? 'Enabled' : 'Disabled';
    echo "{$state} OJS plugin {$path} in vestnik-it.\n";
}
