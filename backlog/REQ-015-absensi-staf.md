# REQ-015: Absensi staf (absen masuk, jadwal kerja, koreksi, rekap jam)

- **Status:** done
- **Owner:** @radityaaa43
- **Module:** module:platform
- **Updated:** 2026-12-18

## User stories

| # | Story | Journey | AC |
|---|---|---|---|
| US-1 | Sebagai **staf** (kasir, pelayan, dapur), saya ingin absen masuk dan absen pulang dari akun saya sendiri, agar jam kerja saya tercatat tanpa buku absen kertas. | J1 | AC-01 sampai AC-08 |
| US-2 | Sebagai **staf**, saya ingin melihat jadwal kerja saya minggu ini dan riwayat absen saya bulan ini, agar tahu kapan harus datang dan bisa mengecek catatan saya. | J1, J2 | AC-07, AC-13 |
| US-3 | Sebagai **manajer outlet**, saya ingin menyusun jadwal kerja mingguan per staf, agar keterlambatan dan ketidakhadiran bisa diukur terhadap rencana. | J2 | AC-09 sampai AC-14 |
| US-4 | Sebagai **manajer outlet**, saya ingin mengoreksi absen yang salah atau terlupa dengan alasan, agar rekap tetap benar dan setiap perubahan bisa ditelusuri. | J3 | AC-15 sampai AC-21 |
| US-5 | Sebagai **pemilik**, saya ingin rekap bulanan per staf (hari hadir, total jam, terlambat, tidak hadir, lupa absen pulang), agar bisa menilai kedisiplinan dan menyiapkan gaji di luar aplikasi. | J4 | AC-22 sampai AC-26 |

## Context

Hari ini aplikasi tidak mencatat kapan staf mulai dan selesai bekerja. Shift kasir (`cashier_shifts`) hanya untuk kas, hanya untuk kasir, dan dibuka sekali per sesi kas; staf dapur dan pelayan tidak punya catatan apa pun. Pemilik memakai buku absen kertas atau grup chat, lalu menghitung jam secara manual. Tidak ada tabel, izin, atau halaman absensi (survei kode 2026-12-01; REQ-013 menyebut "Upah atau absensi karyawan" di luar cakupan). Dipilih sebagai REQ berikutnya karena tabelnya sendiri dan tidak menyentuh checkout, pembayaran, atau laporan laba, tempat beberapa PR sedang berjalan (permintaan tech-lead 2026-12-01; nilai 21 di tabel kandidat REQ-013, setara Menu habis hari ini yang sudah menjadi REQ-014).

**Decisions** (Business/PM, didelegasikan pemilik, 2026-12-01):

