<?php
declare(strict_types=1);

use APP\core\Application;
use PKP\cliTool\CommandLineTool;
use PKP\plugins\LazyLoadPlugin;
use PKP\plugins\PluginRegistry;

chdir('/var/www/html');
require 'tools/bootstrap.php';
new CommandLineTool($argv);

$context = Application::getContextDAO()->getByPath('vestnik-it');
if (!$context) {
    throw new RuntimeException('Cannot find the reference journal vestnik-it');
}
$contextId = (int) $context->getId();
$declared = array_map('trim', file(__DIR__ . '/plugins.list', FILE_IGNORE_NEW_LINES));
$enabled = [];

foreach (file(__DIR__ . '/seed-plugins.list', FILE_IGNORE_NEW_LINES) as $line) {
    $path = trim($line);
    if ($path === '' || str_starts_with($path, '#') || isset($enabled[$path])) {
        continue;
    }
    if (!preg_match('~^[a-zA-Z0-9]+/[a-zA-Z0-9]+$~D', $path) || !in_array($path, $declared, true)) {
        throw new RuntimeException("Seed plugin must be declared in docker/plugins.list: {$path}");
    }
    [$category, $name] = explode('/', $path, 2);
    $plugin = PluginRegistry::loadPlugin($category, $name, $contextId);
    if (!$plugin instanceof LazyLoadPlugin || $plugin->isSitePlugin() || !$plugin->getCanEnable()) {
        throw new RuntimeException("Plugin cannot be enabled per journal: {$path}");
    }
    $enabled[$path] = $plugin;
}

foreach ($enabled as $path => $plugin) {
    $plugin->updateSetting($contextId, 'enabled', true, 'bool');
    echo "Enabled OJS plugin {$path} in vestnik-it.\n";
}
