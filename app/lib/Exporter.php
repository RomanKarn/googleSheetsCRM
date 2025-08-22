<?php

namespace MyCom\GoogleDocs;

use MyCom\GoogleDocs\tools\WriteLog;

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

class Exporter
{
    private GoogleSheetsClient $googleClient;
    private DealsAggregator $dealsAggregator;

    public function __construct($pathKeyGoogle, $idSheet,$webhook)
    {
        try {
            $this->googleClient = new GoogleSheetsClient($pathKeyGoogle, $idSheet);
            $this->dealsAggregator = new DealsAggregator($webhook);
        }
        catch (\Exception $e) {
            WriteLog::writeLog("Ошибка в конструкторе Exporter: " . $e->getMessage());
        }

    }
    public function generateDailyReport(): bool
    {
        try {
            // Получаем данные о сделках
            $dealsData = $this->dealsAggregator->GetDeals();

            if (empty($dealsData)) {
                WriteLog::writeLog("Нет данных о сделках для отчета");
                return false;
            }

            $currentDate = new \DateTime();

            // Записываем данные в Google Таблицу
            $result = $this->googleClient->writeDayBlock($currentDate, $dealsData);

            if ($result) {
                WriteLog::writeLog("Ежедневный отчет успешно сформирован и отправлен в Google Таблицу");
                return true;
            } else {
                WriteLog::writeLog("Ошибка при записи данных в Google Таблицу");
                return false;
            }
            return true;

        } catch (\Exception $e) {
            WriteLog::writeLog("Ошибка в generateDailyReport: " . $e->getMessage());
            return false;
        }
    }
}