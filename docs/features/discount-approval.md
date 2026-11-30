# Discount Approval

Discount approval mengontrol diskon yang melewati batas kebijakan sebelum checkout diselesaikan.

## Alur

1. Kasir membuat permintaan diskon pada transaksi.
2. Sistem menyimpan status `pending` dan detail nilai diskon.
3. User dengan permission approval meninjau permintaan.
4. Permintaan dapat `approved` atau `rejected` dengan catatan.
5. Checkout hanya memakai diskon yang sudah disetujui.

### Shift ditutup

Penjualan dengan diskon `pending` menahan penutupan shift: barisnya muncul di daftar "Belum selesai" pada halaman shift, dan pemegang permission approval dapat menyetujui atau menolaknya langsung dari daftar itu (kasir tanpa permission hanya melihat barisnya). Close paksa tetap boleh dengan catatan: penjualan dan permintaannya dibiarkan `pending`, uang yang sudah diterima tetap dihitung di rekap shift itu, dan rekap yang tersimpan tidak berubah saat keputusan menyusul. Penolakan — sebelum maupun sesudah shift ditutup — menyimpan uang yang sudah diterima: tunai, transfer atau gateway tetap dihitung di rekap shift asal menurut metodenya, dan sisanya ditagih dengan Bayar selisih pada shift yang menerima pembayaran (#509 BR-1, BR-2).

## Pengecualian Kredit

Halaman yang sama (`/dashboard/discount-approvals`) juga memuat pengajuan pengecualian kredit. Halaman terbuka untuk
`discounts-approve` atau `customers-credit-approve`; tiap daftar hanya tampil bagi pemegang izinnya, dan hanya untuk
outletnya. Aturannya di `receivables.md` (Batas Piutang).

## Audit dan Permission

Approval menyimpan perubahan status dan aktor pada audit log. Akses kasir dan approver dipisahkan melalui permission discount approval.

## File Sentral

- `app/Http/Controllers/Apps/DiscountApprovalController.php`
- `app/Models/DiscountApprovalLog.php`
- `app/Services/CreditApprovalService.php`, `app/Http/Controllers/Apps/CreditApprovalController.php`
- `docs/features/pos-transactions.md`
