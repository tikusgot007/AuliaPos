# CHANGELOG

## 2026-12-18 — Konfirmasi Refund Otomatis saat Edit Nota & Pilihan Kategori Kas Keluar

- **Konfirmasi refund saat edit transaksi (`Transaksi::edit()`, `Transaksi::updateTransaksi()`, `app/Views/kasir/edit.php`)**:
  - Ketika edit transaksi menurunkan `grand_total` dan memunculkan tambahan kelebihan bayar (`tambahan_kelebihan_bayar > 0`), halaman edit menampilkan modal konfirmasi dengan 3 pilihan: **Simpan & Catat Refund**, **Simpan Tanpa Catat Refund**, atau **Kembali Edit**.
  - Hanya jika pengguna memilih **Simpan & Catat Refund** (`catat_refund: true`), backend mencatat selisih tambahan tersebut ke `cash_expense` (`kategori = 'refund_penjualan'`, tanggal hari ini) dalam satu transaksi database atomik bersama update nota.
  - Pengaman: hanya selisih baru (delta) yang dicatat agar edit berulang tidak menggandakan refund; ditolak (`422`) bila hari ini sudah ada snapshot `closing_kas`; peringatan metode bayar non-tunai ditampilkan bila pembayaran awal memakai QRIS/Transfer.
- **Pilihan kategori di Kas Keluar (`Cash::pengeluaran()`, `Cash::tambahPengeluaran()`, `Cash::updatePengeluaran()`, `CashExpenseModel`, `app/Views/cash/pengeluaran.php`)**:
  - Modal Kas Keluar kini menampilkan dropdown kategori (`CashExpenseModel::KATEGORI_KELUAR`: `pengeluaran`, `refund_penjualan`, `penyesuaian`) dan backend memvalidasi serta menyimpan/memperbarui kategori tersebut (default tetap `pengeluaran` bila tidak dikirim).
- **Tidak berubah**: skema database (tanpa migrasi baru), jalur pembayaran POS, alur Inbox, dan WA-Gateway.

## 2026-12-17 — Leaderboard Karyawan Bulanan (Realtime Polling)

- **Fitur baru (`GET /leaderboard`, `GET /leaderboard/data`, filter `auth`)**:
  - Menampilkan peringkat bulanan karyawan dalam 3 kategori: **Jumlah Transaksi**, **Nominal Terbanyak** (`SUM(total_dibayar)`), dan **Rasio per Transaksi** (dengan batas minimum **50 transaksi/bulan** agar akun bervolume kecil tidak mendominasi rasio, tetap ikut di dua kategori lain).
  - Definisi hitungan konsisten dengan `Laporan.php`: berdasarkan `transaksi.tanggal`, mengelompokkan semua user pembuat transaksi (`transaksi.kasir_id`), dan mengecualikan `status IN ('batal', 'mangkrak')`. Peringkat seri di posisi 1 ditampilkan sebagai pemenang bersama.
  - Menampilkan ringkasan **Pemenang Bulan Lalu** dengan menggabungkan data live MySQL dan archive SQLite (`TransaksiArchiveService::getTransaksiMentah()`) tanpa hitung ganda (`id` live menang).
- **Realtime**: menggunakan penyegaran berkala (*polling*) JSON setiap **10 detik** ke `GET /leaderboard/data` (jeda otomatis saat tab tidak aktif) dan sorotan halus saat peringkat naik, tanpa mengubah WA-Gateway maupun Inbox.
- **File baru/diubah**: `app/Services/LeaderboardService.php`, `app/Controllers/Leaderboard.php`, `app/Views/leaderboard/index.php`, `app/Views/layout/main.php`, `app/Config/Routes.php`, `tests/unit/LeaderboardServiceTest.php`, `docs/requirements/2026-12-17-leaderboard-karyawan.md`, `docs/design/2026-12-17-leaderboard-karyawan.md`.
- **Tidak berubah**: skema database, transaksi, pembayaran, harga manual, `no_order`, Inbox, dan WA-Gateway.

## 2026-12-08 — Inbox: sinkronisasi changed-since (`?since=`), daftar paralel, dan UX multi-kasir (Tahap 5)

- **Sinkronisasi daftar changed-since (Opsi A)**:
  - `Inbox::apiConversations()` kini menerima parameter opsional `?since=...` (format `Y-m-d H:i:s` WIB atau ISO-8601; tidak valid → `400`), menyaring di sisi SQL (`updated_at >= since - 2s OR last_message_at >= since - 2s`, jendela tumpang tindih 2 detik untuk granularitas 1 detik), serta mengembalikan `conversations`, `deleted_ids` (percakapan soft-deleted sejak `since - 2s`), dan `server_time`. Tanpa `since`, paginasi lama tetap berlaku dan ikut menyertakan `server_time`.
  - Perbaikan jalur mutasi: `Inbox::ambilPercakapan()` kini ikut menulis `updated_at` WIB (A2) agar klaim kasir langsung terlihat oleh kasir lain dalam satu tick polling (~6 detik); `catatanInternal()` dan `aksiPesanKeluar()` (edit/hapus pesan keluar) ikut menyentuh `conversations.updated_at` melalui `ConversationModel::touchUpdatedAt()` (A3 opsi a). Batasan terdokumentasi: pesan `outgoing` backlog bertimestamp lama dari WA Web/HP serta `messageEvent`/`messageStatus` hanya memperbarui tabel `messages` dan mengikuti polling thread (4/12 dtk) + putaran penuh fallback.
  - `inbox-page.js`: tick polling daftar dan `segarkanSetelahAksi()` (menutup `TODO-INBOX-LIST4`) memakai `muatUlangDaftarSejak()` dengan `server_time` dari server (`INBOX_PAGE_CONFIG.serverTime` / respons API). Putaran penuh tetap menjadi fallback berkala (tiap 3 menit), saat reconnect WebSocket, saat `since` gagal/kosong, dan saat pencarian `q` aktif.
- **Daftar paralel (Opsi E)**: `ambilSemuaConversation()` mengambil halaman secara paralel per batch 5 halaman setelah halaman 1, mengurutkan ulang sesuai nomor halaman dengan dedupe `id`, dan menolak seluruh putaran bila salah satu halaman gagal.
- **UX tombol aksi & daftar (UX1–UX7)**:
  - `Ambil`, `Lepas`, `Tutup`, `Tandai Dibaca` (termasuk Nudge 1): optimistic update instan di daftar dan header, tombol disabled + spinner mencegah klik ganda, dan rollback otomatis beserta pesan error server (403/409) saat gagal.
  - `Snooze` (Follow-up): modal tidak ditutup sebelum respons server; alasan dipertahankan bila gagal dengan tombol `Coba lagi` dan `Coba simpan alasan lagi` jika snooze sukses namun catatan gagal.
  - `Kirim pesan` / `Kirim media`: status `"Mengirim…"` dan progres `"Mengirim n dari m…"` tampil di `#statusKirimBalasan`.
  - `Edit` / `Hapus pesan keluar`: optimistic update & rollback di `inbox-thread.js` serta penyegaran entri daftar setelah sukses.
  - `renderDaftarConversation()` mempertahankan `scrollTop` panel daftar.
- **Tidak berubah**: WA-Gateway, kontrak WebSocket Gateway, skema database, interval polling, serta aturan `no_order`, harga, dan pembayaran.

## 2026-12-06 — Cetak thermal: format nomor order (`format_no_order`)

- **Perbaikan tampilan**: jalur cetak thermal ESC/POS server-side (`Cetak::cetakTicketThermal()` dan `Cetak::cetakHeaderThermal()`) kini memformat `no_order` melalui `format_no_order()` sehingga struk dan ticket mencetak label blok 10.000 (mis. `110106` tercetak `B0106`), sama dengan tampilan web dan nota HTML/PDF.
- **File diubah**: `app/Controllers/Cetak.php` (2 baris).
- **Verifikasi**: simulasi lokal via `MemoryPrintConnector` lulus untuk `110106 -> B0106`, `110000 -> B0000`, dan `120000 -> C0000`; `OrderHelperTest` (32 test, 49 assertion) lulus. Uji cetak fisik pada printer thermal belum dilakukan.
- **Tidak berubah**: nilai `no_order` tersimpan di database, aturan format nomor order, dan view HTML/PDF (`nota.php`, `ticket.php`).

## 2026-12-06 — Nomor order: blok 9999 menjadi 10000 (B0106 = 110106)

- **Perubahan aturan**: pemetaan tampilan nomor order berubah dari blok 9999 ke blok 10000. `format_no_order`/`parse_no_order` (dan salinan JS di kasir + layout) kini memakai huruf = blok 10.000 dan suffix 4 digit. `B0106 = 110106` (sebelumnya 110105), `B0000` valid, `A0000` tetap ditolak (bertabrakan dengan angka polos 100000). Angka polos <= 100000 tetap tampil apa adanya; `A0001 = 100001` tidak berubah.
- **File diubah**: `app/Helpers/order_helper.php` (format + parse: ukuran blok `10000`, lebar suffix dipisah dari ukuran blok dan tetap 4 digit), `public/assets/js/kasir-shared.js` (`formatNoOrder`), `app/Views/layout/main.php` (`formatNoOrder`/`parseNoOrder`), `tests/unit/OrderHelperTest.php` (provider + kasus baru).
- **Data lama dimigrasi di Tahap 1 (2026-12-06)**: 137 baris `transaksi` (no_order >= 110000) di produksi digeser agar label tetap sama (`110105 -> 110106`, dst.). Backup pra-eksekusi: `prod-aulia_kasirdb_PREEXEC_20261206_105900.sql`.
- **Tidak berubah**: cara nomor dibuat (`max + 1`, integer), skema database, tampilan `no_order` mentah di halaman Laporan, dan pengiriman nomor dari kasir (nilai mentah).
- **Ditunda**: perbaikan format nomor order pada cetak thermal (nota/ticket).

## 2026-11-22 — Auto-SELESAI transaksi lunas setelah 7 hari

- **Aturan bisnis baru**: transaksi berstatus PROSES yang sudah LUNAS dan berumur >= 7 hari (dihitung dari tanggal transaksi) otomatis menjadi SELESAI. Sebelumnya SELESAI hanya lewat tombol, sehingga ratusan transaksi lunas menumpuk di PROSES. Ini satu-satunya pengecualian aturan "lunas tidak langsung selesai"; tombol Selesai manual tetap ada.
- **Yang tidak disentuh**: belum_bayar/dp, MANGKRAK, BATAL, dan transaksi yang sudah digabung (merged_into). Transisi tetap lewat TransaksiModel::ubahStatus(), jadi syarat LUNAS dicek ulang dari tabel pembayaran (cache status_pembayaran yang basi ditolak dan dilaporkan sebagai dilewati).
- **Cara jalan**: (1) Spark command aulia:auto-selesai [--hari=7] [--dry-run], bisa dijadwalkan bila Scheduled Task tersedia; (2) **halaman admin** Admin > Auto-Selesai Transaksi (/auto-selesai-transaksi) untuk server tanpa Scheduled Task: admin melihat jumlah kandidat, lalu menekan "Selesaikan sekarang" (konfirmasi dulu). Tidak ada migrasi dan tidak ada perubahan skema.
- **Halaman admin**: admin-only dua lapis (AuthFilter + cek inline), diproses per batch 300 transaksi supaya tidak kena batas waktu PHP (UI mengulang sampai habis). Sebelum mengubah, id + status lama ditulis ke writable/backups/auto-selesai-YYYYMMDD-HHMMSS.csv; kalau backup gagal ditulis, proses dibatalkan. Hasil dicatat di log (user_id, diubah, dilewati, sisa). Tidak otomatis: admin harus menekan tombolnya.
- **Test**: tests/integration/TransaksiAutoSelesaiTest.php (6 test, termasuk parameter limit per batch).
- **Status**: selesai test lokal; belum di-deploy. Hari pertama jalan akan menyelesaikan seluruh backlog lunas+proses yang berumur >= 7 hari, jadi jalankan --dry-run dulu.

## 2026-11-09 — Inbox: "Buat Pesanan" tidak lagi menutup window Inbox

- **Perubahan perilaku**: setelah tab utama POS diarahkan ke halaman Kasir, window Inbox **tetap
  terbuka** dan menampilkan toast "Pesanan dibuka di tab Kasir.". Sebelumnya Inbox menutup diri
  (`window.close()`) supaya tab Kasir otomatis menjadi window aktif karena `opener.focus()`
  diblokir browser.
- **Toast pelanggan baru digabung**: `#liveToast` hanya punya satu slot, jadi info "Pelanggan baru
  dibuat" dilebur menjadi "Pelanggan baru dibuat. Pesanan dibuka di tab Kasir." agar tidak saling
  menimpa.
- **Jalur cadangan**: bila tidak ada opener (Inbox dibuka dari bookmark atau tab utama ditutup) dan
  tab Kasir baru berhasil dibuka, toast yang sama juga tampil di Inbox. Bila tab baru diblokir,
  halaman Inbox sendiri yang pindah ke Kasir (tanpa toast).
- Test: `tests/js/inbox-buat-pesanan.test.js` (29 test) diperbarui pada N-3, N-7, N-13, N-22; seluruh
  8 file test JS lulus. Tidak ada perubahan PHP, route, atau skema.

## 2026-10-19 — Identitas pelanggan lewat nomor HP (Kasir + Inbox), Tahap 1

- **Aturan bisnis baru**: nomor HP = identitas pelanggan, nama hanya label. Nama tidak lagi dipakai menebak pelanggan lama (dua "Budi" tidak tertukar). Satu `PelangganResolver` dipakai `Api::simpanTransaksi` dan `Transaksi::update`; 4 digit nama selalu dihitung server dari nomor (`NAMA 4DIGIT`; tanpa nomor `NAMA` polos).
- **Kasir**: tidak ada auto-select pelanggan; dropdown selalu punya item "+ Jadikan Pelanggan Baru"; Enter memilih item teratas. Kolom telp selalu terbuka. Ganti nomor di kasir = pelanggan lain (nomor terdaftar -> pakai pemiliknya; belum terdaftar -> `NAMA 4DIGIT` baru); ganti nomor orang yang sama lewat Master Pelanggan. Piutang wajib pelanggan ber-HP.
- **Atas nama**: kolom baru `transaksi.atas_nama` (migrasi `2026-10-19-000001`) + input "Atas nama (opsional)" di Kasir; dari Inbox terisi otomatis bila nama chat beda dari pelanggan hasil nomor. Tahap 1 hanya menyimpan; tampilan `Alby(Suherman)` di daftar/laporan/arsip = Tahap 2.
- **Inbox**: nama chat sama dengan pelanggan lama TANPA nomor -> modal "Ya, Orang yang Sama" (nomor diisikan ke pelanggan lama) atau "Bukan, Pelanggan Baru".
- **Tahap 2 (tampilan)**: bila `atas_nama` ada, nama pelanggan tampil `Alby(SUHERMAN 1234)` di daftar transaksi, hari ini, detail, laporan (periode, item, pembayaran), tagihan, pencarian global, nota/ticket/thermal. Pencarian ikut mencocokkan `atas_nama`. Lewat satu helper `PelangganResolver::tampil()` / `sqlTampil()`; view `v_daftar_pembayaran` diperbarui migrasi `2026-10-19-000002`. Arsip SQLite: snapshot nama disimpan sudah dalam bentuk tampilan (tanpa ubah skema arsip); baris arsip lama tidak berubah.
- **Deploy**: jalankan `php spark migrate` (2 migrasi) SEBELUM kode ini aktif.

