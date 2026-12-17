<?php

namespace App\Services;

use Config\Tagihan as TagihanConfig;

/**
 * Pure/stateless formatter untuk pesan pengingat tagihan merah Level 1 & Level 2.
 * Sengaja dipisah dari DB/HTTP supaya mudah diuji unit test.
 */
class TagihanPenagihanFormatter
{
    public const CATATAN_OTOMATIS = '_Pesan pengingat ini dikirimkan secara otomatis oleh sistem kami untuk membantu pencatatan tagihan. Jika Anda merasa sudah melakukan pembayaran, silakan balas pesan ini agar tim kami segera memeriksanya._';

    /**
     * Hitung urutan penagihan berikutnya, level pesan (1 atau 2), dan flag eskalasi.
     * Penagihan ke-1 & ke-2 -> Level 1 (sopan & ringan).
     * Penagihan ke-3 ke atas -> Level 2 (lebih tegas namun profesional + eskalasi admin).
     *
     * @return array{penagihan_ke: int, level: int, perlu_eskalasi: bool}
     */
    public static function tentukanLevel(int $jumlahTerkirimSebelumnya): array
    {
        $penagihanKe = max(0, $jumlahTerkirimSebelumnya) + 1;
        $level       = $penagihanKe >= 3 ? 2 : 1;

        return [
            'penagihan_ke'   => $penagihanKe,
            'level'          => $level,
            'perlu_eskalasi' => $penagihanKe >= 3,
        ];
    }

    public static function formatRupiah(float $nominal): string
    {
        return 'Rp ' . number_format((int) round($nominal), 0, ',', '.');
    }

    /**
     * Susun teks pesan WA gabungan untuk 1 pelanggan.
     *
     * @param string $namaPelanggan
     * @param array<int, array{kode_invoice: string, no_order: ?string, tanggal: string, sisa: float}> $daftarNota
     */
    public static function susunPesan(
        string $namaPelanggan,
        array $daftarNota,
        float $totalSisa,
        int $level,
        TagihanConfig $config,
        ?string $blokPembayaranTemplate = null
    ): string {
        $nama = trim($namaPelanggan) !== '' ? trim($namaPelanggan) : 'Pelanggan';

        $barisNota = [];
        foreach ($daftarNota as $nota) {
            $kode = trim((string) ($nota['kode_invoice'] ?? ''));
            if ($kode === '' && !empty($nota['no_order'])) {
                $kode = 'Order #' . $nota['no_order'];
            }
            $tgl = !empty($nota['tanggal'])
                ? date('d/m/Y', strtotime((string) $nota['tanggal']))
                : '-';
            $baris = "- {$kode} ({$tgl}): sisa " . self::formatRupiah((float) $nota['sisa']);

            $items = $nota['items'] ?? [];
            if (is_array($items) && $items !== []) {
                foreach ($items as $item) {
                    $namaProduk = trim((string) ($item['nama_produk'] ?? ''));
                    if ($namaProduk === '') {
                        continue;
                    }
                    $qtyRaw = (float) ($item['jumlah'] ?? 0);
                    $qtyStr = rtrim(rtrim(number_format($qtyRaw, 2, '.', ''), '0'), '.');
                    $baris .= "\n  • {$namaProduk} x{$qtyStr}";
                }
            }

            $barisNota[] = $baris;
        }

        $blokNota = implode("\n", $barisNota);
        $totalFmt = self::formatRupiah($totalSisa);

        $bagian = [];
        if ($level >= 2) {
            $bagian[] = "Halo Bapak/Ibu {$nama},\nKami mengingatkan kembali terkait tagihan berikut yang hingga saat ini belum terselesaikan:";
        } else {
            $bagian[] = "Halo Bapak/Ibu {$nama},\nKami ingin mengingatkan tagihan berikut yang sudah melewati jatuh tempo:";
        }

        $bagian[] = $blokNota . "\nTotal sisa tagihan: *{$totalFmt}*";

        if ($level >= 2) {
            $bagian[] = 'Mohon kesediaannya untuk segera melakukan pelunasan atau konfirmasi jadwal pembayaran melalui balasan pesan ini.';
        }

        if ($config->rekeningLengkap()) {
            $bagian[] = "Pembayaran dapat ditransfer ke rekening:\n{$config->rekeningBank} {$config->rekeningNomor} a.n. {$config->rekeningAtasNama}";
        } elseif ($blokPembayaranTemplate !== null && trim($blokPembayaranTemplate) !== '') {
            $bagian[] = trim($blokPembayaranTemplate);
        }

        $bagian[] = self::CATATAN_OTOMATIS;

        return implode("\n\n", $bagian);
    }
}
