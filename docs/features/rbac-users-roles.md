# RBAC, Users, Roles

Kembali ke indeks dokumentasi: `docs/README.md`

## Tujuan

Mengatur kontrol akses berbasis role dan permission untuk semua modul dashboard.

## Fitur Saat Ini

- user management
- role management
- permission list
- route protection dengan middleware permission
- permission map dibagikan ke frontend via Inertia

## Halaman dan Route

- `dashboard/users`
- `dashboard/roles`
- `dashboard/permissions`

## Permission Umum

Setiap modul memakai permission sendiri, contohnya:

- `transactions-access`
- `sales-returns-*`
- `stock-opnames-*`
- `cashier-shifts-*`
- `audit-logs-access`

## Role Bawaan

`RoleSeeder` menyiapkan role berikut:

- **`super-admin`** — bypass seluruh permission, akses semua outlet.
- **`manager`** — akses operasional penuh lintas outlet yang ditugaskan (produk, stok, purchasing,
  transaksi, laporan, CRM, diskon), **tanpa** administrasi `users`/`roles`/`permissions`/`outlets`
  dan tanpa update kredensial payment gateway. Dibuat oleh `RoleSeeder::createManagerRole()`.
- **`cashier`** — transaksi POS, buka/tutup shift, tambah pelanggan, upgrade member, bayar piutang/hutang, dan
  seluruh alur pesanan dine-in (terima, mulai buat, siap, serahkan, bayar tagihan).
- **Permission dine-in per langkah** — `dine-orders-process` (terima/tolak, bayar tagihan), `dine-orders-prepare`
  (Mulai Buat dan Siap, dapur), `dine-orders-handover` (Serahkan ke pelanggan), `dine-orders-move` (Pindah meja).
  Tiap langkah punya permission sendiri
  yang bisa diberikan ke role apa pun di Settings → Roles (mis. role dapur hanya `dine-orders-access` + `dine-orders-prepare`);
  `cashier` dan `manager` mendapat semuanya. Di production jalankan ulang `PermissionSeeder` lalu `RoleSeeder` (idempoten).
- **`modifiers-manage`** — pengaturan modifier (`docs/features/modifiers.md`); default: role ber-`products-edit`.
- **`settings-manage`** — menyimpan profil toko, target penjualan, printer, dan loyalty (`docs/features/settings-payments.md`);
  default: `manager`, `super-admin`, dan role ber-`roles-update`.
- **`payment-fees-manage`** — tarif biaya pembayaran per outlet dan metode (menu Pengaturan → Biaya pembayaran);
  default: hanya `super-admin`, bisa diberikan ke role lain di Settings → Roles.
- **`menu-sold-out-manage`** — menandai menu habis hari ini di POS (`docs/features/pos-transactions.md`); default: setiap
  role ber-`pos-access` dan `super-admin` (migrasi untuk instalasi lama, `RoleSeeder` pada run pertama). Seed ulang
  tidak mengembalikannya ke role yang izinnya sudah dicabut pemilik.
- **`fixed-costs-manage`** — halaman Biaya tetap (`docs/features/reports-documents.md`); default hanya `super-admin`
  (`manager` tidak mendapatnya). Di production jalankan ulang `PermissionSeeder` lalu `RoleSeeder`.
- **`attendance-roster-manage`** — mengisi dan mengubah Jadwal kerja mingguan (`docs/features/attendance.md`); default:
  `manager` dan `super-admin` lewat sinkronisasi `RoleSeeder`. Pemilik `attendance-clock` melihat barisnya sendiri saja.
  `attendance-clock`, `attendance-roster-manage` dan `attendance-manage` dibuat oleh `PermissionSeeder` dan migrasi tabel jadwal.
- **`attendance-manage`** — halaman Absensi: melihat, mengoreksi, menambah dan membatalkan absen staf outlet
  (`docs/features/attendance.md`); default: `manager` dan `super-admin` lewat sinkronisasi `RoleSeeder`. Hanya super-admin yang
  boleh mengoreksi absennya sendiri.
- Role per modul lain (mis. `products-access`, `transactions-access`) dibuat otomatis dari pola
  permission.

## Alur Otorisasi

1. permission diseed di `PermissionSeeder`
2. role disusun di `RoleSeeder`
3. user admin dibuat melalui first-install setup wizard di `/setup`
4. route memakai middleware `permission:*`
5. frontend membaca map permission dari `HandleInertiaRequests`

## Catatan Super Admin

- user `super-admin` mendapat role `super-admin`
- backend memperlakukan role `super-admin` sebagai bypass permission yang konsisten untuk `can`, `canAny`, dan middleware Spatie
- `UserSeeder` hanya digunakan untuk data demo/test, bukan oleh `DatabaseSeeder`
- cache permission Spatie harus di-reset saat seeding agar permission baru terbaca konsisten
- role lama `permission-access` dinormalisasi ke `permissions-access` saat seeding agar naming RBAC tidak ambigu

## Integrasi Frontend

Frontend membaca:

- `auth.permissions`
- `auth.super`

Ini dipakai untuk menampilkan atau menyembunyikan menu dan action tertentu.

Helper frontend utama:

- `resources/js/Utils/authorization.js`
- `resources/js/Utils/Permission.jsx`

## Batasan Saat Ini

- backend tetap menjadi sumber kebenaran utama
- frontend hanya untuk gating UI, bukan keamanan final

## File Sentral

- `database/seeders/PermissionSeeder.php`
- `database/seeders/RoleSeeder.php`
- `database/seeders/UserSeeder.php`
- `app/Http/Middleware/HandleInertiaRequests.php`
- `resources/js/Utils/Menu.jsx`
