<?php
declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use PKP\cliTool\CommandLineTool;

function applyPluginMigrations(mysqli $connection, array $plugins, bool $cliReady = false): void
{
    $pending = [];
    foreach ($plugins as $plugin) {
        $manifest = "plugins/{$plugin}/migrations.json";
        if (!file_exists($manifest)) {
            continue;
        }

        $contents = file_get_contents($manifest);
        if ($contents === false) {
            throw new RuntimeException("Cannot read {$manifest}");
        }
        $entries = json_decode($contents, flags: JSON_THROW_ON_ERROR);
        if (!is_array($entries)) {
            throw new RuntimeException("Expected a list in {$manifest}");
        }

        $namespace = 'APP\\plugins\\' . str_replace('/', '\\', $plugin) . '\\';
        foreach ($entries as $entry) {
            $id = $entry->id ?? null;
            $class = $entry->class ?? null;
            if (!is_string($id) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,189}$/D', $id)
                || !is_string($class) || !str_starts_with($class, $namespace)
                || isset($pending[$plugin][$id])) {
                throw new RuntimeException("Invalid or duplicate migration in {$manifest}");
            }
            $pending[$plugin][$id] = $class;
        }
    }

    if (!$pending) {
        return;
    }

    $connection->query('CREATE TABLE IF NOT EXISTS vestnik_plugin_migrations (
        plugin VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        migration_id VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        PRIMARY KEY (plugin, migration_id)
    ) ENGINE=InnoDB');
    $applied = $connection->prepare('SELECT 1 FROM vestnik_plugin_migrations WHERE plugin = ? AND migration_id = ?');
    $record = $connection->prepare('INSERT INTO vestnik_plugin_migrations (plugin, migration_id) VALUES (?, ?)');

    foreach ($pending as $plugin => $entries) {
        foreach ($entries as $id => $class) {
            $applied->execute([$plugin, $id]);
            if ($applied->get_result()->fetch_row()) {
                continue;
            }

            try {
                if (!$cliReady) {
                    require_once 'tools/bootstrap.php';
                    new CommandLineTool([]);
                    $cliReady = true;
                }
                if (!is_subclass_of($class, Migration::class)) {
                    throw new RuntimeException("Expected an OJS migration class: {$class}");
                }
                (new $class())->up();
                $record->execute([$plugin, $id]);
            } catch (Throwable $error) {
                throw new RuntimeException("Plugin migration failed: {$plugin}/{$id}", previous: $error);
            }
            echo "Applied plugin migration {$plugin}/{$id}.\n";
        }
    }
}
