<?php

namespace Config;

$routes = Services::routes();

// Default routes
if (is_file(SYSTEMPATH . 'Config/Routes.php')) {
    require SYSTEMPATH . 'Config/Routes.php';
}

$routes->setDefaultNamespace('App\Controllers');
$routes->setDefaultController('Kasir');
$routes->setDefaultMethod('index');
$routes->setTranslateURIDashes(false);
$routes->set404Override();

// ==========================================
// ROUTE AUTH (LOGIN/LOGOUT) - TIDAK PERLU AUTH
// ==========================================

$routes->get('/login', 'Auth::login');
$routes->post('/auth/proses-login', 'Auth::prosesLogin');
$routes->get('/logout', 'Auth::logout');

// ==========================================
// ROUTE GATEWAY WHATSAPP INBOX (MACHINE-TO-MACHINE, BEARER TOKEN)
// ==========================================
// Dipanggil oleh Gateway Node.js/Baileys terpisah di LAN, BUKAN dari
// browser kasir -- sengaja dikecualikan dari filter session 'auth'
// (lihat app/Config/Filters.php), diproteksi filter 'gatewaytoken'
// sendiri. Lihat app/Controllers/InboxGatewayApi.php.
$routes->post('/api/inbox/gateway/messages', 'InboxGatewayApi::messages', ['filter' => 'gatewaytoken']);
$routes->post('/api/inbox/gateway/status', 'InboxGatewayApi::status', ['filter' => 'gatewaytoken']);
// TODO-F7: penanda lifecycle (pesan diedit/dihapus pelanggan).
$routes->post('/api/inbox/gateway/message-event', 'InboxGatewayApi::messageEvent', ['filter' => 'gatewaytoken']);
$routes->post('/api/inbox/gateway/message-status', 'InboxGatewayApi::messageStatus', ['filter' => 'gatewaytoken']);

// ==========================================
// ROUTE M.A.R.A (MACHINE-TO-MACHINE, BEARER TOKEN TERPISAH DARI GATEWAY)
// ==========================================
// Dipanggil oleh M.A.R.A (agent AI pemantau Inbox, jalan di aulia7,
// satu LAN), BUKAN dari browser kasir -- dikecualikan dari filter
// session 'auth' (lihat app/Config/Filters.php), diproteksi filter
// 'maratoken' sendiri (token BEDA dari gatewaytoken -- lihat
// app/Config/Mara.php). Lihat app/Controllers/MaraController.php.
$routes->get('/api/inbox/mara/export/conversations', 'MaraController::export', ['filter' => 'maratoken']);
$routes->get('/api/inbox/mara/resolve/(:num)', 'MaraController::resolve/$1', ['filter' => 'maratoken']);
// M.A.R.A -> AuliaPos -> kasir: kirim saran (balasan / daftar-periksa /
// peringatan) untuk ditampilkan di Inbox. ADDITIVE -- kontrak export/
// resolve/webhook yang sudah live TIDAK disentuh. Lihat
// docs/requirements/2026-10-13-mara-saran-ke-kasir.md.
$routes->post('/api/inbox/mara/suggestions', 'MaraController::suggestions', ['filter' => 'maratoken']);
$routes->get('/api/inbox/mara/tagihan-merah', 'MaraController::tagihanMerah', ['filter' => 'maratoken']);
$routes->post('/api/inbox/mara/tagihan-merah/kirim', 'MaraController::kirimTagihanMerah', ['filter' => 'maratoken']);

// ==========================================
// ROUTE REKONSILIASI AUTO-HEAL INBOX (WAGRAB -> AULIAPOS)
// ==========================================
$routes->post('/api/inbox/sync-missing', '\App\Controllers\Api\InboxReconcile::syncMissing');

