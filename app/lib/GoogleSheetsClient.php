<?php
namespace MyCom\GoogleDocs;

use MyCom\GoogleDocs\tools\WriteLog;

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
class GoogleSheetsClient
{
    var \Google_Client $client;
    var \Google_Service_Sheets $service;
    var string $pathKeyGoogle;
    var string $idSheet;

    protected array $stages = [
        'Новая',
        'В работе',
        'Подбор авто',
        'Выкуп авто',
        'В доставке',
        'Выдано',
        'Провалено',
    ];
    public function __construct($pathKeyGoogle,$idSheet)
    {
        $this->pathKeyGoogle = $pathKeyGoogle;
        $this->idSheet = $idSheet;

        try {
            $client = new \Google_Client();
            $this->client =  $client;

            $client->setAuthConfig($pathKeyGoogle);
            $client->setScopes([\Google_Service_Sheets::SPREADSHEETS]);

            $service = new \Google_Service_Sheets($client);
            $this->service = $service;
        } catch (\Google_Service_Exception $e) {
            WriteLog::writeLog("Google Service Error: " . $e->getMessage());
        } catch (\Google_Exception $e) {
            WriteLog::writeLog("Google Client Error: " . $e->getMessage());
        }
    }

    public function writeDayBlock($date, array $data): bool
    {
        // нормализуем дату
        if (!($date instanceof \DateTime)) {
            $dateObj = new \DateTime($date);
        } else {
            $dateObj = $date;
        }

        $sheetTitle = $this->getMonthSheetTitle($dateObj);
        try {
            $this->ensureSheetExists($sheetTitle);
            $existingRows = $this->getSheetRowCount($sheetTitle); // количество уже существующих строк
            $startRow = $existingRows + 2;

            $dateRowIndex = $startRow;
            $headerRowIndex = $startRow + 1;
            $dataStartRow = $startRow + 2;
            $namesCount = count($data);
            $dataEndRow = $namesCount > 0 ? ($dataStartRow + $namesCount - 1) : ($dataStartRow - 1);
            $totalsRowIndex = $dataEndRow + 1;
            $conversionStartRow = $totalsRowIndex + 1;

            // Формируем блок значений (последовательность строк)
            $values = [];

            // 1) строка с датой (в первой колонке)
            $values[] = ['Дата: ' . $dateObj->format('Y-m-d')];

            // 2) заголовок
            $header = array_merge(['Имена'], $this->stages, ['Всего']);
            $values[] = $header;

            // 3) строки данных по именам
            // приводим входной массив к порядку колонок
            $rowIndex = $dataStartRow;
            foreach ($data as $name => $stagesMap) {
                $row = [];
                $row[] = $name;
                foreach ($this->stages as $stageName) {
                    $val = isset($stagesMap[$stageName]) ? $stagesMap[$stageName] : 0;
                    // явный числовой тип
                    $row[] = is_numeric($val) ? (float)$val : 0;
                }
                // формула для колонки "Всего" (последняя колонка H) =SUM(B{row}:G{row})
                $colStart = $this->colLetter(1); // B
                $colEnd = $this->colLetter(count($this->stages)); // G
                $formula = sprintf('=SUM(%s%d:%s%d)', $colStart, $rowIndex, $colEnd, $rowIndex);
                $row[] = $formula;
                $values[] = $row;
                $rowIndex++;
            }

            // 4) строка итогов (суммы по колонкам)
            // если нет данных (namesCount == 0), поставим пустую строку и нули
            if ($namesCount > 0) {
                $totalsRow = [];
                $totalsRow[] = 'Всего';
                // для каждой стадии (B..G) формула =SUM(B{dataStart}:B{dataEnd})
                for ($i = 0; $i < count($this->stages); $i++) {
                    $col = $this->colLetter($i + 1); // 1 -> B
                    $formula = sprintf('=SUM(%s%d:%s%d)', $col, $dataStartRow, $col, $dataEndRow);
                    $totalsRow[] = $formula;
                }
                // итог по "Всего" (колонка H) = SUM(H{dataStart}:H{dataEnd})
                $colTotal = $this->colLetter(count($this->stages) + 1); // H
                $formulaTotal = sprintf('=SUM(%s%d:%s%d)', $colTotal, $dataStartRow, $colTotal, $dataEndRow);
                $totalsRow[] = $formulaTotal;
                $values[] = $totalsRow;
            } else {
                // если строк нет — добавим строку "Всего" с нулями
                $emptyTotals = array_merge(['Всего'], array_fill(0, count($this->stages), 0), [0]);
                $values[] = $emptyTotals;
            }

            // 5) Добавляем конверсии
            if ($namesCount > 0) {
                $conversionFormulas = [
                    'Конверсия В работе/Подбор' => sprintf(
                        '=IFERROR((SUM(%s%d:%s%d)/%s%d); 0)',
                        $this->colLetter(3), $totalsRowIndex, // D (Подбор авто)
                        $this->colLetter(6), $totalsRowIndex, // G (Выдано)
                        $this->colLetter(2), $totalsRowIndex  // C (В работе)
                    ),
                    'Конверсия Подбор/Выкуп' => sprintf(
                        '=IFERROR((SUM(%s%d:%s%d)/SUM(%s%d:%s%d)); 0)',
                        $this->colLetter(4), $totalsRowIndex, // E (Выкуп авто)
                        $this->colLetter(6), $totalsRowIndex, // G (Выдано)
                        $this->colLetter(3), $totalsRowIndex, // D (Подбор авто)
                        $this->colLetter(6), $totalsRowIndex  // G (Выдано)
                    ),
                    'Конверсия Всего/Провалено' => sprintf(
                        '=IFERROR((%s%d/%s%d); 0)',
                        $this->colLetter(7), $totalsRowIndex, // H (Провалено)
                        $this->colLetter(8), $totalsRowIndex  // I (Всего)
                    ),
                    'Конверсия Всего/Успех' => sprintf(
                        '=IFERROR((%s%d/%s%d); 0)',
                        $this->colLetter(6), $totalsRowIndex, // G (Выдано)
                        $this->colLetter(8), $totalsRowIndex  // I (Всего)
                    )
                ];

                foreach ($conversionFormulas as $label => $formula) {
                    $row = array_fill(0, count($this->stages) + 2, '');
                    $row[0] = $label;
                    $row[count($this->stages) + 1] = $formula;
                    $values[] = $row;
                }
            }
            // Теперь делаем append — вставим строки в лист, начиная с A{startRow}
            $range = $this->escapeSheetTitle($sheetTitle) . '!A' . $startRow;
            $body = new \Google_Service_Sheets_ValueRange(['values' => $values]);
            $params = [
                'valueInputOption' => 'USER_ENTERED',
                'insertDataOption' => 'INSERT_ROWS',
            ];
            $this->service->spreadsheets_values->append($this->idSheet, $range, $body, $params);

            return true;
        } catch (\Throwable $e) {
            WriteLog::writeLog("writeDayBlock error: " . $e->getMessage());
            return false;
        }
    }

