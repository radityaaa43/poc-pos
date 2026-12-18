<?php

namespace Tests\Feature\Inventory;

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Outlet;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditLogService;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/** REQ-016: the stock opname counting sheet, at its two HTTP endpoints (download, upload). */
class StockOpnameTemplateTest extends TestCase
{
    use RefreshDatabase;

    private const HEADING = ['ID', 'SKU', 'Nama', 'Kategori', 'Satuan', 'Stok fisik', 'Catatan'];

    private User $user;

    private Warehouse $warehouse;

    private StockOpname $opname;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['stock-opnames-access', 'stock-opnames-create', 'stock-opnames-finalize'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $outlet = Outlet::create(['code' => 'MAL', 'name' => 'Malabar', 'is_active' => true]);
        $this->warehouse = Warehouse::create([
            'code' => 'MAL', 'name' => 'Gudang Malabar', 'type' => 'branch',
            'is_active' => true, 'sort_order' => 0, 'outlet_id' => $outlet->id,
        ]);
        $this->user = $this->userWith(['stock-opnames-access', 'stock-opnames-create', 'stock-opnames-finalize'], $outlet);
        $this->unit = Unit::create(['code' => 'KGX', 'name' => 'Kilogram uji', 'symbol' => 'kg']);
        $this->opname = $this->draft();
    }

    // ---- download ---------------------------------------------------------------------------------------

    public function test_download_lists_the_warehouse_products_by_category_then_name_without_system_stock(): void
    {
        $sayur = $this->category('Sayur');
        $bumbu = $this->category('Bumbu');
        $bayam = $this->stocked('Bayam', 12, $sayur);
        $kunyit = $this->stocked('Kunyit', 30, $bumbu);
        $asam = $this->stocked('Asam', 5, $bumbu);
        $this->stocked('Barang gudang lain', 9, $sayur, $this->otherWarehouse());

        $sheet = $this->download($this->opname);

        $this->assertSame(self::HEADING, $sheet->toArray(null, false, false, false)[0]);
        $rows = $sheet->toArray(null, false, false, false);
        $this->assertEquals([$asam->id, $kunyit->id, $bayam->id], array_column(array_slice($rows, 1), 0));
        $this->assertSame([$kunyit->sku, 'Kunyit', 'Bumbu', 'kg', null, null], array_slice($rows[2], 1));
        $this->assertSame('G', $sheet->getHighestColumn(), 'no system stock or difference column');
        $this->assertSame(4, $sheet->getHighestRow());
    }

    public function test_download_can_be_limited_to_one_category(): void
    {
        $sayur = $this->category('Sayur');
        $bumbu = $this->category('Bumbu');
        $this->stocked('Bayam', 12, $sayur);
        $kunyit = $this->stocked('Kunyit', 30, $bumbu);

        $rows = $this->download($this->opname, ['category_id' => $bumbu->id])->toArray(null, false, false, false);

        $this->assertEquals([$kunyit->id], array_column(array_slice($rows, 1), 0));
    }

    public function test_download_carries_the_figures_and_notes_already_in_the_draft_and_keeps_a_zero(): void
    {
        $habis = $this->stocked('Cabai', 4);
        $selisih = $this->stocked('Garam', 10);
        $belum = $this->stocked('Lada', 3);
        $this->item($habis, 4, 0, 'Habis');
        $this->item($selisih, 10, 8, '2 pcs rusak');
        $this->item($belum, 3, null);

        $rows = array_slice($this->download($this->opname)->toArray(null, false, false, false), 1);
        $byId = array_column($rows, null, 0);

        $this->assertNotNull($byId[$habis->id][5], 'zero is a count, not an empty cell');
        $this->assertEquals(0, $byId[$habis->id][5]);
        $this->assertSame('Habis', $byId[$habis->id][6]);
        $this->assertEquals(8, $byId[$selisih->id][5]);
        $this->assertSame('2 pcs rusak', $byId[$selisih->id][6]);
        $this->assertSame([null, null], array_slice($byId[$belum->id], 5, 2));
        $this->assertSame('G', $this->download($this->opname)->getHighestColumn());
    }

