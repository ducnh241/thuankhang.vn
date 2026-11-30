<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithFreezePane;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use ZipArchive;

/**
 * Khung chung cho các file Excel xuất từ trang quản trị (Laravel Excel / PhpSpreadsheet):
 *   - dòng tiêu đề in đậm, nền xám, cố định khi cuộn, có nút lọc;
 *   - chữ LUÔN ghi dạng chữ (nội dung bắt đầu bằng "=", "+", "-", "@" không bao giờ thành công thức), số ghi dạng số;
 *   - các cột khai báo ở linkColumns() có link http(s) thì thành liên kết bấm được.
 * Lớp con: query() / collection() (FromQuery / FromCollection…), headings(), map(), và tùy chọn columnFormats(),
 * columnWidths(), title().
 */
abstract class BaseExport extends DefaultValueBinder implements WithCustomValueBinder, WithEvents, WithFreezePane, WithHeadings, WithMapping, WithStyles
{
    /** PhpSpreadsheet cần phần mở rộng zip của PHP để ghi .xlsx. */
    public static function available(): bool
    {
        return class_exists(ZipArchive::class);
    }

    /** Chữ cột chứa link (VD ['G']). */
    protected function linkColumns(): array
    {
        return [];
    }

    public function bindValue(Cell $cell, mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_NUMERIC);

            return true;
        }
        if ($value === null || $value === '') {
            return parent::bindValue($cell, $value);
        }
        $cell->setValueExplicit(is_bool($value) ? ($value ? 'Có' : 'Không') : (string) $value, DataType::TYPE_STRING);

        return true;
    }

    public function freezePane(): string
    {
        return 'A2';
    }

    public function styles(Worksheet $sheet): ?array
    {
        return [1 => [
            'font' => ['bold' => true],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF2F2F2']],
        ]];
    }

    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $event) {
            $sheet = $event->getSheet()->getDelegate();
            $lastRow = $sheet->getHighestRow();
            $sheet->setAutoFilter('A1:'.$sheet->getHighestColumn().$lastRow);
            foreach ($this->linkColumns() as $column) {
                for ($row = 2; $row <= $lastRow; $row++) {
                    $cell = $sheet->getCell($column.$row);
                    $url = (string) $cell->getValueString();
                    if (preg_match('#^https?://#i', $url) && strlen($url) <= 2000) {
                        $cell->getHyperlink()->setUrl($url);
                        $cell->getStyle()->getFont()->setUnderline(true)->getColor()->setARGB('FF0563C1');
                    }
                }
            }
        }];
    }
}
