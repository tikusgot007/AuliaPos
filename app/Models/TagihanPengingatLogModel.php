<?php

namespace App\Models;

use CodeIgniter\Model;

/**
 * Model untuk tabel `tagihan_pengingat_log` (koneksi default).
 */
class TagihanPengingatLogModel extends Model
{
    protected $table            = 'tagihan_pengingat_log';
    protected $primaryKey       = 'id';
    protected $useAutoIncrement = true;
    protected $returnType       = 'array';
    protected $useTimestamps    = false;

    protected $allowedFields = [
        'pelanggan_id',
        'tanggal_kirim',
        'sukses_tanggal',
        'level',
        'penagihan_ke',
        'jumlah_nota',
        'total_sisa',
        'daftar_invoice',
        'no_hp_tujuan',
        'pesan_teks',
        'status',
        'error_message',
        'sumber',
        'triggered_by_user_id',
        'conversation_id',
        'created_at',
    ];

    /**
     * Cek apakah pelanggan sudah menerima pengingat sukses pada tanggal tertentu.
     */
    public function sudahTerkirimPadaTanggal(int $pelangganId, string $tanggal): bool
    {
        return $this->where('pelanggan_id', $pelangganId)
            ->where('sukses_tanggal', $tanggal)
            ->countAllResults() > 0;
    }

    /**
     * Ambil map [pelanggan_id => true] untuk semua pelanggan yang sudah
     * menerima pengingat sukses pada tanggal tertentu (1 query).
     *
     * @return array<int, bool>
     */
    public function mapTerkirimPadaTanggal(string $tanggal): array
    {
        $rows = $this->select('pelanggan_id')
            ->where('sukses_tanggal', $tanggal)
            ->findAll();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['pelanggan_id']] = true;
        }

        return $map;
    }

    /**
     * Hitung jumlah pengingat sukses per pelanggan sejak tanggal nota merah
     * tertua masing-masing pelanggan (reset otomatis saat siklus tagihan lunas).
     *
     * @param array<int, string> $tanggalTertuaPerPelanggan [pelanggan_id => 'Y-m-d']
     * @return array<int, int> [pelanggan_id => jumlah_terkirim]
     */
    public function hitungTerkirimSiklusAktif(array $tanggalTertuaPerPelanggan): array
    {
        if ($tanggalTertuaPerPelanggan === []) {
            return [];
        }

        $pelangganIds = array_map('intval', array_keys($tanggalTertuaPerPelanggan));
        $minTanggal   = min(array_values($tanggalTertuaPerPelanggan));

        $rows = $this->select('pelanggan_id, tanggal_kirim')
            ->whereIn('pelanggan_id', $pelangganIds)
            ->where('status', 'terkirim')
            ->where('tanggal_kirim >=', $minTanggal)
            ->findAll();

        $hitung = [];
        foreach ($pelangganIds as $pid) {
            $hitung[$pid] = 0;
        }

        foreach ($rows as $row) {
            $pid = (int) $row['pelanggan_id'];
            $batas = $tanggalTertuaPerPelanggan[$pid] ?? null;
            if ($batas !== null && $row['tanggal_kirim'] >= $batas) {
                $hitung[$pid]++;
            }
        }

        return $hitung;
    }
}