// Endpoint browser POS (kasir/admin, session-authenticated) untuk
// kirim balasan text -- Phase 3. UI utama + polling -- Phase 4.
$routes->get('/inbox', 'Inbox::index', ['filter' => 'auth']);
$routes->get('/inbox/api/conversations', 'Inbox::apiConversations', ['filter' => 'auth']);
$routes->get('/inbox/api/conversations/(:num)/messages', 'Inbox::apiMessages/$1', ['filter' => 'auth']);
// Saran aktif dari M.A.R.A untuk satu percakapan (session kasir). Sumber
// data: tabel mara_suggestions (grup inbox), diisi lewat
// POST /api/inbox/mara/suggestions. Lihat
// docs/requirements/2026-10-13-mara-saran-ke-kasir.md.
$routes->get('/inbox/api/conversations/(:num)/suggestions', 'Inbox::apiSuggestions/$1', ['filter' => 'auth']);
$routes->get('/inbox/api/conversations/(:num)/tunggakan', 'Inbox::apiTunggakan/$1', ['filter' => 'auth']);
$routes->post('/inbox/api/conversations/(:num)/generate-saran', 'Inbox::generateSaran/$1', ['filter' => ['auth', 'csrf']]);
$routes->get('/inbox/api/gateway-status', 'Inbox::apiGatewayStatus', ['filter' => 'auth']);
$routes->get('/inbox/api/realtime-ticket', 'Inbox::apiRealtimeTicket', ['filter' => 'auth']);
$routes->get('/inbox/media/(:num)', 'Inbox::media/$1', ['filter' => 'auth']);
$routes->get('/inbox/test', 'Inbox::testPage', ['filter' => 'auth']);
$routes->post('/inbox/kirim', 'Inbox::kirim', ['filter' => 'auth']);
$routes->post('/inbox/kirim-media', 'Inbox::kirimMedia', ['filter' => 'auth']);
// Pesan KELUAR: edit (teks, <=15 menit) & hapus-untuk-semua. `(:num)` =
// `messages.id` lokal; controller memetakan ke `wa_message_id` sebelum
// memanggil adapter. Sesi auth (browser) -- token Gateway tidak pernah
// sampai ke browser (lihat Inbox::callGatewayDelete/Edit).
$routes->post('/inbox/pesan/(:num)/edit', 'Inbox::editPesan/$1', ['filter' => 'auth']);
$routes->post('/inbox/pesan/(:num)/hapus', 'Inbox::hapusPesan/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/hapus', 'Inbox::hapusPercakapan/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/ambil', 'Inbox::ambilPercakapan/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/lepas', 'Inbox::lepasPercakapan/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/tutup', 'Inbox::tutupPercakapan/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/profil', 'Inbox::updateCustomerProfile/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/konfirmasi-nomor', 'Inbox::konfirmasiNomorWhatsapp/$1', ['filter' => 'auth']);
// Inbox -> Kasir: cari/buat pelanggan, tautkan ke percakapan, balas URL Kasir.
// Lihat docs/design/2026-10-16-inbox-ke-kasir.md.
// Filter 'csrf' dipasang PER-ROUTE di sini (route baru, menulis ke dua DB).
// Filter csrf global tetap mati (keputusan TODO-BL22b); jangan hapus 'csrf'
// dari baris ini tanpa mengganti dengan perlindungan setara.
$routes->post('/inbox/percakapan/(:num)/buat-pesanan', 'Inbox::buatPesanan/$1', ['filter' => ['auth', 'csrf']]);
$routes->post('/inbox/percakapan/(:num)/tandai-dibaca', 'Inbox::tandaiDibaca/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/whatsapp-dibaca', 'Inbox::whatsappDibaca/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/snooze', 'Inbox::snoozePercakapan/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/catatan', 'Inbox::catatanInternal/$1', ['filter' => 'auth']);
// Nudge 2 (Fase 2): log keputusan kasir "[Unduh saja]" pada percakapan
// belum_diambil. Note internal server-side (teks dibangun server), coalesce
// 30 menit; tidak menyentuh kepemilikan/last-message.
$routes->post('/inbox/percakapan/(:num)/nudge-unduh', 'Inbox::catatNudgeUnduh/$1', ['filter' => 'auth']);
$routes->post('/inbox/percakapan/(:num)/handoff', 'Inbox::handoffPercakapan/$1', ['filter' => 'auth']);
// Riwayat Handoff (baca, TB-03) -- pasangan GET dari route POST di atas.
// Gerbang baca cukup `auth` (Q7); TIDAK ada gerbang assignee seperti di
// jalur tulis, dan `GET /inbox/api/conversations/(:num)/messages` tetap
// tidak tersentuh.
$routes->get('/inbox/percakapan/(:num)/handoff', 'Inbox::apiHandoffs/$1', ['filter' => 'auth']);
$routes->post('/inbox/mulai-percakapan', 'Inbox::mulaiPercakapan', ['filter' => 'auth']);
$routes->get('/inbox/api/perlu-dibalas-count', 'Inbox::apiPerluDibalasCount', ['filter' => 'auth']);
$routes->get('/inbox/api/notifikasi-ringkas', 'Inbox::apiNotifikasiRingkas', ['filter' => 'auth']);
// Daftar Template Balasan Cepat untuk dipilih kasir di composer (TODO-R1,
// read-only, admin+kasir -- bukan route CRUD, tidak masuk $adminRoutes).
$routes->get('/inbox/api/balasan-template', 'Inbox::apiBalasanTemplate', ['filter' => 'auth']);

