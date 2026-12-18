<?php

namespace App\Exports;

use App\Models\Product;
use App\Models\StockOpname;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\DefaultValueBinder;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Protection;

/**
 * The counting sheet of a draft stock opname (REQ-016): the products held in its warehouse, blind (no system
 * stock), with Stok fisik and Catatan prefilled from the draft. Columns are read back by position on upload.
 */
class StockOpnameTemplateExport extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithStrictNullComparison
{
    public function __construct(private readonly StockOpname $stockOpname, private readonly ?int $categoryId = null) {}

    /** The heading row in `$locale`; the upload accepts either language's. */
    public static function headingsIn(?string $locale = null): array
    {
        return trans('messages.stock.opname_template.headings', [], $locale);
    }

    public function headings(): array
    {
        return self::headingsIn();
    }

    public function array(): array
    {
        $items = $this->stockOpname->items()->get()->keyBy('product_id');

        return Product::query()
            ->join('product_warehouse', 'product_warehouse.product_id', '=', 'products.id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('product_warehouse.warehouse_id', $this->stockOpname->warehouse_id)
            ->when($this->categoryId, fn ($query, $categoryId) => $query->where('products.category_id', $categoryId))
            ->select('products.id', 'products.sku', 'products.title', 'categories.name as category_name')
            ->withUnitSymbol()
            ->orderBy('categories.name')
            ->orderBy('products.title')
            ->orderBy('products.id')
            ->get()
            ->map(fn (Product $product) => [
                $product->id,
                $product->sku,
                $product->title,
                $product->category_name ?? '',
                $product->unit_symbol ?? '',
                $items->get($product->id)?->physical_stock,
                $items->get($product->id)?->adjustment_reason,
            ])
            ->all();
    }

    // Fixed widths: auto-sizing 5,000 rows costs more than the download budget (REQ-016 BR-4) can spare.
    public function columnWidths(): array
    {
        return ['A' => 10, 'B' => 18, 'C' => 40, 'D' => 22, 'E' => 10, 'F' => 14, 'G' => 40];
    }

    // A text that starts with = + - or @ stays text: never a formula when the sheet opens in Excel (AC-05).
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value)) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function registerEvents(): array
    {
        return [
            // Sheet protection is a help, not security: the upload validates every row on the server.
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $sheet->getProtection()->setSheet(true);

                // REQ-016 R2: the "empty = not counted" hint travels with the file. A cell comment keeps the cells positional.
                $comment = $sheet->getComment('F1');
                $comment->getText()->createTextRun(__('messages.stock.opname_template.hint'));
                $comment->setWidth('220pt')->setHeight('60pt');

                $lastRow = $sheet->getHighestRow();
                if ($lastRow >= 2) {
                    $sheet->getStyle("F2:G{$lastRow}")->getProtection()->setLocked(Protection::PROTECTION_UNPROTECTED);
                }
            },
        ];
    }
}
