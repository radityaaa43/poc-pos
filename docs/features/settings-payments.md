# Settings & Payments

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Mengelola konfigurasi bisnis dan pembayaran yang dipakai aplikasi secara operasional.

## Fitur Saat Ini

- payment gateway settings
- bank account management
- store profile settings
- target penjualan

## Halaman dan Route

- `dashboard/settings/payments`
- `dashboard/settings/bank-accounts`
- `dashboard/settings/store`
- `dashboard/settings/target`

## Permission

- `payment-settings-access`
- `dashboard-access` untuk melihat profil toko, target, printer, dan loyalty
- `settings-manage` untuk menyimpan keempatnya, di web (`permission:`) dan API (`abilities:`). Tanpa permission itu halaman hanya bisa
  dibaca (tanpa tombol simpan) dan server menjawab 403. Default: `manager`, `super-admin`, dan setiap role yang punya
  `roles-update` saat rilis (migrasi `grant_settings_manage_permission`). Token API lama perlu login ulang.

## Tarif biaya pembayaran

`dashboard/payment-fees` (permission `payment-fees-manage`) menyimpan potongan penyedia pembayaran per outlet dan
metode: persen (0–100) + biaya tetap per pembayaran (0–1.000.000), dengan tanggal berlaku mulai hari ini
(Asia/Jakarta) atau sesudahnya. Biaya satu pembayaran = persen dari jumlah, dibulatkan setengah ke atas, + biaya
tetap. Tarif hanya bertambah, tidak diubah (ADR 0002); setiap simpan masuk audit log. Outlet yang punya tarif tidak
bisa dihapus.

## Alur User

1. admin mengatur gateway pembayaran
2. admin menambah rekening bank aktif
3. admin mengatur profil toko
4. admin mengisi target penjualan

## Integrasi Data

- `payment_settings`
- `bank_accounts`
- `settings`
- transaksi dan receivable/payable payment yang memakai bank account

## Efek Bisnis Penting

- payment gateway settings memengaruhi checkout
- bank account aktif memengaruhi transfer manual dan pembayaran finansial lain
- `APP_URL` yang salah dapat membuat webhook tidak usable
- A guest paying an accepted dine-in order from the QR menu status page (REQ-005, `docs/features/dine-in.md`) uses the
  gateway of the **bill's outlet** (`PaymentSetting::forOutlet`, Midtrans first, then Xendit), the same setting the
  webhook verifies with. No ready gateway there means the guest is told to pay at the counter. Turning the gateway off
  takes effect on the guest's next poll. The guest's QRIS and hosted page expire after 15 minutes and the gateway
  sends the guest back to the order status page (`PaymentGatewayManager` takes an optional return URL and expiry;
  every other caller keeps the receipt page and the gateway's default expiry).

## Batasan Saat Ini

- payment gateway tetap memerlukan konfigurasi provider di luar aplikasi
- warning webhook ditampilkan, tetapi deployment publik tetap tanggung jawab environment

## File Sentral

- `app/Http/Controllers/Apps/PaymentSettingController.php`
- `app/Http/Controllers/Apps/BankAccountController.php`
- `app/Http/Controllers/Apps/SettingController.php`
