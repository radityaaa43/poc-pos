<?php

namespace App\Imports;

use App\Exports\StockOpnameTemplateExport;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\ToArray;
use Maatwebsite\Excel\Excel as ExcelType;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Reads a filled stock opname template (REQ-016) by column position: ID, SKU, Nama, Kategori, Satuan,
 * Stok fisik, Catatan. Only rows with a Stok fisik count; the rest of the sheet is ignored.
 */
class StockOpnameTemplateImport implements ToArray
{
    public const MAX_ROWS = 5000;

    // products.id is an unsigned bigint, but Excel keeps numbers as doubles: 2^53 is the largest ID it can hold exactly.
    private const MAX_PRODUCT_ID = 9007199254740991;

    // stock_opname_items.physical_stock is a signed 32-bit integer column.
    private const MAX_STOCK = 2147483647;

    public function array(array $array): void {}

    /**
     * File-level checks first (a ValidationException on `file`), then every counted row. Returns the counted
     * rows keyed by Excel row number, and the cell-level causes per row, so the caller can add its own.
     *
     * @return array{rows: array<int, array{id: ?int, physical: ?int, note: ?string}>, errors: array<int, list<string>>}
     */
    public function read(UploadedFile $file): array
    {
        try {
            $sheet = Excel::toArray($this, $file, null, ExcelType::XLSX)[0] ?? [];
        } catch (\Exception) { // a corrupt or fake .xlsx surfaces as several reader exception types
            $this->refuse('unreadable');
        }

        $this->checkLayout($sheet[0] ?? []);

        $data = array_slice($sheet, 1, null, true);
        while ($data !== [] && $this->isBlank(end($data))) {
            array_pop($data);
        }
        if (count($data) > self::MAX_ROWS) {
            $this->refuse('too_many_rows', ['max' => number_format(self::MAX_ROWS, 0, ',', '.')]);
        }

        $rows = [];
        $errors = [];
        $firstRowOfId = [];
        foreach ($data as $index => $cells) {
            if ($this->isBlankCell($cells[5] ?? null)) {
                continue; // not counted: nothing to validate, nothing to apply
            }

            $row = $index + 1;
            $id = $this->whole($cells[0] ?? null, self::MAX_PRODUCT_ID);
            $physical = $this->whole($cells[5], self::MAX_STOCK);
            $note = trim((string) ($cells[6] ?? ''));

            if ($id === null) {
                $errors[$row][] = __('messages.stock.opname_template.row.unknown_id');
            } elseif (isset($firstRowOfId[$id])) {
                $errors[$row][] = __('messages.stock.opname_template.row.duplicate', ['first' => $firstRowOfId[$id]]);
            } else {
                $firstRowOfId[$id] = $row;
            }
            if ($physical === null) {
                $errors[$row][] = __('messages.stock.opname_template.row.physical');
            }
            if (mb_strlen($note) > 255) {
                $errors[$row][] = __('messages.stock.opname_template.row.note_too_long');
            }

            $rows[$row] = ['id' => $id, 'physical' => $physical, 'note' => $note === '' ? null : $note];
        }

        if ($rows === []) {
            $this->refuse('no_counted_row');
        }

        return ['rows' => $rows, 'errors' => $errors];
    }

    /** The heading row must be the template's, in either language (a counter may switch language after download). */
    private function checkLayout(array $heading): void
    {
        $cells = array_map(fn ($cell) => mb_strtolower(trim((string) $cell)), array_slice($heading, 0, 7));

        foreach (['id', 'en'] as $locale) {
            if ($cells === array_map('mb_strtolower', StockOpnameTemplateExport::headingsIn($locale))) {
                return;
            }
        }

        $this->refuse('layout');
    }

    /** A whole number from 0 up to `$max` as Excel hands it over: 12, 12.0 or the text "12"; otherwise null. */
    private function whole(mixed $value, int $max): ?int
    {
        if (is_string($value)) {
            $value = trim($value);
            if (! preg_match('/^\d+$/', $value)) {
                return null;
            }
            $value = (float) $value;
        }

        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return $value >= 0 && $value <= $max && floor($value) == $value ? (int) $value : null;
    }

    private function isBlankCell(mixed $cell): bool
    {
        return $cell === null || trim((string) $cell) === '';
    }

    private function isBlank(array $cells): bool
    {
        return array_filter($cells, fn ($cell) => ! $this->isBlankCell($cell)) === [];
    }

    private function refuse(string $cause, array $replace = []): never
    {
        throw ValidationException::withMessages([
            'file' => __("messages.stock.opname_template.file.{$cause}", $replace),
        ]);
    }
}
