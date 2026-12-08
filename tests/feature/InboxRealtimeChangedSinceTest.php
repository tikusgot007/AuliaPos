<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\GatewayApiTestTrait;
use App\Controllers\Inbox as InboxController;
use Config\Inbox as InboxConfig;

/**
 * Stub controller to test A3 (edit/hapus pesan updates conversations.updated_at)
 * without a live WA-Gateway HTTP call.
 */
class InboxChangedSincePesanStub extends InboxController
{
    protected function callGatewayEdit(InboxConfig $config, string $chatId, string $waMessageId, string $newText, ?string $operationId): array
    {
        return ['ok' => true, 'state' => 'edited', 'replayed' => false];
    }

    protected function callGatewayDelete(InboxConfig $config, string $chatId, string $waMessageId, ?string $operationId): array
    {
        return ['ok' => true, 'state' => 'deleted', 'replayed' => false];
    }
}

/**
 * Verifikasi Tahap 5 Opsi A (A2, A3, A4) pada GET /inbox/api/conversations?since=...
 * Rencana §10.3 & §10.4.
 *
 * @internal
 */
final class InboxRealtimeChangedSinceTest extends CIUnitTestCase
{
    use FeatureTestTrait;
    use GatewayApiTestTrait;

    private int $seedSeq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gatewaySetUp();
        $this->inbox->table('conversation_handoffs')->emptyTable();

        putenv('inbox.gatewayBaseUrl=http://127.0.0.1:1');
        $now = date('Y-m-d H:i:s');
        $this->inbox->table('gateway_status')->where('id', 1)->delete();
        $this->inbox->table('gateway_status')->insert([
            'id'                => 1,
            'status'            => 'connected',
            'last_heartbeat_at' => $now,
            'updated_at'        => $now,
        ]);

        $forge = \Config\Database::forge();
        $forge->dropTable('jadwal', true);
        $forge->dropTable('users', true);

