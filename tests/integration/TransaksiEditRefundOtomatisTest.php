<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Verifies Transaksi::updateTransaksi() opt-in refund recording:
 * - Overpayment without `catat_refund` writes no cash_expense row.
 * - Overpayment with `catat_refund: true` records `refund_penjualan` atomically.
 * - Repeated downward edits record only the new delta (no duplicate refund).
 * - Upward edit with no additional excess writes no refund even if flag is true.
 * - Closing lock on today's date rejects `catat_refund: true` and rolls back edit.
 *
 * @internal
 */
final class TransaksiEditRefundOtomatisTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
        $this->seed();
    }

    protected function tearDown(): void
    {
        $this->dropSchema();

        parent::tearDown();
    }

    private function postEdit(int $trxId, float $subtotal, bool $catatRefund, ?string $penerima = null)
    {
        $payload = [
            'keranjang' => [[
                'produk_id'   => 1,
                'nama'        => 'Print A4/F4 HVS 1 Sisi',
                'kategori_id' => 2,
                'jumlah'      => 1,
                'harga'       => $subtotal,
                'subtotal'    => $subtotal,
            ]],
            'diskon'                  => 0,
            'diskon_pelanggan_aktif'  => false,
            'catat_refund'            => $catatRefund,
        ];

        if ($penerima !== null) {
            $payload['penerima_refund'] = $penerima;
        }

        return $this
            ->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->withBodyFormat('json')
            ->post('/transaksi/update-transaksi/' . $trxId, $payload);
    }

    public function testEditWithExcessWithoutConsentWritesNoCashExpense(): void
    {
        $response = $this->postEdit(1, 59000, false);
        $json = json_decode($response->getJSON(), true);

        $this->assertSame('success', $json['status']);
        $this->assertEqualsWithDelta(23000.0, (float) $json['kelebihan_bayar'], 0.01);
        $this->assertEqualsWithDelta(23000.0, (float) $json['tambahan_kelebihan_bayar'], 0.01);
        $this->assertFalse($json['refund_dicatat']);
        $this->assertSame(0, db_connect()->table('cash_expense')->countAllResults());
    }

    public function testEditWithConsentRecordsRefundAtomicallyAndRepeatedEditRecordsOnlyDelta(): void
    {
        $r1 = $this->postEdit(1, 59000, true);
        $j1 = json_decode($r1->getJSON(), true);

        $this->assertSame('success', $j1['status']);
        $this->assertTrue($j1['refund_dicatat']);
        $this->assertEqualsWithDelta(23000.0, (float) $j1['refund_nominal'], 0.01);

        $rows = db_connect()->table('cash_expense')->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(1, $rows);
        $this->assertSame('refund_penjualan', $rows[0]['kategori']);
        $this->assertEqualsWithDelta(23000.0, (float) $rows[0]['nominal'], 0.01);
        $this->assertSame('KIA 1539', $rows[0]['penerima']);
        $this->assertSame(11, (int) $rows[0]['user_id']);
        $this->assertStringContainsString('INV-20261217-013', $rows[0]['keterangan']);

        // Second downward edit: grand_total 59000 -> 50000 (total excess 32000, delta 9000).
        $r2 = $this->postEdit(1, 50000, true, 'KIA 1539 (susulan)');
        $j2 = json_decode($r2->getJSON(), true);

        $this->assertSame('success', $j2['status']);
        $this->assertTrue($j2['refund_dicatat']);
        $this->assertEqualsWithDelta(32000.0, (float) $j2['kelebihan_bayar'], 0.01);
        $this->assertEqualsWithDelta(9000.0, (float) $j2['tambahan_kelebihan_bayar'], 0.01);
        $this->assertEqualsWithDelta(9000.0, (float) $j2['refund_nominal'], 0.01);

        $rowsAfter = db_connect()->table('cash_expense')->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(2, $rowsAfter);
        $this->assertEqualsWithDelta(9000.0, (float) $rowsAfter[1]['nominal'], 0.01);
        $this->assertSame('KIA 1539 (susulan)', $rowsAfter[1]['penerima']);
    }

    public function testUpwardEditWithFlagWritesNoRefund(): void
    {
        $response = $this->postEdit(1, 90000, true);
        $json = json_decode($response->getJSON(), true);

        $this->assertSame('success', $json['status']);
        $this->assertFalse($json['refund_dicatat']);
        $this->assertEqualsWithDelta(0.0, (float) $json['kelebihan_bayar'], 0.01);
        $this->assertSame(0, db_connect()->table('cash_expense')->countAllResults());
    }

    public function testClosedTodayRollsBackBothEditAndRefund(): void
    {
        db_connect()->table('closing_kas')->insert([
            'tanggal'      => date('Y-m-d') . ' 23:59:59',
            'saldo_sistem' => 100000,
            'saldo_fisik'  => 100000,
            'selisih'      => 0,
            'updated_at'   => date('Y-m-d H:i:s'),
            'updated_by'   => 1,
        ]);

        $response = $this->postEdit(1, 59000, true);
        $response->assertStatus(422);

        $json = json_decode($response->getJSON(), true);
        $this->assertSame('error', $json['status']);
        $this->assertStringContainsString('closing', strtolower($json['message']));

        // Transaction grand_total and detail must be rolled back to 82000.
        $trx = db_connect()->table('transaksi')->where('id', 1)->get()->getRowArray();
        $this->assertEqualsWithDelta(82000.0, (float) $trx['grand_total'], 0.01);
        $this->assertSame(0, db_connect()->table('cash_expense')->countAllResults());
    }

    private function seed(): void
    {
        $db = db_connect();

        $db->table('pelanggan')->insert([
            'id'     => 1,
            'nama'   => 'KIA 1539',
            'no_hp'  => '08123456789',
            'diskon' => 0,
        ]);

        $db->table('transaksi')->insert([
            'id'                => 1,
            'kode_invoice'      => 'INV-20261217-013',
            'tanggal'           => '2026-12-17 09:42:58',
            'pelanggan_id'      => 1,
            'kasir_id'          => 11,
            'subtotal'          => 82000,
            'diskon'            => 0,
            'pajak'             => 0,
            'grand_total'       => 82000,
            'total_dibayar'     => 82000,
            'status_pembayaran' => 'lunas',
            'status'            => 'proses',
        ]);

        $db->table('detail_transaksi')->insert([
            'transaksi_id' => 1,
            'produk_id'    => 1,
            'nama_produk'  => 'Print A4/F4 HVS 1 Sisi',
            'kategori_id'  => 2,
            'jumlah'       => 82,
            'harga_satuan' => 1000,
            'subtotal'     => 82000,
            'catatan'      => '',
        ]);

        $db->table('pembayaran')->insert([
            'transaksi_id'  => 1,
            'tanggal'       => '2026-12-17 09:42:58',
            'jumlah'        => 82000,
            'uang_diterima' => 100000,
            'kembalian'     => 18000,
            'metode'        => 'tunai',
            'keterangan'    => 'Lunas (Kembali: Rp 18.000)',
            'kasir_id'      => 11,
            'status'        => 'aktif',
        ]);
    }

    private function createSchema(): void
    {
        $forge = \Config\Database::forge();

        $forge->addField([
            'id'                      => ['type' => 'INTEGER', 'auto_increment' => true],
            'merged_into'             => ['type' => 'INTEGER', 'null' => true],
            'kode_invoice'            => ['type' => 'VARCHAR', 'constraint' => 20],
            'no_order'                => ['type' => 'INTEGER', 'null' => true],
            'tanggal'                 => ['type' => 'DATETIME', 'null' => true],
            'pelanggan_id'            => ['type' => 'INTEGER', 'null' => true],
            'atas_nama'               => ['type' => 'VARCHAR', 'constraint' => 100, 'null' => true],
            'kasir_id'                => ['type' => 'INTEGER', 'null' => true],
            'subtotal'                => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'diskon'                  => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'diskon_pelanggan_persen' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'null' => true],
            'pajak'                   => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'grand_total'             => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'selisih_pembulatan'      => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'total_dibayar'           => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'status_pembayaran'       => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'belum_bayar'],
            'status'                  => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'proses'],
            'sumber'                  => ['type' => 'VARCHAR', 'constraint' => 30, 'default' => 'kasir_pos'],
            'created_at'              => ['type' => 'DATETIME', 'null' => true],
            'updated_at'              => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('transaksi', true);

        $forge->addField([
            'id'           => ['type' => 'INTEGER', 'auto_increment' => true],
            'transaksi_id' => ['type' => 'INTEGER'],
            'produk_id'    => ['type' => 'INTEGER', 'default' => 1],
            'nama_produk'  => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'kategori_id'  => ['type' => 'INTEGER', 'default' => 1],
            'jumlah'       => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 1],
            'harga_satuan' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'subtotal'     => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'catatan'      => ['type' => 'TEXT', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('detail_transaksi', true);

        $forge->addField([
            'id'            => ['type' => 'INTEGER', 'auto_increment' => true],
            'transaksi_id'  => ['type' => 'INTEGER'],
            'tanggal'       => ['type' => 'DATETIME', 'null' => true],
            'jumlah'        => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'uang_diterima' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'null' => true],
            'kembalian'     => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'metode'        => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'tunai'],
            'keterangan'    => ['type' => 'VARCHAR', 'constraint' => 200, 'null' => true],
            'kasir_id'      => ['type' => 'INTEGER', 'null' => true],
            'status'        => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'aktif'],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('pembayaran', true);

        $forge->addField([
            'id'     => ['type' => 'INTEGER', 'auto_increment' => true],
            'nama'   => ['type' => 'VARCHAR', 'constraint' => 100],
            'no_hp'  => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
            'alamat' => ['type' => 'TEXT', 'null' => true],
            'diskon' => ['type' => 'DECIMAL', 'constraint' => '5,2', 'default' => 0],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('pelanggan', true);

        $forge->addField([
            'id'         => ['type' => 'INTEGER', 'constraint' => 11, 'auto_increment' => true],
            'tanggal'    => ['type' => 'DATETIME', 'null' => true],
            'kategori'   => ['type' => 'VARCHAR', 'constraint' => 50],
            'nominal'    => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'keterangan' => ['type' => 'VARCHAR', 'constraint' => 255, 'null' => true],
            'penerima'   => ['type' => 'VARCHAR', 'constraint' => 150, 'null' => true],
            'user_id'    => ['type' => 'INTEGER', 'constraint' => 11],
            'created_at' => ['type' => 'DATETIME', 'null' => true],
            'updated_at' => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('cash_expense', true);

        $forge->addField([
            'id'           => ['type' => 'INTEGER', 'constraint' => 11, 'auto_increment' => true],
            'tanggal'      => ['type' => 'DATETIME'],
            'saldo_sistem' => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'saldo_fisik'  => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'selisih'      => ['type' => 'DECIMAL', 'constraint' => '15,2', 'default' => 0],
            'updated_at'   => ['type' => 'DATETIME'],
            'updated_by'   => ['type' => 'INTEGER', 'constraint' => 11],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('closing_kas', true);
    }

    private function dropSchema(): void
    {
        $forge = \Config\Database::forge();
        $forge->dropTable('closing_kas', true);
        $forge->dropTable('cash_expense', true);
        $forge->dropTable('pelanggan', true);
        $forge->dropTable('pembayaran', true);
        $forge->dropTable('detail_transaksi', true);
        $forge->dropTable('transaksi', true);
    }
}
