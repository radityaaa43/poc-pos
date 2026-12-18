# REQ-014: Menu habis hari ini

- **Status:** done
- **Owner:** @radityaaa43
- **Module:** module:sales
- **Updated:** 2026-12-18

## User stories

| # | Story | Journey | AC |
|---|---|---|---|
| US-1 | Sebagai **kasir atau staf outlet**, saya ingin menandai menu habis sampai akhir hari dengan satu ketukan di POS, agar tidak ada yang menjual atau memesan menu yang sudah tidak bisa dibuat. | J1 | AC-01, AC-02, AC-03, AC-04, AC-05, AC-06 |
| US-2 | Sebagai **kasir**, saya ingin POS menolak menu yang sudah ditandai habis, termasuk yang sudah ada di keranjang, agar saya tidak menerima uang untuk menu yang tidak bisa diberikan. | J2 | AC-07, AC-08, AC-09, AC-10 |
| US-3 | Sebagai **tamu meja (QR)**, saya ingin melihat menu yang habis sebelum memesan, agar pesanan saya tidak ditolak setelah menunggu. | J3 | AC-11, AC-12 |
| US-4 | Sebagai **staf yang menerima pesanan QR**, saya ingin pesanan berisi menu habis tidak bisa diterima tanpa sengaja, agar dapur tidak menerima pesanan yang tidak bisa dibuat. | J3 | AC-13 |
| US-5 | Sebagai **pemilik**, saya ingin melihat siapa menandai menu habis dan kapan, agar tahu menu mana yang sering kehabisan. | J1 | AC-14 |

## Context

Hari ini menu hanya tampil **Habis** kalau menu itu memakai resep dan bahannya kurang di gudang (REQ-001 AC-04; `sold_out` di POS, API mobile, dan menu QR). Menu tanpa resep, menu yang stok sistemnya tidak akurat, atau menu yang dapur putuskan berhenti dibuat (oven rusak, bahan segar habis lebih cepat dari catatan) tetap bisa dijual. Kasir harus ingat sendiri, dan tamu QR tetap memesan, lalu staf menolak pesanan dengan alasan "Habis" (penolakan pesanan dine-in). Modifier punya saklar per outlet (REQ-008 keputusan 6), tetapi menu tidak.

**Decisions** (each dated, with who decided):

