<?php
require_once __DIR__ . '/../vendor/autoload.php';

use MyCom\GoogleDocs\Exporter;

try {
    $config = require __DIR__ . '/../config.php';
    $exporter = new Exporter($config['google']['key_path'],  $config['google']['sheet_id'],  $config['bitrix']['webhook']);
    $exporter->generateDailyReport();
} catch (\Exception $e) {
    WriteLog::writeLog("Ошибка в index.php: " . $e->getMessage());
}