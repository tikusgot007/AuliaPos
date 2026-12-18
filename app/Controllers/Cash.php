<?php

namespace App\Controllers;

use App\Models\CashOpnameModel;
use App\Models\CashExpenseModel;
use App\Models\ClosingKasModel;

class Cash extends BaseController
{
    /**
     * Dashboard Kas
     */
    public function index()
    {
        $opnameModel = new CashOpnameModel();
        $opnameTerakhir = $opnameModel->getLastOpnameToday();

        // Selalu hitung realtime untuk "Penerimaan sampai saat ini"
        $saldo = getSaldoKasHariIni();
        $saldoSistem = $saldo['saldo'];

        // Semua angka kartu (kas awal, penjualan tunai, pengeluaran) diambil
        // dari SATU hasil CashBalanceService supaya
        // kas_awal + penjualan - pengeluaran selalu sama dengan saldo
        // (TODO-BL29). Pengeluaran sudah termasuk refund; sebelumnya kotak
        // ini memakai CashExpenseModel::getTotalPengeluaranHariIni() yang
        // dihitung terpisah dengan batas waktu berbeda.
        $kasAwal = $saldo['kas_awal'];

        $data = [
            'title' => 'Kas | AULIA',
            'content' => 'cash/index',
            'saldo_sistem' => $saldoSistem,
            'kas_awal' => $kasAwal,
            'penjualan_tunai' => $saldo['penjualan'],
            'opname_terakhir' => $opnameTerakhir,
            'total_pengeluaran' => $saldo['pengeluaran'],
            'riwayat' => $opnameModel->getRiwayat(10),
        ];

        return view('layout/main', $data);
    }
    /**
     * Form Opname Kas
     */
    public function opname()
    {
        // Cek jika ada request POST
        if ($this->request->getMethod() === 'post') {
            return $this->simpanOpname();
        }

        // Hitung saldo sistem saat ini
        $saldo = getSaldoKasHariIni();
        $kasAwal = getKasAwalHari();
        $opnameModel = new CashOpnameModel();
        $opnameTerakhir = $opnameModel->getLastOpnameToday();

        $data = [
            'title' => 'Opname Kas | AULIA',
            'content' => 'cash/opname',
            'saldo_sistem' => $saldo['saldo'],
            'kas_awal' => $kasAwal,
            'penjualan_tunai' => $saldo['penjualan'],
            'pengeluaran' => $saldo['pengeluaran'],
            'opname_terakhir' => $opnameTerakhir,
            'is_edit' => false,
        ];

        return view('layout/main', $data);
    }