// ==========================================
// ROUTE GANTI PASSWORD - OTOMATIS KENA AUTH
// ==========================================

$routes->get('/ganti-password', 'Auth::gantiPassword', ['filter' => 'auth']);
$routes->post('/auth/proses-ganti-password', 'Auth::prosesGantiPassword', ['filter' => 'auth']);

// ==========================================
// ROUTE PROFIL SAYA (SEMUA ROLE YANG LOGIN) - OTOMATIS KENA AUTH
// ==========================================
// Prefix 'profil' & 'foto-profil' sengaja TIDAK match salah satu
// prefix di AuthFilter::$adminRoutes, jadi bisa diakses kasir & admin.

$routes->get('/profil', 'Profil::index', ['filter' => 'auth']);
$routes->post('/profil/update', 'Profil::update', ['filter' => 'auth']);
$routes->post('/profil/foto/upload', 'Profil::uploadFoto', ['filter' => 'auth']);
$routes->post('/profil/foto/hapus', 'Profil::hapusFoto', ['filter' => 'auth']);
$routes->get('/foto-profil/(:any)', 'Profil::foto/$1', ['filter' => 'auth']);

// ==========================================
// ROUTE PREVIEW BANNER (SEMUA ROLE YANG LOGIN)
// ==========================================
$routes->get('/preview-banner', 'PreviewBanner::index', ['filter' => 'auth']);

// ==========================================
// ROUTE MIGRASI MANUAL (ADMIN-ONLY) - alternatif php spark migrate
// untuk hosting tanpa akses CLI/SSH. Lihat catatan keamanan di
// app/Controllers/MigrasiManual.php.
// ==========================================
$routes->get('/migrasi-manual', 'MigrasiManual::index', ['filter' => 'auth']);
$routes->post('/migrasi-manual/jalankan', 'MigrasiManual::jalankan', ['filter' => 'auth']);

// ==========================================
// ROUTE ARCHIVE TRANSAKSI (ADMIN-ONLY) - pindahkan transaksi lama ke
// SQLite terpisah. Lihat App\Services\TransaksiArchiveService.
// ==========================================
$routes->get('/archive-transaksi', 'ArchiveTransaksi::index', ['filter' => 'auth']);
$routes->post('/archive-transaksi/preview', 'ArchiveTransaksi::preview', ['filter' => 'auth']);
$routes->post('/archive-transaksi/jalankan', 'ArchiveTransaksi::jalankan', ['filter' => 'auth']);

// ==========================================
// ROUTE AUTO-SELESAI TRANSAKSI (ADMIN-ONLY) - pengganti Scheduled Task
// `aulia:auto-selesai`. Lihat App\Controllers\AutoSelesaiTransaksi.
// ==========================================
$routes->get('/auto-selesai-transaksi', 'AutoSelesaiTransaksi::index', ['filter' => 'auth']);
$routes->post('/auto-selesai-transaksi/preview', 'AutoSelesaiTransaksi::preview', ['filter' => 'auth']);
$routes->post('/auto-selesai-transaksi/jalankan', 'AutoSelesaiTransaksi::jalankan', ['filter' => 'auth']);

