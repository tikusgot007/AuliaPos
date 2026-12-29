<?php

use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\FeatureTestTrait;
use Tests\Support\GatewayApiTestTrait;

/**
 * Tests optional fail-open `extra` metadata (`kind='album_item'`) accepted by
 * InboxGatewayApi::messages() for image/video/document/unsupported items.
 *
 * @internal
 */
final class InboxGatewayApiAlbumItemTest extends CIUnitTestCase
{
    use FeatureTestTrait;
    use GatewayApiTestTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gatewaySetUp();
    }

    protected function tearDown(): void
    {
        $this->gatewayTearDown();
        parent::tearDown();
    }

    private function extraJson(string $waMessageId): ?array
    {
        $row = $this->inbox->table('messages')
            ->select('extra_json')
            ->where('wa_message_id', $waMessageId)
            ->get()
            ->getRowArray();

        if ($row === null || $row['extra_json'] === null) {
            return null;
        }

        return json_decode((string) $row['extra_json'], true);
    }

    public function testValidAlbumImageStoresExtraJson(): void
    {
        $chatId = '6281400000001@s.whatsapp.net';
        $this->seedConversation($chatId);

        $response = $this->postGatewayMessage([
            'wa_message_id'     => 'WAMSG-ALB-IMG-0001',
            'chat_id'           => $chatId,
            'jid_type'          => 'pn',
            'message_type'      => 'image',
            'text'              => 'Print ukuran 10R',
            'media'             => ['direct_path' => 'evolution-media:alb-1', 'media_key_base64' => 'evolution'],
            'extra'             => ['kind' => 'album_item', 'album_id' => 'AC3132C5AF7B854B0EF8AE619A3F8417', 'expected_count' => 5],
            'message_timestamp' => $this->nowIso(),
            'direction'         => 'incoming',
        ]);

        $response->assertStatus(200);
        $this->assertSame([
            'kind'           => 'album_item',
            'album_id'       => 'AC3132C5AF7B854B0EF8AE619A3F8417',
            'expected_count' => 5,
        ], $this->extraJson('WAMSG-ALB-IMG-0001'));
    }

    public function testUnsupportedAlbumItemPreservesAlbumMetadata(): void
    {
        $chatId = '6281400000002@s.whatsapp.net';
        $this->seedConversation($chatId);

        $response = $this->postGatewayMessage([
            'wa_message_id'     => 'WAMSG-ALB-UNS-0001',
            'chat_id'           => $chatId,
            'jid_type'          => 'pn',
            'message_type'      => 'unsupported',
            'text'              => 'Customer mengirim berkas — gagal diambil, cek WhatsApp Web.',
            'extra'             => ['kind' => 'album_item', 'album_id' => 'ALB-PARTIAL-01'],
            'message_timestamp' => $this->nowIso(),
            'direction'         => 'incoming',
        ]);

        $response->assertStatus(200);
        $this->assertSame([
            'kind'     => 'album_item',
            'album_id' => 'ALB-PARTIAL-01',
        ], $this->extraJson('WAMSG-ALB-UNS-0001'));
    }

    public function testInvalidAlbumIdFailsOpenWithoutRejectingMedia(): void
    {
        $chatId = '6281400000003@s.whatsapp.net';
        $this->seedConversation($chatId);

        $response = $this->postGatewayMessage([
            'wa_message_id'     => 'WAMSG-ALB-BAD-0001',
            'chat_id'           => $chatId,
            'jid_type'          => 'pn',
            'message_type'      => 'image',
            'text'              => 'foto tetap masuk',
            'media'             => ['direct_path' => 'evolution-media:alb-bad', 'media_key_base64' => 'evolution'],
            'extra'             => ['kind' => 'album_item', 'album_id' => 'bad id; DROP TABLE messages;'],
            'message_timestamp' => $this->nowIso(),
            'direction'         => 'incoming',
        ]);

        $response->assertStatus(200);
        $this->assertNull($this->extraJson('WAMSG-ALB-BAD-0001'));
    }

    public function testOutOfRangeExpectedCountIsDroppedButAlbumIdKept(): void
    {
        $chatId = '6281400000004@s.whatsapp.net';
        $this->seedConversation($chatId);

        foreach ([0, 201, '5.5', true] as $idx => $badCount) {
            $waId = 'WAMSG-ALB-EXP-' . $idx;
            $response = $this->postGatewayMessage([
                'wa_message_id'     => $waId,
                'chat_id'           => $chatId,
                'jid_type'          => 'pn',
                'message_type'      => 'video',
                'extra'             => ['kind' => 'album_item', 'album_id' => 'ALB-VALID-99', 'expected_count' => $badCount],
                'message_timestamp' => $this->nowIso(),
                'direction'         => 'incoming',
            ]);

            $response->assertStatus(200);
            $this->assertSame([
                'kind'     => 'album_item',
                'album_id' => 'ALB-VALID-99',
            ], $this->extraJson($waId));
        }
    }

    public function testWrongKindOnImageIsIgnoredSafely(): void
    {
        $chatId = '6281400000005@s.whatsapp.net';
        $this->seedConversation($chatId);

        $response = $this->postGatewayMessage([
            'wa_message_id'     => 'WAMSG-ALB-KIND-0001',
            'chat_id'           => $chatId,
            'jid_type'          => 'pn',
            'message_type'      => 'image',
            'media'             => ['direct_path' => 'evolution-media:alb-kind', 'media_key_base64' => 'evolution'],
            'extra'             => ['kind' => 'location', 'latitude' => -6.2, 'longitude' => 106.8],
            'message_timestamp' => $this->nowIso(),
            'direction'         => 'incoming',
        ]);

        $response->assertStatus(200);
        $this->assertNull($this->extraJson('WAMSG-ALB-KIND-0001'));
    }
}
