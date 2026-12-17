<?php

declare(strict_types=1);

use App\Services\TagihanPenagihanFormatter;
use Config\Tagihan as TagihanConfig;
use PHPUnit\Framework\TestCase;

final class TagihanPenagihanFormatterTest extends TestCase
{
    public function testTentukanLevelPenagihanPertamaDanKeduaAdalahLevel1(): void
    {
        $ke1 = TagihanPenagihanFormatter::tentukanLevel(0);
        $this->assertSame(1, $ke1['penagihan_ke']);
        $this->assertSame(1, $ke1['level']);
        $this->assertFalse($ke1['perlu_eskalasi']);

        $ke2 = TagihanPenagihanFormatter::tentukanLevel(1);
        $this->assertSame(2, $ke2['penagihan_ke']);
        $this->assertSame(1, $ke2['level']);
        $this->assertFalse($ke2['perlu_eskalasi']);
    }

    public function testTentukanLevelPenagihanKetigaKeAtasAdalahLevel2DanEskalasi(): void
    {
        $ke3 = TagihanPenagihanFormatter::tentukanLevel(2);
        $this->assertSame(3, $ke3['penagihan_ke']);
        $this->assertSame(2, $ke3['level']);
        $this->assertTrue($ke3['perlu_eskalasi']);
    }

    public function testSusunPesanGabunganMenyertakanSemuaNotaRekeningDanCatatanOtomatis(): void
    {
        $config                   = new TagihanConfig();
        $config->rekeningBank     = 'BCA';
        $config->rekeningNomor    = '1234567890';
        $config->rekeningAtasNama = 'Aulia';

        $pesan = TagihanPenagihanFormatter::susunPesan(
            'Budi',
            [
                [
                    'kode_invoice' => 'INV-001',
                    'no_order'     => '101',
                    'tanggal'      => '2026-12-01 10:00:00',
                    'sisa'         => 50000,
                    'items'        => [
                        ['nama_produk' => 'Cetak Banner 2x1m', 'jumlah' => 2.0, 'subtotal' => 50000],
                    ],
                ],
                [
                    'kode_invoice' => 'INV-002',
                    'no_order'     => '102',
                    'tanggal'      => '2026-12-05 11:00:00',
                    'sisa'         => 75000,
                    'items'        => [
                        ['nama_produk' => 'Stiker Vinyl A3', 'jumlah' => 1.5, 'subtotal' => 75000],
                    ],
                ],
            ],
            125000,
            1,
            $config
        );

        $this->assertStringContainsString('Halo Bapak/Ibu Budi,', $pesan);
        $this->assertStringContainsString('INV-001 (01/12/2026): sisa Rp 50.000', $pesan);
        $this->assertStringContainsString('• Cetak Banner 2x1m x2', $pesan);
        $this->assertStringContainsString('INV-002 (05/12/2026): sisa Rp 75.000', $pesan);
        $this->assertStringContainsString('• Stiker Vinyl A3 x1.5', $pesan);
        $this->assertStringContainsString('Total sisa tagihan: *Rp 125.000*', $pesan);
        $this->assertStringContainsString('BCA 1234567890 a.n. Aulia', $pesan);
        $this->assertStringContainsString(TagihanPenagihanFormatter::CATATAN_OTOMATIS, $pesan);
    }

    public function testSusunPesanLevel2LebihTegasDanMenghilangkanBlokRekeningJikaKosong(): void
    {
        $config = new TagihanConfig();

        $pesan = TagihanPenagihanFormatter::susunPesan(
            'Siti',
            [['kode_invoice' => 'INV-009', 'no_order' => null, 'tanggal' => '2026-12-01 09:00:00', 'sisa' => 100000]],
            100000,
            2,
            $config
        );

        $this->assertStringContainsString('hingga saat ini belum terselesaikan', $pesan);
        $this->assertStringContainsString('segera melakukan pelunasan', $pesan);
        $this->assertStringNotContainsString('ditransfer ke rekening', $pesan);
        $this->assertStringContainsString(TagihanPenagihanFormatter::CATATAN_OTOMATIS, $pesan);
    }

    public function testSusunPesanMenggunakanBlokPembayaranTemplateJikaConfigRekeningKosong(): void
    {
        $config = new TagihanConfig();
        $blok   = "Rekening\n\nBCA\n1851094666\na.n Muhammad Anshar";

        $pesan = TagihanPenagihanFormatter::susunPesan(
            'Andi',
            [['kode_invoice' => 'INV-010', 'no_order' => null, 'tanggal' => '2026-12-01 09:00:00', 'sisa' => 80000]],
            80000,
            1,
            $config,
            $blok
        );

        $this->assertStringContainsString('1851094666', $pesan);
        $this->assertStringContainsString('Muhammad Anshar', $pesan);
    }
}