## 2026-10-19 — Tombol "Minta Saran AI" di panel saran Inbox

- **Aturan bisnis baru**: kasir bisa menekan "Minta Saran AI" di panel saran. AuliaPos membaca pesan percakapan hari ini (bila kosong, 15 pesan terakhir), meminta AI lewat 9router (model `aan-hermes`, batas 15 detik), lalu menyimpan satu saran bertipe `balasan` (tanpa daftar periksa dan peringatan). Bila pesanan sudah deal dan semua item ada di katalog 15 produk, saran juga membawa `action=buka_kasir` dan `cart_items` sehingga tombol "Buat Pesanan" terisi. Kasir tetap memeriksa dan mengirim sendiri; tidak ada balasan otomatis ke pelanggan.
- **Model cadangan saran AI**: batas tunggu 8 detik per model (sebelumnya 15). Bila model utama timeout, tak terhubung, atau 5xx, server mencoba `aigateway.modelCadangan` (isi dari `.env`, maks 2). Error 4xx (kecuali 429) tidak pindah model. Total terburuk 24 detik. **Model utama dan cadangan hanya dari `.env`** (tanpa default di kode): `aigateway.model = aan-hermes`, `aigateway.modelCadangan = groq/openai/gpt-oss-120b,ds/deepseek-v4-flash` (kosong = tanpa cadangan). `aigateway.model` WAJIB diisi, kosong = saran AI menolak dengan pesan jelas.
- **Kecepatan saran AI**: satu klik kini 1 panggilan AI (sebelumnya 2). Kata cari produk ditebak lokal (`AiSuggestionService::kataCariLokal`: ukuran 4R/10RS/3x4, frame, ktp, fotokopi, print, jilid, banner) di atas 15 produk populer (`produkDasar`). Diukur ±6 detik vs ±11 detik. Mode lama (AI menebak kata cari): `aigateway.kataCariDenganAi = true` di `.env`.
- **Batasan**: tombol tidak tersedia dan server menolak (403) untuk percakapan grup. Saran AI lama bertipe sama diganti saran baru. Nomor dan nama pelanggan tidak dikirim ke AI, hanya isi pesan.
- **Ganti saran**: klik "Minta Saran AI" menandai SEMUA saran aktif percakapan itu (balasan, daftar-periksa, peringatan, termasuk dari M.A.R.A) sebagai `superseded`, lalu menyimpan balasan baru. Bila AI kena HTTP 429, service mengulang satu kali setelah jeda 3 detik (`AiGateway::$jedaUlangDetik`). Jam "Sekarang" yang dikirim ke AI dihitung eksplisit di zona Asia/Jakarta, tidak bergantung `date.timezone` PHP.
- **Produk dari tabel `produk`**: tanpa katalog hardcode. Dua panggilan AI per klik: (1) AI menebak kata cari dari percakapan (maks 5, batas 8 detik; gagal = dilewati), (2) `ProdukPencari` mencari di `produk` (aktif, tidak terkunci, harga > 0, maks 30 baris) dan hasilnya digabung dengan 15 produk dasar (`Config\AiGateway::$produkDasar`) sebagai katalog prompt: nama + ID, TANPA harga. ID di `cart_items` dicek ulang ke `produk`; jumlah harus bilangan bulat 1-999; `action` selain `buka_kasir` dibuang.
- **Harga dihitung server**: AI dilarang menulis harga. Kalimat balasan yang memuat angka harga (`Rp 2.500`, `10rb`) dibuang. Bila ada `cart_items` sah, server menyisipkan `Total Rp N.` dari harga master `produk` sebelum emoji penutup. Tanpa keranjang tidak ada total (AI diminta menulis "harga ... kami cek dulu"). Biaya: ±3.000 token dan ±3-6 detik per klik.
- **Status**: selesai di dev (tes unit, feature, JS lulus dengan AI palsu). Belum dites dengan `aan-hermes` sungguhan; belum di-deploy. Di server wajib: 9router hidup, combo `aan-hermes` ada, `aigateway.apiKey` diisi di `.env`.

## 2026-10-18 — Keranjang Kasir dari saran M.A.R.A

- **Aturan bisnis baru**: saran M.A.R.A dengan `action = buka_kasir` boleh membawa `cart_items` berisi hanya `produk_id` dan `jumlah`. POS membatasi maksimal 20 baris, jumlah 1–999, serta menjumlahkan id produk kembar.
- **Harga aman**: nama, satuan, kategori, dan harga dari M.A.R.A tidak dipercaya. Kasir selalu membaca ulang master `produk`; produk tidak aktif, tidak ada, atau `harga_jual <= 0` dilewati dan kasir mendapat peringatan jumlah item gagal.
- **Tautan aman**: URL Kasir hanya menerima `saran_id`. POS memeriksa ulang saran aktif, belum kedaluwarsa, milik percakapan pelanggan yang sama, lalu mengisi keranjang sekali saat datang dari Inbox. Refresh tidak menggandakan isi.
- **Kompatibilitas browser**: berkas JavaScript Inbox/Kasir sekarang memakai query versi berbasis `filemtime`, agar browser tidak memakai skrip lama setelah rilis.
- **Status**: selesai di dev; test, mutasi, smoke HTTP, dan uji browser dev lulus. Belum di-deploy. Ada migrasi Inbox.

## 2026-10-18 — Nama pelanggan dari Inbox berformat `NAMA 4DIGIT` + "Buat Pesanan" mengarahkan tab utama

- **Aturan bisnis baru**: pelanggan yang dibuat dari tombol "Buat Pesanan" di Inbox tidak lagi
  memakai nama profil WhatsApp apa adanya. Kasir mengoreksi nama lewat modal, dan sistem menyimpan
  `NAMA + 4 digit terakhir nomor HP` dalam huruf besar (contoh: `RULY 6600`). Emoji/simbol dibuang,
  nama 2-95 karakter. 4 digit selalu dihitung server dari nomor pelanggan, tidak pernah dari input
  browser, sehingga kasir tidak bisa salah ketik nomor.
- **Pelanggan lama dirapikan bertahap**: saat "Buat Pesanan" dipakai pada pelanggan yang namanya
  belum sesuai format, nama diperbarui (UPDATE, bukan baris baru) dan `no_hp` hanya diisi bila masih
  kosong. Nomor pelanggan lain tidak pernah ditimpa. Tidak ada migrasi/penulisan massal.
- **Tanpa nomor terverifikasi tidak bisa membuat pesanan**: percakapan `@lid` murni atau nomor
  non-Indonesia (mis. `60…`) ditolak dengan pesan "Konfirmasi nomor WhatsApp dulu". Kasir memakai
  aksi konfirmasi nomor yang sudah ada.
- **Tautan percakapan tetap diutamakan**: bila percakapan sudah tertaut ke pelanggan, tautan itu
  dipakai walau nomor HP pelanggan berbeda dengan nomor chat.
- **Alur browser**: "Buat Pesanan" mengarahkan tab utama POS (window pembuka Inbox) ke halaman Kasir,
  bukan membuka tab Kasir baru. Bila tab itu masih berisi keranjang atau sedang mengedit transaksi,
  kasir diminta konfirmasi lebih dulu; keranjang lama dibuang karena pesanan yang dibuka adalah
  pesanan baru.
- **Status**: kode + test + smoke test HTTP di dev selesai; belum di-commit, belum di-deploy, uji
  browser kasir belum. Tidak ada perubahan skema database.

## 2026-10-17 — Fail-safe WAGRAB: worker reconciler di aulia7 (endpoint POS belum live)

- **Fitur (aturan bisnis baru, belum aktif penuh)**: pesan masuk WhatsApp yang tertangkap WAGRAB
  tetapi tidak masuk Inbox (drop di Evolution/Bad MAC) kini bisa ditambal otomatis. Worker
  `C:\AuliaPosGateway\scripts\wagrab-reconciler.mjs` di gateway `aulia7` berjalan tiap 3 menit,
  membaca pesan `direction='in'` dari SQLite WAGRAB dalam jendela UTC 30 → 2 menit lalu, mengabaikan
  `album`/`revoked`/`ciphertext`, dan mengirimnya ke `POST /api/inbox/sync-missing`.
- **Penandaan**: pesan hasil tambalan ditandai prefix `⚠️ [CEK WA WEB] ` pada `text` untuk media
  (file fisik tetap di WhatsApp Web, `media_path` NULL) dan `wa_message_id` yang sama tidak pernah
  tersimpan dua kali (idempotensi di endpoint). Kasir bisa membedakan pesan tambalan dari pesan normal.
- **Alarm**: bila endpoint melaporkan `inserted > 0`, worker mengirim satu notifikasi Telegram
  (`🚨 INBOX ALARM: …`) berisi jumlah pesan dan nomor pengirim terakhir-4-digit. Alert bersifat
  opsional: kredensial Telegram kosong berarti alert dilewati, rekonsiliasi tetap jalan.
- **Batas yang disengaja**: worker tidak mengunduh media, tidak menyentuh sesi Signal, dan tidak
  menulis ke database WAGRAB. Pesan lebih tua dari 30 menit tidak ditambal otomatis.
- **Status deploy**: worker + Scheduled Task `WAGRAB-Reconciler` (SYSTEM, tiap 3 menit) **aktif
  di `aulia7`**, dan endpoint `POST /api/inbox/sync-missing` **sudah live di produksi**
  (`aulia-server2`, commit `9747c31`) sejak 2026-10-17. Smoke test produksi lulus: tanpa token 401,
  token salah 401, token valid `[]` → 200, duplikat `wa_message_id` → `ignored`. Alarm Telegram
  belum diisi, dan belum ada pesan sungguhan yang ditambal sejak deploy.
- Ref: `docs/requirements/2026-10-17-wagrab-reconciler.md`, `docs/design/2026-10-17-wagrab-reconciler.md`,
  `docs/sesi/2026-10-17-wagrab-reconciler-aulia7.md`.

## 2026-10-17 — Inbox ke Kasir: tombol "Buat Pesanan" + aksi "Buka di Kasir" pada saran M.A.R.A

- **Fitur baru (aturan bisnis)**: di percakapan WhatsApp pribadi, kasir bisa menekan **Buat Pesanan**
  untuk membuka halaman Kasir dengan pelanggan sudah terisi. Server mencari pelanggan secara berurutan:
  (1) pelanggan yang sudah tertaut ke percakapan itu; (2) pelanggan dengan **nomor yang sama persis**
  (format apa pun: `08…`, `62…`, `+62 …`, spasi/strip/titik/kurung diabaikan); (3) bila tidak ada,
  **membuat pelanggan baru** dari nama percakapan (nama manual, lalu nama WhatsApp; maks. 100 karakter),
  nomor format `08…`, diskon 0. Hasilnya ditautkan ke percakapan (`conversations.pelanggan_id`).
- **Aturan penolakan**: percakapan grup dan percakapan yang dipegang kasir lain (admin boleh) ditolak;
  tanpa nama layak (kosong / kurang dari 2 karakter) ditolak 422 dengan arahan memakai Edit Profil; nama yang
  sudah dipakai pelanggan lain dengan **nomor berbeda** ditolak 409 (tidak otomatis memakai pelanggan itu,
  agar tidak salah orang). Percakapan `@lid` tanpa nomor terverifikasi **tidak pernah dicocokkan lewat
  nomor** (tidak menebak); nomor `pn` tanpa `phone` diambil dari `chat_id` `…@s.whatsapp.net`.
- **Kasir**: halaman Kasir tidak diubah; memakai ulang parameter URL yang sudah dipahami
  (`pelanggan_id`, `pelanggan_nama`, `pelanggan_telp`, `pelanggan_diskon`). Tab Kasir dibuka baru; bila
  pop-up diblokir browser, halaman Inbox berpindah ke Kasir. Tombol dinonaktifkan selama permintaan berjalan.
- **Keamanan**: route `POST /inbox/percakapan/(:num)/buat-pesanan` diverifikasi **CSRF per-route**
  (`['auth','csrf']`). Filter CSRF **global tetap mati** (keputusan TODO-BL22b, 2026-10-11) dan
  `Filters.php`/`Security.php` tidak diubah. Token berputar tiap POST; setiap balasan (sukses maupun error)
  membawa token baru. Halaman Inbox yang terbuka di dua tab bisa kedaluwarsa: kasir diminta memuat ulang.
- **Kontrak M.A.R.A (perubahan additive)**: `POST /api/inbox/mara/suggestions` menerima field opsional
  `action`. Satu-satunya nilai sah: `buka_kasir`; hanya untuk tipe `balasan` / `peringatan`; selain itu
  **400** dan saran ditolak utuh. `action` hanya **pengenal**, bukan URL/parameter: kasir melihat tombol
  "Buka di Kasir" pada saran itu, dan tombol menjalankan alur yang sama dengan Buat Pesanan untuk
  percakapan yang sedang terbuka. M.A.R.A tidak memanggil endpoint transaksional dan tidak bisa membuat
  pelanggan sendiri. Saran tanpa `action` berperilaku seperti sebelumnya; webhook AuliaPos → M.A.R.A,
  export, dan resolve **tidak berubah**. **Sisi M.A.R.A belum dikonfirmasi** (di luar workspace ini).
- **Skema (additive, nullable, tanpa FK)**: `conversations.pelanggan_id INT UNSIGNED NULL` dan
  `mara_suggestions.action VARCHAR(30) NULL`, keduanya di grup `inbox`
  (`2026-10-16-000001_AddPelangganIdToConversations`, `2026-10-17-000001_AddActionToMaraSuggestions`).
  **Belum dijalankan di dev maupun produksi**; produksi lewat `/migrasi-manual`, **jalankan migrasi
  sebelum deploy kode** (kode memakai `conversations.pelanggan_id` di jalur panas).
- **Catatan**: `pelanggan_id` adalah rujukan logis lintas-database. Pelanggan yang dihapus kemudian
  membuat tautan menggantung; ditangani dengan menyelesaikan ulang saat tombol ditekan. Pelanggan baru yang
  dibuat lalu gagal ditautkan dihapus kembali (dua database tidak bisa atomik). Pencocokan nomor memeriksa
  maksimal 20 kandidat per pencarian (batas yang disengaja, didokumentasikan di test).
