<?php

namespace MyCom\GoogleDocs\tools;

class WriteLog
{
    public static function writeLog($text, $file = null)
    {
        $file = $file ?: (__DIR__ . '/../../log/all.log');
        $line = "[" . date('Y-m-d H:i:s') . "] " . $text . PHP_EOL;
        @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
    }
}