// ==========================================
// ROUTE LOG AUDIT (ADMIN-ONLY, READ-ONLY) - TODO-L3
// ==========================================
$routes->get('/log-kirim-gagal', 'LogKirimGagal::index', ['filter' => 'auth']);
$routes->get('/log-kirim-gagal/data', 'LogKirimGagal::data', ['filter' => 'auth']);
$routes->get('/log-audit-kas', 'LogAuditKas::index', ['filter' => 'auth']);
$routes->get('/log-audit-kas/data', 'LogAuditKas::data', ['filter' => 'auth']);
$routes->get('/log-closing-kas', 'LogClosingKas::index', ['filter' => 'auth']);
$routes->get('/log-closing-kas/data', 'LogClosingKas::data', ['filter' => 'auth']);

// ==========================================
// ROUTE MANAJEMEN USER (HANYA ADMIN) - OTOMATIS KENA AUTH
// ==========================================

$routes->get('/user-management', 'Auth::userManagement', ['filter' => 'auth']);
$routes->get('/auth/tambah-user', 'Auth::tambahUser', ['filter' => 'auth']);
$routes->post('/auth/simpan-user', 'Auth::simpanUser', ['filter' => 'auth']);
$routes->get('/auth/edit-user/(:num)', 'Auth::editUser/$1', ['filter' => 'auth']);
$routes->post('/auth/update-user/(:num)', 'Auth::updateUser/$1', ['filter' => 'auth']);
$routes->post('/auth/hapus-user/(:num)', 'Auth::hapusUser/$1', ['filter' => 'auth']);

// ==========================================
// ROUTE UNTUK APLIKASI KASIR AULIA - OTOMATIS KENA AUTH
// ==========================================

// Halaman Utama (Kasir)
$routes->get('/', 'Kasir::index', ['filter' => 'auth']);
$routes->get('/kasir', 'Kasir::index', ['filter' => 'auth']);


// Route Produk (CRUD)
$routes->get('/produk', 'Produk::index', ['filter' => 'auth']);
$routes->get('/produk/tambah', 'Produk::tambah', ['filter' => 'auth']);
$routes->post('/produk/simpan', 'Produk::simpan', ['filter' => 'auth']);
$routes->get('/produk/edit/(:num)', 'Produk::edit/$1', ['filter' => 'auth']);
$routes->post('/produk/update/(:num)', 'Produk::update/$1', ['filter' => 'auth']);
$routes->post('/produk/hapus/(:num)', 'Produk::hapus/$1', ['filter' => 'auth']);
$routes->post('/produk/update-inline', 'Produk::updateInline', ['filter' => 'auth']);
$routes->post('/produk/kunci/(:num)', 'Produk::kunci/$1', ['filter' => 'auth']);
$routes->post('/produk/buka-kunci/(:num)', 'Produk::bukaKunci/$1', ['filter' => 'auth']);

// Route Kategori (CRUD)
$routes->get('/kategori', 'Kategori::index', ['filter' => 'auth']);
$routes->get('/kategori/tambah', 'Kategori::tambah', ['filter' => 'auth']);
$routes->post('/kategori/simpan', 'Kategori::simpan', ['filter' => 'auth']);
$routes->get('/kategori/edit/(:num)', 'Kategori::edit/$1', ['filter' => 'auth']);
$routes->post('/kategori/update/(:num)', 'Kategori::update/$1', ['filter' => 'auth']);
$routes->post('/kategori/hapus/(:num)', 'Kategori::hapus/$1', ['filter' => 'auth']);

// Route Template Balasan Cepat (CRUD, admin-only -- lihat AuthFilter.php
// $adminRoutes; TODO-R1)
$routes->get('/balasan-template', 'BalasanTemplate::index', ['filter' => 'auth']);
$routes->get('/balasan-template/tambah', 'BalasanTemplate::tambah', ['filter' => 'auth']);
$routes->post('/balasan-template/simpan', 'BalasanTemplate::simpan', ['filter' => 'auth']);
$routes->get('/balasan-template/edit/(:num)', 'BalasanTemplate::edit/$1', ['filter' => 'auth']);
$routes->post('/balasan-template/update/(:num)', 'BalasanTemplate::update/$1', ['filter' => 'auth']);
$routes->post('/balasan-template/hapus/(:num)', 'BalasanTemplate::hapus/$1', ['filter' => 'auth']);