- Ref: `docs/requirements/2026-10-16-inbox-ke-kasir.md`, `docs/design/2026-10-16-inbox-ke-kasir.md`.
  Test: `tests/feature/InboxBuatPesananTest.php` (28), `tests/feature/PelangganFindByNomorTest.php` (13,
  MariaDB sungguhan), `tests/feature/MaraSuggestionsTest.php` (+3 test `action`),
  `tests/js/inbox-buat-pesanan.test.js` (14), `tests/js/inbox-suggestions.test.js` (+6).

## 2026-10-13 — Inbox: M.A.R.A mengirim saran ke kasir (balasan / daftar-periksa / peringatan)

- **Fitur baru**: M.A.R.A (asisten AI pemantau Inbox di `aulia7`) kini punya jalur resmi
  mengirim **saran** ke kasir lewat AuliaPos: `POST /api/inbox/mara/suggestions` (bearer token
  `mara.apiToken`, terpisah dari token WA-Gateway). AuliaPos menyimpan saran di tabel baru
  `mara_suggestions` (database `aulia_inboxdb`), lalu kasir melihatnya di halaman Inbox saat
  membuka/menyegarkan percakapan — lewat `GET /inbox/api/conversations/(:num)/suggestions`.
- **Tiga jenis saran**: `balasan` (draft siap-pakai; kasir klik untuk mengisi kotak balasan,
  **tidak** otomatis terkirim), `daftar-periksa` (`items` sebagai checklist yang bisa dicentang
  satu-satu), dan `peringatan` (alert). Warna mengikuti `priority`: normal (biru), tinggi
  (kuning), darurat (merah).
- **Aturan saran**: maksimal 1 aktif per tipe per percakapan (tipe sama saling menggantikan;
  total maksimal 3). Jaminan ini ditegakkan lewat kunci baris percakapan (`SELECT ... FOR UPDATE`)
  di dalam transaksi supersede+insert, supaya tetap berlaku walau ada dua kiriman bersamaan.
  `expires_at` hilang otomatis: kasir membalas **atau** lewat 30 menit (default bila M.A.R.A
  tidak mengirim). Saran yang lewat waktu tidak ditampilkan (tanpa label "basi").
- **Saat kasir membalas**: begitu sebuah pesan keluar berhasil terkirim (balasan biasa, teruskan,
  **atau** balasan staff yang disinkronkan dari WA Web/HP lewat webhook Gateway) pada percakapan
  itu, semua saran aktif di percakapan itu diset `expired` — barisnya **tetap ada** sebagai jejak
  audit (tidak dihapus). Kalau kirim gagal, status saran tidak berubah.
- **Jalur "cukup simpan" (Opsi A)**: tanpa push realtime — saran muncul beberapa detik setelah
  M.A.R.A mengirim, jauh di dalam SLA. Tidak ada perubahan pada Gateway maupun kontrak
  export/resolve/webhook yang sudah live.
- **Skema**: tabel baru `mara_suggestions` (grup `inbox`, additive murni, tanpa FK). Perlu
  dijalankan saat deploy produksi lewat `/migrasi-manual`.
- **Keamanan**: M.A.R.A diperlakukan sebagai pemanggil tidak tepercaya — semua input divalidasi
  penuh sebelum simpan; teks saran di-escape saat render (anti-XSS). M.A.R.A tidak pernah
  menyentuh database/gateway/browser langsung.
- **Terbuka**: bentuk balasan yang diharapkan M.A.R.A (`{status, data:{id}}`) masih perlu
  dikonfirmasi ke sisi M.A.R.A saat integrasi (di luar workspace ini).
- **Deploy produksi 2026-10-13**: AULIA-SERVER2 (`192.168.1.10`) `7f44401` → `007a9a5`; migrasi
  `mara_suggestions` via `/migrasi-manual`. Smoke test produksi lulus (401 tanpa token, 201 kirim
  valid, 302 baca kasir tanpa session). Tidak ada perubahan gateway.
- Ref: `docs/requirements/2026-10-13-mara-saran-ke-kasir.md`,
  `docs/design/2026-10-13-mara-saran-ke-kasir.md`. Test:
  `tests/feature/MaraSuggestionsTest.php`, `tests/js/inbox-suggestions.test.js`.

## 2026-10-12 — Inbox: pemilih emoji di composer + reaksi pelanggan tampil sebagai kutipan

- **Pemilih emoji**: tombol senyum baru di composer membuka panel ±80 emoji umum dalam
  beberapa kelompok. Emoji disisipkan di posisi kursor (tidak mengganti teks) dan belum
  terkirim sampai kasir menekan Kirim. Daftar emoji tersimpan lokal (tanpa internet, tanpa
  library baru); belum ada fitur cari.
- **Perubahan aturan — reaksi pelanggan kini tercatat**: sebelumnya reaksi emoji pelanggan
  pada sebuah pesan dibuang Gateway tanpa jejak. Sekarang reaksi di **chat pribadi (1-1)**
  masuk ke Inbox sebagai pesan masuk berisi emoji yang **mengutip pesan yang direaksi**, dan
  diperlakukan sebagai **pesan baru**: menjadi pesan terakhir, percakapan kembali "perlu
  dibalas", dan percakapan yang sudah ditutup terbuka kembali — sama seperti pesan masuk biasa.
- **Tetap diabaikan**: reaksi di grup, reaksi dari perangkat toko sendiri, dan reaksi yang
  ditarik pelanggan. Bila pelanggan mengganti reaksinya, reaksi baru tampil sebagai baris baru.
- **Tidak berubah**: skema database, endpoint CI4, kirim/balas/teruskan. Membalas bubble reaksi
  tetap bisa, tetapi terkirim tanpa kutipan.
- **Lintas repositori**: perubahan ada di `evolution-gateway` (`normalize.js`,
  `webhookRoutes.js`); berlaku setelah adapter di-deploy ke aulia7.
- Ref: `docs/requirements/2026-10-12-reaksi-masuk-dan-emoji-picker-inbox.md`,
  `docs/design/2026-10-12-reaksi-masuk-dan-emoji-picker-inbox.md`. Test:
  `tests/js/inbox-emoji.test.js`, `tests/feature/InboxGatewayApiReaksiMasukTest.php`,
  `evolution-gateway/test/simulate-evolution-adapter.js`, `test/test-contract-ci4.js`.

## 2026-10-11 — Inbox: penanda pesan dihapus tidak lagi dobel + tombol aksi bubble melayang

- **Masalah**: bubble pesan yang dihapus di WhatsApp menampilkan informasi yang sama
  sampai tiga kali: label "Pesan diedit — teks terbaru" (bila sempat diedit), label
  "Pesan dihapus — cek WhatsApp Web" (TODO-F7), dan placeholder "Pesan ini telah dihapus"
  (task 2026-10-07). Label TODO-F7 dibuat saat isi pesan yang dihapus masih ditampilkan
  samar; sejak 2026-10-07 isi itu diganti placeholder, sehingga label tersebut berulang.
- **Perubahan tampilan**: untuk pesan `is_revoked`, hanya placeholder
  "Pesan ini telah dihapus" yang tampil. Label "Pesan dihapus — cek WhatsApp Web" dihapus,
  dan label "Pesan diedit" tidak ditampilkan lagi setelah pesan dihapus. Toggle admin
  untuk melihat isi pesan teks yang dihapus tetap sama. Label "Pesan diedit" pada pesan
  yang TIDAK dihapus tetap seperti sebelumnya.
- **Aksi bubble jadi menu dropdown** (pola WhatsApp Web): deretan tombol
  Balas/Teruskan/Edit/Hapus diganti satu panah kecil di pojok kanan-atas bubble yang
  membuka menu. Sebelumnya tombolnya hanya transparan saat tidak di-hover, sehingga tetap
  memakan satu baris kosong, membuat bubble pendek melebar, dan masih bisa terklik walau
  tak terlihat. Menu muncul saat hover/fokus dan tetap terbuka selama dipakai; pada
  perangkat sentuh panahnya selalu tampil. Bootstrap dropdown dipakai karena bundle-nya
  sudah dimuat halaman ini; tidak ada library baru. Aturan kelayakan tiap aksi tidak
  berubah (mis. Teruskan untuk audio/video/lokasi/kontak tetap tampil tapi nonaktif).
- **Tidak berubah**: data, API, skema, kebijakan privasi pesan dihapus (tetap ditentukan
  server lewat `expandable`).
- Test: `tests/js/inbox-thread.test.js` (93 test, termasuk kasus baru "edited-then-revoked").

## 2026-10-11 — Kegagalan kirim ke Gateway tidak lagi dijawab HTTP 200 (TODO-Q2b) + test jalur kirim/handoff (TODO-Q2, TODO-Q2a)

- **Masalah (TODO-Q2b)**: bila Gateway membalas HTTP 200 tetapi isinya `success:false`,
  `Inbox::gatewayFailureResponse()` meneruskan kode HTTP Gateway apa adanya, sehingga
  browser kasir menerima **HTTP 200** dengan `status:'error'`. Tampilan kasir tetap
  benar (UI membaca `json.status`), tetapi log dan monitoring melihat "sukses".
- **Perbaikan**: bila kode HTTP Gateway di bawah 400 (atau tidak ada), browser menerima
  **502**. Kode error dari Gateway (400/409/500/504, dll.) tetap diteruskan apa adanya.
  Kolom `message_send_audit.http_code` tetap menyimpan kode asli dari Gateway.
  Berlaku untuk kirim teks, kirim media, edit, dan hapus pesan (satu fungsi bersama).
- **Tidak berubah**: bentuk JSON respons, isi pesan ke kasir, skema, route, kontrak
  Gateway. Tidak ada perubahan di sisi Gateway.
- **Test baru (hanya file test, kode aplikasi lain tidak diubah)**:
  - Fake gateway `php -S` (`tests/_support/fake-gateway-router.php`,
    `FakeGatewayServer.php`) sehingga cURL asli di `Inbox.php` diuji lewat HTTP
    sungguhan tanpa mengirim ke WhatsApp.
  - `InboxKirimGatewayPalsuTest` (13 test), `InboxKirimMediaGatewayPalsuTest` (7 test),
    `InboxHandoffPercakapanTest` (23 test), `InboxLepasDanAlurPercakapanTest` (6 test),
    `InboxKirimGatewayAsliTest` (manual, di-skip kecuali `INBOX_REAL_GATEWAY_TO` diisi).
- **Verifikasi**: 2 test TODO-Q2b gagal terhadap kode lama (200 ≠ 502) dan lulus
  terhadap kode baru. Feature **233 OK** (1 skipped = test manual), unit **128 OK**
  (7 incomplete pra-ada), integration **65 OK**.
- **Deploy**: perlu `git pull` di AULIA-SERVER2; tanpa migrasi.
- Ref: `docs/TODO.md` **TODO-Q2**, **TODO-Q2a**, **TODO-Q2b**.

## 2026-10-11 — Saldo sistem negatif diperingatkan dan butuh konfirmasi sebelum opname/closing (TODO-BL30)

- **Masalah**: `CashBalanceService::getBalance()` menghitung `pemasukan - pengeluaran`
  tanpa batas bawah. Saldo kas fisik tidak mungkin negatif, jadi nilai negatif hampir
  pasti menandakan data salah (kas awal belum diisi, pengeluaran/refund salah nominal,
  atau penjualan tunai salah catat). Sebelumnya nilai itu dipakai diam-diam oleh
  Opname (`Cash::simpanOpname`) dan Closing (`Cash::simpanClosing`), dan closing
  menyimpannya sebagai snapshot imutabel (TODO-BL02), sehingga kesalahan menempel
  permanen. Terbukti bisa terjadi lewat input yang ada (mis. pengeluaran tanpa kas
  awal, atau refund besar): saldo jadi negatif tanpa peringatan apa pun.
- **Perbaikan (opsi B, keputusan user 2026-10-11)**:
  - Saat saldo sistem < 0, **server menolak** penyimpanan opname dan closing dengan
    HTTP 422 + pesan berisi nominal, sampai request membawa
    `konfirmasi_saldo_negatif = true`. Penegakan di server (bukan cuma tombol di
    browser) supaya request langsung ke endpoint tidak bisa melewatinya.
  - Opname yang dikonfirmasi mencatat jejak permanen di `alasan_selisih` dengan awalan
    `[SALDO SISTEM NEGATIF Rp -X - dikonfirmasi kasir]` (terpotong aman di 255).
  - `Cash::closingDetail()` menambahkan field `saldo_negatif`; kartu "Penerimaan
    sampai saat ini" (`/cash`) menampilkan banner merah; pop-up Opname dan modal
    Closing menampilkan peringatan + kotak centang wajib.
- **Batasan yang disengaja**: tabel `closing_kas` tidak punya kolom catatan, jadi
  konfirmasi closing tidak tersimpan sebagai teks; jejaknya hanya berupa lolosnya
  penyimpanan dari pemeriksaan server (menambah kolom = perubahan skema, diluar cakupan
  ini). Snapshot closing yang SUDAH ada tetap imutabel dan tidak diperiksa ulang.
- **Tidak berubah**: rumus saldo, nilai yang disimpan, skema, route, API
  `/cash/get-saldo-sistem`. Kasus sah tetap bisa lolos (kasir cukup mencentang).
- **Belum terverifikasi**: perilaku kotak centang/tombol di browser (test tidak
  menjalankan JavaScript). Mohon uji sekali dengan saldo negatif (pengeluaran tanpa
  kas awal) di data uji.
- **Verifikasi**: `tests/integration/CashSaldoNegatifTest.php` (6 test, endpoint
  sungguhan: opname/closing negatif ditolak tanpa konfirmasi, diterima dengan
  konfirmasi, awalan tercatat, saldo normal tak berubah, banner di `/cash`). Terhadap
  kode lama 4 test gagal; terhadap kode baru lulus. Unit **128 OK** (7 incomplete
  pra-ada), integration **65 OK**, feature **183 OK** (2 skipped).
- Ref: `docs/TODO.md` **TODO-BL30**.

## 2026-10-11 — Istilah "Pemasukan" di layar Kas diseragamkan (TODO-BL29)

- **Masalah**: kata "Pemasukan" berarti dua hal berbeda pada hari yang sama. Kartu biru
  di **Dashboard Kas** (`/cash`, menu Kas) menampilkan kotak "Penjualan / Pemasukan" =
  `saldo - kas awal` (sudah dikurangi pengeluaran dan refund; **net**), sedangkan
  pop-up **Opname Kas** ("Masuk"), halaman `/cash/opname` ("Pemasukan") dan nilai
  tersimpan `cash_opname.pemasukan_tunai` = `kas awal + penjualan tunai` (**gross**).
  Contoh (kas awal 100.000, penjualan tunai 500.000, pengeluaran 30.000, refund
  20.000): kartu menampilkan 450.000, opname 600.000. Kotak "Pengeluaran" di kartu
  juga diambil dari sumber lain (`CashExpenseModel::getTotalPengeluaranHariIni()`,
  batas waktu berbeda, tanpa memisahkan refund) daripada yang dipakai menghitung saldo.