        $forge->addField([
            'id'          => ['type' => 'INTEGER', 'auto_increment' => true],
            'karyawan_id' => ['type' => 'INTEGER'],
            'tanggal'     => ['type' => 'TEXT'],
            'shift'       => ['type' => 'TEXT'],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('jadwal', true);

        $forge->addField([
            'id'        => ['type' => 'INTEGER', 'auto_increment' => true],
            'username'  => ['type' => 'TEXT'],
            'nama'      => ['type' => 'TEXT', 'null' => true],
            'inisial'   => ['type' => 'TEXT', 'null' => true],
            'role'      => ['type' => 'TEXT', 'default' => 'kasir'],
            'is_active' => ['type' => 'INTEGER', 'default' => 1],
            'priority'  => ['type' => 'INTEGER', 'null' => true],
        ]);
        $forge->addKey('id', true);
        $forge->createTable('users', true);

        foreach ([[11, 'kasir'], [12, 'kasir'], [1, 'admin']] as [$id, $role]) {
            db_connect()->table('users')->insert([
                'id'        => $id,
                'username'  => 'user' . $id,
                'nama'      => 'User ' . $id,
                'inisial'   => 'U' . $id,
                'role'      => $role,
                'is_active' => 1,
                'priority'  => null,
            ]);
        }
    }

    protected function tearDown(): void
    {
        putenv('inbox.gatewayBaseUrl');
        $forge = \Config\Database::forge();
        $forge->dropTable('jadwal', true);
        $forge->dropTable('users', true);
        $this->gatewayTearDown();
        parent::tearDown();
    }

    private function seedConv(array $override = []): int
    {
        $ts = $override['updated_at'] ?? '2026-10-01 08:00:00';
        $seq = str_pad((string) ($this->seedSeq++), 6, '0', STR_PAD_LEFT);
        $this->inbox->table('conversations')->insert(array_merge([
            'chat_id'                => '6281200' . $seq . '@s.whatsapp.net',
            'jid_type'               => 'pn',
            'whatsapp_name'          => 'Customer Test',
            'status'                 => 'open',
            'assigned_to'            => null,
            'last_message_direction' => 'incoming',
            'last_message_at'        => $ts,
            'created_at'             => $ts,
            'updated_at'             => $ts,
        ], $override));
        $id = (int) $this->inbox->insertID();

        $row = $this->inbox->table('conversations')->where('id', $id)->get()->getRowArray();
        $this->inbox->table('conversation_identities')->insert([
            'conversation_id' => $id,
            'chat_id'         => $row['chat_id'],
            'jid_type'        => $row['jid_type'],
            'created_at'      => $ts,
        ]);

        return $id;
    }

    private function json($response): array
    {
        $decoded = json_decode(trim(strip_tags($response->getBody())), true);

        return is_array($decoded) ? $decoded : [];
    }

    private function getConversations(string $query = '', int $userId = 11, string $role = 'kasir')
    {
        return $this->withSession(['isLoggedIn' => true, 'id_user' => $userId, 'role' => $role])
            ->get('/inbox/api/conversations' . $query);
    }

    public function testUnauthenticatedRequestIsRejected(): void
    {
        $response = $this->get('/inbox/api/conversations?since=' . urlencode('2026-10-01 10:00:00'));

        $this->assertNotSame(200, $response->response()->getStatusCode());
    }

    public function testInvalidSinceReturns400(): void
    {
        $this->seedConv();

        foreach (['', 'bukan-tanggal', '2026-02-30 10:00:00', '2026-13-01 00:00:00'] as $bad) {
            $response = $this->getConversations('?since=' . urlencode($bad));
            $response->assertStatus(400);
            $json = $this->json($response);
            $this->assertSame('error', $json['status'] ?? null);
        }
    }

    public function testWithoutSinceKeepsLegacyPaginationAndReturnsServerTime(): void
    {
        for ($i = 0; $i < 55; $i++) {
            $this->seedConv(['updated_at' => '2026-10-01 08:00:' . str_pad((string) ($i % 60), 2, '0', STR_PAD_LEFT)]);
        }

        $p1 = $this->getConversations('?page=1');
        $p1->assertStatus(200);
        $json1 = $this->json($p1);
        $this->assertCount(50, $json1['conversations']);
        $this->assertNotEmpty($json1['server_time'] ?? null);

        $p2 = $this->getConversations('?page=2');
        $p2->assertStatus(200);
        $json2 = $this->json($p2);
        $this->assertCount(5, $json2['conversations']);
    }

    public function testSinceValidReturnsOnlyChangedRowsWithExpectedFields(): void
    {
        $lama = $this->seedConv(['updated_at' => '2026-10-01 08:00:00', 'last_message_at' => '2026-10-01 08:00:00']);
        $baru = $this->seedConv(['updated_at' => '2026-10-01 09:00:10', 'last_message_at' => '2026-10-01 09:00:10']);
        $hanyaLastMsg = $this->seedConv(['updated_at' => '2026-10-01 08:00:00', 'last_message_at' => '2026-10-01 09:00:15']);

        $response = $this->getConversations('?since=' . urlencode('2026-10-01 09:00:00'));
        $response->assertStatus(200);

        $json = $this->json($response);
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $json['conversations']);
        sort($ids);

        $this->assertSame([$baru, $hanyaLastMsg], $ids);
        $this->assertNotContains($lama, $ids);
        $this->assertSame([], $json['deleted_ids']);
        $this->assertNotEmpty($json['server_time']);

        $sample = $json['conversations'][0];
        foreach (['sla_color', 'queue_status', 'response_state', 'bisa_diambil', 'bisa_ditutup', 'assigned_to_name', 'match_snippet'] as $field) {
            $this->assertArrayHasKey($field, $sample);
        }
    }

    public function testTwoSecondOverlapWindowCatchesSameSecondUpdates(): void
    {
        $c1 = $this->seedConv(['updated_at' => '2026-10-01 10:00:00', 'last_message_at' => '2026-10-01 08:00:00']);
        $c2 = $this->seedConv(['updated_at' => '2026-10-01 09:59:59', 'last_message_at' => '2026-10-01 08:00:00']);
        $cOld = $this->seedConv(['updated_at' => '2026-10-01 09:59:55', 'last_message_at' => '2026-10-01 08:00:00']);

        $json = $this->json($this->getConversations('?since=' . urlencode('2026-10-01 10:00:00')));
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $json['conversations']);