// Gambar template: prefix TERPISAH ('foto-template', bukan 'balasan-template'),
// pola sama dengan /foto-profil/ di atas -- sengaja TIDAK match prefix
// apa pun di AuthFilter::$adminRoutes, supaya kasir (pemakai template di
// composer Inbox) bisa memuatnya. CRUD tetap admin-only lewat rute di atas.
$routes->get('/foto-template/(:any)', 'BalasanTemplate::foto/$1', ['filter' => 'auth']);

// Route API Transaksi

$routes->post('/api/simpan-transaksi', 'Api::simpanTransaksi', ['filter' => 'auth']);
$routes->get('/api/modal/pembayaran', 'Api::modalPembayaran', ['filter' => 'auth']);
// Selesaikan transaksi dari workflow Kasir (POS) — kapabilitas khusus
// konteks, TERPISAH dari /api/ubah-status. Enforcement di controller +
// TransaksiModel::ubahStatus (syarat lunas).
$routes->post('/api/kasir/selesaikan-transaksi', 'Api::selesaikanTransaksiKasir', ['filter' => 'auth']);



// Route Pelanggan
$routes->get('/pelanggan', 'Pelanggan::index', ['filter' => 'auth']);
$routes->get('/pelanggan/tambah', 'Pelanggan::tambah', ['filter' => 'auth']);
$routes->post('/pelanggan/simpan', 'Pelanggan::simpan', ['filter' => 'auth']);
$routes->get('/pelanggan/edit/(:num)', 'Pelanggan::edit/$1', ['filter' => 'auth']);
$routes->post('/pelanggan/update/(:num)', 'Pelanggan::update/$1', ['filter' => 'auth']);
$routes->post('/pelanggan/hapus/(:num)', 'Pelanggan::hapus/$1', ['filter' => 'auth']);

// Route Transaksi (Riwayat)
$routes->get('/transaksi', 'Transaksi::index', ['filter' => 'auth']);
$routes->get('/transaksi/data', 'Transaksi::data', ['filter' => 'auth']);
$routes->get('/transaksi/detail/(:num)', 'Transaksi::detail/$1', ['filter' => 'auth']);
$routes->post('/transaksi/batal/(:num)', 'Transaksi::batal/$1', ['filter' => 'auth']);
$routes->get('/transaksi/hari-ini', 'Transaksi::hariIni', ['filter' => 'auth']);

// Route Edit Transaksi
$routes->get('/transaksi/edit/(:num)', 'Transaksi::edit/$1', ['filter' => 'auth']);
$routes->post('/transaksi/update-transaksi/(:num)', 'Transaksi::updateTransaksi/$1', ['filter' => 'auth']);

// Route Laporan
$routes->get('/laporan', 'Laporan::index', ['filter' => 'auth']);
$routes->post('/laporan/get-data', 'Laporan::getData', ['filter' => 'auth']);
$routes->get('/laporan/periode-data', 'Laporan::periodeData', ['filter' => 'auth']);
$routes->get('/laporan/periode-export', 'Laporan::periodeExport', ['filter' => 'auth']);
$routes->post('/laporan/export-excel', 'Laporan::exportExcel', ['filter' => 'auth']);

// Route Leaderboard Karyawan
$routes->get('/leaderboard', 'Leaderboard::index', ['filter' => 'auth']);
$routes->get('/leaderboard/data', 'Leaderboard::data', ['filter' => 'auth']);

// Route Tagihan
$routes->get('/tagihan', 'Tagihan::index', ['filter' => 'auth']);
$routes->get('/tagihan/data', 'Tagihan::data', ['filter' => 'auth']);
$routes->get('/tagihan/detail/(:num)', 'Tagihan::detail/$1', ['filter' => 'auth']);
$routes->post('/tagihan/lunasi/(:num)', 'Tagihan::lunasi/$1', ['filter' => 'auth']);
$routes->get('/tagihan/penagihan-merah/preview', 'Tagihan::previewPenagihan', ['filter' => 'auth']);
$routes->post('/tagihan/penagihan-merah/kirim', 'Tagihan::kirimPenagihan', ['filter' => 'auth']);

// Route API
$routes->post('/api/get-sisa-tagihan', 'Api::getSisaTagihan', ['filter' => 'auth']);
$routes->get('/api/get-jumlah-tagihan', 'Api::getJumlahTagihan', ['filter' => 'auth']);