- **Perbaikan (hanya label dan sumber angka; rumus saldo dan data tersimpan tidak
  berubah)**:
  - kartu `/cash`: kotak menjadi **"Penjualan tunai"** berisi penjualan tunai
    sebenarnya (500.000); kotak Pengeluaran kini dari `CashBalanceService` (sudah
    termasuk refund), sehingga `kas awal + penjualan tunai - pengeluaran = saldo`
    selalu cocok (100.000 + 500.000 - 50.000 = 550.000);
  - pop-up Opname: "Masuk" menjadi **"Kas awal + penjualan"** (angka tetap);
  - halaman `/cash/opname`: "Pemasukan" menjadi **"Penjualan tunai"** (500.000) di
    samping Kas Awal dan Pengeluaran;
  - halaman detail opname (`/cash/detail/(:num)`): "Pemasukan Tunai" menjadi
    **"Penjualan Tunai"** = `pemasukan_tunai - saldo_awal_hari`, karena nilai tersimpan
    sudah memuat kas awal yang tampil di baris atasnya (sebelumnya terbaca dua kali).
- **Keputusan user (2026-10-11)**: opsi A (pisahkan istilah, tanpa mengubah angka
  tersimpan) dan kotak Pengeluaran disamakan dengan perhitungan saldo.
- **Tidak berubah**: `CashBalanceService`, saldo sistem, nilai `cash_opname`
  (`pemasukan_tunai` tetap berisi kas awal + penjualan), closing kas, laporan, API
  `/cash/get-saldo-sistem` (field sama, termasuk `pemasukan`), skema, route. Tidak ada
  aturan bisnis yang berubah.
- **Dampak**: dua angka di kartu `/cash` berubah tampil: kotak penjualan (net menjadi
  penjualan murni) dan kotak Pengeluaran (kini termasuk refund bila ada).
- **Belum terverifikasi**: (1) tampilan visual di browser (test tidak menjalankan
  JavaScript; yang diuji adalah HTML yang dirender); (2) asumsi bahwa
  `pemasukan_tunai` pada opname lama di produksi selalu berisi kas awal + penjualan —
  benar untuk kode saat ini (`Cash::simpanOpname()`), tetapi opname yang dibuat oleh
  versi kode lebih lama tidak bisa diperiksa dari sini (data lokal: 0 opname).
- **Verifikasi**: `tests/integration/CashPemasukanLabelTest.php` (5 test, halaman
  sungguhan pada SQLite uji: angka kartu cocok dengan saldo, kata ambigu hilang,
  halaman opname, detail opname tanpa hitung ganda kas awal dan nilai DB utuh,
  endpoint `get-saldo-sistem` tetap). Terhadap kode lama 4 test gagal; terhadap kode
  baru lulus. Unit **128 OK** (7 incomplete pra-ada), integration **59 OK**, feature
  **183 OK** (2 skipped).
- Ref: `docs/TODO.md` **TODO-BL29**.

## 2026-10-11 — Transaksi bertotal Rp 0 mendapat status pembayaran sesuai rumus resmi (TODO-BL25)

- **Masalah** (`Api::simpanTransaksi()`): cabang `piutang` dan `draft` menulis
  `status_pembayaran = 'belum_bayar'` secara hard-coded, sedangkan rumus resmi
  `KalkulasiStatusPembayaran::hitung()` menyatakan total Rp 0 = `lunas` (tidak ada
  sisa untuk dibayar; aturan ini sudah ada dan diuji). Akibatnya transaksi Rp 0
  tersimpan `belum_bayar`: daftar tagihan (yang menghitung ulang dari angka)
  menampilkan **LUNAS**, tetapi filter "belum lunas", badge tagihan terbuka
  (`status_pembayaran != 'lunas'`) dan laporan yang membaca kolom DB melihat
  `belum_bayar`. Tagihan itu tidak bisa dilunasi (`Tagihan::lunasi` menolak karena
  sisa Rp 0) dan tidak bisa dibayar (`tambahPembayaran` menolak jumlah di atas sisa).
- **Perbaikan**: cabang `piutang` dan `draft` kini memakai
  `KalkulasiStatusPembayaran::hitung($jumlahBayar, $grandTotal)`. Total > 0 tetap
  `belum_bayar` (identik dengan sebelumnya); total tepat Rp 0 menjadi `lunas`.
  Tidak ada baris pembayaran yang dibuat untuk total Rp 0. Cabang `dp` dan metode
  bayar biasa tidak disentuh.
