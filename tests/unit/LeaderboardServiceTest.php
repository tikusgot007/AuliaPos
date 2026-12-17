<?php

namespace Tests\Unit;

use App\Services\LeaderboardService;
use CodeIgniter\Test\CIUnitTestCase;

class LeaderboardServiceTest extends CIUnitTestCase
{
    public function testAgregasiMengecualikanBatalDanMangkrakSertaPakaiTotalDibayar(): void
    {
        // AC-1
        $userMap = [
            1 => ['id' => 1, 'nama' => 'Budi', 'inisial' => 'BD', 'username' => 'budi'],
            2 => ['id' => 2, 'nama' => '', 'inisial' => 'SR', 'username' => 'sari'],
        ];

        $rows = [
            ['id' => 10, 'kasir_id' => 1, 'total_dibayar' => 50000, 'grand_total' => 100000, 'status' => 'proses'],
            ['id' => 11, 'kasir_id' => 1, 'total_dibayar' => 30000, 'grand_total' => 30000, 'status' => 'selesai'],
            ['id' => 12, 'kasir_id' => 1, 'total_dibayar' => 99999, 'grand_total' => 99999, 'status' => 'batal'],
            ['id' => 13, 'kasir_id' => 1, 'total_dibayar' => 88888, 'grand_total' => 88888, 'status' => 'mangkrak'],
            ['id' => 14, 'kasir_id' => 2, 'total_dibayar' => 120000, 'grand_total' => 150000, 'status' => 'selesai'],
        ];

        $board = LeaderboardService::susunLeaderboardBulan($rows, $userMap, 'Desember 2026', 50);

        $this->assertSame(3, $board['total_transaksi']);
        $this->assertSame(200000.0, $board['total_nominal']);

        $txTop = $board['kategori']['transaksi']['items'][0];
        $this->assertSame('BD', $txTop['nama']);
        $this->assertSame(2, $txTop['jumlah_transaksi']);
        $this->assertSame(80000.0, $txTop['nominal']);

        $nomTop = $board['kategori']['nominal']['items'][0];
        $this->assertSame('SR', $nomTop['nama']);
        $this->assertSame(120000.0, $nomTop['nominal']);
    }

    public function testBatasMinimumRasioHanyaMenyaringKategoriRasio(): void
    {
        // AC-2
        $userMap = [
            1 => ['id' => 1, 'nama' => 'Bot', 'inisial' => 'BT', 'username' => 'bot'],
            2 => ['id' => 2, 'nama' => 'Kasir Reguler', 'inisial' => 'KR', 'username' => 'kasir'],
        ];

        $rows = [
            ['id' => 1, 'kasir_id' => 1, 'total_dibayar' => 1000000, 'status' => 'selesai'],
            ['id' => 2, 'kasir_id' => 1, 'total_dibayar' => 1000000, 'status' => 'selesai'],
        ];

        for ($i = 10; $i < 60; $i++) {
            $rows[] = ['id' => $i, 'kasir_id' => 2, 'total_dibayar' => 20000, 'status' => 'selesai'];
        }

        $board = LeaderboardService::susunLeaderboardBulan($rows, $userMap, 'November 2026', 50);

        // Bot tetap menang di kategori nominal walau hanya 2 transaksi
        $this->assertSame('BT', $board['kategori']['nominal']['winners'][0]['nama']);

        // Bot tidak masuk kategori rasio (< 50 transaksi); Kasir Reguler menang rasio
        $rasioItems = $board['kategori']['rasio']['items'];
        $this->assertCount(1, $rasioItems);
        $this->assertSame('KR', $rasioItems[0]['nama']);
        $this->assertSame(20000.0, $rasioItems[0]['rasio']);
    }

    public function testSeriPeringkatSatuSemuaDitampilkanSebagaiPemenang(): void
    {
        // AC-3
        $userMap = [
            1 => ['id' => 1, 'nama' => 'Ani', 'inisial' => '', 'username' => 'ani'],
            2 => ['id' => 2, 'nama' => 'Budi', 'inisial' => '', 'username' => 'budi'],
            3 => ['id' => 3, 'nama' => 'Cici', 'inisial' => '', 'username' => 'cici'],
        ];

        $rows = [
            ['id' => 1, 'kasir_id' => 1, 'total_dibayar' => 50000, 'status' => 'selesai'],
            ['id' => 2, 'kasir_id' => 1, 'total_dibayar' => 50000, 'status' => 'selesai'],
            ['id' => 3, 'kasir_id' => 2, 'total_dibayar' => 60000, 'status' => 'selesai'],
            ['id' => 4, 'kasir_id' => 2, 'total_dibayar' => 40000, 'status' => 'selesai'],
            ['id' => 5, 'kasir_id' => 3, 'total_dibayar' => 70000, 'status' => 'selesai'],
        ];

        $board = LeaderboardService::susunLeaderboardBulan($rows, $userMap, 'Desember 2026', 1);

        $this->assertCount(2, $board['kategori']['transaksi']['winners']);
        $this->assertCount(2, $board['kategori']['nominal']['winners']);
        $this->assertSame(3, $board['kategori']['nominal']['items'][2]['rank']);
    }

    public function testGabungLiveDanArsipTanpaHitungGanda(): void
    {
        // AC-5
        $live = [
            ['id' => 101, 'kasir_id' => 1, 'total_dibayar' => 50000, 'status' => 'selesai'],
            ['id' => 102, 'kasir_id' => 1, 'total_dibayar' => 25000, 'status' => 'proses'],
        ];
        $archive = [
            ['id' => 101, 'kasir_id' => 1, 'total_dibayar' => 50000, 'status' => 'selesai'], // duplikat live
            ['id' => 99, 'kasir_id' => 2, 'total_dibayar' => 40000, 'status' => 'selesai'],
            ['id' => 100, 'kasir_id' => 2, 'total_dibayar' => 90000, 'status' => 'mangkrak'],
        ];

        $merged = LeaderboardService::gabungBarisLiveDanArsip($live, $archive);
        $this->assertCount(4, $merged);

        $board = LeaderboardService::susunLeaderboardBulan($merged, [], 'November 2026', 50);
        $this->assertSame(3, $board['total_transaksi']);
        $this->assertSame(115000.0, $board['total_nominal']);
    }

    public function testBulanLaluKosongMenghasilkanNullYangAman(): void
    {
        // AC-5
        $board = LeaderboardService::susunLeaderboardBulan([], [], 'November 2026', 50);

        $this->assertSame(0, $board['total_transaksi']);
        $this->assertSame([], $board['kategori']['transaksi']['winners']);
        $this->assertSame([], $board['kategori']['nominal']['winners']);
        $this->assertSame([], $board['kategori']['rasio']['winners']);
    }
}
