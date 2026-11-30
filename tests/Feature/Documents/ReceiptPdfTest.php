<?php

namespace Tests\Feature\Documents;

use App\Models\Outlet;
use App\Models\Transaction;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ReceiptPdfTest extends TestCase
{
    use RefreshDatabase;

    public function test_receipt_pdf_renders_in_both_sizes(): void
    {
        $outlet = Outlet::create(['code' => 'RCP', 'name' => 'Receipt']);
        $warehouse = Warehouse::create([
            'code' => 'WH-RCP',
            'name' => 'Warehouse',
            'type' => 'branch',
            'is_active' => true,
            'sort_order' => 0,
            'outlet_id' => $outlet->id,
        ]);
        $user = User::factory()->create();
        $user->markEmailAsVerified();
        $user->outlets()->attach($outlet->id, ['is_default' => true]);
        $user->givePermissionTo(Permission::firstOrCreate(['name' => 'transactions-access', 'guard_name' => 'web']));
        $transaction = Transaction::create([
            'cashier_id' => $user->id,
            'warehouse_id' => $warehouse->id,
            'invoice' => 'INV-RECEIPT-PDF',
            'cash' => 10000,
            'change' => 0,
            'discount' => 0,
            'grand_total' => 10000,
            'total' => 10000,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);

        foreach (['58', '80'] as $size) {
            $this->actingAs($user)
                ->get(route('pdf.transactions.receipt', [$transaction->invoice, $size]))
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');
        }

        // 80mm is the route default
        $this->actingAs($user)
            ->get(route('pdf.transactions.receipt', $transaction->invoice))
            ->assertOk();
    }

    /** REQ-010: the cash due and its rounding print in both sizes; an old sale (0) has neither line. */
    public function test_cash_rounding_lines_print_in_both_sizes_and_languages(): void
    {
        $sale = $this->sale(['grand_total' => 47250, 'total' => 47250, 'cash' => 47500, 'change' => 0, 'cash_rounding' => 250]);

        foreach (['58' => 'pdf.receipt_58', '80' => 'pdf.receipt_80'] as $size => $view) {
            // 58 mm is written in Indonesian; 80 mm follows the locale.
            $this->assertMatchesRegularExpression('/Total tunai\s*Rp\s*47\.500/', $this->text($view, $sale, 'id'), "receipt_{$size} id due");
            $this->assertMatchesRegularExpression('/Pembulatan\s*\+Rp\s*250/', $this->text($view, $sale, 'id'), "receipt_{$size} id rounding");
        }

        $english = $this->text('pdf.receipt_80', $sale, 'en');
        $this->assertMatchesRegularExpression('/Cash total\s*Rp\s*47\.500/', $english);
        $this->assertMatchesRegularExpression('/Rounding\s*\+Rp\s*250/', $english);
    }

    public function test_old_sale_has_no_rounding_line(): void
    {
        $sale = $this->sale(['grand_total' => 10000, 'total' => 10000, 'cash' => 10000, 'change' => 0, 'cash_rounding' => 0]);

        foreach (['58' => 'pdf.receipt_58', '80' => 'pdf.receipt_80'] as $size => $view) {
            foreach (['id', 'en'] as $locale) {
                $text = $this->text($view, $sale, $locale);
                $this->assertStringNotContainsString('Pembulatan', $text, "receipt_{$size} {$locale}");
                $this->assertStringNotContainsString('Rounding', $text, "receipt_{$size} {$locale}");
            }
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function sale(array $overrides): Transaction
    {
        $user = User::factory()->create();

        return Transaction::create($overrides + [
            'cashier_id' => $user->id,
            'warehouse_id' => Warehouse::create([
                'code' => 'WH-RND', 'name' => 'Warehouse', 'type' => 'branch',
                'is_active' => true, 'sort_order' => 0,
            ])->id,
            'invoice' => 'INV-RND-'.uniqid(),
            'discount' => 0,
            'payment_method' => 'cash',
            'payment_status' => 'paid',
        ]);
    }

    private function text(string $view, Transaction $transaction, string $locale): string
    {
        $html = view($view, [
            'transaction' => $transaction->load('cashier', 'customer', 'details.product'),
            'barcode' => '',
            'locale' => $locale,
            'store' => ['name' => 'Toko', 'logo' => null, 'logo_data' => null, 'address' => '', 'phone' => '', 'email' => '', 'website' => '', 'city' => ''],
        ])->render();

        return trim(preg_replace('/\s+/', ' ', strip_tags(preg_replace('#<style.*?</style>#s', '', $html))));
    }
}