- **Keputusan user (2026-10-11)**: opsi A — ikuti rumus yang ada (bukan menolak
  transaksi Rp 0, yang akan mengubah aturan bisnis dan dialog "Total belanja Rp 0.
  Lanjutkan transaksi?" di `kasir/index.php`). Draft Rp 0 ikut `lunas`; ini hanya
  berarti "tidak ada yang harus dibayar", status pekerjaan tetap `proses`.
- **Catatan koreksi deskripsi TODO**: transaksi Rp 0 **tidak** terjebak selamanya —
  `ubahStatus('selesai')` memanggil `sinkronkanPembayaran()` dulu sehingga syarat
  lunas terpenuhi. Dampak nyatanya adalah ketidakkonsistenan tampilan/filter/laporan.
- **Tidak berubah**: aturan bisnis, `KalkulasiStatusPembayaran`, `Tagihan`,
  `TransaksiModel`, skema, kontrak respons. Data lama tidak disentuh.
- **Belum terverifikasi**: apakah ada transaksi Rp 0 di produksi. Data uji lokal
  (`aulia_kasirdb`: 2 transaksi, `aulia_kasirdb_clone`: kosong) tidak memilikinya,
  tetapi itu bukan data toko. Cek read-only di server:
  `SELECT id, kode_invoice, tanggal, status, status_pembayaran FROM transaksi WHERE grand_total = 0;`
  Bila ada yang berstatus `belum_bayar`, perintah `RepairTotalDibayar` dapat
  merapikannya — hanya dengan persetujuan terpisah.
- **Verifikasi**: `tests/integration/TransaksiTotalNolStatusTest.php` (6 test, lewat
  endpoint `Api::simpanTransaksi` sungguhan: piutang/draft Rp 0 → lunas,
  piutang/draft > 0 → belum_bayar, tanpa baris pembayaran, DP dan tunai tak
  berubah). Terhadap `Api.php` lama 2 test gagal; terhadap yang baru lulus. Unit
  **128 OK** (7 incomplete pra-ada), integration **54 OK**, feature **183 OK**
  (2 skipped).
- Ref: `docs/TODO.md` **TODO-BL25**.

## 2026-10-11 — `parse_no_order()` hanya menerima nomor yang bisa dihasilkan `format_no_order()` (TODO-BL24)

- **Masalah** (`app/Helpers/order_helper.php`): `parse_no_order()` hanya memakai regex
  `^([A-Z]+)(\d+)$` tanpa memeriksa rentang. Akibatnya input manual `A10000` dan
  `B0001` sama-sama menjadi nomor internal `110000` (dua format tampilan berbeda
  bertabrakan; nota menampilkan `B0001` padahal kasir mengetik `A10000`), `A0000`
  dipetakan ke `100000` (nomor lama polos), dan input sangat panjang
  (`ZZZZZZZZZZZZZZZZZZZZ0001`, `A99999999999999999999`) memicu **`TypeError`
  (HTTP 500)** karena hasil `float`, sedangkan angka polos 22 digit terpotong diam-diam.
- **Dampak data**: tidak ada duplikat nomor di DB — `no_order` bukan kolom unik dan
  duplikat dicegah aplikasi pada nomor internal (`TransaksiModel.php:380-408`); yang
  salah adalah kesesuaian tampilan dengan input. Hanya jalur input manual
  (checkbox mode manual) yang terpengaruh; dropdown mengirim angka mentah.
- **Perbaikan** (satu fungsi, tiga pemanggil ikut benar: `Api::simpanTransaksi`,
  `Transaksi::updateTransaksi`, pencarian `Transaksi::parseNoOrder`): nomor dalam
  siklus harus `1..9999` (`A0000`, `A10000` ditolak), huruf maksimal 3 karakter,
  angka setelah huruf maksimal 4 digit, angka polos maksimal 9 digit. Input yang
  ditolak memakai pesan yang sudah ada ("Format No Order tidak valid."). Docblock
  ganda di atas fungsi dibersihkan.
- **Keputusan user (2026-10-11)**: bentuk pendek tanpa nol di depan (`A1`) **tetap
  diterima** sebagai `A0001`.
- **Tidak berubah**: aturan penomoran (`siklus=9999`, `ambang=100000`),
  `format_no_order()`, nomor lama (angka polos dan seluruh keluaran
  `format_no_order()` memberi hasil identik — dibuktikan test round trip), skema.
  Belum terverifikasi: apakah ada nomor sah di produksi di luar batas yang dipilih
  (`ZZZ9999` ≈ 182 juta, jauh di atas pemakaian toko).
- **Verifikasi**: `tests/unit/OrderHelperTest.php` (30 test: round trip di batas
  siklus A/B/Z/AA/ZZ/AAA, `A1` tetap valid, huruf kecil/spasi, input tidak valid
  ditolak tanpa error). Dijalankan terhadap helper lama: 7 test gagal (2 di
  antaranya `TypeError`); terhadap helper baru: lulus. Unit **128 OK** (7 incomplete
  pra-ada), integration **48 OK**, feature **183 OK** (2 skipped).
- Ref: `docs/TODO.md` **TODO-BL24**.

## 2026-10-11 — Aksi hapus/batal tidak lagi bisa dipicu lewat link GET (TODO-BL22, sebagian)

- **Masalah**: lima route yang mengubah/menghapus data terdaftar sebagai `GET`, jadi
  satu klik link atau `<img src>` dari halaman lain (selama kasir/admin sedang login)
  sudah cukup memicunya: `/auth/hapus-user/(:num)`, `/kategori/hapus/(:num)`,
  `/pelanggan/hapus/(:num)`, `/balasan-template/hapus/(:num)`, `/transaksi/batal/(:num)`.
  `Transaksi::batal()` tidak memeriksa peran di controller (aturan peran ada di
  `TransaksiModel::ubahStatus()`), sehingga rentan dipicu dengan hak akses korban.
- **Perbaikan**: kelima route diubah menjadi `POST` (URL sama). Tombol hapus di
  `auth/user_management`, `kategori/index`, `pelanggan/index`, dan
  `balasan_template/index` diganti dari `<a href>` menjadi
  `<form method="post" data-confirm-message=...>` berisi `csrf_field()` — memakai
  mekanisme dialog "Yakin ingin menghapus?" yang sudah ada (pola sama dengan
  `produk/index.php`), jadi tampilan dan konfirmasi tidak berubah bagi pengguna.
- **Tidak berubah / sengaja ditunda**: `GET /logout` tetap GET (dampak kecil, banyak
  titik sentuh); filter `csrf` **global tetap mati** — **TODO-BL22b ditutup tanpa
  dikerjakan atas keputusan user** (effort dan risiko terlalu besar: menyalakannya
  akan memutus 71 route POST dan 33 view). Risiko yang diterima: form POST lintas
  situs tidak diblok token; mitigasi: cookie sesi `SameSite=Lax` dan akses hanya di
  LAN. `Transaksi::batal` tidak punya tombol di UI; hanya dijadikan POST, route
  tidak dihapus. Tidak ada perubahan skema atau aturan bisnis.
- **Dampak operasional**: link hapus lama yang tersimpan (bookmark/riwayat browser)
  kini menghasilkan 404. Disarankan klik satu tombol hapus di browser setelah deploy
  untuk memastikan dialog konfirmasi dan penghapusan berjalan.
- **Verifikasi**: `tests/feature/HapusHanyaPostTest.php` (12: tiap route GET →
  route tidak ditemukan, POST sampai ke controller, kasir/non-login ditolak);
  `BalasanTemplateCrudTest` disesuaikan ke POST dan tetap lulus. Unit **98 OK**
  (7 incomplete pra-ada), integration **48 OK**, feature **183 OK** (2 skipped).
  Klik tombol di browser **belum** diverifikasi (test tidak menjalankan JavaScript).
- Ref: `docs/TODO.md` **TODO-BL22** (bagian GET→POST) dan **TODO-BL22b** (ditutup
  tanpa dikerjakan; alasan dan syarat membuka ulang ada di bagian Selesai / Ditutup).

## 2026-10-11 — Perketat "Terapkan master jadwal": lewati non-aktif, atomik, batas 12 minggu (TODO-BL21)

- **Masalah** (`MasterJadwalModel::applyMaster()` / `Jadwal::masterApply()`):
  1. karyawan **non-aktif** tetap dijadwalkan (query detail master tanpa filter
     `is_active`), sehingga muncul di Matrix/Calendar/roster/statistik;
  2. **tidak transaksional**: gagal di tengah meninggalkan jadwal sebagian, dan
     hasil `simpanJadwal()` tidak diperiksa (insert gagal tanpa exception pada
     `DBDebug=false` tetap dihitung `diisi`);
  3. **tanpa batas atas** `jumlah_minggu` di server (batas `max="12"` hanya di
     atribut input HTML).
- **Perbaikan**:
  1. karyawan non-aktif **dilewati dan dilaporkan** di field terpisah
     `dilewati_nonaktif` (jumlah sel) + `nonaktif` (daftar karyawan), tidak
     dicampur dengan `dilewati`/`conflict`; UI menampilkannya sebagai peringatan;
  2. seluruh apply berjalan dalam **satu transaksi DB** dan hasil simpan tiap sel
     diperiksa — gagal berarti rollback total (tidak ada jadwal yang berubah) dan
     controller membalas error generik (detail hanya di log);
  3. server menolak `jumlah_minggu` **> 12** (`Jadwal::MAX_MINGGU_APPLY`).
- **Keputusan user (2026-10-11)**: non-aktif dilewati + dilaporkan; batas 12 minggu;
  apply semua-atau-tidak-sama-sekali.
- **Tidak berubah**: aturan isi slot kosong / lewati conflict / `overwrite`
  eksplisit (Section 24-25), `getDetailMaster()` (tampilan master tetap
  menampilkan semua karyawan), skema DB, route. Respons hanya **bertambah** dua
  field opsional. Jadwal non-aktif yang sudah terlanjur dibuat sebelumnya tidak
  dibersihkan.
- **Verifikasi**: `tests/integration/MasterJadwalApplyTest.php` (5: non-aktif
  dilewati & terlapor, conflict/overwrite tak berubah, semua non-aktif, rollback
  saat gagal di tengah, simpan gagal-diam dibatalkan) dan
  `tests/feature/JadwalMasterApplyBatasTest.php` (4: 13 & 100000 minggu ditolak,
  12 lolos batas, kasir ditolak). Unit **98 OK** (7 incomplete pra-ada),
  integration **48 OK**, feature **171 OK** (2 skipped).
- Ref: `docs/TODO.md` **TODO-BL21**.

## 2026-10-11 — Riwayat revisi closing kas + halaman Log Revisi (TODO-BL28)

- **Masalah**: baris `closing_kas` boleh diubah kapan saja (sesuai desain), tetapi
  hanya menyimpan `updated_at`/`updated_by` — nilai lama (`saldo_sistem`,
  `saldo_fisik`, `selisih`) **hilang** saat ditimpa, sehingga revisi tidak bisa
  diaudit.
- **Perubahan (aturan "closing boleh diedit" TIDAK diubah)**: setiap edit closing
  yang sudah tersimpan kini menulis satu baris riwayat append-only ke tabel baru
  `closing_kas_audit` (snapshot JSON penuh sebelum/sesudah, `user_id`,
  `created_at`) **dalam transaksi DB yang sama** dengan perubahannya — perubahan
  tanpa riwayat tidak mungkin terjadi (gagal catat riwayat → rollback). Pembuatan
  closing pertama tidak dicatat; nilai awalnya terlihat sebagai "Sebelum" pada
  revisi pertama. Pola identik `cash_expense_audit` (TODO-BL10).
- **Perubahan skema (additive)**: migrasi
  `2026-10-11-000001_CreateClosingKasAuditTable.php` membuat `closing_kas_audit`
  (tanpa FK ke `closing_kas`; index `closing_id`, `user_id`). **Wajib dijalankan di
  produksi saat deploy** (via `/migrasi-manual`) — tanpa tabel ini edit closing akan
  gagal. Rollback kode aman; tabel boleh dibiarkan.
- **Halaman baru (admin-only, read-only)**: `/log-closing-kas` ("Log Revisi Closing
  Kas", menu Administrasi) — daftar revisi dengan filter rentang tanggal revisi +
  pagination; guard admin (prefix di `AuthFilter::$adminRoutes` + cek inline).
- **File**: `ClosingKasAuditModel`, `LogClosingKas`, view `log_closing_kas/index`,
  `ClosingKasModel::simpanClosing()` (update via `updateDenganAudit()`), route,
  filter, menu `layout/main.php`.
- **Verifikasi**: `tests/integration/ClosingKasAuditTest.php` (5 test: tanpa
  riwayat saat insert, snapshot before/after, riwayat per edit, rollback saat
  riwayat gagal, JOIN user + filter waktu), `tests/feature/LogClosingKasTest.php`
  (5 test guard admin + data), `ClosingKasSimpanRaceTest` disesuaikan.
  Unit **98 OK** (7 incomplete pra-ada), integration **43 OK**, feature
  (`composer test:feature`) **167 OK** (2 skipped).
- Ref: `docs/TODO.md` **TODO-BL28**.

## 2026-10-11 — Tangani race closing kas secara presisi (TODO-BL27)

- **Bug (keandalan kas)**: `Cash::simpanClosing()` memakai `catch (\Exception)`
  yang menangkap **semua** exception lalu mengulang operasi yang sama ("retry
  buta") — error asli (mis. DB down) ikut diulang dan tertutupi. Selain itu
  `$saved = getByTanggal()` tidak diperiksa `null`, padahal respons tetap
  `status: success` sambil membaca nilai dari baris yang tak ada.
- **Perbaikan**: penanganan race unique-index `closing_kas.tanggal` dipindah ke
  `ClosingKasModel::simpanClosing()` — bila `insert()` gagal (exception **atau**
  `false` saat `DBDebug=false`), cek ulang baris tanggal; bila ada (proses lain
  menang race) → `update()`; bila tidak ada → **error asli diteruskan**. Controller
  memanggil sekali di dalam `try/catch (\Throwable)` yang mencatat log dan
  mengembalikan respons error (tidak ditelan), lalu memeriksa `$saved === null`
  → respons error 500, bukan akses `$saved[...]` pada null.
- **Bukan perubahan aturan bisnis**: snapshot `saldo_sistem` tetap imutabel
  (TODO-BL02), validasi tanggal/saldo fisik dan skema tidak berubah.
- **Verifikasi**: `tests/integration/ClosingKasSimpanRaceTest.php` (5 test:
  insert, update, race → fallback update, error asli rethrow, insert `false`
  non-race). Unit **98 OK** (7 incomplete pra-ada), integration **38 OK**.
  Feature suite tidak dijalankan di lingkungan ini.
- Ref: `docs/TODO.md` **TODO-BL27**.

## 2026-10-11 — Cegah silent data loss saat edit transaksi (TODO-BL26)

- **Bug (data-integrity transaksi)**: `Transaksi::updateTransaksi()` mengabaikan
  hasil `update()` header, `delete()` detail lama, dan setiap `insert()` detail
  baru di dalam transaksi DB. Bila query gagal — khususnya dengan `DBDebug=false`
  (kondisi produksi) kegagalan mengembalikan `false` tanpa exception — edit
  **dianggap sukses lalu di-commit**, sehingga header berubah tetapi baris detail
  hilang **tanpa pesan error**.
- **Perbaikan**: hasil `update()` header, `delete()` detail lama, dan tiap
  `insert()` detail baru kini **diperiksa**; kegagalan melempar exception sehingga
  `catch` yang ada menjalankan `transRollback()` + melepas `GET_LOCK` (tidak ada
  perubahan tersimpan sebagian). Blok hapus+insert detail dipindah ke method
  privat `simpanDetailEdit()` agar teruji; pesan error DB dibungkus
  `pesanErrorDb()` supaya pembuatan pesan tidak pernah gagal sendiri. Pola
  cek-hasil disamakan dengan jalur buat `TransaksiModel::simpanTransaksi()`.
- **Bukan perubahan aturan bisnis/kontrak**: bentuk request/response, kalkulasi
  diskon/grand total, dan aturan kelebihan bayar tidak berubah. Tidak ada
  perubahan skema.
- **Verifikasi**: `tests/unit/TransaksiDetailEditGuardTest.php` (3 test) memakai
  model double yang memaksa `delete()`/`insert()` mengembalikan `false` → pastikan
  exception dilempar (test gagal bila guard dihapus). Unit **98 OK** (7 incomplete
  pra-ada), integration **33 OK**. Feature suite tidak dijalankan di lingkungan ini
  (butuh MySQL `aulia_inboxdb_test`).
- Ref: `docs/TODO.md` **TODO-BL26**.

## 2026-10-11 — Perbaiki double-count laporan saat transaksi ter-archive tetapi gagal dihapus dari MySQL (TODO-BL20)

- **Bug (data-integrity pelaporan)**: `TransaksiArchiveService::jalankan()`
  menyalin transaksi ke archive lalu menghapusnya dari MySQL. Bila langkah hapus
  (`hapusDariUtama()`) gagal setelah salin+validasi sukses, transaksi **tertinggal
  di kedua sumber**. Laporan (`Laporan.php`) menggabungkan live + archive dengan
  `array_merge` **tanpa dedup** → transaksi/detail/pembayaran dihitung **dua kali**
  (nilai & total laporan membengkak).
- **Perbaikan (MySQL menang)**: baris archive yang ID-nya masih ada di MySQL
  dibuang saat merge, di **seluruh** jalur laporan: Per Periode (`getData()`),
  Per Kategori, Pemasukan Harian, Bulanan, Item Harian, Daftar Pembayaran, serta
  ekspor Excel/CSV. `recordsTotal`/paging ikut disesuaikan (Item Harian,
  Pembayaran, Periode) agar konsisten dengan baris yang ditampilkan.
- **Helper baru**: `Laporan::buangArsipKembar()` (kunci tunggal `id`/`pembayaran_id`
  maupun kunci gabungan untuk Item Harian), `Laporan::saringArsipById()`, plus
  deteksi read-only `TransaksiArchiveService::idTransaksiGandaDiAktif()` /
  `idTransaksiGandaPeriodeDiAktif()` (mencatat **satu** warning bila menemukan
  duplikat; tidak ada tulisan DB).
- **Bukan perubahan aturan bisnis**: nilai transaksi tidak diubah; hanya mencegah
  penghitungan ganda pada keadaan langka (penghapusan pasca-archive gagal). Tidak
  ada perubahan skema/migrasi.
- **Verifikasi**: `tests/integration/LaporanDedupArsipTest.php` (7 test) — deteksi
  duplikat live+archive, kunci tunggal & gabungan, filter paging; regresi
  `phpunit.integration.xml` **33 OK**, `phpunit.xml` (unit) **95 OK** (7 incomplete
  pra-ada). Feature suite tidak dijalankan di lingkungan ini (butuh MySQL
  `aulia_inboxdb_test`, tidak tersedia).
- Ref: `docs/TODO.md` **TODO-BL20**.

## 2026-10-10 — Halaman Log Kiriman Gagal + Log Audit Kas (TODO-L3)

- **Fitur baru (admin-only, read-only)**: dua halaman untuk membaca tabel audit
  yang sebelumnya hanya ditulis tanpa cara melihatnya.
  - **Log Kiriman Gagal** (`/log-kirim-gagal`, tabel `message_send_audit`):
    daftar kiriman keluar Inbox (teks/media/edit) yang gagal diteruskan Gateway
    WhatsApp, lengkap dengan **pratinjau isi** dan tautan ke percakapan terkait.
  - **Log Audit Kas** (`/log-audit-kas`, tabel `cash_expense_audit`): riwayat
    edit/hapus pengeluaran kas (dari TODO-BL10) — temuan tambahan sesi ini,
    polanya identik (audit write-only tanpa viewer).
- **Perubahan skema (additive)**: migrasi
  `2026-10-10-000001_AddPreviewToMessageSendAudit.php` menambah kolom
  `preview_text` (VARCHAR 1000), `media_type`, `media_file_name`, `media_size`
  ke `message_send_audit` (semua nullable). Tidak mengubah kolom lama.
- **Perilaku pratinjau**: `preview_text` diisi teks penuh untuk kirim teks/edit,
  dan caption untuk media; untuk media hanya **metadata ringan** (nama file,
  ukuran, tipe) yang disimpan — **bukan isi byte/base64**, demi menghindari
  pembesaran DB dan menjaga semangat SEC-001 (gateway juga sengaja tidak
  menyimpan isi media). Aksi **hapus pesan** tidak mengisi pratinjau (yang gagal
  adalah aksi, bukan konten baru). Baris audit yang terjadi **sebelum** migrasi
  ini akan selamanya tanpa pratinjau (bukan bug).
- **Bukan perubahan aturan bisnis transaksional**: murni penambahan fitur
  audit/visibilitas; tidak menyentuh alur transaksi, pembayaran, tagihan, atau
  kas. Tidak ada perubahan kontrak POS↔Gateway.
- **Deploy produksi**: `aulia-server2` — `git pull --ff-only` + migrasi via
  `/migrasi-manual` (2026-10-10). Backup pra-migrasi: `aulia_inboxdb` &
  `aulia_kasirdb` di `C:\xampp\backup-db-aulia-server2\`.
- Ref: `docs/TODO.md` **TODO-L3**; `docs/sesi/2026-10-10-log-audit-kiriman-gagal-dan-kas-todo-l3.md`.

## 2026-10-10 — Perbaiki korupsi encoding patch Evolution (TODO-F3) di aulia7 + dev

- **Perubahan operasional (bukan aturan bisnis)**: file
  `whatsapp.baileys.service.ts` di aulia7 (`C:\AuliaPosGateway\evolution-api-server`)
  ternyata punya korupsi encoding (mojibake) di ~15 baris komentar upstream berbahasa
  Portugis (mis. `função` → `funÃƒÆ'Ã‚Â§Ã£o`) — hasil double-encoding saat patch
  `PATCH-ADAPTER`/`PATCH-ADAPTER-LID` diterapkan manual sebelumnya. Tidak fungsional
  (hanya komentar), tapi membuat file tidak bisa dipakai sebagai referensi bersih.
- **Ditemukan saat**: membandingkan repo dev `C:\Projects\evolution-api-server`
  (working tree bersih, TANPA patch) dengan aulia7 (working tree ada 2 modifikasi
  lokal tidak ter-commit) atas permintaan user.
- **Perbaikan**: kedua patch (`PATCH-ADAPTER` view-once 2026-10-01,
  `PATCH-ADAPTER-LID` 2026-10-04) diterapkan ulang secara bersih di atas file
  upstream asli di **dev**, lalu file hasil (SHA256 `004E1D6B...`) disalin
  menggantikan file korup di **aulia7**. Diff berkurang dari `+33/-23` menjadi
  `+12/-3` (noise encoding hilang, logic patch identik). Backup file lama:
  `whatsapp.baileys.service.ts.bak-encoding-20261010121735` (aulia7).
- **Restart**: service `AuliaPosGatewayEvolution` di-restart agar source baru
  termuat (dijalankan via `tsx` langsung dari source, tanpa build step).
  Instance `aulia-toko` kembali `connected` ~2 detik pasca-restart; alur pesan
  masuk/keluar terverifikasi normal sebelum & sesudah.
- **Hasil**: dev (`C:\Projects\evolution-api-server`) dan aulia7 kini punya
  patch **identik** (hash sama) — dev dapat dipakai sebagai source of truth
  untuk menerapkan ulang patch saat Evolution di-upgrade.
- Ref: `docs/TODO.md` **TODO-F3**.

## 2026-10-10 — Aktifkan dekripsi teks pesan diedit (TODO-F8) di aulia7

- **Perubahan operasional (bukan aturan bisnis)**: `EVOLUTION_DECRYPT_MESSAGE_EDIT=1`
  ditambahkan ke `.env` adapter di `aulia7` (`C:\AuliaPosGateway\evolution-gateway\.env`).
  Sebelum ini, flag kosong/off menyebabkan adapter hanya mengirim marker lifecycle
  `event:'edited'` tanpa `edited_text` ke CI4 — `InboxGatewayApi::messageEvent()` jatuh
  ke `MessageModel::markLifecycle()` yang hanya mengisi `edited_at`, sehingga Inbox tetap
  menampilkan teks pesan **sebelum** diedit (badge "diedit" muncul, isi tidak berubah).
  Resolver dekripsi (`src/evolution/messageEditResolver.js`,
  `src/evolution/messageEditCrypto.js`) sudah terimplementasi dari spike TODO-F8
  (2026-10-04) tapi belum pernah diaktifkan di konfigurasi produksi manapun.
- **Ditemukan saat**: investigasi laporan user atas percakapan Inbox nomor
  `6281937281996` (kontak "Hamet") — pesan masuk 2026-10-10 10:30 WIB tampil
  "Ok siao" padahal pelanggan sudah mengedit jadi "oke siap"; `messages.edited_at`
  terisi tapi `messages.edited_text_resolved_at` tetap NULL.
- **Perubahan**: backup `.env` lama disimpan sebagai
  `.env.bak-20261010110856` pada folder yang sama; service Windows
  `AuliaPosGatewayAdapter` di-restart agar flag terbaca. Startup terverifikasi
  bersih (tidak ada error baru), koneksi realtime kasir otomatis reconnect.
- **Catatan**: hanya berlaku untuk event edit yang terjadi **setelah** flag aktif;
  pesan "Ok siao" milik Hamet yang sudah lewat tidak otomatis terkoreksi karena
  payload dekripsi hanya tersedia sesaat event diterima (bukan disimpan ulang).
- Ref: `docs/TODO.md` **TODO-F7**/**TODO-F8**.

## 2026-10-10 — Aktifkan webhook `MESSAGES_DELETE` (TODO-F7) di aulia7

- **Perubahan operasional**: `POST /webhook/set/aulia-toko` ke Evolution API aulia7
  menambahkan event `MESSAGES_DELETE` ke daftar subscription (sebelumnya hanya
  `MESSAGES_UPSERT`, `MESSAGES_UPDATE`, `CONNECTION_UPDATE`, `QRCODE_UPDATED`).
  Tanpa event ini, webhook hapus pesan **tidak pernah terkirim** ke adapter sama
  sekali (beda dari kasus edit: bukan payload kosong, event-nya memang tak lewat),
  sehingga `messages.revoked_at` tidak pernah terisi dan Inbox/POS tetap
  menampilkan pesan yang sudah dihapus pelanggan di WhatsApp.
- **Ditemukan saat**: audit lanjutan pasca-temuan TODO-F8 (lihat entri di atas),
  dipicu laporan user mencoba hapus pesan tapi masih tampil di POS.
- **Verifikasi**: `GET /webhook/find/aulia-toko` mengonfirmasi `MESSAGES_DELETE`
  masuk daftar `events`. **Diuji end-to-end oleh user (2026-10-10 ~11:54 WIB)**:
  badge "dihapus" muncul di Inbox; dikonfirmasi di database —
  `messages.id=3127` & `id=3390` (`revoked_at` terisi pasca-perubahan).
- **Audit tambahan** (fitur lain yang sudah diimplementasikan, dicek statusnya):
  `readreceipts: all` sudah aktif (TODO-Q3e, tidak ada masalah); patch Evolution
  view-once + LID preservation sudah terpasang (TODO-F3); Nudge 1/2 (TODO-F9)
  ternyata **sudah live** sejak deploy `a55d86e` — catatan "belum commit/deploy"
  di `docs/TODO.md` sudah dikoreksi.
- Ref: `docs/TODO.md` **TODO-F7**.

## 2026-10-09 — Cutover gateway produksi `aulia3` → `aulia7` + deploy POS ke production

- **Perubahan operasional (bukan aturan bisnis)**: gateway WhatsApp produksi
  dipindah dari `aulia3` (Scheduled Task) ke `aulia7` (Windows Service WinSW:
  `AuliaPosGatewayEvolution` + `AuliaPosGatewayAdapter`). Nomor WhatsApp
  `6285155105633` di-pairing ulang di aulia7. Port/instance tetap identik
  (`:3000` adapter, `:8080` Evolution, instance `aulia-toko`) sehingga kontrak
  CI4↔adapter tidak berubah.
- **CI4 (`aulia-server2`)**: `inbox.gatewayBaseUrl` → `http://192.168.1.68:3000`;
  proxy WebSocket Apache `/realtime-ws` → `ws://192.168.1.68:3000/realtime`
  (realtime Inbox kembali terhubung). `gateway_status` terverifikasi `connected`.
- **aulia3**: task `AuliaEvolution`/`AuliaAdapter`/`AuliaStackWatchdog`/`AuliaMonitor`
  di-**disable** (bukan dihapus) demi rollback; port 3000/8080 berhenti.
- **Deploy POS**: `aulia-server2` di-update `4c99c42` → `a55d86e` (fast-forward,
  36 commit) dan migrasi DB diterapkan — `cash_expense_audit` (`aulia_kasirdb`)
  + `message_send_audit` (`aulia_inboxdb`) — melengkapi fitur yang sebelumnya
  berstatus *"production migration deployment pending"*.
- **Backup pra-deploy**: `C:\xampp\backup-db-aulia-server2\` (mysqldump
  `aulia_kasirdb` + `aulia_inboxdb`, hash SHA256 tercatat).
- Rollback: lihat `docs/deploy.md` §8 (ditulis 2026-10-11, TODO-Q3i).
- Ref: `docs/requirements/2026-10-09-cutover-gateway-aulia7.md`.

## 2026-10-08 — Kas Keluar: audit trail + validasi tanggal (TODO-BL10)

- **Aturan bisnis baru**: pengeluaran kas (tambah/ubah) **tidak boleh**
  bertanggal masa depan, dan **tidak boleh** menyentuh tanggal yang sudah
  punya snapshot `closing_kas` (baik tanggal lama maupun tanggal baru saat
  mengedit). Berlaku juga untuk hapus: baris pada tanggal yang sudah
  di-closing tidak boleh dihapus. Hari ini dan tanggal lampau yang **belum**
  di-closing tetap boleh, tidak berubah dari sebelumnya.
- **DEC-1 (tetap berlaku)**: modul Kas Keluar TIDAK menjadi admin-only; akses
  tetap seperti sebelumnya (filter `auth`, bukan admin-gating).
- **Audit trail baru**: setiap update/delete pada `cash_expense` menulis satu
  baris ke tabel baru `cash_expense_audit` (append-only, tanpa FK supaya
  baris delete tidak ikut terhapus cascade) berisi snapshot JSON nilai
  sebelum & sesudah, pelaku, dan waktu. Create tidak diaudit (sudah tercatat
  lewat `user_id` baris itu sendiri).
- File: `app/Database/Migrations/2026-10-08-000001_CreateCashExpenseAuditTable.php`,
  `app/Models/CashExpenseAuditModel.php`, `app/Models/CashExpenseModel.php`
  (`validasiTanggal()`, `updatePengeluaran()`, `hapusPengeluaran()`),
  `app/Controllers/Cash.php` (`cekTanggalSudahClosing()` + ketiga endpoint
  kas keluar).
- **Self-review menemukan bug**: `updatePengeluaran()`/`hapusPengeluaran()`
  sebelumnya tidak memeriksa hasil `update()`/`delete()` sebelum menulis baris
  audit & commit — kegagalan validasi model (mis. nominal gagal
  `greater_than[0]`) mengembalikan `false` TANPA error level-DB, sehingga
  `transStatus()` saja tidak mendeteksinya; audit palsu bisa tertulis untuk
  perubahan yang sebenarnya tidak terjadi. Diperbaiki dengan memeriksa hasil
  `update()`/`delete()` secara eksplisit dan `transRollback()` manual bila
  gagal, sebelum pernah menulis baris audit.
- Test: `tests/unit/CashExpenseValidasiTanggalTest.php` (4 kasus),
  `tests/integration/CashExpenseAuditTest.php` (4 kasus, termasuk regresi
  bug di atas), `tests/integration/CashExpenseClosingLockTest.php`
  (5 kasus) — seluruhnya lulus (`phpunit.xml`, `phpunit.integration.xml`).
- Ref: `docs/requirements/2026-10-08-audit-validasi-kas-keluar.md`,
  `docs/design/2026-10-08-audit-validasi-kas-keluar.md`.
- **Migrasi belum dijalankan ke database produksi** — menunggu jadwal
  deployment terpisah.

## 2026-10-07 — Inbox: Toggle admin untuk expand isi pesan yang dihapus (teks saja)

- Setting GLOBAL baru (bukan per-user, bukan RBAC) lewat `.env`:
  `inbox.deletedMessageLocked` (default `true` = LOCKED).
- **LOCKED** (default): respons `GET /inbox/api/conversations/(:num)/messages`
  untuk pesan dengan `revoked_at` terisi kini **membuang** `text` dan
  `media_metadata` dari payload server — bukan sekadar disembunyikan UI
  seperti sebelumnya. `expandable:false`.
- **UNLOCKED**: `text` dikirim apa adanya + `expandable:true`, **HANYA**
  untuk `message_type='text'`. Pesan media (image/document/sticker/audio/
  video) yang dihapus **tetap** `expandable:false` walau unlocked (Opsi A,
  cakupan teks saja) — konsisten untuk kedua arah (incoming & outgoing).
- Nilai `.env` yang tidak sah (bukan true/false) **fail-closed** ke LOCKED,
  dengan log warning.
- UI: placeholder pesan dihapus (`.inbox-pesan-dihapus`) kini punya chevron
  ▼ opsional ketika `expandable:true` — klik untuk expand/collapse isi asli
  + label "Dihapus di WhatsApp pada `<timestamp>`". Tanpa chevron saat
  locked/media (perilaku sebelumnya, tidak berubah secara visual).
- **Bug pra-eksisting diperbaiki sekalian**: `renderIsiPesan()` memeriksa
  `message_type` SEBELUM `is_revoked`, sehingga pesan MEDIA yang dihapus
  sebelumnya tetap merender `<img>`/kartu dokumen PENUH (bukan placeholder)
  — bertentangan dengan tujuan fitur "Pesan dihapus" itu sendiri. Guard
  `is_revoked` sekarang dicek PALING AWAL di `renderIsiPesan()`.
- **Tanpa migrasi, tanpa route baru, tanpa halaman admin, tanpa audit log**
  (sesuai scope). Kontrak adapter `/delete`/`/edit`, handler lifecycle, dan
  tombol Edit/Hapus TIDAK disentuh.
- File: `app/Config/Inbox.php`, `.env.example`, `app/Controllers/Inbox.php`
  (`terapkanKebijakanPesanDihapus()`), `public/assets/js/inbox-thread.js`
  (`renderPlaceholderDihapus()`, `togglePesanDihapus()`), `app/Views/inbox/index.php` (CSS).
- Test: `tests/feature/InboxApiMessagesDeletedLockTest.php` (12 kasus),
  `tests/js/inbox-thread.test.js` (+4 kasus baru, total 60).

## 2026-10-07 — Inbox: Edit & Hapus pesan KELUAR + tampilan "Pesan dihapus"

- Fitur baru: kasir bisa **mengedit** (teks, maks 15 menit) dan **menghapus**
  (teks & media, "hapus untuk semua orang") pesan KELUAR langsung dari Inbox.
  Adapter gateway `POST /delete`/`POST /edit` (Bearer `gatewayToken`) dipanggil
  oleh CI4; token tidak pernah sampai ke browser.
- POS: endpoint baru `POST /inbox/pesan/(:num)/edit` & `.../hapus` (filter `auth`);
  `(:num)` = `messages.id` lokal, dipetakan server ke `wa_message_id`. Otorisasi
  mengikuti pola `kirim()` (cukup `auth`, konsisten operasional shift); validasi
  baris harus `direction='outgoing'` & milik percakapan (cegah IDOR).
- Aturan bisnis: edit hanya `message_type='text'`; di luar jendela 15 menit
  ditolak (`EDIT_WINDOW_EXPIRED`); pesan tanpa `wa_message_id` nyata (placeholder
  `local-…`) ditolak (`MESSAGE_NOT_SYNCED`); hapus idempoten (sudah `revoked_at`
  → sukses tanpa memanggil adapter). `operation_id` wajib untuk edit, opsional
  untuk hapus; `*_UNRESOLVED` TIDAK auto-retry (kunci dipertahankan untuk retry
  manual).
- UI: tombol **Edit**/**Hapus** pada bubble pesan keluar; modal edit + modal
  konfirmasi hapus; pesan yang dihapus dirender placeholder italic abu-abu
  "Pesan ini telah dihapus" dan aksi Balas/Teruskan disembunyikan.
- **Tanpa migrasi**: memakai kolom yang sudah ada `revoked_at`/`edited_at`/
  `edited_text_resolved_at` (TODO-F7/F8). Handler `message-event` yang ada tetap
  dipakai (webhook `MESSAGES_DELETE` menyusul hapus dari POS, idempoten).
- Referensi: `docs/requirements/2026-10-07-edit-hapus-pesan-keluar-inbox.md`,
  `docs/design/2026-10-07-edit-hapus-pesan-keluar-inbox.md`.

## 2026-10-07 — Inbox: WhatsApp read receipt dua arah

- Arah 1 (customer -> POS): saat kasir membuka percakapan pribadi (atau menekan
  "Tandai Dibaca"), AuliaPos meminta Gateway/Evolution menandai pesan MASUK
  pelanggan sebagai dibaca, sehingga WhatsApp mengirim blue tick ke pelanggan.
  Fail-soft: kegagalan TIDAK menggagalkan buka percakapan. Grup & `@lid` dilewati.
- Arah 2 (POS -> customer): event `MESSAGES_UPDATE` Evolution (`READ`/`DELIVERY_ACK`)
  kini diteruskan Gateway ke `POST /api/inbox/gateway/message-status`.
  `messages.read_at`/`delivered_at` diisi idempotent & monoton; pesan tak cocok
  (bukan outgoing / tak ada) -> 200 `matched:false` (tanpa retry tak berujung).
- UI: pesan keluar menampilkan centang ganda (`delivered`) / centang ganda biru
  (`read`). State internal `last_seen_by_assignee_at` dan makna
  `send_status(received/sent/failed)` **tidak** berubah.
- Endpoint baru: Gateway `POST /read` (Bearer), POS
  `POST /api/inbox/gateway/message-status` (gatewaytoken), POS
  `POST /inbox/percakapan/:id/whatsapp-dibaca` (auth).
- Migrasi: `2026-10-07-000001_AddReadStatusToMessages` (kolom `delivered_at`,
  `read_at`; DB group `inbox`).
- Referensi: `docs/requirements/2026-10-07-whatsapp-read-receipt.md`,
  `docs/design/2026-10-07-whatsapp-read-receipt.md`; test
  `tests/feature/InboxGatewayApiMessageStatusTest.php` (POS) +
  `test/test-read-status.js` (Gateway).

## 2026-10-07 — Inbox: Balasan POS ke percakapan closed membuka kembali (reopen)

- Aturan baru: kasir membalas (teks/balasan/Teruskan/media) dari POS ke percakapan
  `closed` membuka kembali percakapan ke `status='open'` + auto-assign ke kasir
  pengirim. `snoozed_until` direset. `closed_at`/`closed_by` dibiarkan sebagai
  "terakhir ditutup" (tidak ada audit reopen tambahan, keputusan Q-A).
- Pemicu reopen: **hanya balasan dari POS**. Outgoing yang disinkronkan dari
  WA Web/HP (direction='outgoing' lewat Gateway) **tidak** membuka kembali —
  hanya sync pesan, status tidak diubah. Incoming customer tetap reopen seperti
  sebelumnya (TANPA auto-assign).
- Auto-assign saat reopen: kasir pengirim POS menjadi `assigned_to` (model
  `assigned_to` = penangan aktif; percakapan `closed` tidak boleh punya penangan
  aktif). Percakapan `open` tanpa pemilik -> auto-assign seperti sebelumnya.
  Owner lain pada `open` TIDAK dioverride.
- Internal note tidak membuka kembali (bukan pesan ke customer).
- Implementasi: helper tunggal `updateSetelahKirimSukses()` di
  `app/Controllers/Inbox.php` dipakai bersama oleh `kirimTeksViaGateway()`
  (teks/balasan/Teruskan) dan `kirimMediaViaGateway()` (media) supaya aturan
  reopen/auto-assign tidak terduplikasi.
- Referensi: `tests/feature/InboxReopenFromPosTest.php`.

## 2026-10-07 — Inbox: Tutup sekaligus lepas kepemilikan + tombol Tutup sesuai hak

- Aturan lama: `tutupPercakapan()` hanya menulis `status='closed'`, `closed_at`, dan
  `closed_by`; `assigned_to` tetap terisi. Tombol "Tutup" di UI dirender hanya
  berdasarkan `status === 'open'` (bukan grup), tanpa mengecek kepemilikan — sehingga
  tombol muncul untuk semua kasir walau endpoint server bisa menolak 403.
- Aturan baru:
  1. **Tutup = menutup + melepas kepemilikan.** Saat berhasil, `assigned_to` di-set
     `NULL` (tidak ada konsep PIC tetap/VIP; `assigned_to` hanya menandai siapa yang
     sedang menangani percakapan aktif). Riwayat pesan tetap utuh; `closed_by` tetap
     mencatat siapa yang menutup.
  2. **Flag `bisa_ditutup` server** menjadi satu-satunya sumber kebenaran hak tampil
     tombol "Tutup" di UI. Dihitung dari aturan yang sama dengan guard server
     `tutupPercakapan()`/`cekOwnership()`: grup → false; `status != open` → false;
     `assigned_to` NULL/self/admin → true; milik staff lain → false.
- Reopen tetap satu arah: pesan masuk customer pada percakapan `closed` membukanya
  kembali (`status='open'`) TANPA mengembalikan `assigned_to` (tetap NULL), sehingga
  percakapan kembali "belum diambil" dan kasir mana pun yang tersedia bisa mengambilnya.
- Idempoten dipertahankan: menutup percakapan yang sudah `closed` tidak menimpa
  `closed_at`/`closed_by` lama.
- Implementasi: `bisaTutupPercakapan()` + `attachBisaDitutup()` di
  `app/Controllers/Inbox.php`, di-chain ke `index()`/`apiConversations()`/
  `apiMessages()`/`tutupPercakapan()`; `tombolTutup` di `app/Views/inbox/index.php`
  memakai `conv.bisa_ditutup`.
- Referensi: `tests/feature/InboxTutupPercakapanTest.php`.

## 2026-10-06 — Inbox: Ambil Alih percakapan (takeover via tombol)

- Aturan lama: tombol "Ambil" hanya berlaku untuk percakapan belum diambil siapa pun
  (`assigned_to IS NULL`); kasir non-admin tidak bisa mengambil percakapan yang sudah
  dipegang staf lain (harus menunggu admin melepas). Setelah pergantian shift, chat
  masih tercatat milik staf shift sebelumnya.
- Aturan baru: kasir non-admin boleh mengambil alih percakapan yang sudah dipegang
  orang lain lewat tombol **"Ambil Alih"** bila salah satu berlaku:
  1. owner sedang off-shift: tidak ada row `jadwal` hari ini, `shift = 'L'` (Libur),
     atau jam sekarang di luar sesi shift-nya (dievaluasi dengan
     `EvaluasiJendelaKerjaShift::sedangBekerja()`), **atau**
  2. pengambil adalah Shift Leader aktif saat itu (override — berlaku walau owner
     masih on-shift).
  Untuk owner off-shift berlaku **grace 30 menit**: selama owner masih menunjukkan
  aktivitas (`last_seen_by_assignee_at` dalam 30 menit terakhir), percakapan tetap
  dianggap miliknya (mencegah chat lepas saat lembur). Grup tidak pernah bisa
  diambil alih (CON-004); admin tetap bisa override kapan pun (regresi: perilaku
  admin tidak berubah).
- Aturan balas TIDAK berubah: `cekOwnership()` tetap owner/null/admin — orang lain
  tetap harus klik Ambil/Ambil Alih dulu sebelum bisa membalas (menghindari balasan
  siluman tanpa jejak perpindahan).
- Race dua staf menekan tombol bersamaan tetap ditangani conditional UPDATE
  (`WHERE assigned_to = <nilai owner lama>` untuk takeover, `IS NULL` untuk klaim);
  yang kalah menerima 409 dengan nama pemenang.
- Implementasi: `ambilPercakapan()` (`app/Controllers/Inbox.php`) + flag
  `bisa_diambil` pada daftar percakapan (`index()`/`apiConversations()`) yang dipakai
  UI untuk merender tombol "Ambil" (unassigned) / "Ambil Alih" (owned).
- Batasan diketahui: perpindahan takeover tidak tercatat di `conversation_handoffs`
  (tabel riwayat Handoff eksplisit); jejak takeover hanya implicit dari
  `messages.sent_by_user_id` (di luar scope perubahan ini).
- Referensi: `tests/feature/InboxAmbilAlihTest.php`.

## 2026-10-06 — Inbox: Handoff menjadi event timeline

- Aturan lama: riwayat Handoff ditampilkan sebagai panel sticky di atas thread dan dibaca
  melalui endpoint riwayat terpisah.
- Aturan baru: Handoff tetap disimpan append-only di `conversation_handoffs`, tetapi
  diproyeksikan sebagai event di timeline Inbox bersama Internal Note. Tidak ada row baru
  yang ditambahkan ke `messages`.
- Alasan: Handoff adalah aktivitas internal pada percakapan, sehingga konteksnya lebih
  mudah dibaca bila berada pada posisi kronologisnya, tanpa mengambil ruang sticky.
- Referensi: branch `feat/inbox-handoff-timeline`, test feature/JS terkait.

## 2026-10-06 — Inbox: sederhanakan form Handoff

- Aturan lama: Handoff meminta ringkasan percakapan dan tindakan lanjutan sebagai dua
  field wajib, dengan catatan tambahan opsional.
- Aturan baru: Handoff hanya meminta satu **Catatan Handoff** yang opsional. Target
  kasir tetap wajib dipilih.
- Alasan: Handoff merupakan penanda perpindahan tanggung jawab; kasir tidak selalu
  perlu menulis template ringkasan/tindakan terpisah.
- Catatan teknis: schema `conversation_handoffs` tidak diubah. Kolom `next_action`
  legacy tetap disimpan sebagai string kosong untuk data Handoff baru.
- Referensi: branch `fix/inbox-handoff-form`.

## 2026-10-05 — Inbox: notifikasi Windows sebagai jalur utama (toast jadi fallback)

- Aturan lama: pesan Inbox yang perlu dibalas diberi tahu lewat toast hijau sticky di
  dalam halaman (plus judul tab, favicon, dan beep).
- Aturan baru: jalur utama pemberitahuan pesan Inbox adalah **notifikasi Windows**
  (browser `Notification` API) yang muncul walau tab POS tidak difokuskan; klik
  notifikasi membuka window Inbox ke percakapan itu. Toast hijau tetap ada **hanya**
  sebagai fallback bila API tidak tersedia atau izin user belum diberikan. Tombol
  "Aktifkan notifikasi" tampil di sidebar saat izin masih `default`.
- Alasan: kasir perlu tahu ada pesan WA perlu dibalas walau POS tidak sedang aktif /
  pesan masuk ke Action Center, bukan hanya saat halaman dipandang.
- Catatan operasional: `Notification` API hanya aktif di secure context; produksi
  HTTP LAN (`http://192.168.1.10/aulia`) harus disajikan HTTPS self-signed dulu
  (langkah infra terpisah, **belum dikerjakan**). Selama HTTP, yang aktif adalah
  fallback toast.
- Referensi: `docs/requirements/2026-10-05-notifikasi-windows-inbox.md`,
  `docs/design/2026-10-05-notifikasi-windows-inbox.md`,
  `public/assets/js/inbox-notifikasi.js`, `tests/js/inbox-notifikasi.test.js`.

## 2026-10-05 — Inbox WhatsApp: tampilkan teks edit yang sudah tervalidasi

- Aturan lama: semua pesan yang ditandai "diedit" ditampilkan samar dengan label
  "Pesan diedit — versi ini belum tentu terbaru", termasuk ketika Gateway sudah
  berhasil memproses dan menyimpan teks hasil edit yang benar.
- Aturan baru: pesan diedit yang teksnya SUDAH berhasil divalidasi dan disimpan
  POS ditampilkan normal dengan label "Pesan diedit — teks terbaru".
  Pesan diedit tanpa hasil edit tervalidasi tetap samar dengan label lama.
- Alasan: kasir perlu membedakan teks versi lama yang masih perlu dikonfirmasi
  dari teks hasil edit yang sudah tersedia dan tervalidasi di Inbox.
- Referensi: branch `todo-f8-message-text` (verification recorded 2026-10-05),
  `docs/requirements/2026-10-05-tampilkan-teks-edit-tervalidasi-inbox.md`,
  `docs/design/2026-10-05-tampilkan-teks-edit-tervalidasi-inbox.md`.
- Deploy produksi 2026-10-05: AuliaPos `v2.4` (`a127d63`) di AULIA-SERVER2 + migrasi
  `2026-10-05-000001` (kolom `edited_text_resolved_at` di `aulia_inboxdb`); gateway
  `evolution` di aulia3 dengan `EVOLUTION_DECRYPT_MESSAGE_EDIT=1`. Uji nyata F7 & F8
  lulus; lihat `docs/sesi/2026-10-05-deploy-produksi-f8.md`.

Perubahan aturan bisnis Aulia Kasir. Bahasa Indonesia (AGENTS.md §15).

Format entri:

```
## YYYY-MM-DD — <judul singkat>
- Aturan lama: <apa>
- Aturan baru: <apa>
- Alasan: <mengapa>
- Referensi: commit `<hash>`, docs/sesi/<file>
```

---

## 2026-10-04 — Inbox WhatsApp: tandai pesan yang diedit/dihapus pelanggan

- Aturan lama: pelanggan **mengedit** pesannya -> muncul baris noise
  `unsupported` ("...secretEncryptedMessage...") sementara pesan asli tetap
  menampilkan teks LAMA; pelanggan **menghapus** (untuk semua) pesannya -> tidak
  berjejak sama sekali dan pesan aslinya tetap tampil seolah masih ada.
- Aturan baru: pesan ASLI ditandai di Inbox — badge "Diedit pelanggan — versi ini
  belum tentu terbaru" (teks yang tampil adalah versi lama; isi edit tidak bisa
  dibaca) dan "Dihapus pelanggan — cek WhatsApp Web". Edit/hapus **tidak** lagi
  membuat baris pesan baru.
- Alasan: kasir tidak boleh salah membaca teks lama sebagai isi final, atau
  mengira pesan yang sudah dihapus masih berlaku. Isi hasil edit terenkripsi dan
  tidak terbaca gateway (spike 2026-10-04), jadi yang ditampilkan hanya penanda.
  Deteksi hapus butuh langganan webhook `MESSAGES_DELETE` di Evolution.
- Referensi: `docs/requirements/2026-10-04-tandai-pesan-diedit-inbox.md`,
  `docs/design/2026-10-04-tandai-pesan-diedit-inbox.md`, `docs/TODO.md` (TODO-F7).

## 2026-10-04 — Inbox WhatsApp: label edit/hapus tidak lagi menyebut "pelanggan"

- Aturan lama: badge selalu berbunyi "Diedit pelanggan — ..." / "Dihapus
  pelanggan — ..." untuk SEMUA pesan yang ditandai, tanpa membedakan arah.
- Aturan baru: badge jadi "Pesan diedit — versi ini belum tentu terbaru" /
  "Pesan dihapus — cek WhatsApp Web", tanpa menyebut pelaku.
- Alasan: event edit/hapus WhatsApp juga berlaku untuk pesan KELUAR
  (`direction=outgoing`) yang staf kirim & edit/hapus sendiri lewat WA Web/HP
  langsung (di luar POS) — ditemukan nyata saat uji end-to-end TODO-F8
  (2026-10-04, pesan `Wkwkw` diedit staf sendiri tetap berlabel "pelanggan").
  Label lama menyesatkan pada kasus ini.
- Referensi: `public/assets/js/inbox-thread.js` (`renderLabelDiedit`,
  `renderLabelDihapus`), `tests/js/inbox-thread.test.js`, `docs/TODO.md` (TODO-F7/F8).

## 2026-10-04 — Archive transaksi: piutang aktif tidak ikut diarsipkan

- Aturan lama: Archive Transaksi memindahkan **semua** transaksi pada bulan yang
  dipilih, tanpa memandang status pembayaran; transaksi `belum_bayar`/`dp`
  (piutang) ikut dipindah lalu dihapus dari DB utama, sehingga hilang dari daftar
  Tagihan.
- Aturan baru: hanya transaksi **`lunas`**, **`batal`**, atau **`mangkrak`** yang
  eligible diarsipkan. Piutang aktif (`belum_bayar`/`dp`, status bukan
  batal/mangkrak) **tetap** di DB utama. Piutang macet tetap bisa diarsipkan
  setelah admin menandainya `mangkrak` (katup keluar). Preview menampilkan jumlah
  & nilai piutang aktif yang **tidak** ikut diarsipkan.
- Alasan: piutang adalah data hidup yang masih harus ditagih; arsip tidak boleh
  menghilangkannya dari Tagihan (keputusan produk DEC-3: "A+ dengan katup E").
- Referensi: `app/Services/TransaksiArchiveService.php`,
  `app/Views/archive_transaksi/index.php`,
  `docs/requirements/2026-10-04-arsip-piutang.md`,
  `docs/design/2026-10-04-arsip-piutang.md`,
  `docs/TODO.md` (TODO-BL06, TODO-DEC3).

## 2026-10-04 — Transaksi POS: validasi baris item (jumlah/harga/subtotal)

- Aturan lama: jumlah, harga, dan subtotal tiap baris keranjang dipercaya apa
  adanya dari klien; `jumlah <= 0`, nilai negatif, dan `subtotal` yang tidak
  konsisten dengan `harga × jumlah` tetap tersimpan.
- Aturan baru: server menolak baris dengan `jumlah <= 0`, `jumlah > 9999`, harga
  atau subtotal negatif, dan (untuk item non-banner) `subtotal != harga × jumlah`.
  Item banner memakai `subtotal` (total masukan kasir) sebagai acuan dan
  `harga_satuan` dihitung server `round(subtotal / jumlah)`. Aturan ini dipakai
  bersama jalur buat & edit lewat `ValidasiItemTransaksi`.
- Alasan: laporan dan grand_total menjumlahkan `detail_transaksi.subtotal`;
  input klien yang tidak masuk akal bisa merusaknya.
- Referensi: `app/Services/ValidasiItemTransaksi.php`, `app/Controllers/Api.php`,
  `app/Controllers/Transaksi.php`,
  `docs/requirements/2026-10-04-validasi-item-transaksi.md`,
  `docs/design/2026-10-04-validasi-item-transaksi.md`, `docs/TODO.md` (TODO-BL03).

## 2026-10-04 — Closing kas: snapshot `saldo_sistem` bersifat final

- Aturan lama: `saldo_sistem` closing dihitung ulang dari data live setiap kali
  modal closing dibuka atau disimpan ulang. Setelah transaksi satu bulan
  dipindahkan ke arsip (baris live dihapus), hitung ulang menghasilkan penjualan
  tunai = 0 sehingga snapshot closing yang benar bisa tertimpa angka salah.
- Aturan baru: `saldo_sistem` closing yang sudah tersimpan bersifat **final**
  (imutabel); edit closing hanya mengubah `saldo_fisik` dan `selisih`
  (`selisih = saldo_fisik − saldo_sistem tersimpan`). Hitung ulang hanya untuk
  tanggal yang belum pernah di-closing, dan hitungan itu sudah mencakup
  penjualan tunai yang ada di database arsip.
- Alasan: closing adalah fakta historis; laporan kas & audit tidak boleh berubah
  hanya karena data operasional lama dipindahkan ke arsip.
- Referensi: `app/Controllers/Cash.php`, `app/Models/ClosingKasModel.php`,
  `app/Services/KalkulasiClosingKas.php`,
  `app/Services/TransaksiArchiveService.php`,
  `docs/requirements/2026-10-04-closing-kas-arsip.md`,
  `docs/design/2026-10-04-closing-kas-arsip.md`, `docs/TODO.md` (TODO-BL02).

## 2026-10-03 — Foto profil: batas ukuran 2 MB benar-benar ditegakkan

- Aturan lama: unggahan foto profil dibatasi 2 MB, tetapi validasinya memakai
  `UploadedFile::getSizeByUnit('kb')` yang mengembalikan string berformat ribuan
  (mis. `"2,048.000"`). Perbandingan `>` terhadap batas int karena itu selalu
  gagal, sehingga **file lebih dari 2 MB tetap tersimpan**.
- Aturan baru: batas 2 MB ditegakkan dengan membandingkan byte mentah
  (`getSize() > 2048 * 1024`); file lebih dari 2 MB ditolak dengan pesan
  "Ukuran file maksimal 2 MB." Nilai batasnya sendiri tidak berubah.
- Alasan: batas yang dijanjikan ke pengguna (maksimal 2 MB) harus benar-benar
  berlaku; bug ini membuat file besar lolos dan tersimpan ke disk.
- Referensi: `app/Libraries/FotoProfilService.php`,
  `tests/feature/FotoProfilServiceTest.php`, `docs/TODO.md` (TODO-F7); pola
  perbaikan sama dengan PR #48 (`BalasanTemplateImageService`).

## 2026-10-03 — Laporan: ekspor Excel saja (hapus Print/Copy/PDF) + format `.xls` berkolom

- Aturan lama: tabel laporan (Item Harian, Laporan Pembayaran, tab Periode, dan
  tab agregat Harian/Bulanan/Kategori) punya tombol Print/Copy/PDF/Excel; pada
  tabel server-side tombol hanya mencakup halaman aktif, dan CSV berpemisah `;`
  terbaca **satu kolom** di Excel (setting locale tertentu).
- Aturan baru: hanya **satu tombol Excel** per tabel; Print, Copy, dan PDF
  dihapus. Ekspor server-side menghasilkan berkas **`.xls` (tabel HTML)** via
  `App\Libraries\ExcelTable`, sehingga Excel membuka dengan kolom yang benar
  tanpa bergantung pada pemisah daftar/locale. Item Harian & Laporan Pembayaran
  memakai endpoint ekspor server-side yang sudah ada; tab Periode memakai
  `/laporan/periode-export` (seluruh baris terfilter); tab agregat tetap
  client-side (`excelHtml5`, seluruh baris).
- Alasan: kebutuhan operasional hanya ekspor Excel; tombol cetak/salin/PDF hanya
  mencakup halaman aktif dan format CSV berdelimiter menyesatkan kasir.
- Referensi: commit `853413d` (merge PR #45),
  `docs/sesi/2026-10-03-inbox-media-notifikasi-ops-gateway.md`,
  `app/Libraries/ExcelTable.php`, `tests/unit/ExcelTableTest.php`.

## 2026-10-03 — Inbox: notifikasi lintas halaman (judul tab, favicon, suara, toast)

- Aturan lama: satu-satunya mekanisme lintas halaman adalah badge angka diam
  di sidebar (`GET /inbox/api/perlu-dibalas-count`, total tim); tidak ada yang
  menarik perhatian kasir di luar window Inbox.
- Aturan baru: endpoint baru `GET /inbox/api/notifikasi-ringkas` mengembalikan
  percakapan `perlu_dibalas` yang RELEVAN untuk user yang login (belum ada
  yang pegang, ATAU dipegang user itu sendiri; admin melihat semua, sama
  seperti `cekOwnership()`). Poller di layout utama memakainya untuk: judul
  tab `(N) ...`, titik merah di favicon, beep (bisa dibisukan lewat lonceng
  di sidebar, `localStorage`), dan toast **sticky** (tidak hilang sendiri)
  yang bisa **menumpuk** (toast baru di BAWAH toast lama, warna hijau
  WhatsApp bukan biru generik, komponen terpisah dari `showToast()`/
  `#liveToast` yang dipakai fitur lain). **Satu toast selalu satu
  percakapan** — kalau beberapa percakapan jadi "baru" dalam satu siklus
  polling yang sama, masing-masing tetap mendapat toast sendiri (bukan
  digabung satu toast banyak nama), hanya satu beep untuk siklus itu;
  diklik selalu membuka window Inbox langsung ke percakapan yang disebut
  toast itu (`?conversation_id=`) DAN langsung menutup toast itu sendiri
  (toast lain yang sedang tampil tidak ikut tertutup). Toast juga hilang
  otomatis begitu percakapan yang disebutnya sudah tidak lagi relevan
  (sudah ditangani dari jalur lain), atau lewat tombol tutup manual.
  Percakapan yang sudah pernah dilaporkan
  (per `last_message_at`) tidak memicu toast/bunyi ulang; percakapan yang
  sudah `perlu_dibalas` SEBELUM tab dibuka juga tidak memicu toast/bunyi
  pada polling pertama sesi itu.
- Alasan: kasir perlu tahu ada pesan yang perlu dibalas walau sedang di
  halaman lain (misalnya layar Kasir), bukan hanya saat membuka Inbox.
- Referensi: `docs/requirements/2026-10-03-notifikasi-inbox-lintas-halaman.md`.
  `apiPerluDibalasCount()`/badge sidebar lama tidak diubah. Kontrak Gateway
  tidak berubah.

## 2026-10-03 — Inbox: unduh gambar & dokumen yang mudah (lightbox, kartu file, unduh massal)

- Aturan lama: gambar hanya bisa disimpan lewat klik kanan (nama `media-<id>` tanpa
  ekstensi); dokumen berupa tautan yang membuka tab baru, dan kegagalan media
  (kadaluarsa/Gateway mati) tampil sebagai tab berisi JSON.
- Aturan baru: klik gambar membuka lightbox dengan tombol Unduh; gambar/sticker
  punya ikon unduh saat hover; dokumen tampil sebagai kartu (ikon, nama, jenis/ukuran,
  tombol Unduh). File tersimpan dengan nama berekstensi (`media-<id>.jpg`, atau nama
  asli pengirim). Kegagalan unduh tampil sebagai toast dengan penyebab. Tombol
  "Pilih media" mengaktifkan mode pilih untuk mengunduh banyak file sekaligus
  (berurutan, maksimum 100 per aksi, tanpa ZIP, ke folder Download browser; Brave
  dapat meminta izin unduh banyak file sekali). `?unduh=1` pada `/inbox/media/:id`
  memaksa `attachment`; hanya gambar non-SVG yang `inline`.
- Alasan: kasir perlu menyimpan foto/nota/dokumen pelanggan dengan cepat dan jelas.
- Referensi: `docs/requirements/2026-10-03-unduh-media-inbox.md`. Audio/video tetap
  placeholder; kontrak Gateway tidak berubah.

## 2026-10-02 — Inbox: riwayat thread menampilkan 200 pesan TERBARU dengan pagination

- Aturan lama: thread percakapan mengambil 500 pesan **tertua**
  (`message_timestamp ASC` + `LIMIT 500`), tanpa cara membuka pesan lain.
  Percakapan lebih dari 500 pesan berhenti menampilkan pesan baru.
- Aturan baru: `GET /inbox/api/conversations/{id}/messages` mengembalikan
  200 pesan **terbaru** (urut lama ke baru). Parameter opsional `before_id`
  mengambil 200 pesan tepat sebelum pesan itu (kursor `message_timestamp, id`),
  dan respons memuat `has_more`. Di thread Inbox, tombol "Muat pesan lama"
  di atas daftar pesan memuat 200 pesan sebelumnya; pesan yang sudah dimuat
  tidak hilang saat polling. Klik kutipan memuat riwayat lama secara bertahap
  (maksimum 5 halaman, sekitar 1000 pesan) sampai pesan asal ditemukan.
- Alasan: bug batas 500 memotong pesan terbaru; pagination menggantikan
  keputusan "tanpa pagination" setelah spike `vue-advanced-chat`
  (`docs/laporan-spike-vue-advanced-chat.md`).
- Perubahan tampilan yang menyertai (bukan aturan bisnis, dicatat agar tim
  tahu): pemisah tanggal (Hari ini / Kemarin / tanggal), kotak kutipan bisa
  diklik untuk meloncat ke pesan asal, format teks WhatsApp (`*tebal*`,
  `_miring_`, `~coret~`, kode) dan tautan `http(s)` yang bisa diklik pada isi
  pesan dan caption, centang pada pesan keluar terkirim dan tanda "!" pada
  yang gagal, serta tombol "gulung ke pesan terbaru" dengan jumlah pesan baru.
  Thread tidak lagi digambar ulang seluruhnya tiap 4 detik.
- Referensi: `docs/requirements/2026-10-02-perbaikan-thread-inbox.md` (AC-1..AC-31),
  `docs/design/2026-10-02-perbaikan-thread-inbox.md`,
  `tests/feature/InboxMessagesPaginationTest.php`, `tests/js/inbox-thread.test.js`

## 2026-10-02 — Inbox: nama conversation tidak lagi berubah saat staff balas dari WA Web/HP

- Aturan lama: endpoint webhook Gateway (`InboxGatewayApi::messages()`)
  menulis `conversations.whatsapp_name` untuk SEMUA pesan (incoming maupun
  outgoing) selama nilainya berbeda. Untuk pesan outgoing yang disinkronkan
  dari WhatsApp Web/HP (`fromMe=true`), `contact_name` di payload adalah push
  name STAFF yang membalas, sehingga nama percakapan berubah menjadi nama
  staff.
- Aturan baru: `whatsapp_name` hanya dimutakhirkan dari push name customer
  untuk pesan **incoming** (`direction='incoming'`). Pesan outgoing dari WA
  Web/HP tidak lagi menyentuh `whatsapp_name`, sehingga nama percakapan tetap
  nama customer.
- Alasan: nama percakapan harus merefleksikan identitas customer, bukan staff
  yang membalas dari luar POS (laporan bug dari tim, dokumen "Penjelasan
  masalah untuk tim 01").
- Referensi: `docs/sesi/2026-10-02-bug-nama-conversation-wa-web.md`,
  `tests/feature/InboxGatewayApiWhatsappNameTest.php`.

## 2026-10-02 — Standardisasi pemilih tanggal/rentang/periode

- Aturan lama: tiap halaman mendefinisikan locale, preset, mode terapkan, dan
  pemuatan aset date picker sendiri-sendiri; nama parameter rentang bercampur
  (`tanggal_mulai/sampai` vs `tanggal_awal/akhir`).
- Aturan baru: satu konfigurasi standar (`App\Config\DatePicker`) + helper
  `public/assets/js/date-range.js`; locale Indonesia penuh, 6 preset, mode
  "Terapkan", aset dipin (`moment@2.31.0`, `daterangepicker@3.1.0`) dimuat
  global dari layout. Parameter rentang diseragamkan ke `tanggal_awal`/
  `tanggal_akhir` (termasuk `item_harian` & `laporan_pembayaran`). Default
  rentang per konteks dipertahankan.
- Alasan: konsistensi UX dan menghapus duplikasi yang menyebabkan drift.
- Referensi: `docs/requirements/2026-10-02-standardisasi-pemilih-tanggal.md`,
  `docs/design/2026-10-02-standardisasi-pemilih-tanggal.md`,
  `docs/sesi/2026-10-02-standardisasi-pemilih-tanggal.md`.

## 2026-09-30 — Import CSV Maintenance produk: kolom kosong Aktif/Locked

- Aturan lama: kolom Aktif/Locked yang kosong di CSV dipaksa menjadi 0 saat
  baris sudah ada di database (mengoverwrite nilai locked yang sedang
  berlaku).
- Aturan baru: untuk baris yang sudah ada, kolom Aktif/Locked yang kosong
  mempertahankan nilai di database. INSERT baris baru tetap default
  aktif=1, locked=0. Aksi NONAKTIF eksplisit tetap memaksa aktif=0.
- Alasan: import CSV yang tidak mengisi kolom Locked secara tidak sengaja
  membuka kunci semua produk yang diproses (lihat docs/sesi/2026-09-30-modul-produk.md).
- Referensi: commit `fc099ea` (fix(produk): keep Aktif/Locked when their CSV
  columns are blank).

## 2026-09-30 — Inbox: status gateway `degraded` (sesi WA terhubung tapi rusak)

- Aturan lama: gateway WhatsApp hanya punya status terhubung/terputus; sesi
  yang rusak (socket `connected` tapi gagal mendekripsi semua pesan) tidak
  terdeteksi sehingga pesan hilang tanpa peringatan.
- Aturan baru: status gateway dapat bernilai `degraded` saat terhubung tetapi
  sesi bermasalah. Inbox POS menampilkan badge merah dan memblokir kirim
  pesan sampai sesi dipulihkan (scan QR ulang).
- Alasan: mencegah kejadian 2026-09-29/30 terulang tanpa terdeteksi.
- Referensi: commit `f26138b`, `6afb732`;
  docs/sesi/2026-09-30-wa-gateway-sesi-degraded.md.