    public function test_download_locks_the_identity_columns_names_the_file_and_follows_the_ui_language(): void
    {
        $this->stocked('Bayam', 12);

        $response = $this->actingAs($this->user)->get(route('stock-opnames.template.download', $this->opname));
        $disposition = $response->headers->get('content-disposition');
        $sheet = $this->open($response);

        $this->assertStringContainsString($this->opname->code, $disposition);
        $this->assertStringContainsString('gudang-malabar', $disposition);
        $this->assertTrue($sheet->getProtection()->getSheet());
        foreach (['A1', 'A2', 'E2', 'F1'] as $locked) {
            $this->assertNotSame('unprotected', $sheet->getStyle($locked)->getProtection()->getLocked(), $locked);
        }
        foreach (['F2', 'G2'] as $editable) {
            $this->assertSame('unprotected', $sheet->getStyle($editable)->getProtection()->getLocked(), $editable);
        }

        // The "empty = not counted" hint travels with the file as a comment on the Stok fisik heading.
        $this->assertSame('Kosong = tidak dihitung. Stok habis: tulis 0.', $sheet->getComment('F1')->getText()->getPlainText());

        $this->user->update(['locale' => 'en']);
        $english = $this->download($this->opname);
        $this->assertSame(['ID', 'SKU', 'Name', 'Category', 'Unit', 'Physical stock', 'Note'], $english->toArray(null, false, false, false)[0]);
        $this->assertSame('Empty = not counted. Write 0 for an item that has run out.', $english->getComment('F1')->getText()->getPlainText());
    }

