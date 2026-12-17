<?php

namespace App\Services;

use App\Models\UserModel;
use Config\Database;

class LeaderboardService
{
    public const MIN_TRANSAKSI_RASIO = 50;
    public const STATUS_DIKECUALIKAN = ['batal', 'mangkrak'];

    /**
     * Merge live MySQL rows and SQLite archive rows without double counting.
     * Live MySQL wins when the same transaction ID exists in both sources.
     *
     * @param array<int, array<string, mixed>> $liveRows
     * @param array<int, array<string, mixed>> $archiveRows
     * @return array<int, array<string, mixed>>
     */
    public static function gabungBarisLiveDanArsip(array $liveRows, array $archiveRows): array
    {
        $seenIds = [];
        $merged  = [];

        foreach ($liveRows as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if ($id > 0) {
                $seenIds[$id] = true;
            }
            $merged[] = $row;
        }

        foreach ($archiveRows as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if ($id > 0 && isset($seenIds[$id])) {
                continue;
            }
            if ($id > 0) {
                $seenIds[$id] = true;
            }
            $merged[] = $row;
        }

        return $merged;
    }

    /**
     * Aggregate per-cashier transaction counts, total paid amount, and ratio.
     *
     * @param array<int, array<string, mixed>> $transaksiRows
     * @param array<int, array<string, mixed>> $userMap
     * @return array<int, array<string, mixed>>
     */
    public static function hitungStatistikKasir(array $transaksiRows, array $userMap = []): array
    {
        $grouped = [];

        foreach ($transaksiRows as $row) {
            $status = strtolower(trim((string) ($row['status'] ?? '')));
            if (in_array($status, self::STATUS_DIKECUALIKAN, true)) {
                continue;
            }

            $kasirId = (int) ($row['kasir_id'] ?? 0);
            if ($kasirId <= 0) {
                continue;
            }

            if (!isset($grouped[$kasirId])) {
                $grouped[$kasirId] = [
                    'kasir_id'         => $kasirId,
                    'nama'             => self::resolveNamaKasir($kasirId, $userMap, $row),
                    'jumlah_transaksi' => 0,
                    'nominal'          => 0.0,
                    'rasio'            => 0.0,
                ];
            }

            $grouped[$kasirId]['jumlah_transaksi']++;
            $grouped[$kasirId]['nominal'] += (float) ($row['total_dibayar'] ?? 0);
        }

        foreach ($grouped as $kasirId => $stat) {
            $jml = $stat['jumlah_transaksi'];
            $grouped[$kasirId]['nominal'] = round((float) $stat['nominal'], 2);
            $grouped[$kasirId]['rasio']   = $jml > 0 ? round($grouped[$kasirId]['nominal'] / $jml, 2) : 0.0;
        }

        return array_values($grouped);
    }

    /**
     * Rank cashiers for one metric with competition ranking (1, 1, 3) and tie winners.
     *
     * @param array<int, array<string, mixed>> $stats
     * @return array<int, array<string, mixed>>
     */
    public static function susunPeringkatKategori(array $stats, string $metricKey, int $minTransaksi = 0): array
    {
        $eligible = array_values(array_filter(
            $stats,
            static fn (array $row): bool => (int) ($row['jumlah_transaksi'] ?? 0) >= max(1, $minTransaksi)
        ));

        if ($eligible === []) {
            return [];
        }

        usort($eligible, static function (array $a, array $b) use ($metricKey): int {
            $va = (float) ($a[$metricKey] ?? 0);
            $vb = (float) ($b[$metricKey] ?? 0);

            if (abs($vb - $va) >= 0.005) {
                return $vb <=> $va;
            }

            $txCmp = ((int) $b['jumlah_transaksi']) <=> ((int) $a['jumlah_transaksi']);
            if ($txCmp !== 0) {
                return $txCmp;
            }

            return strcasecmp((string) $a['nama'], (string) $b['nama']);
        });

        $topValue = (float) ($eligible[0][$metricKey] ?? 0);
        $ranked   = [];
        $prevVal  = null;
        $prevRank = 0;

        foreach ($eligible as $idx => $row) {
            $val = (float) ($row[$metricKey] ?? 0);
            if ($prevVal !== null && abs($val - $prevVal) < 0.005) {
                $rank = $prevRank;
            } else {
                $rank     = $idx + 1;
                $prevRank = $rank;
                $prevVal  = $val;
            }

            $progress = $topValue > 0 ? round(($val / $topValue) * 100, 1) : 0.0;

            $ranked[] = [
                'rank'             => $rank,
                'is_winner'        => $rank === 1,
                'kasir_id'         => (int) $row['kasir_id'],
                'nama'             => (string) $row['nama'],
                'jumlah_transaksi' => (int) $row['jumlah_transaksi'],
                'nominal'          => (float) $row['nominal'],
                'rasio'            => (float) $row['rasio'],
                'nilai'            => $metricKey === 'jumlah_transaksi' ? (int) $row['jumlah_transaksi'] : $val,
                'progress_pct'     => min(100.0, max(0.0, $progress)),
            ];
        }

        return $ranked;
    }