1. **Absen dari akun staf sendiri**, di bilah atas aplikasi, untuk outlet aktif. Alasan: login sudah ada (email dan sandi), jadi siapa yang absen sudah pasti tanpa permukaan login baru. Ditolak: kios PIN bersama di perangkat POS (perlu cara masuk baru dan aturan keamanannya; tiket lanjutan bila toko memintanya), foto selfie dan lokasi GPS (data pribadi dan izin perangkat; di luar cakupan).
2. **Waktu absen adalah waktu server**, tidak pernah waktu perangkat, dan absen butuh koneksi internet; tidak ada antrean offline. Alasan: jam kerja tidak boleh bisa dimundurkan dari perangkat. Ditolak: antrean offline seperti penjualan (waktu perangkat bisa diubah).
3. **Satu absen terbuka per staf**, di outlet mana pun. Absen masuk kedua ditolak selama absen pertama terbuka kurang dari 16 jam. Absen yang terbuka 16 jam atau lebih menjadi **Lupa absen pulang**: tidak dihitung jamnya sampai manajer mengoreksi, dan staf boleh absen masuk lagi. Alasan: shift F&B terpanjang yang wajar di bawah 16 jam; staf yang lupa tidak boleh terkunci keesokan harinya. Ditolak: menutup otomatis di tengah malam (shift malam melewati tengah malam).
4. **Jadwal kerja: satu jadwal per staf per outlet per tanggal**, berupa jam mulai dan jam selesai; jam selesai lebih kecil dari jam mulai berarti selesai keesokan harinya (shift malam). Jadwal tanggal yang sudah lewat tidak bisa diubah. Alasan: keterlambatan dan ketidakhadiran masa lalu tidak boleh berubah karena jadwal diedit belakangan. Ditolak: beberapa jadwal per hari di outlet yang sama (split shift jarang; pakai dua outlet atau satu jadwal panjang), salin minggu lalu (tiket lanjutan).
5. **Terlambat** = absen masuk pertama di tanggal jadwal (WIB) lebih dari **5 menit** setelah jam mulai jadwal. Menit terlambat dihitung dari jam mulai jadwal. Toleransi 5 menit tetap untuk semua outlet. Alasan: praktik umum dan menghindari "terlambat 1 menit" karena jam berbeda. Ditolak: pengaturan toleransi per outlet (tiket lanjutan bila diminta).
6. **Koreksi hanya oleh pemegang `attendance-manage`, dengan alasan wajib, dan tidak untuk absen milik sendiri** (kecuali super-admin). Setiap koreksi tercatat di audit log tanpa nama staf dan tanpa isi alasan. Alasan: mencegah manajer memperbaiki jam sendiri. Ditolak: staf mengajukan koreksi sendiri dengan persetujuan (alur persetujuan; tiket lanjutan).
7. **Jam kerja dihitung per absen** dari masuk sampai pulang, tanpa potongan istirahat, dan masuk ke tanggal (dan bulan) absen masuknya (WIB). Alasan: sederhana dan bisa diperiksa staf. Ditolak: pencatatan istirahat (di luar cakupan).
8. **Tidak ada gaji, tarif per jam, atau lembur.** Rekap hanya jam. Alasan: aturan gaji berbeda per toko dan menyentuh uang; rekap jam cukup untuk menyiapkan gaji di luar aplikasi.
9. **Izin baru, dapat diatur per peran:** `attendance-clock` (absen sendiri dan melihat jadwal dan riwayat sendiri), `attendance-roster-manage` (menyusun jadwal outlet), `attendance-manage` (melihat semua absen outlet, mengoreksi, dan membuka rekap). Saat rilis `attendance-clock` diberikan **sekali** ke setiap peran yang sudah ada (migrasi data untuk instalasi lama, pemberian seeder peran yang hanya berjalan pertama kali untuk instalasi baru; pola REQ-014 keputusan 3); pemilik bisa mencabutnya per peran dan deploy berikutnya tidak memberikannya lagi. Dua izin lain mengikuti pola manajer yang sudah ada (manajer mendapat semua izin kecuali pola yang dikecualikan) dan super-admin. Karena pola itu, peran bawaan `manager` selalu memegang ketiga izin `attendance-*` setelah seed; pencabutan per peran berlaku untuk peran lain (feasibility #711).

## Process

**As-is.**
1. Staf datang, menulis jam di buku absen atau mengirim pesan ke grup.
2. Manajer membuat jadwal di kertas atau spreadsheet.
3. Akhir bulan pemilik menghitung jam dan keterlambatan dari buku, sering tidak lengkap.

**To-be.**
1. Manajer menyusun jadwal minggu depan di **Jadwal kerja** (J2).
2. Staf membuka aplikasi, menekan **Absen masuk**; bilah atas menampilkan sejak kapan ia masuk. Saat pulang ia menekan **Absen pulang** (J1).
3. Bila staf lupa, manajer mengoreksi di **Absensi** dengan alasan (J3).
4. Akhir bulan pemilik membuka **Rekap absensi** (J4).

## User journey and flow

### Journeys per role

**J1. Absen masuk dan pulang** (staf, setiap hari kerja)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Membuka aplikasi dengan outlet aktif | Staf | Bilah atas menampilkan tombol **Absen masuk** | AC-01 | Tanpa izin: tombol tidak ada (AC-08) |
| 2 | Menekan **Absen masuk** | Staf | Toast `Absen masuk tercatat pukul {jam}.`; bilah atas menampilkan `Masuk sejak {jam}` dan tombol **Absen pulang** | AC-01 | Offline: ditolak (AC-06); dua ketukan: satu absen (AC-05) |
| 3 | Sudah masuk lalu menekan absen masuk lagi (perangkat lain) | Staf | Ditolak: `Anda sudah absen masuk di {outlet} sejak {jam}.` | AC-03 | — |
| 4 | Menekan **Absen pulang** | Staf | Toast `Absen pulang tercatat pukul {jam}. Total {durasi}.` | AC-02 | Pindah outlet aktif di tengah shift: absen tetap di outlet awal (AC-02) |
| 5 | Lupa absen pulang, datang lagi esok hari | Staf | Absen lama menjadi **Lupa absen pulang**; absen masuk baru diterima | AC-04 | Jam lama tidak dihitung sampai dikoreksi (AC-04, J3) |
| 6 | Membuka **Absensi saya** | Staf | Daftar absen bulan ini: tanggal, outlet, masuk, pulang, durasi, status, tanda **Dikoreksi** | AC-07 | — |

**J2. Menyusun jadwal kerja** (manajer, mingguan; staf melihat jadwalnya)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Membuka **Jadwal kerja** untuk outlet aktif | Manajer | Grid minggu ini: baris staf outlet, kolom Senin sampai Minggu | AC-09 | Tanpa izin kelola: hanya baris sendiri, baca saja (AC-13) |
| 2 | Memilih sel, mengisi jam mulai dan selesai, menyimpan | Manajer | Sel menampilkan `08:00–16:00` | AC-10 | Jam selesai lebih kecil: shift malam (AC-10) |
| 3 | Mengosongkan sel | Manajer | Jadwal hari itu dihapus | AC-11 | — |
| 4 | Mengubah sel tanggal yang sudah lewat | Manajer | Ditolak: `Jadwal hari yang sudah lewat tidak bisa diubah.` | AC-12 | — |
| 5 | Dua manajer mengubah sel yang sama | Manajer | Tetap satu jadwal; simpanan terakhir berlaku | AC-14 | — |
| 6 | Staf membuka **Jadwal kerja** | Staf | Hanya barisnya sendiri, tanpa tombol ubah | AC-13 | — |

**J3. Koreksi absen** (manajer, saat ada yang salah atau terlupa)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Membuka **Absensi** untuk outlet aktif dan rentang tanggal | Manajer | Daftar absen semua staf outlet, saring staf dan status | AC-15 | Tanpa izin: 403 (AC-21) |
| 2 | Mengubah jam masuk atau pulang, mengisi alasan | Manajer | Absen tersimpan dengan tanda **Dikoreksi**; status mengikuti jam baru | AC-16 | Jam tidak masuk akal: ditolak (AC-18) |
| 3 | Menambah absen untuk staf yang lupa absen masuk sama sekali | Manajer | Absen baru bertanda **Ditambahkan manajer** | AC-17 | Tumpang tindih: ditolak (AC-18) |
| 4 | Membatalkan absen yang keliru, dengan alasan | Manajer | Status **Dibatalkan**; tidak dihitung di rekap | AC-19 | — |
| 5 | Mencoba mengoreksi absennya sendiri | Manajer | Ditolak: `Absen Anda sendiri dikoreksi oleh pengelola lain.` | AC-20 | Super-admin boleh |

**J4. Rekap bulanan** (pemilik, akhir bulan)

| # | Step | Actor | What they see or do | AC | Weak point |
|---|---|---|---|---|---|
| 1 | Membuka **Rekap absensi**, memilih bulan | Pemilik | Satu baris per staf: hari hadir, total jam, terlambat (kali dan menit), tidak hadir, lupa absen pulang | AC-22, AC-23 | Bulan berjalan: hanya sampai hari ini (AC-24) |
| 2 | Membandingkan dengan jadwal | Pemilik | Absen tanpa jadwal dihitung jamnya, bukan terlambat | AC-23 | — |
| 3 | Staf sudah dihapus | Pemilik | Baris tetap tampil dengan nama saat absen | AC-25 | — |

### Flow

```mermaid
flowchart TD
    A[Staf menekan Absen masuk] --> B{Online?}
    B -->|tidak| X[Absen butuh koneksi internet]
    B -->|ya| C{Ada absen terbuka?}
    C -->|ya, < 16 jam| D[Ditolak: sudah absen masuk]
    C -->|ya, >= 16 jam| E[Absen lama: Lupa absen pulang]
    E --> F[Absen baru: Masuk]
    C -->|tidak| F
    F --> G[Absen pulang]
    G --> H[Selesai: durasi dihitung]
    E --> I[Manajer mengoreksi dengan alasan]
    I --> H
    H --> J[Rekap bulanan]
    K[Jadwal kerja] --> J
```

### States

```mermaid
stateDiagram-v2
    [*] --> Masuk: staf absen masuk / manajer menambah tanpa jam pulang
    Masuk --> Selesai: staf absen pulang / manajer mengisi jam pulang
    Masuk --> LupaPulang: 16 jam berlalu tanpa absen pulang (dihitung, bukan job)
    LupaPulang --> Selesai: manajer mengisi jam pulang
    [*] --> Selesai: manajer menambah dengan jam pulang
    Selesai --> Selesai: manajer mengoreksi jam
    Masuk --> Dibatalkan: manajer membatalkan
    LupaPulang --> Dibatalkan: manajer membatalkan
    Selesai --> Dibatalkan: manajer membatalkan
    Dibatalkan --> [*]
```

Jadwal kerja tidak punya status: ada atau tidak ada untuk satu staf, outlet, dan tanggal.

## Stakeholders

| Party | Role in the flow | What they care about | What they decide |
|---|---|---|---|
| Staf | Absen masuk dan pulang | Jamnya tercatat benar, bisa dicek | — |
| Manajer outlet | Jadwal dan koreksi | Jadwal cepat disusun, koreksi tercatat | Jadwal dan koreksi |
| Pemilik | Membaca rekap | Rekap lengkap untuk gaji dan kedisiplinan | Izin per peran |

## Acceptance criteria

### Absen masuk dan pulang (J1)

- **AC-01:** Given staf dengan `attendance-clock` dan outlet aktif yang bisa ia akses, when ia menekan **Absen masuk** / **Clock in** di bilah atas, then absen tersimpan dengan waktu server, toast `Absen masuk tercatat pukul {jam}.` / `Clocked in at {time}.` tampil, dan bilah atas menampilkan `Masuk sejak {jam}` / `In since {time}` dengan tombol **Absen pulang** / **Clock out**.
- **AC-02:** Given staf punya absen terbuka, when ia menekan **Absen pulang** (dari outlet aktif mana pun), then absen itu ditutup dengan waktu server dan toast `Absen pulang tercatat pukul {jam}. Total {durasi}.` / `Clocked out at {time}. Total {duration}.` tampil (durasi `{j} jam {m} menit` / `{h} h {m} min`); absen tetap milik outlet tempat ia masuk.
- **AC-03:** Given staf punya absen terbuka kurang dari 16 jam, when ia absen masuk lagi (perangkat atau outlet lain), then ditolak dengan `Anda sudah absen masuk di {outlet} sejak {jam}.` / `You are already clocked in at {outlet} since {time}.` dan tidak ada absen baru.
- **AC-04:** Given absen terbuka 16 jam atau lebih, then statusnya **Lupa absen pulang** / **Missed clock-out**, jamnya tidak dihitung di rekap, dan absen masuk baru diterima seperti AC-01.
- **AC-05:** Given dua permintaan absen masuk dari staf yang sama hampir bersamaan, then hanya satu absen terbuka tersimpan dan permintaan lain mendapat pesan AC-03.
- **AC-06:** Given perangkat offline, when staf menekan absen masuk atau pulang, then tidak ada yang diantrekan dan tampil `Absen butuh koneksi internet.` / `Clocking in or out needs an internet connection.`
- **AC-07:** Given staf dengan `attendance-clock`, when ia membuka **Absensi saya** / **My attendance**, then tampil absennya bulan ini (bisa pilih bulan lain) dengan kolom tanggal, outlet, masuk, pulang, durasi, dan status, plus tanda **Dikoreksi** / **Corrected** atau **Ditambahkan manajer** / **Added by a manager** bila ada.
- **AC-08:** Given pengguna tanpa `attendance-clock`, then tombol absen dan menu **Absensi saya** tidak tampil, dan permintaan langsung mendapat 403.

### Jadwal kerja (J2)

- **AC-09:** Given pengguna dengan `attendance-roster-manage`, when ia membuka **Jadwal kerja** / **Work schedule** untuk outlet aktif, then tampil grid satu minggu (Senin sampai Minggu, bisa maju dan mundur per minggu) dengan baris setiap staf yang punya akses ke outlet dan `attendance-clock`, ditambah staf lain yang sudah punya jadwal minggu itu.
- **AC-10:** Given sel staf dan tanggal hari ini atau setelahnya, when manajer mengisi jam mulai dan jam selesai lalu menyimpan, then sel menampilkan `{mulai}–{selesai}`; jam selesai lebih kecil dari jam mulai disimpan sebagai selesai keesokan harinya dan ditampilkan `{mulai}–{selesai} (+1)`; jam mulai sama dengan jam selesai ditolak dengan `Jam selesai harus berbeda dari jam mulai.` / `The end time must differ from the start time.`
- **AC-11:** Given sel berisi jadwal hari ini atau setelahnya, when manajer menghapusnya, then jadwal hari itu hilang.
- **AC-12:** Given tanggal sebelum hari ini (WIB), when manajer mencoba menambah, mengubah, atau menghapus jadwalnya, then ditolak dengan `Jadwal hari yang sudah lewat tidak bisa diubah.` / `A schedule for a past day can't be changed.`
- **AC-13:** Given pengguna dengan `attendance-clock` tanpa `attendance-roster-manage`, when ia membuka **Jadwal kerja**, then hanya barisnya sendiri yang tampil, tanpa tombol ubah, dan permintaan ubah langsung mendapat 403.
- **AC-14:** Given dua manajer menyimpan sel yang sama hampir bersamaan, then tetap satu jadwal untuk staf, outlet, dan tanggal itu, dan simpanan terakhir berlaku.

### Koreksi absen (J3)

- **AC-15:** Given pengguna dengan `attendance-manage`, when ia membuka **Absensi** / **Attendance** untuk outlet aktif dan rentang tanggal (bawaan: minggu ini), then tampil absen semua staf outlet dengan saringan staf dan status (Masuk, Selesai, Lupa absen pulang, Dibatalkan).
- **AC-16:** Given absen staf lain berstatus apa pun kecuali Dibatalkan, when manajer mengubah jam masuk dan/atau pulang dan mengisi alasan (3 sampai 200 karakter), then absen tersimpan dengan tanda **Dikoreksi**, status mengikuti jam baru (berisi jam pulang: Selesai), dan audit `attendance.corrected` mencatat siapa, kapan, absen mana, serta jam sebelum dan sesudah. Jam pulang yang sudah terisi bisa diubah tetapi tidak bisa dikosongkan: ditolak dengan `Jam pulang bisa diubah, tidak bisa dihapus.` / `A clock-out can be changed, not removed.` (keputusan pemilik 2026-12-16, #717); jam pulang yang salah diperbaiki dengan mengubahnya, atau membatalkan absen lalu menambah yang baru.
- **AC-17:** Given staf yang tidak absen sama sekali, when manajer menambah absen untuk staf itu di outlet aktif dengan jam masuk, jam pulang (boleh kosong), dan alasan, then absen tersimpan dengan tanda **Ditambahkan manajer** dan audit `attendance.added`.
- **AC-18:** Given koreksi atau penambahan dengan jam pulang tidak setelah jam masuk, durasi lebih dari 24 jam, jam di masa depan, atau jam yang tumpang tindih dengan absen lain staf itu yang tidak dibatalkan, then ditolak dengan pesan per kasus: `Jam pulang harus setelah jam masuk.` / `Clock-out must be after clock-in.`, `Satu absen paling lama 24 jam.` / `One entry can't be longer than 24 hours.`, `Jam tidak boleh di masa depan.` / `Times can't be in the future.`, `Jam ini bertabrakan dengan absen lain {nama} pada {tanggal}.` / `These times overlap another entry of {name} on {date}.`
- **AC-19:** Given absen yang tidak Dibatalkan, when manajer membatalkannya dengan alasan, then statusnya **Dibatalkan** / **Voided**, tidak dihitung di rekap, tetap tampil di daftar, dan audit `attendance.voided`. Absen yang dibatalkan tidak bisa diubah lagi.
- **AC-20:** Given manajer bukan super-admin, when ia mengoreksi, menambah, atau membatalkan absennya sendiri, then ditolak dengan `Absen Anda sendiri dikoreksi oleh pengelola lain.` / `Your own entries are corrected by another manager.`
- **AC-21:** Given pengguna tanpa `attendance-manage` atau tanpa akses ke outlet absen itu, then menu **Absensi** tidak tampil dan permintaan baca atau ubah langsung mendapat 403.

### Rekap bulanan (J4)

- **AC-22:** Given pengguna dengan `attendance-manage`, when ia membuka **Rekap absensi** / **Attendance summary** untuk outlet aktif dan satu bulan (WIB, bawaan bulan ini), then tampil satu baris per staf yang punya absen atau jadwal di bulan itu, dengan kolom `Hari hadir` / `Days present`, `Total jam` / `Total hours`, `Terlambat` / `Late` (`{n} kali, {m} menit` / `{n} times, {m} min`), `Tidak hadir` / `Absent`, dan `Lupa absen pulang` / `Missed clock-outs`, serta baris total.
- **AC-23:** Aturan hitung: **Hari hadir** = tanggal (WIB, tanggal absen masuk) dengan minimal satu absen Selesai; **Total jam** = jumlah durasi absen Selesai, ditampilkan `{j} jam {m} menit`; **Terlambat** = jadwal yang absen masuk pertama di tanggal jadwal di outlet itu lebih dari 5 menit setelah jam mulai, dengan menit dihitung dari jam mulai; **Tidak hadir** = jadwal yang tanggalnya sudah lewat tanpa absen (selain Dibatalkan) di tanggal itu di outlet itu; **Lupa absen pulang** = absen berstatus itu. Absen Dibatalkan tidak dihitung di kolom mana pun. Absen tanpa jadwal masuk Hari hadir dan Total jam, tidak pernah Terlambat.
- **AC-24:** Given bulan berjalan, then Tidak hadir hanya menghitung jadwal sampai kemarin, dan jadwal hari ini yang belum diabsen tidak dihitung.
- **AC-25:** Given staf yang sudah dihapus, then barisnya tetap tampil dengan nama yang tersimpan saat absen dan tanda `(dihapus)` / `(deleted)`.
- **AC-26:** Given tidak ada absen maupun jadwal di bulan itu, then tampil `Belum ada absen atau jadwal di bulan ini.` / `No attendance or schedule this month.` tanpa tabel.
- **Rincian rekap** (keputusan pemilik 2026-12-16, #718):
  1. Kolom staf berlabel `Staf` / `Staff`; baris total berlabel `Total`.
  2. Menit terlambat dihitung dalam menit utuh, dibulatkan ke bawah (masuk 08:05:30 untuk jadwal 08:00: terlambat 5 menit).
  3. Staf yang absennya di bulan itu hanya yang Dibatalkan tidak mendapat baris.
  4. Nilai nol tetap ditulis lengkap: `0 kali, 0 menit` dan `0 jam 0 menit`.
  5. Baris total menjumlahkan setiap kolom (Hari hadir di baris total = jumlah hari-orang).
  6. Staf yang dihapus memakai nama pada absen terakhirnya, atau pada jadwalnya jika tidak punya absen.
  7. Tanpa outlet aktif, halaman menampilkan kalimat AC-26.

## Business rules

- **Money:** n/a: tidak ada gaji, tarif per jam, atau lembur (keputusan 8). Shift kasir dan kas tidak berubah; absen tidak membuka atau menutup shift kasir dan shift kasir tidak membuat absen.
- **Stock:** n/a: absensi tidak menyentuh stok.
- **Permissions:** `attendance-clock`, `attendance-roster-manage`, `attendance-manage` (keputusan 9), semuanya bisa diatur per peran di editor peran. Data hanya untuk outlet yang bisa diakses pengguna; absen dan jadwal tidak pernah tampil di outlet lain.
- **Settings:** n/a: toleransi 5 menit dan batas 16 jam tetap (keputusan 3 dan 5); pengaturan per outlet di luar cakupan.
- **Waktu:** semua tanggal dan bulan WIB (`Asia/Jakarta`); batas hari dan bulan selalu dibangun di `Asia/Jakarta`, tidak dari zona waktu aplikasi yang bisa UTC. Outlet tidak punya zona waktu sendiri (feasibility #711).

**Kasus tepi**

| Kasus | Hasil |
|---|---|
| Offline (POS antre penjualan) | Absen tidak diantrekan; pesan AC-06. Penjualan offline tidak terpengaruh |
| Dua pengguna bersamaan | AC-05 (absen masuk ganda), AC-14 (jadwal yang sama) |
| Peristiwa datang dua kali (ketukan ganda) | Satu absen (AC-05); absen pulang kedua: `Anda belum absen masuk.` / `You are not clocked in.` |
| Aksi dari kanal lain | Hanya web; API mobile di luar cakupan. Dua perangkat web: AC-03 |
| Pindah outlet aktif saat masuk | Absen tetap di outlet awal; absen pulang dari outlet mana pun menutupnya (AC-02) |
| Shift kasir ditutup paksa | Tidak memengaruhi absen |
| Shift malam melewati tengah malam | Masuk ke tanggal absen masuk (keputusan 7); jadwal `(+1)` (AC-10) |
| Staf dihapus | Absen dan jadwal tetap; rekap memakai nama tersimpan (AC-25); jadwal hari depan staf yang dihapus tidak ditampilkan di grid |
| Staf dicabut aksesnya ke outlet | Absen lama tetap di rekap outlet itu; jadwal hari depan tetap tampil di grid sampai manajer menghapusnya |
| Outlet punya absen atau jadwal lalu akan dihapus | Ditolak. Bila absensi satu-satunya riwayat outlet: `Outlet ini punya data absensi dan tidak bisa dihapus.` / `This outlet has attendance records and can't be deleted.`; bila outlet juga punya riwayat lain: pesan penolakan yang sudah ada hari ini (feasibility #711) |
| Outlet dinonaktifkan | Tidak bisa absen masuk ke outlet itu (bukan outlet aktif yang bisa dipilih); absen terbuka tetap bisa ditutup |
| Data sebelum rilis | Tidak ada absen atau jadwal lama; tidak ada backfill. Rekap bulan rilis hanya berisi data sejak rilis |
| Menu dan teks | Semua teks baru dalam bahasa Indonesia dan Inggris seperti tertulis di AC |

**Di mana setiap nilai tampil**

| Nilai | Bilah atas | Absensi saya | Jadwal kerja | Absensi (manajer) | Rekap | Audit log | Struk, dokumen pelanggan, dapur, ekspor |
|---|---|---|---|---|---|---|---|
| Jam masuk dan pulang | Masuk sejak | Ya | — | Ya | Dijumlahkan | Jam sebelum dan sesudah koreksi | Tidak |
| Status dan tanda koreksi | — | Ya | — | Ya | Dijumlahkan | Nama peristiwa | Tidak |
| Alasan koreksi | — | Tidak | — | Ya | — | **Tidak** (teks bebas) | Tidak |
| Nama staf | — | — | Ya | Ya | Ya | **Tidak** (hanya id absen) | Tidak |
| Jadwal | — | — | Ya | — | Dipakai untuk terlambat dan tidak hadir | `attendance_roster.updated` tanpa nama | Tidak |

## Non-functional requirements

- **Speed:** absen masuk dan pulang selesai dalam 2 detik; rekap satu outlet satu bulan terbuka dalam 3 detik untuk 50 staf.
- **Reliability:** tanpa koneksi tidak ada absen (AC-06); tidak ada job terjadwal: Lupa absen pulang dihitung saat dibaca.
- **Security:** semua izin diperiksa di server; data dibatasi ke outlet yang bisa diakses; waktu dari server.
- **Audit:** `attendance.corrected`, `attendance.added`, `attendance.voided`, `attendance_roster.updated`, dengan pelaku, waktu, outlet, dan id; tanpa nama staf dan tanpa alasan. Absen masuk dan pulang biasa tidak diaudit (absennya sendiri adalah catatan).
- **Language and accessibility:** Indonesia dan Inggris; tombol absen setidaknya 44 px untuk layar sentuh.

## Data and integrations

- **Data:** tabel absen (staf, outlet, jam masuk, jam pulang, nama staf saat absen, status batal, tanda koreksi atau tambahan, alasan, pengoreksi) dan tabel jadwal (staf, outlet, tanggal, jam mulai, jam selesai, pengubah terakhir), unik per staf, outlet, dan tanggal. Rinciannya keputusan tech-lead. Tidak ada kolom baru di `users`.
- **Integrations:** tidak ada yang baru.

## Success metrics

- **Pemakaian:** staf dengan `attendance-clock` di outlet yang absen masuk minimal sekali per minggu ÷ semua staf itu, per outlet per minggu (WIB). Sumber: tabel absen. Baseline 0 saat rilis; target 80% pada minggu keempat (pemilik mengonfirmasi).
- **Mutu catatan:** absen yang dikoreksi, ditambahkan, atau Lupa absen pulang ÷ semua absen, per outlet per bulan (WIB). Sumber: tabel absen. Target di bawah 10% pada bulan kedua.

## Out of scope

- Kios PIN atau absen di perangkat bersama, foto selfie, lokasi GPS, dan pemindai sidik jari.
- Gaji, tarif per jam, lembur, potongan, dan ekspor ke penggajian.
- Istirahat, cuti, izin sakit, dan tukar shift.
- Salin jadwal dari minggu lalu, toleransi terlambat per outlet, dan batas Lupa absen pulang per outlet.
- API mobile untuk absen dan notifikasi (WhatsApp, push) untuk jadwal atau keterlambatan.
- Ekspor rekap ke Excel.

## Risks and assumptions

| Risk | Impact | Mitigation |
|---|---|---|
| Staf absen dari rumah lewat ponselnya | Jam tidak jujur | Diterima untuk versi ini: keputusan 1 menolak GPS; rekap dan koreksi manajer jadi kontrolnya; tiket lanjutan kios PIN bila toko memintanya |
| Staf dapur tidak punya akun | Tidak bisa absen | Pemilik membuat akun untuk mereka; peran bawaan mendapat `attendance-clock` saat rilis |
| Manajer memperbaiki jamnya sendiri | Rekap tidak jujur | AC-20 dan audit |
| Jadwal diedit setelah hari lewat | Terlambat masa lalu berubah | AC-12 |

- [assumption] Setiap staf punya akun sendiri dan tidak berbagi akun.

## Open questions

- **Q1 (dijawab tech-lead, #711):** dua tabel (absen dan jadwal); satu absen terbuka per staf dijaga dengan kunci baris `users` di transaksi absen masuk; status (Masuk, Lupa absen pulang, Selesai, Dibatalkan) dihitung saat dibaca.
- **Q2 (dijawab tech-lead, #711):** potongan di bawah berlaku; T1 dan T3 masing-masing di bawah 1.700 baris terhitung. T1 dan T2 sama-sama membuat ketiga izin (siapa pun yang merge duluan), hanya T1 yang memberikan `attendance-clock`.

Tidak ada pertanyaan terbuka.

## Delivered by

Potongan (feasibility tech-lead #711):

- **T1 — Absen masuk dan pulang:** AC-01 sampai AC-08, tabel absen, izin dan migrasi data, penjaga hapus outlet.
- **T2 — Jadwal kerja:** AC-09 sampai AC-14, tabel jadwal. Paralel dengan T1.
- **T3 — Koreksi absen:** AC-15 sampai AC-21. Diblokir oleh T1.
- **T4 — Rekap bulanan:** AC-22 sampai AC-26. Diblokir oleh T1 dan T2.

- **Done 2026-12-18:** every issue naming this item is closed as completed, none is open. Issues: #711, #714, #715, #716, #717, #718. Merged PRs whose body names it: #712, #751, #752, #777, #779.
