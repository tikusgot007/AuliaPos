<?php

namespace App\Database\Migrations;

use CodeIgniter\Database\Migration;

/**
 * Tabel log penagihan tagihan merah otomatis/manual per pelanggan.
 *
 * Pengaman anti-dobel harian: kolom `sukses_tanggal` diisi `Y-m-d` saat
 * `status = 'terkirim'` dan NULL saat `status = 'gagal'`. Unique index
 * `(pelanggan_id, sukses_tanggal)` menjamin 1 pelanggan maksimal menerima
 * 1 pengingat sukses per hari (NULL tidak bentrok di MySQL/MariaDB).
 */
class CreateTagihanPengingatLog extends Migration
{
    public function up()
    {
        $this->forge->addField([
            'id' => [
                'type'           => 'BIGINT',
                'constraint'     => 20,
                'unsigned'       => true,
                'auto_increment' => true,
            ],
            'pelanggan_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'tanggal_kirim' => [
                'type' => 'DATE',
                'null' => false,
            ],
            'sukses_tanggal' => [
                'type' => 'DATE',
                'null' => true,
            ],
            'level' => [
                'type'       => 'TINYINT',
                'constraint' => 3,
                'unsigned'   => true,
                'null'       => false,
                'default'    => 1,
            ],
            'penagihan_ke' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
                'default'    => 1,
            ],
            'jumlah_nota' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => false,
            ],
            'total_sisa' => [
                'type'       => 'DECIMAL',
                'constraint' => '15,2',
                'null'       => false,
            ],
            'daftar_invoice' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'no_hp_tujuan' => [
                'type'       => 'VARCHAR',
                'constraint' => 30,
                'null'       => true,
            ],
            'pesan_teks' => [
                'type' => 'TEXT',
                'null' => false,
            ],
            'status' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => false,
            ],
            'error_message' => [
                'type' => 'TEXT',
                'null' => true,
            ],
            'sumber' => [
                'type'       => 'VARCHAR',
                'constraint' => 20,
                'null'       => false,
            ],
            'triggered_by_user_id' => [
                'type'       => 'INT',
                'constraint' => 11,
                'unsigned'   => true,
                'null'       => true,
            ],
            'conversation_id' => [
                'type'       => 'BIGINT',
                'constraint' => 20,
                'unsigned'   => true,
                'null'       => true,
            ],
            'created_at' => [
                'type' => 'DATETIME',
                'null' => false,
            ],
        ]);

        $this->forge->addKey('id', true);
        $this->forge->addKey(['pelanggan_id', 'tanggal_kirim']);
        $this->forge->addUniqueKey(['pelanggan_id', 'sukses_tanggal'], 'uq_pelanggan_sukses_tanggal');
        $this->forge->addKey('status');

        $this->forge->createTable('tagihan_pengingat_log', true, [
            'ENGINE'  => 'InnoDB',
            'CHARSET' => 'utf8mb4',
            'COLLATE' => 'utf8mb4_general_ci',
        ]);
    }

    public function down()
    {
        $this->forge->dropTable('tagihan_pengingat_log', true);
    }
}