$routes->post('/api/ubah-status', 'Api::ubahStatus', ['filter' => 'auth']);
$routes->post('/api/tambah-pembayaran', 'Api::tambahPembayaran', ['filter' => 'auth']);
$routes->get('/api/kasir-list', 'Api::kasirList', ['filter' => 'auth']);

// Route API No Order
$routes->get('/api/generate-order', 'Api::generateOrder', ['filter' => 'auth']);
$routes->get('/api/get-available-no-orders', 'Api::getAvailableNoOrders', ['filter' => 'auth']);

// Route API Pelanggan
$routes->get('/api/search-pelanggan', 'Api::searchPelanggan', ['filter' => 'auth']);
$routes->post('/api/tambah-pelanggan', 'Api::tambahPelanggan', ['filter' => 'auth']);

$routes->get('/api/get-produk-cetak', 'Api::getProdukCetak', ['filter' => 'auth']);
// Route Cetak Nota (alias)
$routes->get('/cetak/nota/(:num)', 'Cetak::index/$1', ['filter' => 'auth']);
$routes->get('/cetak/nota-langsung/(:num)', 'Cetak::notaLangsung/$1', ['filter' => 'auth']);
$routes->get('/cetak/thermal/(:num)', 'Cetak::thermal/$1', ['filter' => 'auth']);
$routes->get('/cetak/ticket/(:num)', 'Cetak::ticket/$1', ['filter' => 'auth']);
// Route API untuk cari atau buat produk (Manual Input)
$routes->post('/api/cari-atau-buat-produk', 'Api::cariAtauBuatProduk', ['filter' => 'auth']);
// Route API Search Global
$routes->get('/api/search-global', 'Api::searchGlobal', ['filter' => 'auth']);
// Skala Ukuran
$routes->get('ukuran', 'Ukuran::index', ['filter' => 'auth']);
$routes->get('ukuran/getList', 'Ukuran::getList', ['filter' => 'auth']);

// Route Cash (redesign)
$routes->get('/cash', 'Cash::index', ['filter' => 'auth']);
$routes->get('/cash/opname', 'Cash::opname', ['filter' => 'auth']);
$routes->post('/cash/opname', 'Cash::opname', ['filter' => 'auth']);
$routes->get('/cash/get-saldo-sistem', 'Cash::getSaldoSistem', ['filter' => 'auth']);
$routes->post('/cash/simpan-opname', 'Cash::simpanOpname', ['filter' => 'auth']);
$routes->get('/cash/riwayat', 'Cash::riwayat', ['filter' => 'auth']);
$routes->get('/cash/detail/(:num)', 'Cash::detail/$1', ['filter' => 'auth']);
$routes->post('/cash/simpan-kas-awal', 'Cash::simpanKasAwal', ['filter' => 'auth']);
// Route Closing Kas (admin only -- lihat AuthFilter::$adminRoutes prefix 'cash/closing')
$routes->get('/cash/closing', 'Cash::closing', ['filter' => 'auth']);
$routes->get('/cash/closing/data', 'Cash::closingData', ['filter' => 'auth']);
$routes->get('/cash/closing/detail', 'Cash::closingDetail', ['filter' => 'auth']);
$routes->post('/cash/closing/simpan', 'Cash::simpanClosing', ['filter' => 'auth']);
// Route API untuk DataTables Produk
$routes->get('/produk/get-produk-data', 'Produk::getProdukData', ['filter' => 'auth']);
// Route Kas Keluar
$routes->get('/cash/pengeluaran', 'Cash::pengeluaran', ['filter' => 'auth']);
$routes->post('/cash/tambah-pengeluaran', 'Cash::tambahPengeluaran', ['filter' => 'auth']);
// GET - mengambil data pengeluaran
$routes->get(
    '/cash/edit-pengeluaran/(:num)',
    'Cash::getPengeluaran/$1',
    ['filter' => 'auth']
);

// POST - update pengeluaran
$routes->post(
    '/cash/edit-pengeluaran/(:num)',
    'Cash::updatePengeluaran/$1',
    ['filter' => 'auth']
);
$routes->delete('/cash/hapus-pengeluaran/(:num)', 'Cash::hapusPengeluaran/$1', ['filter' => 'auth']);

