# Requirements: Leaderboard Karyawan Bulanan (Realtime)

- **Tanggal**: 2026-12-17
- **Status**: disetujui
- **Tier SDLC**: A
- **Penanggung jawab**: Dev auliapos

## 1. Tujuan

Menyediakan halaman **Leaderboard Karyawan Bulanan** di dalam AuliaPos untuk menyemangati karyawan setiap bulan dengan menampilkan peringkat berdasarkan 3 kategori (Jumlah Transaksi, Nominal Terbanyak, dan Rasio Nominal per Transaksi), berhadiah 1 kaleng wafer per kategori (pemenang bebas memilih ditaruh di toko untuk dinikmati bersama atau dibawa pulang).

## 2. Kondisi saat ini (terverifikasi)

- Belum ada halaman maupun layanan leaderboard karyawan di AuliaPos (`app/Config/Routes.php`, `app/Views/layout/main.php`).
- Di `app/Controllers/Laporan.php:135-136,147-148`, transaksi yang dihitung mengecualikan `status != 'batal'` dan `status != 'mangkrak'`.
- Mekanisme WebSocket realtime yang sudah ada (`app/Controllers/Inbox.php:969-1003` -> WA-Gateway `aulia7`) hanya menyiarkan event `message.created` dari WhatsApp, bukan event transaksi/pembayaran POS.
- Data volume produksi bulan November 2026 (`aulia_kasirdb.transaksi`, status selain `batal` dan `mangkrak`): 13 kasir reguler aktif mencatat **102–434 transaksi/bulan**, `Anshar` (`admin`) 25 transaksi (`Rp 4.053.700`), dan `aan_bot` (`kasir`) 2 transaksi (`Rp 2.111.000`).

## 3. User story

- Sebagai **karyawan/kasir** dan **admin**, saya ingin melihat peringkat bulanan saya dan rekan kerja secara langsung di AuliaPos pada 3 kategori, supaya suasana kerja lebih bersemangat.
- Sebagai **pemilik**, saya ingin melihat pemenang bulan berjalan maupun pemenang bulan lalu secara jelas dan adil (termasuk batas minimum transaksi pada kategori rasio dan aturan seri), supaya pembagian hadiah 1 kaleng wafer per kategori berjalan transparan.

## 4. Acceptance criteria

- **AC-1**: Given halaman `/leaderboard` dibuka oleh user login (`auth`: kasir maupun admin), when sistem menghitung data bulan berjalan, then sistem mengelompokkan transaksi berdasarkan `transaksi.tanggal` pada bulan berjalan dan `transaksi.kasir_id` untuk semua user, mengecualikan `status IN ('batal', 'mangkrak')`, menghitung `jumlah_transaksi = COUNT(*)`, `nominal = SUM(COALESCE(total_dibayar, 0))`, dan `rasio = nominal / jumlah_transaksi`.
- **AC-2**: Given ada kasir dengan `jumlah_transaksi < 50` pada bulan tersebut, when kategori Rasio per Transaksi dihitung, then kasir tersebut tidak masuk peringkat kategori Rasio, namun tetap dihitung pada kategori Jumlah Transaksi dan Nominal Terbanyak.
- **AC-3**: Given dua kasir atau lebih memiliki nilai tertinggi yang sama persis di posisi pertama pada satu kategori, when peringkat ditampilkan, then seluruhnya ditampilkan sebagai pemenang bersama (peringkat 1) pada kategori tersebut.
- **AC-4**: Given user membuka `/leaderboard`, when ada perubahan transaksi/pembayaran baru, then layar memperbarui data otomatis lewat polling berkala tiap 10 detik ke `GET /leaderboard/data` (jeda saat tab tidak aktif) tanpa mengubah WA-Gateway maupun Inbox, serta menyorot sebentar nama yang peringkatnya naik tanpa membuat layar berkedip.
- **AC-5**: Given halaman `/leaderboard` dibuka, when data bulan sebelumnya tersedia (termasuk setelah transaksi di-archive ke SQLite), then sistem menggabungkan data live MySQL dan archive SQLite tanpa hitung ganda (mengikuti pola `Laporan.php`) dan menampilkan ringkasan pemenang 3 kategori bulan sebelumnya (atau keterangan kosong yang sopan bila belum ada transaksi di bulan sebelumnya).
- **AC-6**: Given user belum login, when mengakses `GET /leaderboard` atau `GET /leaderboard/data`, then akses ditolak (`AuthFilter` mengarahkan ke `/login`).
- **AC-7**: Nama kasir yang ditampilkan di-escape (`esc()` / `textContent`), dan seluruh fitur bersifat baca saja (tidak mengubah tabel, harga manual, `no_order`, pembayaran, Inbox, atau WA-Gateway).

## 5. Batasan dan di luar cakupan

- Batasan: menggunakan indeks yang sudah ada (`idx_tanggal`, `kasir_id`), tanpa migrasi/indeks baru.
- Tidak termasuk: tampilan TV toko/publik, perubahan WA-Gateway atau Inbox, perhitungan dari `pembayaran.tanggal` (tetap memakai `transaksi.tanggal` dan `transaksi.total_dibayar`).

## 6. Dampak aturan bisnis

- [x] Mengubah aturan bisnis / menambah fitur baru (wajib dicatat di `docs/CHANGELOG.md`)
- [x] Menyentuh data keuangan (`transaksi`, read-only)
- [ ] Mengubah skema database
- [ ] Mengubah kontrak POS <-> WA Gateway (perubahan lintas repositori)

## 7. Asumsi dan pertanyaan terbuka

- Keputusan pemilik (2026-12-17): kategori Rasio per Transaksi memakai batas minimum **50 transaksi** per bulan berdasarkan data November 2026 (kasir reguler 102–434 transaksi, `aan_bot` 2 transaksi dengan rasio ~Rp1,05 juta). Kasir di bawah 50 transaksi tetap masuk kategori Jumlah Transaksi dan Nominal Terbanyak.
- Keputusan pemilik (2026-12-17): pemenang bulan lalu menggabungkan data live MySQL dan archive SQLite tanpa hitung ganda (mengikuti pola `Laporan.php`).
- Tidak ada pertanyaan terbuka.

## 8. Persetujuan (Gate 1)

- [x] Disetujui oleh: Muhammad, tanggal: 2026-12-17
