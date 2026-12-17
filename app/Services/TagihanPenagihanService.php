<?php

namespace App\Services;

use App\Libraries\BalasanTemplateImageService;
use App\Libraries\InboxGatewayClient;
use App\Libraries\InboxOutgoingRequest;
use App\Libraries\MaraWebhookDispatcher;
use App\Libraries\PelangganResolver;
use App\Libraries\PhoneNumber;
use App\Models\BalasanTemplateModel;
use App\Models\ConversationModel;
use App\Models\GatewayStatusModel;
use App\Models\MessageModel;
use App\Models\TagihanPengingatLogModel;
use Config\Inbox as InboxConfig;
use Config\Tagihan as TagihanConfig;

/**
 * Orkestrator penagihan tagihan merah (lewat jatuh tempo N hari) per pelanggan:
 *  - Mengelompokkan nota merah aktif milik 1 pelanggan menjadi 1 pesan gabungan.
 *  - Memeriksa ulang status belum lunas & kunci anti-dobel harian sebelum kirim.
 *  - Mengirim WA melalui InboxGatewayClient dan mencatatnya ke aulia_inboxdb
 *    serta tabel audit `tagihan_pengingat_log`.
 */
class TagihanPenagihanService
{
    private TagihanConfig $tagihanConfig;
    private InboxConfig $inboxConfig;

    public function __construct(?TagihanConfig $tagihanConfig = null, ?InboxConfig $inboxConfig = null)
    {
        $this->tagihanConfig = $tagihanConfig ?? config('Tagihan');
        $this->inboxConfig   = $inboxConfig ?? new InboxConfig();
    }

