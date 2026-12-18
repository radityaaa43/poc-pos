<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Authentication
    |--------------------------------------------------------------------------
    */
    'auth' => [
        'login' => 'Berhasil masuk.',
        'logout' => 'Berhasil keluar.',
        'failed' => 'Email atau password salah.',
        'throttle' => 'Terlalu banyak percobaan masuk. Silakan coba lagi dalam :seconds detik.',
        'password_reset_link_sent' => 'Link reset password telah dikirim ke email Anda.',
        'reset' => 'Password Anda telah direset.',
        'confirm_password' => 'Password yang Anda masukkan salah.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - General
    |--------------------------------------------------------------------------
    */
    'general' => [
        'created' => 'Data berhasil dibuat.',
        'updated' => 'Data berhasil diperbarui.',
        'deleted' => 'Data berhasil dihapus.',
        'saved' => 'Data berhasil disimpan.',
        'error' => 'Terjadi kesalahan. Silakan coba lagi.',
        'not_found' => 'Data tidak ditemukan.',
        'required' => 'Field ini wajib diisi.',
        'success' => 'Operasi berhasil.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Products
    |--------------------------------------------------------------------------
    */
    'products' => [
        'created' => 'Produk baru berhasil ditambahkan.',
        'updated' => 'Data produk berhasil diperbarui.',
        'deleted' => 'Produk berhasil dihapus.',
        'not_found' => 'Produk tidak ditemukan.',
        'import_success' => 'Import produk berhasil. :count produk diimpor.',
        'import_error' => 'Gagal import produk. Silakan periksa format file.',
        'export_success' => 'Export produk berhasil.',
        'barcode_generated' => 'Barcode berhasil di-generate.',
        'stock_insufficient' => 'Stok tidak mencukupi.',
        'min_stock_reached' => 'Stok minimum tercapai.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Categories
    |--------------------------------------------------------------------------
    */
    'categories' => [
        'created' => 'Kategori berhasil ditambahkan.',
        'updated' => 'Kategori berhasil diperbarui.',
        'deleted' => 'Kategori berhasil dihapus.',
        'not_found' => 'Kategori tidak ditemukan.',
        'has_products' => 'Kategori tidak dapat dihapus karena masih memiliki produk.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Customers
    |--------------------------------------------------------------------------
    */
    'customers' => [
        'created' => 'Pelanggan berhasil ditambahkan.',
        'updated' => 'Data pelanggan berhasil diperbarui.',
        'deleted' => 'Pelanggan berhasil dihapus.',
        'not_found' => 'Pelanggan tidak ditemukan.',
        'import_success' => 'Import pelanggan berhasil.',
        'import_error' => 'Gagal import pelanggan.',
        'segments_synced' => 'Segment manual pelanggan berhasil diperbarui.',
        'upgraded_to_member' => 'Pelanggan berhasil ditingkatkan menjadi member.',
        'credit_limit_not_allowed' => 'Batas piutang hanya untuk pelanggan yang boleh piutang.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Suppliers
    |--------------------------------------------------------------------------
    */
    'suppliers' => [
        'created' => 'Supplier berhasil ditambahkan.',
        'updated' => 'Data supplier berhasil diperbarui.',
        'deleted' => 'Supplier berhasil dihapus.',
        'not_found' => 'Supplier tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Transactions
    |--------------------------------------------------------------------------
    */
    'transactions' => [
        'created' => 'Transaksi berhasil disimpan.',
        'product_added' => 'Produk berhasil ditambahkan.',
        'product_not_found' => 'Produk tidak ditemukan.',
        'stock_insufficient' => 'Stok tidak mencukupi.',
        'cart_empty' => 'Keranjang kosong.',
        'hold_success' => 'Transaksi ditahan: :label',
        'resume_success' => 'Transaksi dilanjutkan.',
        'hold_cleared' => 'Transaksi ditahan berhasil dihapus.',
        'hold_not_found' => 'Transaksi ditahan tidak ditemukan.',
        'active_cart_exists' => 'Selesaikan atau tahan transaksi aktif terlebih dahulu.',
        'pending_approval' => 'Transaksi menunggu approval supervisor.',
        'payment_confirmed' => 'Pembayaran berhasil dikonfirmasi.',
        'already_paid' => 'Transaksi sudah dibayar.',
        'share_success' => 'Transaksi berhasil dishare.',
        'print_success' => 'Struk siap dicetak.',
        'transfer_rejected' => 'Transfer untuk invoice :invoice ditolak. Penjualan dapat dibayar dengan metode lain.',
        'reject_reason_required' => 'Alasan penolakan wajib diisi (minimal 3 huruf).',
        // #646: a short receipt on a pay-now single transfer is recorded; the rest is collected later.
        'partial_received' => 'Pembayaran sebagian untuk invoice :invoice dicatat: Rp :received dari Rp :asked. Sisa Rp :rest ditagih dengan Bayar selisih.',
        'short_receipt_needs_shift' => 'Buka shift dulu untuk mencatat transfer setelah shift ditutup.',
        'short_receipt_other_outlet' => 'Buka shift di outlet penjualan ini.',
        'received_at_least_one' => 'Jumlah diterima harus angka bulat minimal Rp 1.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Sales Returns
    |--------------------------------------------------------------------------
    */
    'sales_returns' => [
        'created' => 'Retur penjualan berhasil dibuat.',
        'updated' => 'Retur penjualan berhasil diperbarui.',
        'completed' => 'Retur penjualan berhasil diselesaikan.',
        'not_found' => 'Retur tidak ditemukan.',
        'qty_exceeded' => 'Jumlah retur melebihi jumlah pembelian.',
        'already_completed' => 'Retur sudah selesai diproses.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Cashier Shifts
    |--------------------------------------------------------------------------
    */
    'cashier_shifts' => [
        'opened' => 'Shift kasir berhasil dibuka.',
        'closed' => 'Shift kasir berhasil ditutup.',
        'force_closed' => 'Shift kasir dipaksa ditutup.',
        'not_found' => 'Shift tidak ditemukan.',
        'already_open' => 'Anda sudah memiliki shift yang aktif.',
        'already_closed' => 'Shift sudah ditutup.',
        'no_active_shift' => 'Tidak ada shift aktif. Buka shift terlebih dahulu.',
        'has_held_carts' => 'Masih ada transaksi ditahan. Selesaikan terlebih dahulu.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Stock Operations
    |--------------------------------------------------------------------------
    */
    'stock' => [
        'opname_created' => 'Stock opname berhasil dibuat.',
        'opname_finalized' => 'Stock opname berhasil di-finalisasi.',
        'opname_updated' => 'Item stock opname berhasil diperbarui.',
        'transfer_created' => 'Transfer stok berhasil dibuat.',
        'transfer_sent' => 'Transfer stok berhasil dikirim.',
        'transfer_received' => 'Transfer stok berhasil diterima.',
        'transfer_cancelled' => 'Transfer stok berhasil dibatalkan.',
        'mutation_logged' => 'Mutasi stok berhasil dicatat.',
        'insufficient_stock' => 'Stok tidak mencukupi untuk operasi ini.',
        'opname_final_edit' => 'Sesi stock opname yang sudah final tidak dapat diubah.',
        'opname_template' => [
            'headings' => ['ID', 'SKU', 'Nama', 'Kategori', 'Satuan', 'Stok fisik', 'Catatan'],
            'finalized' => 'Sesi stock opname sudah final.',
            'hint' => 'Kosong = tidak dihitung. Stok habis: tulis 0.',
            'summary' => ':filled item diisi, :added item baru ditambahkan, :missing item selisih belum punya alasan',
            'file' => [
                'required' => 'Pilih file .xlsx hasil hitung.',
                'not_xlsx' => 'File harus berformat .xlsx.',
                'too_big' => 'Ukuran file maksimal 2 MB.',
                'unreadable' => 'File tidak dapat dibaca sebagai .xlsx.',
                'layout' => 'Susunan kolom tidak sesuai template. Unduh template dari sesi ini.',
                'too_many_rows' => 'File berisi lebih dari :max baris data.',
                'no_counted_row' => 'Tidak ada baris dengan Stok fisik terisi.',
            ],
            'row' => [
                'line' => 'Baris :row: :causes',
                'unknown_id' => 'ID produk tidak dikenal',
                'not_in_warehouse' => 'Produk tidak ada di gudang sesi ini',
                'duplicate' => 'ID sudah muncul di baris :first',
                'physical' => 'Stok fisik harus bilangan bulat 0 atau lebih',
                'note_too_long' => 'Catatan lebih dari 255 karakter',
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Purchase Orders
    |--------------------------------------------------------------------------
    */
    'purchase_orders' => [
        'created' => 'Purchase Order berhasil dibuat.',
        'placed' => 'Purchase Order berhasil di-order.',
        'cancelled' => 'Purchase Order berhasil dibatalkan.',
        'not_found' => 'Purchase Order tidak ditemukan.',
        'cannot_cancel' => 'PO tidak dapat dibatalkan pada status ini.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Goods Receiving
    |--------------------------------------------------------------------------
    */
    'goods_receivings' => [
        'created' => 'Penerimaan barang berhasil dicatat.',
        'not_found' => 'Penerimaan barang tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Supplier Returns
    |--------------------------------------------------------------------------
    */
    'supplier_returns' => [
        'created' => 'Retur supplier berhasil dibuat.',
        'completed' => 'Retur supplier berhasil diselesaikan.',
        'cancelled' => 'Retur supplier berhasil dibatalkan.',
        'not_found' => 'Retur supplier tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Receivables
    |--------------------------------------------------------------------------
    */
    'receivables' => [
        'payment_recorded' => 'Pembayaran piutang berhasil dicatat.',
        'partial_payment' => 'Pembayaran sebagian berhasil.',
        'fully_paid' => 'Piutang lunas.',
        'not_found' => 'Piutang tidak ditemukan.',
        'collection_note_updated' => 'Catatan penagihan berhasil diperbarui.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Payables
    |--------------------------------------------------------------------------
    */
    'payables' => [
        'created' => 'Hutang supplier berhasil dicatat.',
        'payment_recorded' => 'Pembayaran hutang berhasil dicatat.',
        'not_found' => 'Hutang tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Pricing Rules
    |--------------------------------------------------------------------------
    */
    'pricing_rules' => [
        'created' => 'Aturan harga berhasil dibuat.',
        'updated' => 'Aturan harga berhasil diperbarui.',
        'deleted' => 'Aturan harga berhasil dihapus.',
        'not_found' => 'Aturan harga tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Price Lists
    |--------------------------------------------------------------------------
    */
    'price_lists' => [
        'created' => 'Price list berhasil dibuat.',
        'updated' => 'Price list berhasil diperbarui.',
        'deleted' => 'Price list berhasil dihapus.',
        'not_found' => 'Price list tidak ditemukan.',
        'item_added' => 'Item price list berhasil ditambahkan.',
        'item_removed' => 'Item price list berhasil dihapus.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Customer Vouchers
    |--------------------------------------------------------------------------
    */
    'vouchers' => [
        'created' => 'Voucher berhasil dibuat.',
        'updated' => 'Voucher berhasil diperbarui.',
        'deleted' => 'Voucher berhasil dihapus.',
        'redeemed' => 'Voucher berhasil digunakan.',
        'not_found' => 'Voucher tidak ditemukan.',
        'expired' => 'Voucher sudah kadaluarsa.',
        'already_used' => 'Voucher sudah digunakan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Customer Segments
    |--------------------------------------------------------------------------
    */
    'segments' => [
        'created' => 'Segment berhasil dibuat.',
        'updated' => 'Segment berhasil diperbarui.',
        'deleted' => 'Segment berhasil dihapus.',
        'member_added' => 'Customer berhasil ditambahkan ke segment.',
        'member_removed' => 'Customer berhasil dihapus dari segment.',
        'not_found' => 'Segment tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - CRM Campaigns
    |--------------------------------------------------------------------------
    */
    'campaigns' => [
        'created' => 'Campaign berhasil dibuat.',
        'updated' => 'Campaign berhasil diperbarui.',
        'deleted' => 'Campaign berhasil dihapus.',
        'processed' => 'Campaign sedang diproses.',
        'cancelled' => 'Campaign berhasil dibatalkan.',
        'mark_sent' => 'Log campaign berhasil ditandai terkirim.',
        'skip' => 'Log campaign berhasil dilewati.',
        'not_found' => 'Campaign tidak ditemukan.',
        'process_failed' => 'Gagal memproses campaign.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Discount Approvals
    |--------------------------------------------------------------------------
    */
    'discount_approvals' => [
        'approved' => 'Diskon berhasil di-approve.',
        'denied' => 'Diskon berhasil ditolak.',
        'not_found' => 'Request tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Bank Accounts
    |--------------------------------------------------------------------------
    */
    'bank_accounts' => [
        'created' => 'Rekening bank berhasil ditambahkan.',
        'updated' => 'Rekening bank berhasil diperbarui.',
        'deleted' => 'Rekening bank berhasil dihapus.',
        'toggled' => 'Status rekening berhasil diperbarui.',
        'order_updated' => 'Urutan rekening berhasil diperbarui.',
        'not_found' => 'Rekening bank tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Warehouses
    |--------------------------------------------------------------------------
    */
    'warehouses' => [
        'created' => 'Gudang berhasil ditambahkan.',
        'updated' => 'Gudang berhasil diperbarui.',
        'deleted' => 'Gudang berhasil dihapus.',
        'not_found' => 'Gudang tidak ditemukan.',
        'has_transactions' => 'Gudang tidak dapat dihapus karena sudah memiliki transaksi.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Settings
    |--------------------------------------------------------------------------
    */
    'settings' => [
        'saved' => 'Pengaturan berhasil disimpan.',
        'payment_updated' => 'Pengaturan payment berhasil diperbarui.',
        'store_updated' => 'Profil toko berhasil diperbarui.',
        'printer_updated' => 'Pengaturan printer berhasil disimpan.',
        'loyalty_updated' => 'Pengaturan loyalty berhasil disimpan.',
        'target_updated' => 'Target penjualan berhasil diperbarui.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - WhatsApp
    |--------------------------------------------------------------------------
    */
    'whatsapp' => [
        'test_sent' => 'Pesan test berhasil dikirim.',
        'test_failed' => 'Gagal mengirim pesan test.',
        'connected' => 'WhatsApp berhasil terhubung.',
        'disconnected' => 'WhatsApp berhasil disconnected.',
        'qr_generated' => 'QR code berhasil di-generate.',
        'start_failed' => 'Gagal memulai WhatsApp service.',
        'not_connected' => 'WhatsApp belum terhubung.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Users & Roles
    |--------------------------------------------------------------------------
    */
    'users' => [
        'created' => 'User berhasil dibuat.',
        'updated' => 'User berhasil diperbarui.',
        'deleted' => 'User berhasil dihapus.',
        'password_changed' => 'Password berhasil diubah.',
        'not_found' => 'User tidak ditemukan.',
        'cannot_delete_self' => 'Anda tidak dapat menghapus akun sendiri.',
    ],

    'roles' => [
        'created' => 'Role berhasil dibuat.',
        'updated' => 'Role berhasil diperbarui.',
        'deleted' => 'Role berhasil dihapus.',
        'not_found' => 'Role tidak ditemukan.',
        'cannot_delete_system' => 'Role sistem tidak dapat dihapus.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Audit Logs
    |--------------------------------------------------------------------------
    */
    'audit_logs' => [
        'access_denied' => 'Anda tidak memiliki izin untuk melihat audit log.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Flash Messages - Language
    |--------------------------------------------------------------------------
    */
    'language' => [
        'changed' => 'Bahasa berhasil diubah.',
        'not_found' => 'Bahasa tidak ditemukan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Messages - Kitchen Stations
    |--------------------------------------------------------------------------
    */
    'kitchen_stations' => [
        'name_taken' => 'Stasiun dapur dengan nama ini sudah ada.',
        'default_locked' => 'Dapur tidak bisa dihapus.',
    ],
    'dine_tables' => [
        'in_use_order' => 'Meja ini masih punya pesanan #:order. Selesaikan atau batalkan dulu.',
        'in_use_reservation' => 'Meja ini dipesan (reservasi #:reservation, :time). Tandai atau batalkan dulu.',
    ],
    'pos_table_order' => [
        'sent' => 'Pesanan terkirim ke :table',
        'table_unavailable' => 'Meja ini tidak tersedia.',
        'pay_later_off' => 'Bayar Belakangan tidak tersedia di outlet ini. Pilih Bayar di kasir.',
        'cart_empty' => 'Keranjang kosong. Tambahkan item dulu.',
        'raw_material' => ':product adalah bahan baku dan tidak dapat dijual.',
    ],
    'modifiers' => [
        'field_required' => 'Wajib diisi.',
        'whole_number' => 'Isi dengan angka bulat.',
        'too_large' => 'Nilai terlalu besar.',
        'gone' => 'Pilihan ini sudah tidak tersedia. Muat ulang halaman.',
        'option_needed' => 'Tambahkan minimal satu opsi.',
        'min_negative' => 'Minimum pilihan tidak boleh negatif.',
        'min_above_max' => 'Minimum pilihan tidak boleh lebih besar dari maksimum.',
        'too_few_options' => 'Jumlah opsi lebih sedikit dari minimum pilihan.',
        'max_below_one' => 'Maksimum pilihan minimal 1.',
        'required_min' => 'Grup wajib harus punya minimum pilihan minimal 1.',
        'price_negative' => 'Tambahan harga tidak boleh negatif.',
        'option_name_taken' => 'Nama opsi tidak boleh sama dalam satu grup.',
        'one_default' => 'Hanya satu opsi yang boleh menjadi default.',
        'default_required' => 'Grup wajib harus punya satu opsi default.',
        'component_invalid' => 'Bahan harus produk yang punya stok, bukan resep.',
        'component_duplicate' => 'Bahan yang sama tidak boleh dipakai dua kali dalam satu opsi.',
        'qty_below_one' => 'Jumlah bahan minimal 1.',
        'raw_material' => 'Bahan baku tidak bisa diberi modifier.',
        'ingredient_in_use' => 'Produk ini bahan opsi ":option" di grup modifier ":group". Lepas dulu dari opsi itu.',
        'option_unavailable' => 'Opsi :option untuk :menu tidak tersedia lagi.',
        'option_sold_out' => 'Opsi :option untuk :menu habis.',
        'group_min' => 'Grup :group untuk :menu belum lengkap (pilih minimal :min).',
        'group_max' => 'Grup :group untuk :menu maksimal :max pilihan.',
        'group_unavailable' => ':menu tidak bisa dipesan di outlet ini: opsi grup :group di sini kurang dari minimum.',
        'note_line' => 'Catatan: :note',
        'default_unavailable' => ':menu: pilih :group tidak tersedia.',
    ],
    'outlet_bill' => [
        'service_charge_rate' => 'Service charge harus 0 sampai 100, paling banyak 2 angka desimal.',
        'tax_kind' => 'Jenis pajak harus PPN atau PB1.',
        'pb1_rate' => 'Tarif PB1 harus 0 sampai 100, paling banyak 2 angka desimal.',
        'cash_rounding_unit' => 'Pembulatan tunai harus Tanpa, 100, atau 500.',
    ],

    'queue_number' => [
        'exhausted' => 'Nomor antrean habis, pilih format dengan lebih banyak digit',
    ],

    'outlet_queue' => [
        'prefix' => 'Awalan nomor antrean harus 0 sampai 2 huruf.',
        'digits' => 'Jumlah digit harus 2 sampai 4.',
        'reset_time' => 'Jam reset harus berformat JJ:MM.',
        'ready_minutes' => 'Batas waktu harus 1 sampai 120 menit.',
    ],

    'ready_screen' => [
        'name_required' => 'Nama layar wajib diisi.',
        'name_taken' => 'Nama layar sudah dipakai di outlet ini.',
        'language' => 'Pilih bahasa Indonesia atau English.',
        'limit' => 'Maksimal 10 layar aktif per outlet.',
        'disabled' => 'Nyalakan Layar Pesanan Siap di pengaturan outlet dulu.',
        'already_revoked' => 'Layar ini sudah dicabut.',
        'too_many' => 'Terlalu banyak percobaan. Coba lagi sebentar lagi.',
        'created' => 'Layar berhasil dibuat.',
        'regenerated' => 'Tautan layar baru dibuat.',
        'revoked' => 'Layar dicabut.',
    ],

    'dine_reservations' => [
        'clash' => 'Meja ini sudah direservasi atas nama :name pada :time. Beri jarak minimal 2 jam.',
        'not_booked' => 'Reservasi ini sudah ditandai dan tidak bisa diubah lagi.',
        'required' => 'Wajib diisi.',
        'invalid_phone' => 'Nomor HP berisi 6 sampai 30 karakter: angka, spasi, +, -, atau tanda kurung.',
        'invalid_party_size' => 'Jumlah tamu antara 1 dan 100.',
        'table_unavailable' => 'Meja ini tidak tersedia.',
        'table_has_booking' => 'Meja ini punya reservasi :name :time — tandai atau batalkan dulu',
        'clash_at_outlet' => 'Meja ini sudah direservasi outlet :outlet pada :time. Beri jarak minimal 2 jam.',
        'table_has_booking_at_outlet' => 'Meja ini punya reservasi outlet :outlet pada :time — tandai atau batalkan dulu',
    ],

    'bill_split' => [
        'has_received' => 'Tagihan :invoice sudah menerima sebagian pembayaran. Tagih sisanya dari tagihan itu di kasir.',
    ],

    'bill_together' => [
        'empty' => 'Pilih minimal dua meja yang punya tagihan belum lunas.',
        'changed' => 'Tagihan berubah, muat ulang halaman.',
        'guest' => 'Tamu di meja :table sedang membayar online. Ambil alih pembayaran atau tunggu.',
        'pending' => 'Ada tagihan yang sedang menunggu pembayaran — selesaikan pembayaran itu dulu.',
        'split' => 'Ada tagihan yang sudah di-split. Batalkan split yang terbuka dulu.',
        'total_changed' => 'Total berubah, muat ulang halaman.',
        'one_method' => 'Satu metode pembayaran untuk bayar bersama.',
        'method' => 'Bayar bersama menerima tunai atau transfer bank saja.',
        'waiting' => 'Tagihan ini sedang menunggu konfirmasi transfer bayar bersama. Konfirmasi atau batalkan transfer itu dulu.',
        'transfer_recorded' => 'Transfer dicatat. Konfirmasi setelah uang masuk.',
        'transfer_confirmed' => 'Transfer dikonfirmasi. Semua tagihan lunas.',
        'transfer_cancelled' => 'Transfer dibatalkan. Tagihan bisa dibayar dengan metode lain.',
        'no_transfer' => 'Tidak ada transfer yang menunggu.',
        'transfer_stale' => 'Tagihan sudah berubah. Batalkan transfer ini lalu bayar ulang.',
        'full_amount' => 'Transfer hanya bisa dikonfirmasi untuk jumlah penuh. Batalkan transfer lalu bayar dengan cara lain.',
    ],
    'dine_split' => [
        'foreign_line' => 'Item ini bukan bagian dari tagihan meja ini.',
        'qty_over' => 'Jumlah item melebihi yang masih tersisa di tagihan.',
        'unassigned' => 'Masih ada item yang belum ditetapkan.',
        'part_empty' => 'Setiap bagian harus berisi minimal satu item.',
        'no_items' => 'Tagihan ini tidak punya item untuk dibagi per item. Gunakan Bagi rata.',
        'part_zero' => 'Total setiap bagian harus minimal Rp 1.',
        'negative_row' => 'Ada bagian yang nilainya di bawah nol. Bagi ulang itemnya atau gunakan Bagi rata.',
        'invariant' => 'Perhitungan split tidak cocok dengan tagihan. Batalkan split dan buat ulang.',
        'already_paid' => 'Sebagian tagihan sudah dibayar lewat split; bayar sisanya penuh atau Bagi rata',
        'stale' => 'Tagihan berubah, batalkan split dan buat ulang',
    ],

    'dine_move' => [
        'audit' => 'Pesanan #:order dipindah dari :from ke :to.',
        'moved' => 'Pesanan dipindah ke :table.',
        'stale' => 'Pesanan sudah di meja :table. Muat ulang halaman.',
        'inactive' => 'Meja tujuan tidak aktif.',
        'other_outlet' => 'Meja tujuan milik outlet lain.',
        'finished' => 'Pesanan yang sudah selesai tidak bisa dipindah.',
        'guest_paying' => 'Tamu sedang membayar online. Tunggu pembayarannya atau ambil alih pembayaran.',
        'open_split' => 'Tagihan ini sedang di-split. Batalkan split yang terbuka dulu.',
    ],

    'waste' => [
        'reason_required' => 'Pilih alasan.',
        'item_required' => 'Pilih bahan baku atau menu.',
        'qty_invalid' => 'Jumlah harus angka bulat dari 1 sampai 1.000.000.',
        'recorded' => 'Waste tercatat dan stok sudah dipotong.',
        'pending' => 'Waste menunggu persetujuan. Stok belum berubah.',
        'item_not_allowed' => 'Hanya bahan baku dan menu resep yang bisa dicatat sebagai waste. ":item" bukan keduanya.',
        'no_recipe' => 'Menu ":item" belum punya resep.',
        'nothing_to_take' => 'Jumlah ":item" terlalu kecil: tidak ada bahan yang terpotong.',
        'insufficient' => 'Stok :item tidak mencukupi. Tersedia: :left.',
        'product_in_use' => 'Produk ini tidak bisa dihapus karena sudah punya catatan waste.',
        'movement' => 'Waste stok #:id.',
        'audit_recorded' => 'Waste #:id tercatat.',
        'audit_pending' => 'Waste #:id menunggu persetujuan.',
        'rejected' => 'Waste ditolak.',
        'cancelled' => 'Waste dibatalkan dan stok dikembalikan.',
        'own_record' => 'Anda tidak bisa menyetujui catatan waste sendiri; approver lain harus menyetujuinya.',
        'already_handled' => 'Sudah diproses oleh :name; tidak ada yang berubah.',
        'approver' => 'approver lain',
        'audit_approved' => 'Waste #:id disetujui dan stok dipotong.',
        'audit_rejected' => 'Waste #:id ditolak.',
        'audit_cancelled' => 'Waste #:id dibatalkan dan stok dikembalikan.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Customer credit: refusals and the manager exception
    |--------------------------------------------------------------------------
    */
    'credit' => [
        'credit_limit_exceeded' => 'Melebihi batas piutang — sisa :remaining',
        'credit_overdue' => 'Lunasi piutang yang lewat jatuh tempo dulu',
        'awaiting' => 'Menunggu persetujuan kredit',
        'reason_required' => 'Alasan wajib diisi, minimal 3 karakter.',
        'approved' => 'Disetujui',
        'denied' => 'Ditolak',
        'already_approved' => 'Sudah disetujui',
        'already_denied' => 'Sudah ditolak',
        'shift_closed' => 'Shift kasir sudah ditutup.',
        'credit_revoked' => 'Pelanggan tidak lagi boleh piutang.',
        'pay_later_off' => 'Bayar Belakangan sudah dinonaktifkan di outlet ini',
        'cart_gone' => 'Keranjang sudah tidak ada.',
        'total_changed' => 'Total berubah sejak diajukan. Tolak, lalu minta kasir mengajukan ulang.',
    ],

    'loyalty' => [
        'points_short' => 'Poin pelanggan tidak cukup lagi (tersisa :n). Ulangi tanpa penukaran poin atau dengan poin lebih sedikit.',
    ],

    'fixed_costs' => [
        'created' => 'Biaya tetap berhasil ditambahkan.',
        'outlet' => 'Pilih outlet yang bisa Anda akses.',
        'name_required' => 'Nama biaya wajib diisi.',
        'name_max' => 'Nama biaya maksimal 100 karakter.',
        'amount' => 'Nominal harus angka bulat 1 sampai 1.000.000.000.',
        'start_month' => 'Bulan mulai wajib diisi dan tidak boleh sebelum bulan lalu.',
        'end_month' => 'Bulan akhir tidak boleh sebelum bulan mulai.',
        'changed' => 'Nominal biaya tetap berhasil diubah.',
        'ended' => 'Biaya tetap berhasil diakhiri.',
        'cancelled' => 'Biaya tetap berhasil dibatalkan.',
        'replaced' => 'diganti',
        'month' => 'Bulan wajib diisi.',
        'reason_required' => 'Alasan pembatalan wajib diisi.',
        'reason_max' => 'Alasan pembatalan maksimal 255 karakter.',
        'closed' => 'Biaya tetap ini sudah berakhir atau dibatalkan. Muat ulang halaman.',
        'same_amount' => 'Nominal baru sama dengan nominal sekarang.',
        'change_month' => 'Pilih bulan ini atau sesudahnya. Bulan mulai biaya ini hanya bisa dipilih bila tidak lebih lama dari bulan lalu.',
        'after_end' => 'Mulai bulan tidak boleh setelah bulan akhir.',
        'end_past' => 'Bulan akhir harus bulan ini atau sesudahnya, dan tidak sebelum bulan mulai.',
        'end_later' => 'Akhiri hanya bisa memajukan bulan akhir. Perpanjangan dicatat sebagai biaya tetap baru.',
        'cancel_old' => 'Biaya tetap yang bulan awalnya sudah lewat tidak bisa dibatalkan. Gunakan Akhiri.',
    ],

    'attendance_roster' => [
        'saved' => 'Jadwal kerja berhasil disimpan.',
        'cleared' => 'Jadwal kerja berhasil dihapus.',
        'same_time' => 'Jam selesai harus berbeda dari jam mulai.',
        'past' => 'Jadwal hari yang sudah lewat tidak bisa diubah.',
        'foreign_user' => 'Pilih staf dari outlet ini.',
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation Messages
    |--------------------------------------------------------------------------
    */
    'payment_fees' => [
        'saved' => 'Tarif biaya pembayaran disimpan.',
        'outlet' => 'Outlet tidak bisa diakses.',
        'method' => 'Metode pembayaran tidak dikenal.',
        'rate_percent' => 'Persen harus 0 sampai 100, paling banyak dua angka desimal.',
        'fixed_amount' => 'Biaya tetap harus rupiah bulat dari 0 sampai 1.000.000.',
        'effective_from' => 'Tanggal berlaku paling awal hari ini.',
    ],

    'validation' => [
        'required' => 'Field :attribute wajib diisi.',
        'email' => 'Format email tidak valid.',
        'min' => 'Field :attribute minimal :min karakter.',
        'max' => 'Field :attribute maksimal :max karakter.',
        'numeric' => 'Field :attribute harus berupa angka.',
        'unique' => 'Field :attribute sudah digunakan.',
        'exists' => 'Field :attribute tidak ditemukan.',
        'date' => 'Format tanggal tidak valid.',
        'integer' => 'Field :attribute harus berupa bilangan bulat.',
        'positive' => 'Field :attribute harus bernilai positif.',
    ],
    'expense' => [
        'recorded' => 'Biaya harian dicatat.',
        'outlet_invalid' => 'Pilih outlet yang bisa Anda akses.',
        'date_invalid' => 'Tanggal biaya harus antara tanggal 1 bulan lalu dan hari ini.',
        'category_invalid' => 'Pilih kategori dari daftar.',
        'amount_invalid' => 'Jumlah harus angka bulat dari 1 sampai 1.000.000.000 rupiah.',
        'note_invalid' => 'Catatan maksimal 255 karakter.',
        'key_invalid' => 'Formulir tidak lengkap. Muat ulang halaman lalu coba lagi.',
        'audit_recorded' => 'Biaya harian #:id dicatat.',
        'voided' => 'Biaya harian dibatalkan.',
        'already_voided' => 'Biaya ini sudah dibatalkan oleh :name.',
        'reason_invalid' => 'Alasan wajib diisi, maksimal 500 karakter.',
        'audit_voided' => 'Biaya harian #:id dibatalkan.',
    ],
    'menu_sold_out' => [
        'refused' => ':menu sudah habis hari ini. Hapus dari keranjang untuk melanjutkan.',
        'no_outlet' => 'Shift kasir tidak terhubung ke outlet.',
        'qr_refused' => 'Maaf, :menu baru saja habis. Hapus dari pesanan untuk melanjutkan.',
        'accept_refused' => 'Pesanan ini berisi :menu yang habis hari ini. Tolak pesanan atau minta tamu mengganti menu.',
    ],
    'attendance' => [
        'clocked_in' => 'Absen masuk tercatat pukul :time.',
        'clocked_out' => 'Absen pulang tercatat pukul :time. Total :duration.',
        'duration' => ':h jam :m menit',
        'already_in' => 'Anda sudah absen masuk di :outlet sejak :time.',
        'not_in' => 'Anda belum absen masuk.',
        'no_outlet' => 'Pilih outlet aktif sebelum absen.',
        'outlet_delete_refused' => 'Outlet ini punya data absensi dan tidak bisa dihapus.',
        'corrected' => 'Absen dikoreksi.',
        'added' => 'Absen ditambahkan.',
        'voided' => 'Absen dibatalkan.',
        'reason_invalid' => 'Alasan wajib diisi, 3 sampai 200 karakter.',
        'clock_out_not_after' => 'Jam pulang harus setelah jam masuk.',
        'too_long' => 'Satu absen paling lama 24 jam.',
        'future' => 'Jam tidak boleh di masa depan.',
        'overlap' => 'Jam ini bertabrakan dengan absen lain :name pada :date.',
        'own_entry' => 'Absen Anda sendiri dikoreksi oleh pengelola lain.',
        'voided_locked' => 'Absen ini sudah dibatalkan dan tidak bisa diubah.',
        'clock_out_kept' => 'Jam pulang bisa diubah, tidak bisa dihapus.',
        'foreign_user' => 'Pilih staf outlet ini.',
    ],
];