1. **Tanda berlaku per outlet dan sampai akhir hari (WIB).** Menu yang ditandai habis di outlet A tetap tersedia di outlet B. Tanda menyimpan tanggal hari itu, dan berakhir sendiri pukul 00.00 WIB tanpa tugas terjadwal. Alasan: kehabisan menu adalah kejadian harian; tanda yang harus dihapus manual sering terlupa dan menu hilang berhari-hari. Ditolak: sampai dihapus manual (risiko lupa), per shift (outlet dua shift kehilangan tanda di tengah hari). (Business/PM, didelegasikan pemilik, 2026-12-01)
2. **Ditandai dan dibuka lagi dari POS** lewat aksi di kartu menu: **Tandai habis hari ini** dan **Tersedia lagi**. Alasan: POS sudah menampilkan katalog outlet dan dipegang orang yang pertama tahu menu habis. Ditolak: halaman pengaturan terpisah (terlalu jauh dari kasir), layar dapur (tidak menampilkan katalog; dicatat sebagai tindak lanjut). (Business/PM, 2026-12-01)
3. **Izin baru `menu-sold-out-manage`,** diberikan **sekali** ke setiap peran yang punya `pos-access` dan ke super-admin: lewat migrasi data untuk instalasi yang sudah ada, dan lewat pemberian di seeder peran yang hanya berjalan pada instalasi pertama (pola `modifiers-manage`) untuk instalasi baru. Pemilik bisa mencabutnya per peran, dan seed ulang atau deploy berikutnya tidak memberikannya lagi (feasibility #692, plan #695 D-6). Alasan: aturan peran bisa diatur per toko (bukan peran tetap). Ditolak: semua pemegang `pos-access` tanpa izin sendiri, karena toko tidak bisa membatasinya. (Business/PM, 2026-12-01)
4. **Berlaku untuk semua menu,** dengan atau tanpa resep. Tanda tidak mengubah stok, HPP, atau resep. Menu resep yang bahannya kurang tetap **Habis** seperti sekarang; tanda manual hanya menambah alasan lain. (Business/PM, 2026-12-01)
5. **Semua channel penjualan di outlet itu memakai tanda yang sama:** POS online, POS offline (saat katalog dimuat ulang), menu QR, dan API mobile. Server selalu menjadi penentu. (Business/PM, 2026-12-01)
6. **Menu yang sudah di keranjang ditolak saat checkout** dengan pesan yang menyebut menunya; kasir menghapusnya lalu melanjutkan. Penolakan terjadi sebelum pembayaran apa pun disimpan, sehingga tidak ada uang yang harus dikembalikan. Alasan: sama dengan opsi modifier yang habis (REQ-008 AC-13). (Business/PM, 2026-12-01)
7. **Penjualan offline yang sudah terjadi tetap diterima saat sync,** walaupun menunya ditandai habis setelah atau selama POS offline. Alasan: menu sudah diserahkan dan uang sudah diterima; menolaknya membuat kas dan penjualan selisih. Ditolak: menolak saat sync. (Business/PM, 2026-12-01)
8. **Pesanan QR yang masih menunggu diterima** dan berisi menu habis tidak bisa diterima; staf menolaknya dengan alasan seperti biasa. Pesanan yang sudah diterima, item yang sudah di dapur, dan tagihan yang sudah ada tidak berubah. Alasan: tamu QR membayar setelah pesanan diterima (REQ-005 keputusan 1), jadi tidak ada uang yang terlibat. (Business/PM, 2026-12-01)
9. **Setiap tanda dan pembukaan dicatat di audit log** (siapa, kapan, outlet, menu). Alasan: pemilik ingin tahu menu yang sering kehabisan; datanya juga menjadi sumber metrik. (Business/PM, 2026-12-01)

## Process

**As-is.** Dapur memberi tahu kasir bahwa menu habis. Kasir mengingatnya; kasir lain di shift berikutnya tidak tahu. Tamu QR tetap bisa memesan menu itu, lalu staf menolak seluruh pesanan dan tamu memesan ulang.

**To-be.** Siapa pun yang memegang izin menekan **Tandai habis hari ini** di POS. Semua POS dan menu QR di outlet itu menampilkan **Habis**; checkout dan pesanan QR menolak menu itu. Besok pagi menu tersedia lagi tanpa ada yang perlu ingat.

## User journey and flow

### Journeys per role

**J1. Menandai dan membuka lagi** (kasir atau staf dengan `menu-sold-out-manage`, kapan saja selama outlet buka)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka aksi di kartu menu POS | Kasir | **Tandai habis hari ini** | AC-01 | Tanpa izin: aksi tidak tampil, server menolak (AC-05) |
| 2 | Tandai | Kasir | Kartu menu bertanda **Habis hari ini**, pesan `{menu} ditandai habis sampai akhir hari ini.` | AC-01, AC-02 | Dua staf menandai bersamaan: hasilnya satu tanda (AC-06) |
| 3 | Lihat daftar | Kasir | Filter **Habis hari ini ({n})** di POS | AC-03 | — |
| 4 | Buka lagi | Kasir | **Tersedia lagi**; pesan `{menu} tersedia lagi.` | AC-04 | Menu resep yang bahannya kurang tetap Habis (AC-02) |
| 5 | Lewat 00.00 WIB | Sistem | Menu tersedia lagi tanpa tindakan | AC-02 | Outlet buka lewat tengah malam: tanda berakhir 00.00 (Risks) |
| 6 | Pemilik melihat riwayat | Pemilik | Audit log: siapa, kapan, outlet, menu | AC-14 | — |

**J2. Menjual di POS** (kasir)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Pilih menu yang habis | Kasir | Kartu menu tidak bisa ditambahkan ke keranjang | AC-07 | — |
| 2 | Checkout dengan menu yang ditandai habis setelah masuk keranjang | Kasir | Ditolak: `{menu} sudah habis hari ini. Hapus dari keranjang untuk melanjutkan.` | AC-08 | Split payment, bayar nanti, transfer, gateway: semua ditolak sebelum pembayaran disimpan (AC-08) |
| 3 | Tambah item ke tagihan meja dari POS | Kasir | Penolakan yang sama | AC-08 | — |
| 4 | POS offline | Kasir | Katalog terakhir yang dimuat; penjualan offline diterima saat sync | AC-09 | Ditandai saat POS offline: POS baru tahu saat katalog dimuat ulang |
| 5 | API mobile | Aplikasi | Menu membawa `sold_out` = true; checkout ditolak dengan pesan yang sama | AC-10 | — |

**J3. Memesan lewat QR** (tamu meja; staf yang menerima pesanan)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Buka menu QR | Tamu | Menu habis tampil **Habis** dan tidak bisa ditambahkan | AC-11 | — |
| 2 | Kirim pesanan setelah menu ditandai habis | Tamu | Ditolak: `Maaf, {menu} baru saja habis. Hapus dari pesanan untuk melanjutkan.` | AC-12 | — |
| 3 | Staf menerima pesanan yang menunggu | Staf | Ditolak: `Pesanan ini berisi {menu} yang habis hari ini. Tolak pesanan atau minta tamu mengganti menu.` | AC-13 | Pesanan yang sudah diterima tidak berubah |

### Flow

```mermaid
flowchart TD
    A[Staf tekan Tandai habis hari ini] --> B{Punya menu-sold-out-manage?}
    B -->|tidak| X[Aksi tidak tampil; server 403]
    B -->|ya| C[Tanda tersimpan: outlet, menu, tanggal WIB hari ini; audit log]
    C --> D[POS, POS offline saat muat ulang, menu QR, API: Habis]
    D --> E{Menu masuk checkout atau pesanan QR?}
    E -->|checkout POS / API| F[Ditolak sebelum pembayaran; kasir hapus menu]
    E -->|kirim pesanan QR| G[Ditolak; tamu hapus menu]
    E -->|terima pesanan QR yang menunggu| H[Ditolak; staf tolak pesanan]
    E -->|sync penjualan offline| I[Diterima apa adanya]
    C --> J{Tersedia lagi atau lewat 00.00 WIB?}
    J -->|ya| K[Menu tersedia lagi; audit log saat manual]
```

### States

```mermaid
stateDiagram-v2
    [*] --> Tersedia
    Tersedia --> HabisHariIni: Tandai habis hari ini (staf)
    HabisHariIni --> Tersedia: Tersedia lagi (staf)
    HabisHariIni --> Tersedia: 00.00 WIB (tanggal tanda bukan hari ini)
```

Status "Habis" karena bahan resep kurang (REQ-001) tetap terpisah dan dihitung dari stok; menu tampil Habis bila salah satu benar.

## Stakeholders

| Party | Role in the flow | What they care about | What they decide |
|---|---|---|---|
| Kasir / staf outlet | Menandai, menjual | Tidak menjual yang tidak ada; satu ketukan | Menandai dan membuka lagi |
| Dapur | Memberi tahu kasir | Tidak menerima pesanan yang tidak bisa dibuat | — |
| Tamu QR | Memesan | Tidak ditolak setelah menunggu | — |
| Pemilik | Membaca audit, mengatur izin | Menu yang sering habis | Peran yang memegang `menu-sold-out-manage` |

## Acceptance criteria

### Menandai (J1)

- **AC-01:** Given pengguna dengan `menu-sold-out-manage` di POS outlet A, when memilih **Tandai habis hari ini** / **Mark sold out for today** pada sebuah menu, then menu itu tampil **Habis hari ini** / **Sold out today** di POS outlet A dan pesan `{menu} ditandai habis sampai akhir hari ini.` / `{menu} is marked sold out until the end of today.` tampil.
- **AC-02:** Given menu yang ditandai habis hari ini di outlet A, when tanggal WIB berganti, then menu itu tersedia lagi tanpa tindakan; menu resep yang bahannya kurang tetap **Habis** seperti sekarang; outlet lain tidak pernah terpengaruh.
- **AC-03:** Given satu menu atau lebih ditandai habis hari ini, when POS outlet A dibuka, then filter **Habis hari ini ({n})** / **Sold out today ({n})** menampilkan hanya menu itu; tanpa menu habis, filter tidak tampil.
- **AC-04:** Given menu yang ditandai habis hari ini, when pengguna dengan izin memilih **Tersedia lagi** / **Available again**, then menu itu bisa dijual lagi di semua channel outlet A dan pesan `{menu} tersedia lagi.` / `{menu} is available again.` tampil.
- **AC-05:** Given pengguna tanpa `menu-sold-out-manage`, when membuka POS, then aksi tandai dan buka lagi tidak tampil; permintaan langsung ke server ditolak (403) dan tidak mengubah apa pun.
- **AC-06:** Given dua pengguna menandai atau membuka menu yang sama hampir bersamaan, when keduanya selesai, then hanya ada satu tanda untuk menu, outlet, dan tanggal itu; keadaan akhirnya mengikuti permintaan terakhir dan setiap permintaan yang mengubah keadaan tercatat di audit log.
- **AC-14:** Given menu ditandai habis atau dibuka lagi secara manual, when audit log dibuka, then tercatat siapa, kapan, outlet, dan menu (event `menu.sold_out_marked` atau `menu.sold_out_cleared`); berakhir karena pergantian tanggal tidak dicatat.

### Menjual di POS dan API (J2)

- **AC-07:** Given menu yang ditandai habis hari ini, when kasir mengetuk kartunya di POS outlet A, then menu tidak masuk keranjang.
- **AC-08:** Given keranjang POS (termasuk tambah item ke tagihan meja) berisi menu yang ditandai habis setelah masuk keranjang, when checkout dengan metode apa pun (tunai, transfer, gateway, split, bayar nanti), then server menolak sebelum pembayaran apa pun disimpan dengan pesan `{menu} sudah habis hari ini. Hapus dari keranjang untuk melanjutkan.` / `{menu} is sold out today. Remove it from the cart to continue.`, dan keranjang tetap utuh.
- **AC-09:** Given penjualan POS offline yang berisi menu yang ditandai habis, when sync, then penjualan diterima apa adanya (stok, kas, dan laporan seperti penjualan offline lain); POS offline menampilkan tanda habis setelah katalognya dimuat ulang saat online.
- **AC-10:** Given API mobile, when daftar produk outlet A diminta, then menu yang ditandai habis membawa `sold_out` = true; checkout lewat API dengan menu itu ditolak dengan pesan AC-08.

### Memesan lewat QR (J3)

- **AC-11:** Given menu yang ditandai habis hari ini di outlet A, when tamu membuka menu QR meja outlet A, then menu tampil **Habis** / **Sold out** dan tidak bisa ditambahkan, sama seperti menu resep yang bahannya kurang.
- **AC-12:** Given tamu mengirim pesanan berisi menu yang ditandai habis setelah halaman dibuka, when pesanan dikirim, then pesanan ditolak dengan pesan `Maaf, {menu} baru saja habis. Hapus dari pesanan untuk melanjutkan.` / `Sorry, {menu} has just sold out. Remove it from your order to continue.` dan pesanan tamu tetap di halamannya.
- **AC-13:** Given pesanan QR menunggu diterima berisi menu yang ditandai habis, when staf menerima, then ditolak dengan pesan `Pesanan ini berisi {menu} yang habis hari ini. Tolak pesanan atau minta tamu mengganti menu.` / `This order has {menu}, which is sold out today. Reject the order or ask the guest to change it.`; stok tidak berubah; pesanan yang sudah diterima tidak berubah.

<!-- Edge cases:
     - offline (POS queued sale): AC-09
     - insufficient stock: AC-02 (recipe Habis unchanged, separate reason)
     - split payment: AC-08 (refused before any tender is saved)
     - cancellation before payment: n/a — nothing paid yet; AC-08/AC-12/AC-13 refuse before money
     - cancellation or refund after payment: n/a — a sale already paid is never touched (AC-09, AC-13)
     - shift close with open work: n/a — the mark is not work held by a shift
     - failed or expired payment: n/a — refusal happens before any payment
     - permission denied (UI and server): AC-05
     - two users at the same time: AC-06
     - existing data on release: no menu is marked; permission granted per decision 3
     - an event that comes late or twice: AC-06 (double tap gives one mark), AC-09 (late offline sync)
     - master data deleted or renamed while in use: a deleted or deactivated menu leaves the POS and its
       mark is ignored; a renamed menu keeps its mark (the mark points at the product id)
     - the same action from another channel: AC-08, AC-10, AC-11, AC-12, AC-13
     - what another outlet sees: AC-02 (never affected)
     - every new UI text in Indonesian and English: AC-01, AC-03, AC-04, AC-08, AC-12, AC-13
     - where each new field shows: see Business rules → Where the mark shows
     - money instructions on screen: n/a — no refund or cash instruction; every refusal comes before money -->

## Business rules

- **Money:** tanda tidak pernah mengubah penjualan yang sudah dibayar atau disimpan. Penolakan checkout POS/API dan pesanan QR terjadi sebelum pembayaran apa pun disimpan. Kombinasi:

  | Metode | Ditandai sebelum checkout | Ditandai setelah penjualan disimpan |
  |---|---|---|
  | Tunai | Ditolak (AC-08) | Tidak berubah |
  | Transfer menunggu / terkonfirmasi | Ditolak (AC-08) | Tidak berubah |
  | Gateway (POS) | Ditolak sebelum tautan bayar dibuat (AC-08) | Tidak berubah |
  | Split | Ditolak sebelum bagian mana pun disimpan (AC-08) | Tidak berubah |
  | Bayar nanti / tagihan meja | Ditolak (AC-08) | Tidak berubah; sisa tagihan tetap ditagih |
  | Offline | n/a — POS offline tidak tahu; diterima saat sync (AC-09) | Diterima (AC-09) |
  | Bayar online QR (REQ-005) | n/a — bayar setelah diterima; pesanan tidak bisa diterima (AC-13) | Tidak berubah |
  | Retur, diskon ditolak, tutup shift, tutup paksa, bayar terlambat | n/a — tanda tidak ikut dalam peristiwa ini | n/a |

- **Stock:** tanda tidak mengambil atau mengembalikan stok dan tidak mengubah HPP. Menu resep tetap memotong bahannya seperti sekarang saat dijual (termasuk penjualan offline AC-09).
- **Permissions:** `menu-sold-out-manage` untuk menandai dan membuka lagi; melihat tanda Habis tidak butuh izin (semua pengguna POS dan tamu QR). Server memeriksa izin dan akses outlet pada setiap permintaan.
- **Settings:** tidak ada pengaturan baru. Tanda berakhir pukul 00.00 WIB (zona waktu aplikasi), sama di semua outlet.
- **Where the mark shows:**

  | Surface | Shows |
  |---|---|
  | POS kartu menu (staf) | **Habis hari ini**, aksi tandai / Tersedia lagi untuk pemegang izin |
  | POS filter | **Habis hari ini ({n})** |
  | POS offline | Sama dengan POS setelah katalog dimuat ulang |
  | Menu QR (tamu) | **Habis** (teks yang sudah ada), tanpa alasan |
  | API mobile | `sold_out` = true (field yang sudah ada) |
  | Audit log | `menu.sold_out_marked`, `menu.sold_out_cleared` |
  | Struk, invoice A4, invoice publik, portal | n/a — menu habis tidak terjual |
  | Layar dapur, tiket dapur | n/a — tidak berubah; item yang sudah di dapur tetap dibuat |
  | Daftar Belum Lunas, riwayat, laporan, ekspor | n/a — tanda bukan data penjualan |
  | Halaman produk (admin) | n/a — versi ini hanya POS; lihat Out of scope |

## Non-functional requirements

- **Speed:** tanda tampil di POS lain dan menu QR outlet yang sama paling lambat saat halaman atau katalog dimuat ulang; server menolak checkout dan pesanan seketika (AC-08, AC-12, AC-13).
- **Reliability:** POS offline tidak bisa menandai (aksi butuh server); penjualan offline diterima saat sync (AC-09).
- **Security:** izin dan akses outlet diperiksa di server; pengguna tidak bisa menandai menu di outlet yang tidak bisa diaksesnya.
- **Audit:** tanda dan pembukaan manual (AC-14). Tidak ada data pribadi.
- **Language and accessibility:** semua teks baru dalam Indonesia dan English; status Habis tampil sebagai teks, bukan hanya warna.

## Data and integrations

- **Data:** satu baris per outlet, menu, dan tanggal WIB yang ditandai, dengan siapa yang menandai. Menu habis hari ini = ada baris untuk outlet itu dan tanggal hari ini. Tidak ada backfill: saat rilis tidak ada menu yang ditandai. Tanda untuk menu yang dihapus atau dinonaktifkan diabaikan.
- **Integrations:** none new.

## Success metrics

- **Pesanan QR ditolak karena habis:** jumlah pesanan QR yang ditolak dengan alasan berisi "habis" per outlet per bulan (WIB), 30 hari sebelum vs sesudah outlet pertama kali menandai menu. Sumber: alasan penolakan pesanan dine-in dan audit `menu.sold_out_marked`. Target: turun.
- **Pemakaian:** jumlah tanda per outlet per bulan (WIB) dan lima menu yang paling sering ditandai. Sumber: audit `menu.sold_out_marked`. Baseline: bulan pertama.

## Out of scope

- Menandai dari layar dapur atau halaman produk admin (tindak lanjut bila diminta).
- Menandai opsi modifier habis hari ini (opsi sudah punya saklar per outlet, REQ-008 keputusan 6).
- Sisa porsi per hari (mis. "tinggal 5"), jadwal ketersediaan per jam, atau tanda lebih dari satu hari.
- Batas hari bisnis selain 00.00 WIB.
- Pemberitahuan ke tamu atau staf di luar layar yang sedang terbuka.

## Risks and assumptions

| Risk | Impact | Mitigation |
|---|---|---|
| Outlet buka lewat tengah malam | Menu tersedia lagi pukul 00.00 padahal masih habis | Staf menandai lagi; batas hari bisnis di Out of scope |
| Staf lupa membuka lagi setelah bahan datang | Menu tidak terjual sampai besok | **Tersedia lagi** satu ketukan; tanda berakhir sendiri esok hari |
| POS lain atau menu QR yang sudah terbuka belum dimuat ulang | Menu masih bisa dipilih | Server menolak checkout dan pesanan (AC-08, AC-12, AC-13) |
| Penjualan offline untuk menu habis | Menu terjual walau ditandai | Diterima sengaja (keputusan 7); uang dan menu sudah berpindah |
| Tanda masuk beberapa milidetik setelah pemeriksaan checkout | Satu penjualan lagi lolos | Diterima: tanda tidak menjaga stok atau uang (keputusan 4); pemeriksaan adalah baca biasa, bukan kunci (feasibility #692) |

- [assumption] Satu tanggal WIB untuk semua outlet cukup; aplikasi memakai `APP_TIMEZONE=Asia/Jakarta`.

## Open questions

- **Q1 (dijawab tech-lead, #692):** tabel baru, satu baris per outlet, menu, dan tanggal WIB dengan kunci unik; tandai = sisipkan bila belum ada, buka lagi = hapus baris hari ini; audit hanya bila baris benar-benar bertambah atau terhapus (AC-06). Baris lama tetap sebagai riwayat untuk metrik. Ditolak: kolom di `products` (bukan per outlet, butuh tugas reset), `product_warehouse` (gudang bukan outlet).
- **Q2 (dijawab tech-lead, #692):** muat ulang katalog yang ada sekarang cukup; tidak ada polling baru.

Tidak ada pertanyaan terbuka.

## Delivered by

Tiket dipotong menurut feasibility read tech-lead (#692):

- **T1 — Tandai di POS dan tolak saat checkout:** AC-01, AC-02, AC-04, AC-05, AC-06, AC-07, AC-08, AC-09 (sisi server: sync offline diterima), AC-10, AC-14. Penolakan di checkout bersama (POS web, API mobile) dan di pesanan meja bayar nanti; sync offline dikecualikan.
- **T2 — Menu QR, filter POS, dan tampilan offline:** AC-03, AC-09 (tampilan POS offline setelah muat ulang), AC-11, AC-12, AC-13. Diblokir oleh T1.

- **Done 2026-12-18:** every issue naming this item is closed as completed, none is open. Issues: #692, #694, #695, #696. Merged PRs whose body names it: #693, #705, #713, #749.