$routes->get(
    '/laporan/item-harian',
    'Laporan::itemHarian'
);

$routes->get(
    '/laporan/item-harian-data',
    'Laporan::itemHarianData'
);

$routes->get(
    '/laporan/item-harian-export',
    'Laporan::itemHarianExport'
);

// BY DESIGN: laporan pembayaran dapat diakses kasir dan admin untuk rekonsiliasi
// pembayaran QRIS/transfer; cukup menggunakan filter auth.
$routes->get(
    '/laporan-pembayaran',
    'Laporan::pembayaran',
    ['filter' => 'auth']
);
$routes->get(
    '/laporan-pembayaran-data',
    'Laporan::pembayaranData',
    ['filter' => 'auth']
);
$routes->get(
    '/laporan-pembayaran-export',
    'Laporan::pembayaranExport',
    ['filter' => 'auth']
);
$routes->post(
    '/api/koreksi-pembayaran',
    'Api::koreksiPembayaran',
    ['filter' => 'auth']
);
$routes->get('/produk/maintenance', 'Produk::maintenance', ['filter' => 'auth']);
$routes->get('/produk/export-audit', 'Produk::exportAudit', ['filter' => 'auth']);
$routes->post('/produk/preview-import', 'Produk::previewImport', ['filter' => 'auth']);
$routes->post('/produk/eksekusi-import', 'Produk::eksekusiImport', ['filter' => 'auth']);

// ==========================================
// ROUTE JADWAL KARYAWAN (ADMIN-ONLY, lihat AuthFilter::$adminRoutes)
// ==========================================
$routes->get('/jadwal', 'Jadwal::index', ['filter' => 'auth']);
$routes->get('/jadwal/matrix-data', 'Jadwal::matrixData', ['filter' => 'auth']);
$routes->get('/jadwal/calendar-events', 'Jadwal::calendarEvents', ['filter' => 'auth']);
$routes->get('/jadwal/analisis-data', 'Jadwal::analisisData', ['filter' => 'auth']);
$routes->get('/jadwal/karyawan-aktif', 'Jadwal::karyawanAktif', ['filter' => 'auth']);
$routes->post('/jadwal/simpan', 'Jadwal::simpan', ['filter' => 'auth']);
$routes->delete('/jadwal/hapus/(:num)', 'Jadwal::hapus/$1', ['filter' => 'auth']);
$routes->delete('/jadwal/hapus-range', 'Jadwal::hapusRange', ['filter' => 'auth']);
$routes->post('/jadwal/swap', 'Jadwal::swap', ['filter' => 'auth']);
$routes->get('/jadwal/master', 'Jadwal::master', ['filter' => 'auth']);
$routes->post('/jadwal/master/simpan-cell', 'Jadwal::masterSimpanCell', ['filter' => 'auth']);
$routes->delete('/jadwal/master/hapus-cell', 'Jadwal::masterHapusCell', ['filter' => 'auth']);
$routes->post('/jadwal/master/apply', 'Jadwal::masterApply', ['filter' => 'auth']);

// ==========================================
// ROUTE ROSTER (READ-ONLY, untuk role KASIR -- juga bisa admin)
// ==========================================
// Sengaja prefix BEDA dari /jadwal supaya TIDAK ikut ter-blok oleh
// AuthFilter::$adminRoutes (yang melindungi seluruh /jadwal/* khusus
// admin). Cukup filter 'auth' biasa (harus login, role apa saja).
$routes->get('/roster', 'Jadwal::rosterIndex', ['filter' => 'auth']);
$routes->get('/roster/matrix-data', 'Jadwal::rosterMatrixData', ['filter' => 'auth']);
$routes->get('/roster/bulan-data', 'Jadwal::rosterBulanData', ['filter' => 'auth']);
$routes->get('/roster/hari-ini', 'Jadwal::rosterHariIni', ['filter' => 'auth']);
$routes->get('/roster/status-saya', 'Jadwal::statusJadwalSaya', ['filter' => 'auth']);
$routes->get('/roster/shift-leader-saat-ini', 'Jadwal::shiftLeaderSaatIni', ['filter' => 'auth']);
