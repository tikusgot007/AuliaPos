<?php

use App\Models\CashExpenseAuditModel;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;

/**
 * Verifies Kas Keluar category selection (`pengeluaran`, `refund_penjualan`,
 * `penyesuaian`) on create and update endpoints, including defaults,
 * validation against disallowed categories such as `kas_awal_hari`, and
 * audit trail recording on category update.
 *
 * @internal
 */
final class CashExpenseKategoriTest extends CIUnitTestCase
{
    use FeatureTestTrait;

    private const OPEN_DAY = '2026-12-18';

    protected function setUp(): void
    {
        parent::setUp();

        $this->createSchema();
    }

    protected function tearDown(): void
    {
        $this->dropSchema();

        parent::tearDown();
    }

    private function asKasir()
    {
        return $this
            ->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->withBodyFormat('json');
    }

    public function testCreateDefaultsToPengeluaranWhenCategoryOmitted(): void
    {
        $response = $this->asKasir()->post('/cash/tambah-pengeluaran', [
            'nominal'    => 15000,
            'keterangan' => 'Beli kertas',
            'tanggal'    => self::OPEN_DAY . ' 10:00:00',
        ]);

        $json = json_decode($response->getJSON(), true);
        $this->assertSame('success', $json['status']);

        $row = db_connect()->table('cash_expense')->get()->getRowArray();
        $this->assertSame('pengeluaran', $row['kategori']);
    }

    public function testCreateAcceptsRefundPenjualanAndPenyesuaian(): void
    {
        $r1 = $this->asKasir()->post('/cash/tambah-pengeluaran', [
            'kategori'   => 'refund_penjualan',
            'nominal'    => 23000,
            'keterangan' => 'Refund nota edit',
            'penerima'   => 'KIA 1539',
            'tanggal'    => self::OPEN_DAY . ' 10:10:00',
        ]);
        $r2 = $this->asKasir()->post('/cash/tambah-pengeluaran', [
            'kategori'   => 'penyesuaian',
            'nominal'    => 5000,
            'keterangan' => 'Selisih receh',
            'tanggal'    => self::OPEN_DAY . ' 10:20:00',
        ]);

        $this->assertSame('success', json_decode($r1->getJSON(), true)['status']);
        $this->assertSame('success', json_decode($r2->getJSON(), true)['status']);

        $rows = db_connect()->table('cash_expense')->orderBy('id', 'ASC')->get()->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertSame('refund_penjualan', $rows[0]['kategori']);
        $this->assertSame('KIA 1539', $rows[0]['penerima']);
        $this->assertSame('penyesuaian', $rows[1]['kategori']);
    }

    public function testCreateRejectsDisallowedCategory(): void
    {
        $r1 = $this->asKasir()->post('/cash/tambah-pengeluaran', [
            'kategori'   => 'kas_awal_hari',
            'nominal'    => 100000,
            'keterangan' => 'Coba spoof kas awal',
            'tanggal'    => self::OPEN_DAY . ' 08:00:00',
        ]);
        $r2 = $this->asKasir()->post('/cash/tambah-pengeluaran', [
            'kategori'   => 'kategori_ngawur',
            'nominal'    => 10000,
            'keterangan' => 'Ngawur',
            'tanggal'    => self::OPEN_DAY . ' 10:00:00',
        ]);

        $this->assertSame('error', json_decode($r1->getJSON(), true)['status']);
        $this->assertSame('error', json_decode($r2->getJSON(), true)['status']);
        $this->assertSame(0, db_connect()->table('cash_expense')->countAllResults());
    }

    public function testUpdateChangesCategoryAndWritesAudit(): void
    {
        db_connect()->table('cash_expense')->insert([
            'tanggal'    => self::OPEN_DAY . ' 09:00:00',
            'kategori'   => 'pengeluaran',
            'nominal'    => 24000,
            'keterangan' => 'Refund manual',
            'penerima'   => 'Pelanggan',
            'user_id'    => 16,
        ]);
        $id = (int) db_connect()->insertID();

        $response = $this->asKasir()->post('/cash/edit-pengeluaran/' . $id, [
            'tanggal'    => self::OPEN_DAY . ' 09:00:00',
            'kategori'   => 'refund_penjualan',
            'nominal'    => 24000,
            'keterangan' => 'Refund manual',
            'penerima'   => 'Pelanggan',
        ]);

        $this->assertSame('success', json_decode($response->getJSON(), true)['status']);

        $updated = db_connect()->table('cash_expense')->where('id', $id)->get()->getRowArray();
        $this->assertSame('refund_penjualan', $updated['kategori']);

        $audit = (new CashExpenseAuditModel())->where('expense_id', $id)->first();
        $this->assertNotNull($audit);
        $this->assertSame('pengeluaran', json_decode($audit['data_sebelum'], true)['kategori']);
        $this->assertSame('refund_penjualan', json_decode($audit['data_sesudah'], true)['kategori']);
    }

    private function createSchema(): void
    {
        $forge = \Config\Database::forge();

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
            'id'           => ['type' => 'INTEGER', 'constraint' => 20, 'auto_increment' => true],
            'expense_id'   => ['type' => 'INTEGER', 'constraint' => 20],
            'aksi'         => ['type' => 'VARCHAR', 'constraint' => 10],
            'data_sebelum' => ['type' => 'TEXT'],
            'data_sesudah' => ['type' => 'TEXT', 'null' => true],
            'user_id'      => ['type' => 'INTEGER', 'constraint' => 11],
            'created_at'   => ['type' => 'DATETIME', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('cash_expense_audit', true);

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
        $forge->dropTable('cash_expense_audit', true);
        $forge->dropTable('cash_expense', true);
    }
}
