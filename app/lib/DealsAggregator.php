<?php
declare(strict_types=1);

namespace MyCom\GoogleDocs;
use Bitrix24\SDK\Services\ServiceBuilderFactory;
use MyCom\GoogleDocs\tools\WriteLog;

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

class DealsAggregator
{
    private $b24;
    var $groupConfig = [
        'Новая' => [],
        'В работе' => [
            'Новая',
            'Сегодня просмотрено',
            'Недозвон',
            'Воздух',
            'Просчет',
            'Группа создана\/Поиск'
        ],
        'Подбор авто' => [
            'Задаток отправлен',
            'Оплата и подписание договора'
        ],
        'Выкуп авто' => ['Выкуп авто'],
        'В доставке' => [
            'Таможенное оформление',
            'Автомобиль в точке выдачи'
        ],
        'Выдано' => ['Сделка успешна'],
        'Провалено' => ['Сделка провалена']
    ];

    public function __construct($webhook)
    {

        try {
            $this->b24 = ServiceBuilderFactory::createServiceBuilderFromWebhook($webhook);
        }
        catch (\Exception $e) {
            WriteLog::writeLog('Ошибка инициализации Bitrix24 API: ' . $e->getMessage());
        }


    }

    public function GetDeals(): array
    {
        try {
            // Получаем стадии сделок

            $stages = $this->getDealStages();

            // Получаем активных пользователей
            $users = $this->getActiveUsers();

            // Получаем сделки
            $filterStageID = $this->createFilterForDeals($stages);
            $dealsData = $this->getDealsData($filterStageID);

            // Формируем результат
            return $this->formatResult($dealsData, $users, $stages);

        } catch (\Exception $e) {
            WriteLog::writeLog('Ошибка в GetDeals: ' . $e->getMessage());
            return [];
        }
    }

    private function getDealStages(): array
    {
        $out = [];
        try {
            $resp = $this->b24->core->call('crm.status.list', [
                'filter' => ['ENTITY_ID' => 'DEAL_STAGE'],
                'select' => ['STATUS_ID', 'NAME'],
                'start' => -1
            ]);

            $items = $resp->getResponseData()->getResult() ?? [];

            foreach ($items as $it) {
                if (!empty($it['STATUS_ID']) && isset($it['NAME'])) {
                    $out[$it['STATUS_ID']] = $it['NAME'];
                }
            }
        } catch (\Exception $e) {
            WriteLog::writeLog('fetchDealStages error: ' . $e->getMessage());
        }
        return $out;
    }

    private function getActiveUsers(): array
    {

        $out = [];
        try {
            $resp = $this->b24->core->call('user.get', [
                'filter' => ['ACTIVE' => 'Y'],
                'select' => ['ID', 'NAME', 'LAST_NAME'],
                'start' => -1
            ]);
            $items = $resp->getResponseData()->getResult() ?? [];
            foreach ($items as $u) {
                $id = isset($u['ID']) ? (int)$u['ID'] : null;
                if (!$id) continue;
                $name = trim(($u['NAME'] ?? '') . ' ' . ($u['LAST_NAME'] ?? ''));
                $out[$id] = $name ?: ('user_'.$id);
            }
        } catch (\Exception $e) {
            WriteLog::writeLog('fetchActiveUsers error: ' . $e->getMessage());
        }
        return $out;
    }

    private function createFilterForDeals($stages)
    {
        $neededStageIds = [];

        foreach ($stages as $stageId => $stageName) {
            $neededStageIds[] = $stageId;
        }

        return $neededStageIds;
    }
    private function getDealsData($filterStageID): array
    {
        $dealsData = [];
        $start = 0;
        $maxPages = 100; // Защита от бесконечного цикла
        $pageCount = 0;

        try {
            do {
                $pageCount++;

                if ($pageCount > $maxPages) {
                    WriteLog::writeLog('Превышено максимальное количество страниц при получении сделок');
                    break;
                }

                $response = $this->b24->core->call('crm.deal.list', [
                    'select' => ['ASSIGNED_BY_ID', 'STAGE_ID'],
                    'start' => $start,
                    'filter' => $filterStageID
                ]);

                $result = $response->getResponseData()->getResult();

                if (empty($result)) {
                    break;
                }

                foreach ($result as $deal) {
                    $userId = $deal['ASSIGNED_BY_ID'];
                    $stageId = $deal['STAGE_ID'];

                    if (!isset($dealsData[$userId])) {
                        $dealsData[$userId] = [];
                    }

                    if (!isset($dealsData[$userId][$stageId])) {
                        $dealsData[$userId][$stageId] = 0;
                    }

                    $dealsData[$userId][$stageId]++;
                }

                // Увеличиваем стартовую позицию на количество полученных записей
                $start += count($result);

                if (count($result) < 50) {
                    break;
                }

            } while (true);

        } catch (\Exception $e) {
            WriteLog::writeLog('Ошибка получения сделок: ' . $e->getMessage());
        }

        return $dealsData;
    }

    private function formatResult(array $dealsData, array $users, array $stages): array
    {
        $result = [];

        // Инициализируем массив для всех пользователей
        foreach ($users as $userId => $userName) {
            $result[$userName] = array_fill_keys(array_keys($this->groupConfig), 0);
        }

        // Заполняем данными
        foreach ($dealsData as $userId => $userDeals) {
            if (!isset($users[$userId])) {
                continue;
            }

            $userName = $users[$userId];

            foreach ($userDeals as $stageId => $count) {
                if (!isset($stages[$stageId])) {
                    continue;
                }

                $stageName = $stages[$stageId];

                // Находим группу для стадии
                foreach ($this->groupConfig as $groupName => $groupStages) {
                    if (in_array($stageName, $groupStages)) {
                        $result[$userName][$groupName] += $count;
                        break;
                    }
                }
            }
        }

        return $result;
    }


}