    public function test_a_text_that_starts_like_a_formula_is_written_as_text(): void
    {
        $category = $this->category('-Bumbu');
        $product = $this->stocked('=HYPERLINK("http://x")', 5, $category);
        $product->update(['sku' => '+SKU']);
        $this->item($product, 5, 4, '@catatan');

        $sheet = $this->download($this->opname);

        foreach (['B2' => '+SKU', 'C2' => '=HYPERLINK("http://x")', 'D2' => '-Bumbu', 'G2' => '@catatan'] as $cell => $text) {
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell($cell)->getDataType(), $cell);
            $this->assertSame($text, $sheet->getCell($cell)->getValue(), $cell);
        }
    }

    // BR-4 speed (5 s download, 10 s upload) is read from the CI run, not asserted: wall-clock limits flake on shared runners.
    public function test_download_of_five_thousand_products_is_served_in_one_request(): void
    {
        $this->bulkProducts(5000);

        $response = $this->actingAs($this->user)->get(route('stock-opnames.template.download', $this->opname));

        $response->assertOk();
        $this->assertSame(5001, $this->open($response)->getHighestRow());
    }

    // ---- upload: the happy path -------------------------------------------------------------------------

    public function test_a_valid_upload_fills_updates_and_adds_items_without_touching_stock(): void
    {
        $existing = $this->stocked('Garam', 10);
        $fresh = $this->stocked('Gula', 7);
        $exact = $this->stocked('Kopi', 5);
        $skipped = $this->stocked('Lada', 3);
        $this->item($existing, 10, null);

        $response = $this->upload($this->opname, [
            $this->row($existing, 8, 'Rusak di rak'),
            $this->row($fresh, 9),
            $this->row($exact, 5, 'tidak dipakai'),
            $this->row($skipped, null, 'belum dihitung'),
        ]);

        $response->assertRedirect(route('stock-opnames.show', $this->opname));
        $response->assertSessionHas('success', '3 item diisi, 2 item baru ditambahkan, 1 item selisih belum punya alasan');
        $this->assertCount(3, $this->opname->items()->get());
        $this->assertItem($existing, 10, 8, -2, 'Rusak di rak');
        $this->assertItem($fresh, 7, 9, 2, null);
        $this->assertItem($exact, 5, 5, 0, null);
        $this->assertDatabaseMissing('stock_opname_items', ['product_id' => $skipped->id]);
        $this->assertSame('draft', $this->opname->fresh()->status);
        $this->assertSame(10, (int) DB::table('product_warehouse')->where('product_id', $existing->id)->value('stock'));
        $this->assertSame(10, $existing->fresh()->stock);
    }

    public function test_a_difference_keeps_its_reason_unless_a_new_note_replaces_it_or_the_count_matches(): void
    {
        $keeps = $this->stocked('Garam', 10);
        $replaces = $this->stocked('Gula', 10);
        $clears = $this->stocked('Kopi', 10);
        $this->item($keeps, 10, 7, 'Lama');
        $this->item($replaces, 10, 7, 'Lama');
        $this->item($clears, 10, 7, 'Lama');

        $this->upload($this->opname, [$this->row($keeps, 6), $this->row($replaces, 6, 'Baru'), $this->row($clears, 10, 'Baru')]);

        $this->assertItem($keeps, 10, 6, -4, 'Lama');
        $this->assertItem($replaces, 10, 6, -4, 'Baru');
        $this->assertItem($clears, 10, 10, 0, null);
    }

    public function test_the_same_file_twice_leaves_the_draft_as_after_the_first_and_a_later_file_erases_nothing(): void
    {
        $garam = $this->stocked('Garam', 10);
        $gula = $this->stocked('Gula', 7);
        $file = $this->xlsx([$this->row($garam, 8, 'Rusak'), $this->row($gula, 9, 'Lebih')]);

        $this->uploadFile($this->opname, $file);
        $before = $this->opname->items()->orderBy('id')->get(['id', 'product_id', 'system_stock', 'physical_stock', 'difference', 'adjustment_reason'])->toArray();
        $second = $this->uploadFile($this->opname, $file);

        $second->assertSessionHas('success', '2 item diisi, 0 item baru ditambahkan, 0 item selisih belum punya alasan');
        $this->assertSame($before, $this->opname->items()->orderBy('id')->get(['id', 'product_id', 'system_stock', 'physical_stock', 'difference', 'adjustment_reason'])->toArray());

        $this->upload($this->opname, [$this->row($garam, null), $this->row($gula, 11)]);
        $this->assertItem($garam, 10, 8, -2, 'Rusak');
        $this->assertItem($gula, 7, 11, 4, 'Lebih');
    }

    public function test_numbers_as_text_or_with_a_zero_decimal_are_accepted_and_an_empty_stock_is_never_zero(): void
    {
        $text = $this->stocked('Garam', 10);
        $decimal = $this->stocked('Gula', 10);
        $empty = $this->stocked('Kopi', 10);
        $this->item($empty, 10, 6, 'Dihitung');

        $this->upload($this->opname, [$this->row($text, '12'), $this->row($decimal, 12.0), $this->row($empty, ' ')]);

        $this->assertItem($text, 10, 12, 2, null);
        $this->assertItem($decimal, 10, 12, 2, null);
        $this->assertItem($empty, 10, 6, -4, 'Dihitung');
    }

    public function test_the_last_of_two_uploads_wins_on_a_row_both_filled_and_each_applies_whole(): void
    {
        $garam = $this->stocked('Garam', 10);
        $gula = $this->stocked('Gula', 10);
        $kopi = $this->stocked('Kopi', 10);

        $this->upload($this->opname, [$this->row($garam, 1, 'A'), $this->row($gula, 2, 'A')]);
        $this->upload($this->opname, [$this->row($gula, 3, 'B'), $this->row($kopi, 4, 'B')]);

        $this->assertItem($garam, 10, 1, -9, 'A');
        $this->assertItem($gula, 10, 3, -7, 'B');
        $this->assertItem($kopi, 10, 4, -6, 'B');
        $this->assertSame(2, AuditLog::where('event', 'stock.opname.template_uploaded')->count());
    }

    public function test_the_upload_is_audited_once_without_keeping_the_file(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $existing = $this->stocked('Garam', 10);
        $fresh = $this->stocked('Gula', 7);
        $this->item($existing, 10, null);

        $this->actingAs($this->user)->from(route('stock-opnames.show', $this->opname))->post(
            route('stock-opnames.template.upload', $this->opname),
            ['file' => UploadedFile::fake()->createWithContent('hitungan-gudang.xlsx', $this->xlsx([$this->row($existing, 10), $this->row($fresh, 7)]))]
        );

        $log = AuditLog::where('event', 'stock.opname.template_uploaded')->sole();
        $this->assertSame($this->user->id, $log->user_id);
        $this->assertSame($this->opname->id, (int) $log->auditable_id);
        $this->assertEquals(['code' => $this->opname->code, 'warehouse_id' => $this->warehouse->id, 'warehouse' => 'Gudang Malabar', 'file_name' => 'hitungan-gudang.xlsx', 'rows_filled' => 2, 'items_added' => 1], $log->meta);
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_an_upload_of_five_thousand_rows_is_applied_in_one_request(): void
    {
        $products = $this->bulkProducts(5000);
        $file = $this->xlsx($products->map(fn (Product $product) => $this->row($product, 3))->all());

        $response = $this->uploadFile($this->opname, $file);

        $response->assertSessionHas('success');
        $this->assertSame(5000, $this->opname->items()->count());
    }

    // ---- upload: refusals leave the draft untouched -----------------------------------------------------

    public function test_a_bad_row_rejects_the_whole_file_with_each_row_number_and_cause(): void
    {
        $good = $this->stocked('Garam', 10);
        $other = $this->stocked('Gula', 10);
        $elsewhere = $this->stocked('Kopi', 10, null, $this->otherWarehouse());
        $this->item($good, 10, 7, 'Lama');
        $before = $this->opname->items()->get()->toArray();

        $response = $this->upload($this->opname, [
            $this->row($good, 5, 'Baru'),             // row 2: fine
            [999999, 'X', 'Hantu', 'K', 'kg', 3, null],   // row 3: unknown ID
            $this->row($elsewhere, 3),                // row 4: product not in this warehouse
            $this->row($other, 4),                    // row 5: fine
            $this->row($other, 6),                    // row 6: repeated ID
            $this->row($good, 12.5),                  // row 7: repeated + decimal
            $this->row($other, -1),                   // row 8: repeated + negative
            [null, '', '', '', '', 'abc', null],      // row 9: no ID, text stock
            $this->row($this->stocked('Lada', 1), 2, str_repeat('x', 256)), // row 10: note too long
        ]);

        $response->assertSessionHasErrors([
            'rows.3' => 'Baris 3: ID produk tidak dikenal',
            'rows.4' => 'Baris 4: Produk tidak ada di gudang sesi ini',
            'rows.6' => 'Baris 6: ID sudah muncul di baris 5',
            'rows.7' => 'Baris 7: ID sudah muncul di baris 2; Stok fisik harus bilangan bulat 0 atau lebih',
            'rows.8' => 'Baris 8: ID sudah muncul di baris 5; Stok fisik harus bilangan bulat 0 atau lebih',
            'rows.9' => 'Baris 9: ID produk tidak dikenal; Stok fisik harus bilangan bulat 0 atau lebih',
            'rows.10' => 'Baris 10: Catatan lebih dari 255 karakter',
        ]);
        $this->assertSame($before, $this->opname->items()->get()->toArray());
        $this->assertSame(0, AuditLog::where('event', 'stock.opname.template_uploaded')->count());
    }

    public function test_every_bad_row_is_listed_however_many_there_are(): void
    {
        $rows = [];
        $expected = [];
        for ($i = 0; $i < 150; $i++) {
            $rows[] = [900000 + $i, 'X', 'Hantu', 'K', 'kg', 3, null];
            $expected['rows.'.($i + 2)] = 'Baris '.($i + 2).': ID produk tidak dikenal';
        }

        $response = $this->upload($this->opname, $rows);

        $response->assertSessionHasErrors($expected);
        $this->assertCount(150, session('errors')->getBag('default')->keys());
        $this->assertSame(0, $this->opname->items()->count());
    }

    public function test_the_row_errors_follow_the_ui_language(): void
    {
        $this->user->update(['locale' => 'en']);

        $this->upload($this->opname, [[999999, 'X', 'Ghost', 'K', 'kg', 3, null]])
            ->assertSessionHasErrors(['rows.2' => 'Row 2: Unknown product ID']);

        $this->upload($this->opname, [], [])->assertSessionHasErrors(['file' => 'The columns do not match the template. Download the template from this session.']);
    }

    public function test_the_english_summary_reads_the_same_for_one_item_or_many(): void
    {
        $this->user->update(['locale' => 'en']);
        $garam = $this->stocked('Garam', 10);

        $this->upload($this->opname, [$this->row($garam, 8)])
            ->assertSessionHas('success', 'Filled: 1 · New: 1 · Differences without a reason: 1');
    }

    public function test_a_failure_midway_leaves_the_draft_as_it_was(): void
    {
        $garam = $this->stocked('Garam', 10);
        $gula = $this->stocked('Gula', 7);
        $this->item($garam, 10, 9, 'Lama');
        $before = $this->opname->items()->get()->toArray();
        $this->mock(AuditLogService::class)->shouldReceive('log')->andThrow(new RuntimeException('disk full'));
        $this->withoutExceptionHandling();

        try {
            $this->upload($this->opname, [$this->row($garam, 1, 'Baru'), $this->row($gula, 2, 'Baru')]);
            $this->fail('the upload should have failed');
        } catch (RuntimeException) {
            // expected: the audit write is the last step, after every item was written
        }

        $this->assertSame($before, $this->opname->items()->get()->toArray());
    }

    #[DataProvider('fileLevelRefusals')]
    public function test_a_file_that_is_not_the_template_is_refused_with_its_cause(string $message, Closure $upload): void
    {
        $garam = $this->stocked('Garam', 10);
        $this->item($garam, 10, 7, 'Lama');
        $before = $this->opname->items()->get()->toArray();

        $response = $this->actingAs($this->user)->from(route('stock-opnames.show', $this->opname))
            ->post(route('stock-opnames.template.upload', $this->opname), ['file' => $upload($this, $garam)]);

        $response->assertSessionHasErrors(['file' => $message]);
        $this->assertSame($before, $this->opname->items()->get()->toArray());
        $this->assertSame(0, AuditLog::where('event', 'stock.opname.template_uploaded')->count());
    }

    public static function fileLevelRefusals(): array
    {
        return [
            'not xlsx' => ['File harus berformat .xlsx.', fn () => UploadedFile::fake()->createWithContent('hitung.csv', "ID,Stok fisik\n1,2\n")],
            'over 2 MB' => ['Ukuran file maksimal 2 MB.', fn () => UploadedFile::fake()->create('besar.xlsx', 2049)],
            'xlsx in name only' => ['File tidak dapat dibaca sebagai .xlsx.', fn () => UploadedFile::fake()->createWithContent('palsu.xlsx', 'bukan zip')],
            'no file' => ['Pilih file .xlsx hasil hitung.', fn () => null],
            'other columns' => ['Susunan kolom tidak sesuai template. Unduh template dari sesi ini.', fn (self $t, Product $p) => $t->fakeUpload($t->xlsx([[$p->id, 5]], ['Kode', 'Jumlah']))],
            'no counted row' => ['Tidak ada baris dengan Stok fisik terisi.', fn (self $t, Product $p) => $t->fakeUpload($t->xlsx([$t->row($p, null, 'catatan saja')]))],
            'over 5000 rows' => ['File berisi lebih dari 5.000 baris data.', fn (self $t, Product $p) => $t->fakeUpload($t->xlsx(array_fill(0, 5001, $t->row($p, 1))))],
        ];
    }

    public function test_five_thousand_data_rows_are_accepted_and_blank_trailing_rows_do_not_count(): void
    {
        $garam = $this->stocked('Garam', 10);
        $rows = array_fill(0, 4999, $this->row($garam, null));
        $rows[] = $this->row($garam, 8, 'Rusak');
        $rows[] = ['', '', '', '', '', '', ''];

        $this->uploadFile($this->opname, $this->xlsx($rows))->assertSessionHas('success', '1 item diisi, 1 item baru ditambahkan, 0 item selisih belum punya alasan');
    }

    public function test_rows_match_by_id_so_a_renamed_product_still_matches_and_a_removed_one_is_an_error(): void
    {
        $renamed = $this->stocked('Garam', 10);
        $deleted = $this->stocked('Gula', 10);
        $detached = $this->stocked('Kopi', 10);
        $file = $this->xlsx([$this->row($renamed, 8, 'x'), $this->row($deleted, 8, 'x'), $this->row($detached, 8, 'x')]);

        $renamed->update(['title' => 'Garam Halus']);
        $deleted->delete();
        $detached->warehouses()->detach($this->warehouse->id);
        $response = $this->uploadFile($this->opname, $file);

        $response->assertSessionHasErrors(['rows.3' => 'Baris 3: ID produk tidak dikenal', 'rows.4' => 'Baris 4: Produk tidak ada di gudang sesi ini']);
        $this->assertSame(0, $this->opname->items()->count());

        $this->uploadFile($this->opname, $this->xlsx([$this->row($renamed, 8, 'x')]))->assertSessionHas('success');
        $this->assertItem($renamed, 10, 8, -2, 'x');
    }

    // ---- status, permission, concurrency ----------------------------------------------------------------

    public function test_a_finalized_session_refuses_download_and_upload_without_changes(): void
    {
        $garam = $this->stocked('Garam', 10);
        $this->item($garam, 10, 8, 'Rusak');
        $this->opname->update(['status' => 'finalized']);
        $before = $this->opname->items()->get()->toArray();

        $this->actingAs($this->user)->from(route('stock-opnames.show', $this->opname))
            ->get(route('stock-opnames.template.download', $this->opname))
            ->assertSessionHasErrors(['stock_opname' => 'Sesi stock opname sudah final.']);
        $this->upload($this->opname, [$this->row($garam, 1, 'Baru')])
            ->assertSessionHasErrors(['stock_opname' => 'Sesi stock opname sudah final.']);

        $this->assertSame($before, $this->opname->items()->get()->toArray());
        $this->assertSame(0, AuditLog::where('event', 'stock.opname.template_uploaded')->count());
    }

    public function test_an_upload_that_lands_after_a_concurrent_finalize_is_refused_the_same_way(): void
    {
        $garam = $this->stocked('Garam', 10);
        $file = $this->xlsx([$this->row($garam, 8, 'Rusak')]);
        // The session is draft when the request loads it; another user finalizes just before the upload takes its lock.
        $selects = 0;
        DB::beforeExecuting(function (string $sql) use (&$selects) {
            if (preg_match('/^select \* from [`"]stock_opnames[`"] where .*id/', $sql) && ++$selects === 2) {
                DB::table('stock_opnames')->update(['status' => 'finalized']);
            }
        });

        $response = $this->uploadFile($this->opname, $file);

        $this->assertSame(2, $selects, 'route binding, then the locking read');
        $response->assertSessionHasErrors(['stock_opname' => 'Sesi stock opname sudah final.']);
        $this->assertSame(0, $this->opname->items()->count());
        $this->assertSame(0, AuditLog::where('event', 'stock.opname.template_uploaded')->count());
    }

    public function test_without_the_create_permission_or_the_warehouse_both_endpoints_answer_403(): void
    {
        $garam = $this->stocked('Garam', 10);
        $viewer = $this->userWith(['stock-opnames-access'], $this->user->outlets()->first());
        $outsider = $this->userWith(['stock-opnames-access', 'stock-opnames-create'], Outlet::create(['code' => 'PUT', 'name' => 'Puter', 'is_active' => true]));

        foreach ([$viewer, $outsider] as $user) {
            $this->actingAs($user)->get(route('stock-opnames.template.download', $this->opname))->assertForbidden();
            $this->upload($this->opname, [$this->row($garam, 1)], user: $user)->assertForbidden();
        }
        $this->assertSame(0, $this->opname->items()->count());
    }

    public function test_a_draft_made_with_the_screen_before_the_release_round_trips_through_the_template(): void
    {
        $garam = $this->stocked('Garam', 10);
        $this->actingAs($this->user)->post(route('stock-opnames.items.store', $this->opname), ['product_id' => $garam->id]);
        $finalized = $this->draft();
        $finalized->update(['status' => 'finalized']);

        $row = $this->download($this->opname)->toArray(null, false, false, false)[1];
        $row[5] = 6;
        $row[6] = 'Tumpah';
        $this->uploadFile($this->opname, $this->xlsx([$row]))->assertSessionHas('success', '1 item diisi, 0 item baru ditambahkan, 0 item selisih belum punya alasan');

        $this->assertItem($garam, 10, 6, -4, 'Tumpah');
        $this->assertSame(0, $finalized->items()->count());
    }

    // ---- finalize is unchanged --------------------------------------------------------------------------

    public function test_finalizing_an_uploaded_draft_behaves_as_for_a_hand_filled_one(): void
    {
        $short = $this->stocked('Garam', 10);
        $exact = $this->stocked('Gula', 7);
        $untouched = $this->stocked('Lada', 3);
        $this->item($untouched, 3, null);
        $this->upload($this->opname, [$this->row($short, 8), $this->row($exact, 7)]);
        $show = route('stock-opnames.show', $this->opname);

        $this->actingAs($this->user)->from($show)->post(route('stock-opnames.finalize', $this->opname))->assertInvalid(['finalize']);
        $this->assertSame('draft', $this->opname->fresh()->status);

        $shortItem = $this->opname->items()->where('product_id', $short->id)->first();
        $this->actingAs($this->user)->from($show)->patch(route('stock-opnames.items.update', [$this->opname, $shortItem]), ['physical_stock' => 8, 'adjustment_reason' => 'Rusak']);
        $this->actingAs($this->user)->from($show)->post(route('stock-opnames.finalize', $this->opname))->assertRedirect($show);

        $this->assertSame('finalized', $this->opname->fresh()->status);
        $this->assertSame(8, (int) DB::table('product_warehouse')->where('product_id', $short->id)->value('stock'));
        $this->assertSame(8, $short->fresh()->stock);
        $this->assertSame(3, $untouched->fresh()->stock);
        $this->assertDatabaseHas('stock_mutations', ['product_id' => $short->id, 'reference_type' => 'stock_opname', 'reference_id' => $this->opname->id, 'stock_before' => 10, 'stock_after' => 8]);
        $this->assertDatabaseMissing('stock_mutations', ['product_id' => $untouched->id, 'reference_type' => 'stock_opname']);
    }

    public function test_finalize_applies_what_an_upload_committed_just_before_its_lock(): void
    {
        $garam = $this->stocked('Garam', 10);
        $this->item($garam, 10, 9, 'Susut');
        // Finalize has loaded the session when an upload lands: it changes the count before finalize takes its lock.
        $selects = 0;
        DB::beforeExecuting(function (string $sql) use (&$selects, $garam) {
            if (preg_match('/^select \* from [`"]stock_opnames[`"] where .*id/', $sql) && ++$selects === 2) {
                DB::table('stock_opname_items')->where('product_id', $garam->id)->update(['physical_stock' => 4, 'difference' => -6, 'adjustment_reason' => 'Tumpah']);
            }
        });

        $this->actingAs($this->user)->from(route('stock-opnames.show', $this->opname))->post(route('stock-opnames.finalize', $this->opname))->assertSessionHasNoErrors();

        $this->assertSame(3, $selects, 'route binding, the locking read, the refresh after the commit');
        $this->assertSame(4, (int) DB::table('product_warehouse')->where('product_id', $garam->id)->value('stock'));
        $this->assertDatabaseHas('stock_mutations', ['product_id' => $garam->id, 'reference_type' => 'stock_opname', 'stock_before' => 10, 'stock_after' => 4]);
    }

    public function test_finalize_refuses_a_session_another_user_finalized_just_before_its_lock(): void
    {
        $garam = $this->stocked('Garam', 10);
        $this->item($garam, 10, 8, 'Rusak');
        $selects = 0;
        DB::beforeExecuting(function (string $sql) use (&$selects) {
            if (preg_match('/^select \* from [`"]stock_opnames[`"] where .*id/', $sql) && ++$selects === 2) {
                DB::table('stock_opnames')->update(['status' => 'finalized']);
            }
        });

        $this->actingAs($this->user)->from(route('stock-opnames.show', $this->opname))->post(route('stock-opnames.finalize', $this->opname))
            ->assertSessionHasErrors(['stock_opname' => 'Sesi stock opname yang sudah final tidak dapat diubah.']);

        $this->assertSame(10, (int) DB::table('product_warehouse')->where('product_id', $garam->id)->value('stock'));
        $this->assertDatabaseMissing('stock_mutations', ['product_id' => $garam->id, 'reference_type' => 'stock_opname']);
    }

    public function test_every_template_text_exists_in_both_languages(): void
    {
        $keys = fn (string $locale) => array_keys(Arr::dot(trans('messages.stock.opname_template', [], $locale)));

        $this->assertNotEmpty($keys('id'));
        $this->assertSame($keys('id'), $keys('en'));
    }

    // ---- helpers ----------------------------------------------------------------------------------------

    private function userWith(array $permissions, Outlet $outlet): User
    {
        $user = User::factory()->create(['locale' => 'id']);
        $user->markEmailAsVerified();
        $user->outlets()->attach($outlet->id, ['is_default' => true]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    private function draft(): StockOpname
    {
        return StockOpname::create([
            'code' => 'SO-'.Str::upper(Str::random(8)), 'warehouse_id' => $this->warehouse->id,
            'status' => 'draft', 'created_by' => $this->user->id,
        ]);
    }

    private function otherWarehouse(): Warehouse
    {
        return Warehouse::firstOrCreate(['code' => 'OTH'], [
            'name' => 'Gudang lain', 'type' => 'branch', 'is_active' => true, 'sort_order' => 1,
            'outlet_id' => Outlet::create(['code' => 'OTH', 'name' => 'Lain', 'is_active' => true])->id,
        ]);
    }

    private function category(string $name): Category
    {
        return Category::create(['name' => $name, 'description' => 'uji', 'image' => 'category.png']);
    }

    private function stocked(string $title, int $stock, ?Category $category = null, ?Warehouse $warehouse = null): Product
    {
        $product = Product::create([
            'category_id' => ($category ?? $this->category('Umum '.Str::random(4)))->id, 'image' => 'product.png',
            'barcode' => 'BRC-'.Str::upper(Str::random(10)), 'sku' => 'SKU-'.Str::upper(Str::random(8)),
            'title' => $title, 'description' => 'uji', 'buy_price' => 1000, 'sell_price' => 2000,
            'stock' => $stock, 'tax_rate' => 0,
        ]);
        $product->units()->attach($this->unit->id, ['is_base' => true, 'conversion_factor' => 1, 'buy_price' => 1000, 'sell_price' => 2000]);
        $product->warehouses()->attach(($warehouse ?? $this->warehouse)->id, ['stock' => $stock, 'avg_cost' => 1000]);

        return $product;
    }

    /** Products and stock rows for the speed checks, inserted in bulk. */
    private function bulkProducts(int $count)
    {
        $category = $this->category('Massal');
        $now = now();
        foreach (array_chunk(range(1, $count), 500) as $chunk) {
            Product::insert(array_map(fn ($n) => [
                'category_id' => $category->id, 'image' => 'product.png', 'barcode' => "BULK-{$n}", 'sku' => "BULK-{$n}",
                'title' => "Bahan {$n}", 'description' => 'uji', 'buy_price' => 1000, 'sell_price' => 2000,
                'stock' => 10, 'tax_rate' => 0, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }
        $products = Product::where('category_id', $category->id)->orderBy('id')->get();
        foreach ($products->chunk(500) as $chunk) {
            DB::table('product_warehouse')->insert($chunk->map(fn (Product $product) => [
                'product_id' => $product->id, 'warehouse_id' => $this->warehouse->id, 'stock' => 10, 'avg_cost' => 1000,
                'created_at' => $now, 'updated_at' => $now,
            ])->all());
            DB::table('product_units')->insert($chunk->map(fn (Product $product) => [
                'product_id' => $product->id, 'unit_id' => $this->unit->id, 'is_base' => true, 'conversion_factor' => 1,
                'buy_price' => 1000, 'sell_price' => 2000, 'created_at' => $now, 'updated_at' => $now,
            ])->all());
        }

        return $products;
    }

    private function item(Product $product, int $system, ?int $physical, ?string $reason = null): StockOpnameItem
    {
        return $this->opname->items()->create([
            'product_id' => $product->id, 'system_stock' => $system, 'physical_stock' => $physical,
            'difference' => $physical === null ? null : $physical - $system, 'adjustment_reason' => $reason,
        ]);
    }

    private function assertItem(Product $product, int $system, int $physical, int $difference, ?string $reason): void
    {
        $item = $this->opname->items()->where('product_id', $product->id)->sole();

        $this->assertSame([$system, $physical, $difference, $reason], [$item->system_stock, $item->physical_stock, $item->difference, $item->adjustment_reason]);
    }

    /** A sheet row as the template has it, for the product, with the counted stock and the note. */
    public function row(Product $product, int|float|string|null $physical, ?string $note = null): array
    {
        return [$product->id, $product->sku, $product->title, 'Kategori', 'kg', $physical, $note];
    }

    /** The bytes of a real .xlsx: strings stay strings, numbers stay numbers, null stays an empty cell. */
    public function xlsx(array $rows, ?array $heading = null): string
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        foreach ([$heading ?? self::HEADING, ...$rows] as $r => $cells) {
            foreach (array_values($cells) as $c => $value) {
                if ($value !== null) {
                    $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($c + 1).($r + 1), $value, is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'opname');
        (new XlsxWriter($spreadsheet))->save($path);
        $bytes = file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    public function fakeUpload(string $bytes): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('hitung.xlsx', $bytes);
    }

    private function upload(StockOpname $opname, array $rows, ?array $heading = null, ?User $user = null): TestResponse
    {
        return $this->uploadFile($opname, $this->xlsx($rows, $heading), $user);
    }

    private function uploadFile(StockOpname $opname, string $bytes, ?User $user = null): TestResponse
    {
        return $this->actingAs($user ?? $this->user)->from(route('stock-opnames.show', $opname))
            ->post(route('stock-opnames.template.upload', $opname), ['file' => $this->fakeUpload($bytes)]);
    }

    private function download(StockOpname $opname, array $query = []): Worksheet
    {
        return $this->open($this->actingAs($this->user)->get(route('stock-opnames.template.download', [$opname, ...$query])));
    }

    private function open(TestResponse $response): Worksheet
    {
        $response->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $response->baseResponse);

        return (new XlsxReader)->load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
    }
}