    /**
     * API: Simpan kas awal hari (via AJAX POST)
     * Hanya bisa sebelum jam 9 pagi
     */
    public function simpanKasAwal()
    {
        // Cek waktu
        $jam = date('H');
        if ($jam >= 9) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Input kas awal hanya bisa dilakukan sebelum jam 09:00 pagi.'
            ]);
        }

        $request = $this->request->getJSON(true);
        $nominal = (float) ($request['nominal'] ?? 0);
        $catatan = trim($request['catatan'] ?? '');

        if ($nominal < 0) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Nominal tidak boleh negatif.'
            ]);
        }

        $userId = session()->get('id_user') ?? 1;
        $result = catatKasAwalHari($nominal, $userId, $catatan);

        if ($result) {
            return $this->response->setJSON([
                'status' => 'success',
                'message' => 'Kas awal hari berhasil disimpan: Rp ' . number_format($nominal, 0, ',', '.'),
                'nominal' => $nominal
            ]);
        } else {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Gagal menyimpan kas awal hari.'
            ]);
        }
    }

    /**
     * Riwayat Opname
     */
    public function riwayat()
    {
        $opnameModel = new CashOpnameModel();

        $tanggalAwal = $this->request->getGet('tanggal_awal') ?? date('Y-m-01');
        $tanggalAkhir = $this->request->getGet('tanggal_akhir') ?? date('Y-m-d');

        $data = [
            'title' => 'Riwayat Opname | AULIA',
            'content' => 'cash/riwayat',
            'opname' => $opnameModel->getRiwayat(100, 0, $tanggalAwal, $tanggalAkhir),
            'tanggal_awal' => $tanggalAwal,
            'tanggal_akhir' => $tanggalAkhir,
        ];

        return view('layout/main', $data);
    }

    public function detail($id)
    {
        $opnameModel = new CashOpnameModel();
        $opname = $opnameModel->select('cash_opname.*, users.username as user_nama')
            ->join('users', 'users.id = cash_opname.user_id', 'left')
            ->find($id);

        if (!$opname) {
            return redirect()->to('/cash/riwayat')->with('error', 'Data opname tidak ditemukan.');
        }

        $data = [
            'title' => 'Detail Opname | AULIA',
            'content' => 'cash/detail',
            'opname' => $opname,
        ];

        return view('layout/main', $data);
    }

    /**
     * API: Mendapatkan saldo sistem saat ini (via AJAX)
     */
    public function getSaldoSistem()
    {
        $saldo = getSaldoKasHariIni();

        return $this->response->setJSON([
            'status' => 'success',
            'saldo_sistem' => $saldo['saldo'],
            'kas_awal' => $saldo['kas_awal'],
            'pemasukan' => $saldo['pemasukan'],
            'pengeluaran' => $saldo['pengeluaran'],
        ]);
    }
    /**
     * True hanya bila request membawa konfirmasi saldo negatif yang eksplisit
     * (boolean true / "1" / "true"). Nilai lain, termasuk tidak ada, = belum.
     */
    private function konfirmasiSaldoNegatif($request): bool
    {
        $nilai = is_array($request) ? ($request['konfirmasi_saldo_negatif'] ?? false) : false;

        return $nilai === true || $nilai === 1 || $nilai === '1' || $nilai === 'true';
    }

    private function pesanSaldoNegatif(float $saldoSistem): string
    {
        return 'Saldo sistem negatif (Rp -' . number_format(abs($saldoSistem), 0, ',', '.') . '). '
            . 'Periksa kas awal, pengeluaran, dan refund hari ini. '
            . 'Centang konfirmasi untuk tetap melanjutkan.';
    }

    private function awalanSaldoNegatif(float $saldoSistem): string
    {
        return '[SALDO SISTEM NEGATIF Rp -' . number_format(abs($saldoSistem), 0, ',', '.')
            . ' - dikonfirmasi kasir]';
    }

    /**
     * API: Simpan opname (via AJAX POST)
     */
    public function simpanOpname()
    {
        $request = $this->request->getJSON(true);
        if (!is_array($request)) {
            $request = $this->request->getPost();
        }

        $saldoFisik = (float) ($request['saldo_fisik'] ?? 0);
        $alasan = trim($request['alasan_selisih'] ?? '');
        $catatan = trim($request['catatan'] ?? '');

        if ($saldoFisik < 0) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Saldo fisik tidak boleh negatif.'
            ]);
        }

        // Hitung saldo sistem realtime
        $waktuTarget = date('Y-m-d H:i:s');
        $saldo = getSaldoKasHariIni($waktuTarget);
        $saldoSistem = $saldo['saldo'];

        // Saldo kas tidak mungkin negatif: hampir pasti kas awal belum
        // diisi atau pengeluaran/refund salah nominal (TODO-BL30). Server
        // menolak sampai kasir mengonfirmasi eksplisit; konfirmasi dicatat
        // di alasan_selisih agar jejaknya permanen.
        if ($saldoSistem < 0) {
            if (!$this->konfirmasiSaldoNegatif($request)) {
                return $this->response->setStatusCode(422)->setJSON([
                    'status'          => 'error',
                    'message'         => $this->pesanSaldoNegatif($saldoSistem),
                    'saldo_negatif'   => true,
                    'saldo_sistem'    => $saldoSistem,
                ]);
            }

            $alasan = $this->awalanSaldoNegatif($saldoSistem) . ($alasan !== '' ? ' ' . $alasan : '');
            $alasan = mb_substr($alasan, 0, 255);
        }

        // Hitung selisih
        $selisih = $saldoFisik - $saldoSistem;

        // Tentukan status selisih
        if (abs($selisih) < 0.01) {
            $statusSelisih = 'sesuai';
        } elseif ($selisih < 0) {
            $statusSelisih = 'kurang';
        } else {
            $statusSelisih = 'lebih';
        }

        // Simpan ke database
        $opnameModel = new CashOpnameModel();
        $data = [
            'tanggal' => $waktuTarget,
            'saldo_awal_hari' => $saldo['kas_awal'],
            'pemasukan_tunai' => $saldo['pemasukan'],
            'pengeluaran_tunai' => $saldo['pengeluaran'],
            'saldo_sistem' => $saldoSistem,
            'saldo_fisik' => $saldoFisik,
            'selisih' => $selisih,
            'status_selisih' => $statusSelisih,
            'alasan_selisih' => $alasan,
            'catatan' => $catatan,
            'user_id' => session()->get('id_user') ?? 1,
        ];

        try {
            $opnameModel->insert($data);

            return $this->response->setJSON([
                'status' => 'success',
                'message' => 'Opname berhasil disimpan!',
                'saldo_sistem' => $saldoSistem,
                'saldo_fisik' => $saldoFisik,
                'selisih' => $selisih,
                'status_selisih' => $statusSelisih,
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Gagal menyimpan opname: ' . $e->getMessage(),
            ]);
        }
    }
    // ==========================================
    // CLOSING KAS (admin only, lihat AuthFilter::$adminRoutes prefix 'cash/closing')
    // ==========================================

    /**
     * Halaman Closing Kas: tabel seluruh tanggal dalam satu bulan.
     */
    public function closing()
    {
        $bulan = $this->request->getGet('bulan') ?? date('Y-m');
        if (!\Config\DatePicker::bulanValid($bulan)) {
            $bulan = date('Y-m');
        }

        $data = [
            'title' => 'Closing Kas | AULIA',
            'content' => 'cash/closing',
            'bulan' => $bulan,
            'baris' => $this->closingRowsForMonth($bulan),
        ];

        return view('layout/main', $data);
    }

    /**
     * API: daftar baris closing untuk satu bulan (dipakai saat ganti bulan via AJAX).
     */
    public function closingData()
    {
        $bulan = $this->request->getGet('bulan') ?? date('Y-m');
        if (!\Config\DatePicker::bulanValid($bulan)) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Bulan tidak valid.']);
        }

        return $this->response->setJSON([
            'status' => 'success',
            'baris' => $this->closingRowsForMonth($bulan),
        ]);
    }

    /**
     * Bangun daftar tanggal 1..akhir bulan, digabung dengan record closing_kas yang ada.
     */
    private function closingRowsForMonth(string $bulan): array
    {
        $closingModel = new ClosingKasModel();
        $existing = $closingModel->getByBulan($bulan);

        $jumlahHari = (int) date('t', strtotime($bulan . '-01'));
        $hariIni = date('Y-m-d');

        $baris = [];
        for ($d = 1; $d <= $jumlahHari; $d++) {
            $tanggal = $bulan . '-' . str_pad((string) $d, 2, '0', STR_PAD_LEFT);
            $sudahClosing = isset($existing[$tanggal]);

            $baris[] = [
                'tanggal' => $tanggal,
                'sudah_closing' => $sudahClosing,
                'saldo_sistem' => $sudahClosing ? (float) $existing[$tanggal]['saldo_sistem'] : null,
                'saldo_fisik' => $sudahClosing ? (float) $existing[$tanggal]['saldo_fisik'] : null,
                'selisih' => $sudahClosing ? (float) $existing[$tanggal]['selisih'] : null,
                'is_masa_depan_atau_hari_ini' => ($tanggal >= $hariIni),
            ];
        }

        return $baris;
    }

    /**
     * API: data untuk modal Tambah/Edit satu tanggal. Untuk tanggal yang
     * sudah punya snapshot, `saldo_sistem` diambil dari snapshot (final);
     * hanya tanggal baru yang dihitung (live + arsip). Plus opname kasir
     * terakhir sampai cutoff tanggal tsb.
     */
    public function closingDetail()
    {
        $tanggal = $this->request->getGet('tanggal');

        $error = ClosingKasModel::validasiTanggal($tanggal);
        if ($error) {
            return $this->response->setJSON(['status' => 'error', 'message' => $error]);
        }

        $cutoff = $tanggal . ' 23:59:59';

        $closingModel = new ClosingKasModel();
        $existing = $closingModel->getByTanggal($tanggal);

        // Snapshot tersimpan selalu menang (imutabel, TODO-BL02); hitung
        // ulang (live + arsip) hanya kalau tanggal ini belum pernah di-closing.
        $saldoSistem = \App\Services\KalkulasiClosingKas::saldoSistemFinal(
            $existing ? (float) $existing['saldo_sistem'] : null,
            static fn(): float => getSaldoKasHistoris($cutoff)['saldo']
        );

        $opnameModel = new CashOpnameModel();
        $opnameTerakhir = $opnameModel->getLastOpnameUpTo($cutoff);

        return $this->response->setJSON([
            'status' => 'success',
            'tanggal' => $tanggal,
            'saldo_sistem' => $saldoSistem,
            'saldo_negatif' => $saldoSistem < 0,
            'opname_terakhir' => $opnameTerakhir ? [
                'saldo_fisik' => (float) $opnameTerakhir['saldo_fisik'],
                'tanggal' => $opnameTerakhir['tanggal'],
            ] : null,
            'existing' => $existing ? [
                'saldo_sistem' => (float) $existing['saldo_sistem'],
                'saldo_fisik' => (float) $existing['saldo_fisik'],
                'selisih' => (float) $existing['selisih'],
            ] : null,
        ]);
    }

    /**
     * API: simpan (insert atau update) closing kas untuk satu tanggal.
     * `saldo_sistem` diambil dari snapshot bila sudah ada (final); untuk
     * tanggal baru dihitung backend (live + arsip) -- nilai dari browser
     * tidak pernah dipakai untuk itu.
     */
    public function simpanClosing()
    {
        $request = $this->request->getJSON(true);
        $tanggal = $request['tanggal'] ?? null;
        $saldoFisik = (float) ($request['saldo_fisik'] ?? -1);

        $error = ClosingKasModel::validasiTanggal($tanggal);
        if ($error) {
            return $this->response->setJSON(['status' => 'error', 'message' => $error]);
        }

        if (!isset($request['saldo_fisik']) || $saldoFisik < 0) {
            return $this->response->setJSON(['status' => 'error', 'message' => 'Kas fisik tidak valid.']);
        }

        $cutoff = $tanggal . ' 23:59:59';
        $userId = session()->get('id_user') ?? 1;

        $closingModel = new ClosingKasModel();
        $existing = $closingModel->getByTanggal($tanggal);

        // Snapshot tersimpan selalu menang (imutabel, TODO-BL02); hitung
        // ulang (live + arsip) hanya untuk closing baru.
        $saldoSistem = \App\Services\KalkulasiClosingKas::saldoSistemFinal(
            $existing ? (float) $existing['saldo_sistem'] : null,
            static fn(): float => getSaldoKasHistoris($cutoff)['saldo']
        );

        // Saldo negatif hampir pasti kesalahan data (kas awal/pengeluaran/
        // refund). Snapshot yang SUDAH ada dibiarkan imutabel; hanya closing
        // baru yang dicek. Server menolak sampai kasir mengonfirmasi.
        if ($saldoSistem < 0 && !$this->konfirmasiSaldoNegatif($request)) {
            return $this->response->setStatusCode(422)->setJSON([
                'status'        => 'error',
                'message'       => $this->pesanSaldoNegatif($saldoSistem),
                'saldo_negatif' => true,
                'saldo_sistem'  => $saldoSistem,
            ]);
        }

        // Penanganan race unique-index `tanggal` ada di
        // ClosingKasModel::simpanClosing() (bukan retry buta di sini).
        // Error yang benar-benar gagal tidak ditelan -- dilaporkan sebagai error.
        try {
            $closingModel->simpanClosing($tanggal, $saldoSistem, $saldoFisik, $userId);
        } catch (\Throwable $e) {
            log_message('error', 'Gagal menyimpan closing kas: ' . $e->getMessage());

            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 'error',
                'message' => 'Gagal menyimpan closing kas.',
            ]);
        }

        $saved = $closingModel->getByTanggal($tanggal);

        // Tanpa ini, respons tetap "success" padahal nilai saldo dibaca dari
        // baris yang tidak ada (akses offset pada null) -- menyesatkan.
        if ($saved === null) {
            log_message('error', 'Closing kas tidak ditemukan setelah disimpan (tanggal=' . $tanggal . ').');

            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 'error',
                'message' => 'Gagal menyimpan closing kas.',
            ]);
        }

        return $this->response->setJSON([
            'status' => 'success',
            'message' => 'Closing kas berhasil disimpan.',
            'tanggal' => $tanggal,
            'saldo_sistem' => (float) $saved['saldo_sistem'],
            'saldo_fisik' => (float) $saved['saldo_fisik'],
            'selisih' => (float) $saved['selisih'],
        ]);
    }

    // ==========================================