    protected function getMonthSheetTitle(\DateTime $dt): string
    {
        return $dt->format('Y-m'); // можно заменить формат на 'F Y' для читаемости
    }

    protected function ensureSheetExists(string $title): void
    {
        $sheets = $this->getSheetsList();
        foreach ($sheets as $s => $t) {
            if ((string)$t->getTitle() === (string)$title) {
                return;
            }
        }

        // Если не найден — создаём
        $addSheetRequest = new \Google_Service_Sheets_AddSheetRequest([
            'properties' => ['title' => $title]
        ]);
        $request = new \Google_Service_Sheets_Request(['addSheet' => $addSheetRequest]);
        $batchUpdateRequest = new \Google_Service_Sheets_BatchUpdateSpreadsheetRequest([
            'requests' => [$request]
        ]);
        $this->service->spreadsheets->batchUpdate($this->idSheet, $batchUpdateRequest);
        // небольшая пауза безопасности (иногда новый лист создаётся не мгновенно)
        usleep(200000);
    }

    protected function getSheetsList(): array
    {
        $meta = $this->service->spreadsheets->get($this->idSheet);
        $sheets = $meta->getSheets();
        $out = [];
        foreach ($sheets as $s) {
            $out[] = $s->getProperties();
        }
        return $out;
    }

    protected function getSheetRowCount(string $sheetTitle): int
    {
        try {
            // получение всех значений листа
            $resp = $this->service->spreadsheets_values->get($this->idSheet, $sheetTitle);
            $values = $resp->getValues();
            return is_array($values) ? count($values) : 0;
        } catch (\Google_Service_Exception $e) {
            // 400 или иной код при пустом листе — считаем 0
            return 0;
        } catch (\Throwable $e) {
            WriteLog::writeLog("getSheetRowCount error: " . $e->getMessage());
            return 0;
        }
    }

    protected function colLetter(int $index): string
    {
        // index 0 -> A, 1 -> B ...
        // здесь предполагаем index < 26 (нам нужно до H)
        return chr(65 + $index);
    }

    protected function escapeSheetTitle(string $title): string
    {
        // если в названии апострофы — заменим
        $safe = str_replace("'", "\\'", $title);
        return "'" . $safe . "'";
    }

}