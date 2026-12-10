<?php

use APP\plugins\generic\vestnikConverter\classes\ConversionJobs;
use PKP\cliTool\CommandLineTool;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require '/var/www/html/tools/bootstrap.php';
new CommandLineTool($argv);

do {
    try {
        (new ConversionJobs())->pollDue();
    } catch (Throwable $error) {
        error_log('Vestnik conversion worker: ' . $error->getMessage());
        sleep(5);
    }
    if (in_array('--once', $argv, true)) {
        break;
    }
    sleep(1);
} while (true);