        $this->assertContains($c1, $ids);
        $this->assertContains($c2, $ids);
        $this->assertNotContains($cOld, $ids);
    }

    public function testSoftDeletedConversationAppearsInDeletedIds(): void
    {
        $id = $this->seedConv(['status' => 'closed', 'updated_at' => '2026-10-01 08:00:00', 'last_message_at' => '2026-10-01 08:00:00']);
        $since = date('Y-m-d H:i:s', strtotime('-5 seconds'));

        $this->withSession(['isLoggedIn' => true, 'id_user' => 1, 'role' => 'admin'])
            ->post('/inbox/percakapan/' . $id . '/hapus')
            ->assertStatus(200);

        $json = $this->json($this->getConversations('?since=' . urlencode($since)));
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $json['conversations']);

        $this->assertNotContains($id, $ids);
        $this->assertContains($id, $json['deleted_ids']);
    }

    public function testAmbilPercakapanAdvancesUpdatedAtAndAppearsInChangedSince(): void
    {
        // A2: ambilPercakapan() wajib menggerakkan updated_at sehingga kasir lain melihatnya.
        $id = $this->seedConv(['updated_at' => '2026-10-01 08:00:00', 'last_message_at' => '2026-10-01 08:00:00']);
        $since = date('Y-m-d H:i:s', strtotime('-5 seconds'));

        $this->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->post('/inbox/percakapan/' . $id . '/ambil')
            ->assertStatus(200);

        $json = $this->json($this->getConversations('?since=' . urlencode($since), 12, 'kasir'));
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $json['conversations']);

        $this->assertContains($id, $ids);
        $found = array_values(array_filter($json['conversations'], static fn (array $c): bool => (int) $c['id'] === $id))[0];
        $this->assertSame(11, (int) $found['assigned_to']);
        $this->assertSame('U11', $found['assigned_to_name']);
    }

    public function testLepasTutupSnoozeTandaiDibacaAndHandoffAppearInChangedSince(): void
    {
        $cLepas  = $this->seedConv(['assigned_to' => 11]);
        $cTutup  = $this->seedConv(['assigned_to' => 11]);
        $cSnooze = $this->seedConv(['assigned_to' => 11]);
        $cBaca   = $this->seedConv(['assigned_to' => 11]);
        $cHand   = $this->seedConv(['assigned_to' => 11]);

        $since = date('Y-m-d H:i:s', strtotime('-5 seconds'));

        $kasirA = $this->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir']);
        $kasirA->post('/inbox/percakapan/' . $cLepas . '/lepas')->assertStatus(200);
        $kasirA->post('/inbox/percakapan/' . $cTutup . '/tutup')->assertStatus(200);
        $kasirA->withBody(json_encode(['menit' => 60]))->post('/inbox/percakapan/' . $cSnooze . '/snooze')->assertStatus(200);
        $kasirA->post('/inbox/percakapan/' . $cBaca . '/tandai-dibaca')->assertStatus(200);
        $kasirA->post('/inbox/percakapan/' . $cHand . '/handoff', [
            'to_user_id'     => 12,
            'summary'        => 'Titip follow up',
            'expected_owner' => 11,
        ])->assertStatus(200);

        $json = $this->json($this->getConversations('?since=' . urlencode($since), 12, 'kasir'));
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $json['conversations']);

        foreach ([$cLepas, $cTutup, $cSnooze, $cBaca, $cHand] as $expectedId) {
            $this->assertContains($expectedId, $ids);
        }
    }

    public function testA3CatatanInternalEditAndHapusPesanAppearInChangedSince(): void
    {
        $cNote = $this->seedConv(['assigned_to' => 11]);
        $cMsg  = $this->seedConv(['assigned_to' => 11]);
        $now   = date('Y-m-d H:i:s');

        $this->inbox->table('messages')->insert([
            'conversation_id'   => $cMsg,
            'wa_message_id'     => 'WAMSG-A3-EDIT-' . random_int(100, 999),
            'direction'         => 'outgoing',
            'message_type'      => 'text',
            'text'              => 'Teks awal',
            'send_status'       => 'sent',
            'message_timestamp' => $now,
            'created_at'        => $now,
            'is_internal'       => 0,
            'is_forwarded'      => 0,
        ]);
        $msgEditId = (int) $this->inbox->insertID();

        $this->inbox->table('messages')->insert([
            'conversation_id'   => $cMsg,
            'wa_message_id'     => 'WAMSG-A3-DEL-' . random_int(100, 999),
            'direction'         => 'outgoing',
            'message_type'      => 'text',
            'text'              => 'Untuk dihapus',
            'send_status'       => 'sent',
            'message_timestamp' => $now,
            'created_at'        => $now,
            'is_internal'       => 0,
            'is_forwarded'      => 0,
        ]);
        $msgDelId = (int) $this->inbox->insertID();

        $since = date('Y-m-d H:i:s', strtotime('-5 seconds'));

        $this->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->post('/inbox/percakapan/' . $cNote . '/catatan', ['teks' => 'Catatan baru'])
            ->assertStatus(200);

        $this->withRoutes([
            ['POST', 'inbox/pesan/(:num)/edit', '\InboxChangedSincePesanStub::editPesan/$1', ['filter' => 'auth']],
            ['POST', 'inbox/pesan/(:num)/hapus', '\InboxChangedSincePesanStub::hapusPesan/$1', ['filter' => 'auth']],
            ['GET', 'inbox/api/conversations', '\App\Controllers\Inbox::apiConversations', ['filter' => 'auth']],
        ]);

        $this->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->post('/inbox/pesan/' . $msgEditId . '/edit', ['new_text' => 'Teks revisi', 'operation_id' => 'op-edit-1'])
            ->assertStatus(200);

        $jsonAfterEdit = $this->json($this->getConversations('?since=' . urlencode($since)));
        $idsAfterEdit = array_map(static fn (array $c): int => (int) $c['id'], $jsonAfterEdit['conversations']);
        $this->assertContains($cNote, $idsAfterEdit);
        $this->assertContains($cMsg, $idsAfterEdit);

        // Reset updated_at to the past and verify delete message also touches it.
        $this->inbox->table('conversations')->where('id', $cMsg)->update(['updated_at' => '2026-10-01 08:00:00', 'last_message_at' => '2026-10-01 08:00:00']);
        $this->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->post('/inbox/pesan/' . $msgDelId . '/hapus', ['operation_id' => 'op-del-1'])
            ->assertStatus(200);

        $jsonAfterDel = $this->json($this->getConversations('?since=' . urlencode($since)));
        $idsAfterDel = array_map(static fn (array $c): int => (int) $c['id'], $jsonAfterDel['conversations']);
        $this->assertContains($cMsg, $idsAfterDel);
    }

    public function testIncomingBacklogMessageStillAppearsInChangedSince(): void
    {
        $chatId = '6281200009988@s.whatsapp.net';
        $convId = $this->seedConv([
            'chat_id'         => $chatId,
            'status'          => 'open',
            'updated_at'      => '2026-10-01 08:00:00',
            'last_message_at' => '2026-10-01 09:00:00',
        ]);

        $since = date('Y-m-d H:i:s', strtotime('-5 seconds'));

        // Incoming message with OLDER timestamp (backlog): updateLastMessageIfNewer()
        // still writes $conversationUpdate (status='open', snoozed_until=null), moving updated_at.
        $payload = [
            'chat_id'           => $chatId,
            'jid_type'          => 'pn',
            'wa_message_id'     => 'WAMSG-BACKLOG-' . random_int(1000, 9999),
            'direction'         => 'incoming',
            'message_type'      => 'text',
            'text'              => 'Pesan backlog',
            'message_timestamp' => '2026-10-01T01:30:00.000Z',
        ];

        $this->postGatewayMessage($payload)->assertStatus(200);

        $json = $this->json($this->getConversations('?since=' . urlencode($since)));
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $json['conversations']);
        $this->assertContains($convId, $ids);
    }

    public function testUpdateCustomerProfileAdvancesUpdatedAtAndAppearsInChangedSince(): void
    {
        $oldUpdatedAt = '2026-10-01 08:00:00';
        $id = $this->seedConv([
            'assigned_to'     => 11,
            'contact_name'    => 'Nama Lama',
            'updated_at'      => $oldUpdatedAt,
            'last_message_at' => $oldUpdatedAt,
        ]);
        $since = date('Y-m-d H:i:s', strtotime('-5 seconds'));

        $this->withSession(['isLoggedIn' => true, 'id_user' => 11, 'role' => 'kasir'])
            ->post('/inbox/percakapan/' . $id . '/profil', [
                'customer_name' => 'Nama Baru',
                'phone'         => '081234567890',
            ])
            ->assertStatus(200);

        $row = $this->inbox->table('conversations')->where('id', $id)->get()->getRowArray();
        $this->assertNotNull($row);
        $this->assertSame('Nama Baru', $row['contact_name']);
        $this->assertGreaterThan($oldUpdatedAt, $row['updated_at']);

        $json = $this->json($this->getConversations('?since=' . urlencode($since), 12, 'kasir'));
        $found = array_values(array_filter($json['conversations'], static fn (array $c): bool => (int) $c['id'] === $id));
        $this->assertCount(1, $found);
        $this->assertSame('Nama Baru', $found[0]['contact_name']);
    }
}