// KAS KELUAR (PENGELUARAN)
// ==========================================

    /**
     * Halaman daftar pengeluaran
     */
    public function pengeluaran()
    {
        $expenseModel = new CashExpenseModel();

        $tanggalAwal = $this->request->getGet('tanggal_awal') ?? date('Y-m-01');
        $tanggalAkhir = $this->request->getGet('tanggal_akhir') ?? date('Y-m-d');
        $kategori = $this->request->getGet('kategori') ?? '';

        $data = [
            'title' => 'Kas Keluar | AULIA',
            'content' => 'cash/pengeluaran',
            'pengeluaran' => $expenseModel->getPengeluaran(100, 0, $tanggalAwal, $tanggalAkhir, $kategori),
            'tanggal_awal' => $tanggalAwal,
            'tanggal_akhir' => $tanggalAkhir,
            'kategori_filter' => $kategori,
            'total_pengeluaran' => $expenseModel->getTotalPengeluaran($tanggalAwal, $tanggalAkhir),
            'kategori_list' => CashExpenseModel::KATEGORI_KELUAR,
        ];

        return view('layout/main', $data);
    }

    /**
     * Form tambah pengeluaran (via AJAX)
     */
    public function tambahPengeluaran()
    {
        $request = $this->request->getJSON(true);

        $nominal = (float) ($request['nominal'] ?? 0);
        $kategori = trim((string) ($request['kategori'] ?? 'pengeluaran'));
        if ($kategori === '') {
            $kategori = 'pengeluaran';
        }
        $keterangan = trim($request['keterangan'] ?? '');
        $penerima = trim($request['penerima'] ?? '');
        $tanggal = $request['tanggal'] ?? date('Y-m-d H:i:s');

        if (!in_array($kategori, CashExpenseModel::KATEGORI_KELUAR, true)) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Kategori pengeluaran tidak valid.'
            ]);
        }

        if ($nominal <= 0) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Nominal harus lebih dari 0.'
            ]);
        }

        if (empty($keterangan)) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Keterangan wajib diisi.'
            ]);
        }

        $errorTanggal = CashExpenseModel::validasiTanggal($tanggal);
        if ($errorTanggal) {
            return $this->response->setJSON(['status' => 'error', 'message' => $errorTanggal]);
        }

        $errorClosing = $this->cekTanggalSudahClosing($tanggal);
        if ($errorClosing) {
            return $this->response->setJSON(['status' => 'error', 'message' => $errorClosing]);
        }

        $expenseModel = new CashExpenseModel();
        $data = [
            'tanggal' => $tanggal,
            'kategori' => $kategori,
            'nominal' => $nominal,
            'keterangan' => $keterangan,
            'penerima' => $penerima,
            'user_id' => session()->get('id_user') ?? 1,
        ];

        try {
            if ($expenseModel->simpanPengeluaran($data) === false) {
                throw new \Exception('Data pengeluaran gagal divalidasi.');
            }

            return $this->response->setJSON([
                'status' => 'success',
                'message' => 'Pengeluaran berhasil dicatat: Rp ' . number_format($nominal, 0, ',', '.'),
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Gagal menyimpan: ' . $e->getMessage(),
            ]);
        }
    }

    // ==========================================
    // GET: Ambil data pengeluaran berdasarkan ID
    // ==========================================
    public function getPengeluaran($id = null)
    {
        $expenseModel = new CashExpenseModel();

        if (empty($id)) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'ID pengeluaran tidak valid.'
            ]);
        }

        $data = $expenseModel->find($id);

        if (!$data) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Data pengeluaran tidak ditemukan.'
            ]);
        }

        return $this->response->setJSON([
            'status' => 'success',
            'data'   => $data
        ]);
    }


    // ==========================================
    // POST: Update data pengeluaran
    // ==========================================
    public function updatePengeluaran($id = null)
    {
        $expenseModel = new CashExpenseModel();

        if (empty($id)) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'ID pengeluaran tidak valid.'
            ]);
        }

        // Pastikan data ada
        $data = $expenseModel->find($id);

        if (!$data) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Data pengeluaran tidak ditemukan.'
            ]);
        }

        // Ambil JSON dari request
        $request = $this->request->getJSON(true);

        if (!is_array($request)) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Request JSON tidak valid.'
            ]);
        }

        // Ambil data
        $nominal    = isset($request['nominal']) ? (float) $request['nominal'] : 0;
        $keterangan = trim($request['keterangan'] ?? '');
        $penerima   = trim($request['penerima'] ?? '');
        $tanggal    = $request['tanggal'] ?? date('Y-m-d H:i:s');
        $kategori   = null;

        if (array_key_exists('kategori', $request) && $request['kategori'] !== null) {
            $kategori = trim((string) $request['kategori']);
            if (!in_array($kategori, CashExpenseModel::KATEGORI_KELUAR, true)) {
                return $this->response->setJSON([
                    'status'  => 'error',
                    'message' => 'Kategori pengeluaran tidak valid.'
                ]);
            }
        }

        // Validasi nominal
        if ($nominal <= 0) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Nominal harus lebih dari 0.'
            ]);
        }

        // Validasi keterangan
        if (empty($keterangan)) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Keterangan wajib diisi.'
            ]);
        }

        $errorTanggal = CashExpenseModel::validasiTanggal($tanggal);
        if ($errorTanggal) {
            return $this->response->setJSON(['status' => 'error', 'message' => $errorTanggal]);
        }

        // TODO-BL10: tanggal LAMA maupun tanggal BARU tidak boleh jatuh pada
        // hari yang sudah di-closing -- baik mengubah isi baris di hari yang
        // sudah final, maupun memindahkan baris itu ke hari yang sudah final.
        $errorClosingLama = $this->cekTanggalSudahClosing($data['tanggal']);
        if ($errorClosingLama) {
            return $this->response->setJSON(['status' => 'error', 'message' => $errorClosingLama]);
        }

        $errorClosingBaru = $this->cekTanggalSudahClosing($tanggal);
        if ($errorClosingBaru) {
            return $this->response->setJSON(['status' => 'error', 'message' => $errorClosingBaru]);
        }

        $userId = session()->get('id_user') ?? 1;

        try {

            $payloadUpdate = [
                'tanggal'    => $tanggal,
                'nominal'    => $nominal,
                'keterangan' => $keterangan,
                'penerima'   => $penerima,
            ];
            if ($kategori !== null) {
                $payloadUpdate['kategori'] = $kategori;
            }

            $expenseModel->updatePengeluaran($id, $payloadUpdate, $userId);

            return $this->response->setJSON([
                'status'  => 'success',
                'message' => 'Pengeluaran berhasil diperbarui.'
            ]);
        } catch (\Exception $e) {

            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Gagal memperbarui: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Hapus pengeluaran (via AJAX)
     */
    public function hapusPengeluaran($id)
    {
        $expenseModel = new CashExpenseModel();

        $data = $expenseModel->find($id);
        if (!$data) {
            return $this->response->setJSON([
                'status'  => 'error',
                'message' => 'Data pengeluaran tidak ditemukan.'
            ]);
        }

        // TODO-BL10: baris pada tanggal yang sudah di-closing tidak boleh
        // dihapus -- closing adalah snapshot final yang menjumlahkan baris
        // cash_expense ini (lihat CashBalanceService::getBalance()).
        $errorClosing = $this->cekTanggalSudahClosing($data['tanggal']);
        if ($errorClosing) {
            return $this->response->setJSON(['status' => 'error', 'message' => $errorClosing]);
        }

        $userId = session()->get('id_user') ?? 1;

        try {
            $expenseModel->hapusPengeluaran($id, $userId);
            return $this->response->setJSON([
                'status' => 'success',
                'message' => 'Pengeluaran berhasil dihapus.'
            ]);
        } catch (\Exception $e) {
            return $this->response->setJSON([
                'status' => 'error',
                'message' => 'Gagal menghapus: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * TODO-BL10: cek apakah tanggal kalender dari sebuah nilai tanggal/waktu
     * kas keluar sudah punya snapshot `closing_kas`. Closing bersifat final
     * (TODO-BL02) dan ikut menghitung dari cash_expense
     * (CashBalanceService::getBalance()), sehingga tanggal yang sudah
     * closing tidak boleh jadi target create/update/delete pengeluaran.
     * Dipakai oleh tambahPengeluaran(), updatePengeluaran() (tanggal lama &
     * baru), dan hapusPengeluaran().
     */
    private function cekTanggalSudahClosing(?string $tanggalWaktu): ?string
    {
        if (empty($tanggalWaktu)) {
            return null;
        }

        $timestamp = strtotime($tanggalWaktu);
        if ($timestamp === false) {
            return null;
        }

        $tanggal = date('Y-m-d', $timestamp);

        if ((new ClosingKasModel())->getByTanggal($tanggal)) {
            return 'Tanggal ' . $tanggal . ' sudah di-closing dan tidak boleh diubah lagi.';
        }

        return null;
    }
}