    /**
     * Ambil daftar tagihan merah yang dikelompokkan per pelanggan beserta
     * status kesiapan kirim untuk hari ini.
     *
     * @return array<string, mixed>
     */
    public function daftarSiapTagih(?string $sekarang = null): array
    {
        $hariIni = $sekarang ?? $this->sekarangWib()->format('Y-m-d');
        $rows    = $this->ambilBarisTagihanMerah($hariIni);

        $transaksiIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $detailMap    = $this->ambilDetailTransaksiMap($transaksiIds);

        $grup = [];
        foreach ($rows as $row) {
            $pid = (int) ($row['pelanggan_id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }

            $sisa = max(0.0, (float) $row['grand_total'] - (float) $row['total_dibayar']);
            if ($sisa <= 0) {
                continue;
            }

            $tglNota = substr((string) $row['tanggal'], 0, 10);

            if (!isset($grup[$pid])) {
                $noHpRaw = trim((string) ($row['no_hp'] ?? ''));
                $noHpCanon = $noHpRaw !== '' ? PhoneNumber::normalize($noHpRaw) : null;

                $grup[$pid] = [
                    'pelanggan_id'      => $pid,
                    'pelanggan_nama'    => (string) ($row['pelanggan_nama'] ?? 'Pelanggan'),
                    'no_hp'             => $noHpRaw,
                    'no_hp_canonical'   => $noHpCanon,
                    'nomor_valid'       => $noHpCanon !== null,
                    'tanggal_tertua'    => $tglNota,
                    'total_sisa'        => 0.0,
                    'jumlah_nota'       => 0,
                    'nota'              => [],
                ];
            }

            if ($tglNota < $grup[$pid]['tanggal_tertua']) {
                $grup[$pid]['tanggal_tertua'] = $tglNota;
            }

            $grup[$pid]['total_sisa'] += $sisa;
            $grup[$pid]['jumlah_nota']++;
            $tid = (int) $row['id'];
            $grup[$pid]['nota'][] = [
                'id'           => $tid,
                'kode_invoice' => (string) ($row['kode_invoice'] ?? ''),
                'no_order'     => $row['no_order'] ?? null,
                'tanggal'      => (string) $row['tanggal'],
                'sisa'         => $sisa,
                'items'        => $detailMap[$tid] ?? [],
            ];
        }

        $logModel = new TagihanPengingatLogModel();
        $terkirimHariIni = $logModel->mapTerkirimPadaTanggal($hariIni);

        $tanggalTertuaMap = [];
        foreach ($grup as $pid => $item) {
            $tanggalTertuaMap[$pid] = $item['tanggal_tertua'];
        }
        $riwayatSiklus = $logModel->hitungTerkirimSiklusAktif($tanggalTertuaMap);

        $templatePembayaran = $this->ambilTemplatePembayaran();
        $blokPembayaran     = $templatePembayaran['teks'];
        $adaQris            = $templatePembayaran['gambar_path'] !== null;

        $items              = [];
        $siapKirim          = 0;
        $sudahHariIni       = 0;
        $tanpaNomorValid    = 0;

        foreach ($grup as $pid => $item) {
            $sudah = isset($terkirimHariIni[$pid]);
            $levelInfo = TagihanPenagihanFormatter::tentukanLevel($riwayatSiklus[$pid] ?? 0);

            $bisaKirim = $item['nomor_valid'] && !$sudah;
            if ($sudah) {
                $sudahHariIni++;
            } elseif (!$item['nomor_valid']) {
                $tanpaNomorValid++;
            } else {
                $siapKirim++;
            }

            $pesan = TagihanPenagihanFormatter::susunPesan(
                $item['pelanggan_nama'],
                $item['nota'],
                $item['total_sisa'],
                $levelInfo['level'],
                $this->tagihanConfig,
                $blokPembayaran
            );

            $items[] = [
                'pelanggan_id'          => $pid,
                'pelanggan_nama'        => $item['pelanggan_nama'],
                'no_hp'                 => $item['no_hp'],
                'no_hp_canonical'       => $item['no_hp_canonical'],
                'nomor_valid'           => $item['nomor_valid'],
                'sudah_ditagih_hari_ini' => $sudah,
                'bisa_kirim'            => $bisaKirim,
                'penagihan_ke'          => $levelInfo['penagihan_ke'],
                'level'                 => $levelInfo['level'],
                'perlu_eskalasi'        => $levelInfo['perlu_eskalasi'],
                'jumlah_nota'           => $item['jumlah_nota'],
                'total_sisa'            => $item['total_sisa'],
                'total_sisa_formatted'  => TagihanPenagihanFormatter::formatRupiah($item['total_sisa']),
                'nota'                  => $item['nota'],
                'pesan_teks'            => $pesan,
            ];
        }

        usort($items, static fn (array $a, array $b): int => $b['total_sisa'] <=> $a['total_sisa']);

        $rekeningLengkap = $this->tagihanConfig->rekeningLengkap() || trim((string) $blokPembayaran) !== '';

        return [
            'tanggal'                 => $hariIni,
            'tempo_hari'              => $this->tagihanConfig->defaultTempoHari,
            'rekening_lengkap'        => $rekeningLengkap,
            'ada_qris'                => $adaQris,
            'total_pelanggan'         => count($items),
            'siap_kirim'              => $siapKirim,
            'sudah_terkirim_hari_ini' => $sudahHariIni,
            'tanpa_nomor_valid'       => $tanpaNomorValid,
            'items'                   => $items,
        ];
    }

    /**
     * Eksekusi kirim pengingat tagihan merah untuk 1 pelanggan.
     *
     * @return array<string, mixed>
     */
    public function kirimKePelanggan(int $pelangganId, string $sumber, ?int $triggeredByUserId = null): array
    {
        $nowWib  = $this->sekarangWib();
        $hariIni = $nowWib->format('Y-m-d');
        $nowStr  = $nowWib->format('Y-m-d H:i:s');

        if (!(new GatewayStatusModel())->isUsable()) {
            return [
                'ok'      => false,
                'skipped' => false,
                'code'    => 503,
                'reason'  => 'gateway_offline',
                'message' => 'Gateway WhatsApp sedang tidak terhubung.',
            ];
        }

        if ($this->inboxConfig->gatewayBaseUrl === '') {
            return [
                'ok'      => false,
                'skipped' => false,
                'code'    => 503,
                'reason'  => 'gateway_unconfigured',
                'message' => 'Gateway WhatsApp belum dikonfigurasi di server.',
            ];
        }

        $logModel = new TagihanPengingatLogModel();
        if ($logModel->sudahTerkirimPadaTanggal($pelangganId, $hariIni)) {
            return [
                'ok'      => false,
                'skipped' => true,
                'code'    => 409,
                'reason'  => 'already_sent_today',
                'message' => 'Pelanggan ini sudah menerima pengingat tagihan hari ini.',
            ];
        }

        // Ambil data tagihan merah TERBARU khusus pelanggan ini sesaat sebelum kirim
        $daftar = $this->daftarSiapTagih($hariIni);
        $target = null;
        foreach ($daftar['items'] as $item) {
            if ((int) $item['pelanggan_id'] === $pelangganId) {
                $target = $item;
                break;
            }
        }

        if ($target === null) {
            return [
                'ok'      => false,
                'skipped' => true,
                'code'    => 404,
                'reason'  => 'no_overdue_invoice',
                'message' => 'Tidak ada tagihan merah aktif untuk pelanggan ini (mungkin baru saja lunas).',
            ];
        }

        if (!$target['nomor_valid'] || empty($target['no_hp_canonical'])) {
            return [
                'ok'      => false,
                'skipped' => true,
                'code'    => 422,
                'reason'  => 'invalid_phone',
                'message' => 'Nomor HP pelanggan kosong atau formatnya tidak valid.',
            ];
        }

        $phoneClean = (string) $target['no_hp_canonical'];
        $chatId     = $phoneClean . '@s.whatsapp.net';

        $conversationModel = new ConversationModel();
        $resolved          = $conversationModel->resolveConversationId($chatId, 'pn', $phoneClean, null, null, true);
        $conversationId    = (int) $resolved['conversation_id'];
        $conversation      = $conversationModel->find($conversationId);

        $operationId        = 'tagihan-' . $pelangganId . '-' . $hariIni . '-' . bin2hex(random_bytes(4));
        $client             = new InboxGatewayClient($this->inboxConfig);
        $templatePembayaran = $this->ambilTemplatePembayaran();
        $gambarPath         = $templatePembayaran['gambar_path'];
        $mediaInfo          = null;

        if ($gambarPath !== null && is_readable($gambarPath)) {
            $bytes = file_get_contents($gambarPath);
            if ($bytes !== false && $bytes !== '') {
                $mimetype   = mime_content_type($gambarPath) ?: 'image/jpeg';
                $fileName   = basename($gambarPath);
                $mediaInfo  = [
                    'type'     => 'image',
                    'mimetype' => $mimetype,
                    'filename' => $fileName,
                    'size'     => strlen($bytes),
                ];
                $sendResult = $client->sendMedia(
                    InboxOutgoingRequest::media(
                        $chatId,
                        'image',
                        base64_encode($bytes),
                        $mimetype,
                        $fileName,
                        $target['pesan_teks'],
                        $operationId
                    )
                );
            } else {
                $sendResult = $client->send(InboxOutgoingRequest::teks($chatId, $target['pesan_teks'], $operationId));
            }
        } else {
            $sendResult = $client->send(InboxOutgoingRequest::teks($chatId, $target['pesan_teks'], $operationId));
        }

        $daftarInvoice = array_map(
            static fn (array $n): string => $n['kode_invoice'] !== '' ? $n['kode_invoice'] : ('#' . $n['id']),
            $target['nota']
        );

        if (!$sendResult['ok']) {
            $errMsg = (string) ($sendResult['error'] ?? 'Gagal mengirim pesan melalui Gateway.');
            $logModel->insert([
                'pelanggan_id'         => $pelangganId,
                'tanggal_kirim'        => $hariIni,
                'sukses_tanggal'       => null,
                'level'                => $target['level'],
                'penagihan_ke'         => $target['penagihan_ke'],
                'jumlah_nota'          => $target['jumlah_nota'],
                'total_sisa'           => $target['total_sisa'],
                'daftar_invoice'       => json_encode($daftarInvoice),
                'no_hp_tujuan'         => $phoneClean,
                'pesan_teks'           => $target['pesan_teks'],
                'status'               => 'gagal',
                'error_message'        => $errMsg,
                'sumber'               => $sumber,
                'triggered_by_user_id' => $triggeredByUserId,
                'conversation_id'      => $conversationId,
                'created_at'           => $nowStr,
            ]);

            return [
                'ok'      => false,
                'skipped' => false,
                'code'    => (int) ($sendResult['http_code'] ?? 502) ?: 502,
                'reason'  => 'gateway_send_failed',
                'message' => $errMsg,
            ];
        }

        // Catat pesan keluar ke aulia_inboxdb agar muncul di riwayat Inbox kasir
        $this->catatPesanKeInbox(
            $conversationId,
            $conversation ?? [],
            $target['pesan_teks'],
            $sendResult,
            $mediaInfo,
            $operationId,
            $triggeredByUserId,
            $nowStr
        );

        try {
            $logModel->insert([
                'pelanggan_id'         => $pelangganId,
                'tanggal_kirim'        => $hariIni,
                'sukses_tanggal'       => $hariIni,
                'level'                => $target['level'],
                'penagihan_ke'         => $target['penagihan_ke'],
                'jumlah_nota'          => $target['jumlah_nota'],
                'total_sisa'           => $target['total_sisa'],
                'daftar_invoice'       => json_encode($daftarInvoice),
                'no_hp_tujuan'         => $phoneClean,
                'pesan_teks'           => $target['pesan_teks'],
                'status'               => 'terkirim',
                'error_message'        => null,
                'sumber'               => $sumber,
                'triggered_by_user_id' => $triggeredByUserId,
                'conversation_id'      => $conversationId,
                'created_at'           => $nowStr,
            ]);
        } catch (\Throwable $e) {
            log_message('warning', 'TagihanPenagihanService log insert skipped/duplicate: ' . $e->getMessage());
        }

        return [
            'ok'              => true,
            'code'            => 200,
            'pelanggan_id'    => $pelangganId,
            'pelanggan_nama'  => $target['pelanggan_nama'],
            'no_hp_canonical' => $phoneClean,
            'jumlah_nota'     => $target['jumlah_nota'],
            'total_sisa'      => $target['total_sisa'],
            'penagihan_ke'    => $target['penagihan_ke'],
            'level'           => $target['level'],
            'perlu_eskalasi'  => $target['perlu_eskalasi'],
            'conversation_id' => $conversationId,
        ];
    }

    /**
     * Ambil detail barang per transaksi_id dalam 1 query.
     *
     * @param array<int, int> $transaksiIds
     * @return array<int, array<int, array{nama_produk: string, jumlah: float, subtotal: float}>>
     */
    private function ambilDetailTransaksiMap(array $transaksiIds): array
    {
        if ($transaksiIds === []) {
            return [];
        }

        $rows = db_connect()->table('detail_transaksi')
            ->select('transaksi_id, nama_produk, jumlah, subtotal')
            ->whereIn('transaksi_id', $transaksiIds)
            ->orderBy('id', 'ASC')
            ->get()
            ->getResultArray();

        $map = [];
        foreach ($rows as $row) {
            $tid = (int) $row['transaksi_id'];
            $map[$tid][] = [
                'nama_produk' => (string) ($row['nama_produk'] ?? ''),
                'jumlah'      => (float) ($row['jumlah'] ?? 0),
                'subtotal'    => (float) ($row['subtotal'] ?? 0),
            ];
        }

        return $map;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ambilBarisTagihanMerah(string $hariIni): array
    {
        $tempoHari = $this->tagihanConfig->defaultTempoHari;
        $cutoff    = date('Y-m-d', strtotime($hariIni . " -{$tempoHari} days"));

        $db = db_connect();

        return $db->table('transaksi')
            ->select(
                'transaksi.id, transaksi.pelanggan_id, transaksi.kode_invoice, transaksi.no_order, '
                . 'transaksi.tanggal, transaksi.grand_total, transaksi.total_dibayar, '
                . 'pelanggan.no_hp, ' . PelangganResolver::sqlTampil() . ' AS pelanggan_nama',
                false
            )
            ->join('pelanggan', 'pelanggan.id = transaksi.pelanggan_id', 'left')
            ->where('transaksi.status_pembayaran !=', 'lunas')
            ->whereNotIn('transaksi.status', ['batal', 'mangkrak'])
            ->where('transaksi.tanggal <', $cutoff . ' 00:00:00')
            ->orderBy('transaksi.tanggal', 'ASC')
            ->get()
            ->getResultArray();
    }

    /**
     * @param array<string, mixed> $conversation
     * @param array<string, mixed> $sendResult
     * @param array{type: string, mimetype: string, filename: string, size: int}|null $mediaInfo
     */
    private function catatPesanKeInbox(
        int $conversationId,
        array $conversation,
        string $text,
        array $sendResult,
        ?array $mediaInfo,
        string $operationId,
        ?int $userId,
        string $nowStr
    ): void {
        $db           = db_connect('inbox');
        $messageModel = new MessageModel();
        $waMessageId  = $sendResult['wa_message_id'] ?? null;

        $mediaMetadata = null;
        if ($mediaInfo !== null && !empty($sendResult['media_ref'])) {
            $mediaMetadata = json_encode([
                'media_type'       => $mediaInfo['type'],
                'direct_path'      => $sendResult['media_ref']['direct_path'] ?? null,
                'media_key_base64' => $sendResult['media_ref']['media_key_base64'] ?? null,
            ]);
        }

        $db->table('messages')->insert([
            'conversation_id'      => $conversationId,
            'wa_message_id'        => $waMessageId ?: ('local-' . bin2hex(random_bytes(8))),
            'direction'            => 'outgoing',
            'message_type'         => $mediaInfo !== null ? $mediaInfo['type'] : 'text',
            'sender_jid'           => null,
            'text'                 => $text,
            'media_path'           => null,
            'media_mime_type'      => $mediaInfo['mimetype'] ?? null,
            'media_filename'       => $mediaInfo['filename'] ?? null,
            'media_size'           => $mediaInfo['size'] ?? null,
            'media_metadata'       => $mediaMetadata,
            'message_timestamp'    => $nowStr,
            'sent_by_user_id'      => $userId,
            'send_status'          => 'sent',
            'gateway_operation_id' => $operationId,
            'is_forwarded'         => 0,
            'created_at'           => $nowStr,
        ]);

        $newMessageId      = (int) $db->insertID();
        $conversationModel = new ConversationModel();

        $extraUpdate = ['last_seen_by_assignee_at' => $nowStr];
        if ($userId !== null) {
            $extraUpdate['last_replied_by'] = $userId;
        }
        $conversationModel->updateLastMessageIfNewer($conversationId, $nowStr, 'outgoing', $extraUpdate);

        try {
            $newMessageRow = $messageModel->find($newMessageId);
            if ($newMessageRow !== null) {
                MaraWebhookDispatcher::fromConfig()->dispatchAfterInsert(
                    $newMessageRow,
                    $conversationModel->find($conversationId) ?? $conversation
                );
            }
        } catch (\Throwable $e) {
            log_message('warning', 'TagihanPenagihanService webhook dispatch warning: ' . $e->getMessage());
        }
    }

    /**
     * Ambil teks rekening dan path gambar QRIS dari `balasan_template`
     * (default id=1: `01. Qris + Rekening`).
     *
     * @return array{teks: ?string, gambar_path: ?string}
     */
    private function ambilTemplatePembayaran(): array
    {
        try {
            $model = new BalasanTemplateModel();
            $row   = $model->find($this->tagihanConfig->templatePembayaranId);
            if (!is_array($row)) {
                $row = $model->like('nama', 'Qris', 'both')->first()
                    ?? $model->like('nama', 'Rekening', 'both')->first();
            }
            if (!is_array($row)) {
                return ['teks' => null, 'gambar_path' => null];
            }

            $gambarPath = null;
            if (!empty($row['gambar_filename'])) {
                $gambarPath = (new BalasanTemplateImageService())
                    ->resolvePathUntukDitampilkan((string) $row['gambar_filename']);
            }

            return [
                'teks'        => isset($row['teks']) ? (string) $row['teks'] : null,
                'gambar_path' => $gambarPath,
            ];
        } catch (\Throwable $e) {
            log_message('warning', 'TagihanPenagihanService ambilTemplatePembayaran warning: ' . $e->getMessage());

            return ['teks' => null, 'gambar_path' => null];
        }
    }

    private function sekarangWib(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta'));
    }
}