    /**
     * Build full 3-category leaderboard structure for one month.
     *
     * @param array<int, array<string, mixed>> $transaksiRows
     * @param array<int, array<string, mixed>> $userMap
     * @return array<string, mixed>
     */
    public static function susunLeaderboardBulan(
        array $transaksiRows,
        array $userMap,
        string $bulanLabel,
        int $minTransaksiRasio = self::MIN_TRANSAKSI_RASIO
    ): array {
        $stats = self::hitungStatistikKasir($transaksiRows, $userMap);

        $totalTransaksi = 0;
        $totalNominal   = 0.0;
        foreach ($stats as $s) {
            $totalTransaksi += (int) $s['jumlah_transaksi'];
            $totalNominal   += (float) $s['nominal'];
        }

        $rankTransaksi = self::susunPeringkatKategori($stats, 'jumlah_transaksi', 1);
        $rankNominal   = self::susunPeringkatKategori($stats, 'nominal', 1);
        $rankRasio     = self::susunPeringkatKategori($stats, 'rasio', $minTransaksiRasio);

        $extractWinners = static fn (array $list): array => array_values(
            array_filter($list, static fn (array $item): bool => !empty($item['is_winner']))
        );

        return [
            'bulan_label'         => $bulanLabel,
            'min_transaksi_rasio' => $minTransaksiRasio,
            'total_transaksi'     => $totalTransaksi,
            'total_nominal'       => round($totalNominal, 2),
            'total_peserta'       => count($stats),
            'kategori'            => [
                'transaksi' => [
                    'kode'    => 'transaksi',
                    'judul'   => 'Jumlah Transaksi',
                    'items'   => $rankTransaksi,
                    'winners' => $extractWinners($rankTransaksi),
                ],
                'nominal' => [
                    'kode'    => 'nominal',
                    'judul'   => 'Nominal Terbanyak',
                    'items'   => $rankNominal,
                    'winners' => $extractWinners($rankNominal),
                ],
                'rasio' => [
                    'kode'          => 'rasio',
                    'judul'         => 'Rasio per Transaksi',
                    'min_transaksi' => $minTransaksiRasio,
                    'items'         => $rankRasio,
                    'winners'       => $extractWinners($rankRasio),
                ],
            ],
        ];
    }

    /**
     * Fetch live + archive data for current and previous month.
     *
     * @return array<string, mixed>
     */
    public function ambilDataLeaderboard(?\DateTimeImmutable $sekarang = null): array
    {
        $tz  = new \DateTimeZone('Asia/Jakarta');
        $now = ($sekarang ?? new \DateTimeImmutable('now', $tz))->setTimezone($tz);

        $bulanIniStart  = $now->modify('first day of this month')->format('Y-m-d 00:00:00');
        $bulanIniEnd    = $now->modify('last day of this month')->format('Y-m-d 23:59:59');
        $bulanLaluRef   = $now->modify('first day of last month');
        $bulanLaluStart = $bulanLaluRef->format('Y-m-d 00:00:00');
        $bulanLaluEnd   = $bulanLaluRef->modify('last day of this month')->format('Y-m-d 23:59:59');

        $userMap       = $this->ambilUserMap();
        $rowsBulanIni  = $this->ambilTransaksiGabungan($bulanIniStart, $bulanIniEnd);
        $rowsBulanLalu = $this->ambilTransaksiGabungan($bulanLaluStart, $bulanLaluEnd);

        return [
            'generated_at' => $now->format('Y-m-d H:i:s'),
            'bulan_ini'    => self::susunLeaderboardBulan(
                $rowsBulanIni,
                $userMap,
                self::formatBulanIndonesia($now)
            ),
            'bulan_lalu'   => self::susunLeaderboardBulan(
                $rowsBulanLalu,
                $userMap,
                self::formatBulanIndonesia($bulanLaluRef)
            ),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ambilTransaksiGabungan(string $awalDt, string $akhirDt): array
    {
        $db = Database::connect();

        $liveRows = $db->table('transaksi')
            ->select('id, kasir_id, total_dibayar, status, tanggal')
            ->where('tanggal >=', $awalDt)
            ->where('tanggal <=', $akhirDt)
            ->whereNotIn('status', self::STATUS_DIKECUALIKAN)
            ->get()
            ->getResultArray();

        $archiveRows = [];
        try {
            $archiveService = new TransaksiArchiveService();
            $archiveRows    = $archiveService->getTransaksiMentah($awalDt, $akhirDt, true);
        } catch (\Throwable $e) {
            log_message('warning', 'LeaderboardService archive read skipped: ' . $e->getMessage());
        }

        return self::gabungBarisLiveDanArsip($liveRows, $archiveRows);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ambilUserMap(): array
    {
        $users = (new UserModel())
            ->select('id, nama, inisial, username')
            ->findAll();

        $map = [];
        foreach ($users as $u) {
            $map[(int) $u['id']] = $u;
        }

        return $map;
    }

    /**
     * @param array<int, array<string, mixed>> $userMap
     * @param array<string, mixed>             $row
     */
    private static function resolveNamaKasir(int $kasirId, array $userMap, array $row): string
    {
        $user = $userMap[$kasirId] ?? [];
        foreach (['inisial', 'username', 'nama'] as $field) {
            $val = trim((string) ($user[$field] ?? ''));
            if ($val !== '') {
                return $val;
            }
        }

        $fallback = trim((string) ($row['kasir_nama'] ?? ''));
        if ($fallback !== '') {
            return $fallback;
        }

        return 'Kasir #' . $kasirId;
    }

    public static function formatBulanIndonesia(\DateTimeInterface $dt): string
    {
        $bulan = [
            1  => 'Januari',
            2  => 'Februari',
            3  => 'Maret',
            4  => 'April',
            5  => 'Mei',
            6  => 'Juni',
            7  => 'Juli',
            8  => 'Agustus',
            9  => 'September',
            10 => 'Oktober',
            11 => 'November',
            12 => 'Desember',
        ];

        $m = (int) $dt->format('n');

        return ($bulan[$m] ?? $dt->format('F')) . ' ' . $dt->format('Y');
    }
}
