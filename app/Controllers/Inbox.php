<?php

namespace App\Controllers;

use App\Models\ConversationModel;
use App\Models\ConversationHandoffModel;
use App\Models\BalasanTemplateModel;
use App\Models\MessageModel;
use App\Models\MessageSendAuditModel;
use App\Models\GatewayStatusModel;
use App\Models\UserModel;
use App\Models\MaraSuggestionModel;
use App\Libraries\PhoneNumber;
use App\Libraries\InboxMediaStorage;
use App\Libraries\InboxMediaBound;
use App\Libraries\InboxMediaDownload;
use App\Libraries\InboxOutgoingRequest;
use App\Libraries\InboxRealtimeWs;
use App\Libraries\InboxGatewayClient;
use App\Libraries\MaraWebhookDispatcher;
use App\Services\InboxSlaService;
use App\Services\InboxMatchSnippetService;
use App\Services\InboxQuoteSnapshotService;
use App\Services\SenderIdentityFormatter;
use Config\Inbox as InboxConfig;

/**
 * Controller module Shared WhatsApp Inbox untuk sisi browser POS
 * (session-authenticated, dipakai kasir/admin) -- BEDA dari
 * InboxGatewayApi.php yang khusus machine-to-machine dengan Bearer
 * token.
 *
 * Phase 3: outgoing text message (kirim balasan dari POS). Phase 4
 * (UI daftar conversation, dsb) akan menambah method lain di
 * controller ini.
 */
class Inbox extends BaseController
{
    /**
     * Nilai sah parameter `status` di GET /inbox/api/conversations (CL-002).
     * 'grup' ditambahkan Tahap 1 (REQ-001/REQ-002): mengembalikan seluruh
     * percakapan jid_type='group', terlepas dari response_state/queue_status
     * lima status lama.
     */
    private const QUEUE_STATUSES = ['belum_diambil', 'open', 'menunggu', 'ditunda', 'selesai', 'grup'];

    /** Ukuran halaman GET /inbox/api/conversations (CL-010). */
    private const CONVERSATIONS_PER_PAGE = 50;

    /** Ukuran halaman GET /inbox/api/conversations/(:num)/messages (AC-1, AC-23). */
    private const MESSAGES_PER_PAGE = 200;

    /**
     * Jendela edit pesan keluar (detik) = 900 (15 menit), sama dengan batas
     * WhatsApp. Ini hanya penjaga AWAL supaya tombol disembunyikan & request
     * di luar jendela ditolak cepat; adapter/Evolution tetap penentu akhir
     * (dapat menjawab EDIT_WINDOW_EXPIRED).
     */
    private const EDIT_WINDOW_SECONDS = 900;

    /**
     * Prefix `wa_message_id` placeholder untuk baris keluar yang tidak pernah
     * menerima ID WhatsApp asli (lihat Inbox.php:3358). Baris seperti ini
     * TIDAK bisa diedit/dihapus lewat adapter karena tidak punya ID nyata.
     */
    private const WA_MESSAGE_ID_LOCAL_PREFIX = 'local-';

    /**
     * Pesan `400` generik untuk SEMUA kegagalan resolusi kutipan (SEC-001
     * review ronde-2): "sumber tidak ada" dan "sumber di percakapan lain"
     * tidak boleh bisa dibedakan oleh pemanggil yang berhak atas percakapan
     * TUJUAN, supaya endpoint kirim tidak menjadi oracle keberadaan pesan
     * lintas-percakapan. Penyebab sebenarnya tetap dicatat lewat
     * `log_message()` di `resolveKutipan()`.
     */
    private const PESAN_KUTIPAN_TIDAK_VALID = 'Pesan yang ingin dikutip tidak valid.';

    /**
     * Pesan `400` aksi Teruskan (Tahap 4, REQ-006/GUD-001). Berbeda dari
     * kutipan, tiap penyebab memakai pesan sendiri yang bisa dibaca kasir --
     * sumber Teruskan BOLEH berada di percakapan lain (itulah arti aksi ini,
     * REQ-007), jadi tidak ada oracle lintas-percakapan yang perlu disamarkan
     * seperti pada `resolveKutipan()`.
     */
    private const PESAN_TERUSKAN_TIDAK_DITEMUKAN      = 'Pesan yang ingin diteruskan tidak ditemukan.';
    private const PESAN_TERUSKAN_CATATAN_INTERNAL     = 'Catatan internal tidak bisa diteruskan.';
    private const PESAN_TERUSKAN_BELUM_TERKIRIM       = 'Pesan ini belum terkirim, jadi tidak bisa diteruskan.';
    private const PESAN_TERUSKAN_AUDIO_VIDEO          = 'Audio/video tidak dapat diteruskan.';
    private const PESAN_TERUSKAN_TIPE_TIDAK_DIDUKUNG  = 'Jenis pesan ini tidak bisa diteruskan.';
    private const PESAN_TERUSKAN_TANPA_TEKS           = 'Pesan sumber tidak punya teks untuk diteruskan.';
    private const PESAN_TERUSKAN_DAN_KUTIPAN          = 'Tidak bisa menjawab sekaligus meneruskan. Pilih salah satu aksi.';

    /**
     * Pesan `400` saat sumber LAMPIRAN dicoba diteruskan lewat jalur teks
     * `/inbox/kirim` (REQ-101/GUD-001). Cermin terbalik dari guard
     * `TIPE_TERUSKAN_LAMPIRAN` di `kirimMedia()`: penegakan server dua arah,
     * bukan hanya bergantung pada rute otomatis di UI.
     */
    private const PESAN_TERUSKAN_HARUS_MEDIA          = 'Lampiran harus diteruskan lewat jalur media.';

    /**
     * Pesan `400` saat caption (kiriman kasir ATAU turunan pesan sumber
     * Teruskan) melebihi batas protokol WhatsApp. Satu sumber kebenaran
     * supaya jalur biasa dan jalur Teruskan tidak bisa menyimpang.
     */
    private const PESAN_CAPTION_TERLALU_PANJANG       = 'Caption terlalu panjang (maksimal 1024 karakter).';

    /**
     * Pesan `400` Teruskan lampiran saat byte-nya tidak bisa diperoleh lagi
     * (CON-002 all-or-nothing): media hilang permanen, metadata rusak, atau
     * live-fetch Gateway gagal. Seluruh aksi dibatalkan -- TIDAK pernah
     * mengirim teks/caption tanpa lampiran sebagai gantinya.
     */
    private const PESAN_TERUSKAN_MEDIA_TIDAK_TERSEDIA = 'Lampiran ini sudah tidak tersedia, jadi tidak bisa diteruskan.';

    /**
     * Pesan `400` Teruskan lampiran saat live-fetch Gateway gagal SEMENTARA
     * (503/504/502) -- beda dari media yang benar-benar hilang (410), supaya
     * kasir tahu ini layak dicoba lagi, bukan kehilangan permanen.
     */
    private const PESAN_TERUSKAN_MEDIA_GAGAL_DIAMBIL = 'Gagal mengambil lampiran dari WhatsApp. Coba lagi sebentar lagi.';

    /**
     * Pesan `400` Teruskan lampiran saat byte sumber (berkas disk lokal atau
     * hasil live-fetch Gateway) melebihi batas unggahan -- beda dari kegagalan
     * mengambil lampiran, supaya kasir tahu lampirannya memang terlalu besar.
     */
    private const PESAN_TERUSKAN_MEDIA_TERLALU_BESAR = 'Lampiran terlalu besar untuk diteruskan.';

    /** `message_type` sumber yang diteruskan lewat jalur `/inbox/kirim-media`. */
    private const TIPE_TERUSKAN_LAMPIRAN = ['image', 'document', 'sticker'];

    /**
     * `message_type` yang boleh jadi sumber Teruskan (REQ-006): teks selalu,
     * gambar/dokumen/stiker HANYA kalau byte-nya masih bisa diperoleh --
     * ketersediaan file media diperiksa terpisah di jalur media (CON-002).
     * Audio/video tidak pernah masuk daftar ini.
     *
     * PRN-601: DITURUNKAN dari `TIPE_TERUSKAN_LAMPIRAN` supaya kedua daftar
     * tidak bisa menyimpang -- menambah tipe lampiran cukup di satu tempat.
     */
    private const TIPE_TERUSKAN_DIIZINKAN = ['text', ...self::TIPE_TERUSKAN_LAMPIRAN];

    /**
     * Kolom yang dicocokkan parameter `q` (REQ-013, CL-015): semua nama/nomor
     * yang bisa tampil di daftar. Dicek per kolom, tidak pernah digabung.
     */
    private const SEARCH_COLUMNS = ['contact_name', 'whatsapp_name', 'phone', 'manual_phone', 'chat_id'];

    /**
     * Grace period (detik) setelah jam shift owner berakhir -- selama
     * masih ada aktivitas owner (`last_seen_by_assignee_at`) dalam
     * rentang ini, percakapan tetap dianggap miliknya dan belum boleh
     * diambil orang lain.
     */
    private const GRACE_TAKEOVER_MENIT = 30;

    /**
     * Cache per-request hasil "apakah user X = Shift Leader saat ini".
     * `cekOwnership()`/list chat bisa memanggil helper berkali-kali
     * dalam satu request; lookup jadwal+priority tidak perlu diulang.
     * Key: user id. Value: bool.
     */
    private array $shiftLeaderCache = [];

    /**
     * GET /inbox
     *
     * UI Inbox utama (Phase 4): daftar conversation + riwayat pesan +
     * form kirim + status Gateway, dengan polling sederhana (bukan
     * WebSocket, sesuai spec). Data awal (conversation list + status
     * Gateway) dirender langsung dari server untuk first-paint cepat;
     * update berikutnya lewat AJAX ke apiConversations()/
     * apiMessages()/apiGatewayStatus() di bawah.
     */
    public function index()
    {
        $serverNow = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
        $conversationModel = new ConversationModel();
        $conversations = $this->attachResponseState($this->attachBisaDitutup($this->attachBisaDiambil($this->attachAssignedNames($conversationModel->orderBy('last_message_at', 'DESC')->findAll()))));

        $gatewayStatusModel = new GatewayStatusModel();
        $gatewayStatus = $this->buildGatewayStatusPayload($gatewayStatusModel);

        $data = [
            'title'          => 'Inbox WhatsApp | AULIA',
            'content'        => 'inbox/index',
            'conversations'  => $conversations,
            'serverTime'     => $serverNow,
            'gatewayStatus'  => $gatewayStatus,
            'currentUserId'  => (int) session()->get('id_user'),
            'currentUserRole' => (string) session()->get('role'),
            // M3 Fase 2a (TB-01/TASK-004): daftar target dialog Handoff.
            // Sumber sama dengan validasi server (UserModel::daftarKasirAktif,
            // Q6) -- server tetap 403 kalau dropdown basi (RISK-05).
            'daftarKasir'    => (new UserModel())->daftarKasirAktif(),
            // Label semua user dipakai timeline Handoff, termasuk user yang
            // sudah tidak aktif atau admin yang pernah terlibat.
            'semuaUserLabel' => (new UserModel())->labelMapAll(),
            // PRN-301: daftar tipe lampiran forwardable SATU sumber kebenaran --
            // view memakai konstanta server ini (bukan salinannya sendiri),
            // supaya rute otomatis UI dan guard server (TIPE_TERUSKAN_LAMPIRAN
            // di kirimMedia()) tidak bisa menyimpang.
            'tipeTeruskanLampiran' => self::TIPE_TERUSKAN_LAMPIRAN,
            // CLN-701 (opsi B): batas unduh/tampilan media masuk, dipakai
            // view untuk label eksplisit saat `GET /inbox/media` menjawab
            // `413` (bukan "tidak tersedia" generik).
            // A-01: nilai EFEKTIF (setelah plafon kebijakan), bukan env mentah,
            // supaya label "terlalu besar" di UI sama dengan batas yang
            // benar-benar ditegakkan jalur media.
            'maxMediaDownloadMb' => InboxMediaBound::batasEfektifMb((new InboxConfig())->maxMediaDownloadMb),
        ];

        return view('layout/minimal', $data);
    }

    /**
     * GET /inbox/api/conversations
     *
     * Daftar conversation dalam JSON, dipakai polling berkala oleh
     * halaman index() untuk memperbarui daftar (mis. ada conversation
     * baru masuk, atau last_message_at berubah).
     *
     * Spec M3 4.4: parameter divalidasi dulu (400) sebelum query;
     * filter status/q tetap filter-after-fetch atas seluruh dataset,
     * baru hasilnya dipotong 50 per halaman (CL-010) -- paging tidak
     * membatasi dataset yang dicari.
     *
     * `q` cocok bila terkandung (tanpa beda huruf besar/kecil, tanpa
     * normalisasi nomor) di minimal satu dari contact_name, whatsapp_name,
     * phone, manual_phone, chat_id (Fase 1d, REQ-013), ATAU terkandung di
     * isi pesan mana pun di seluruh riwayat (Fase 1e, REQ-014). Bila
     * conversation cuma cocok lewat isi pesan, response membawa
     * `match_snippet` (REQ-015, CL-017/CL-018).
     */
    public function apiConversations()
    {
        $status = trim((string) ($this->request->getGet('status') ?? ''));
        $q = trim((string) ($this->request->getGet('q') ?? ''));
        $pageParam = $this->request->getGet('page');
        $sinceParam = $this->request->getGet('since');

        if ($status !== '' && !in_array($status, self::QUEUE_STATUSES, true)) {
            return $this->badRequest('Parameter status tidak valid.');
        }

        if (mb_strlen($q) > 255) {
            return $this->badRequest('Kata pencarian maksimal 255 karakter.');
        }

        // Hanya digit dan tanpa nol di depan: menolak 0, negatif, desimal,
        // teks, dan string kosong (CL-012). Absen = halaman 1 (CL-011).
        if ($pageParam !== null && !(is_string($pageParam) && preg_match('/^[1-9]\d{0,8}$/', $pageParam))) {
            return $this->badRequest('Parameter page harus bilangan bulat mulai dari 1.');
        }
        $page = $pageParam === null ? 1 : (int) $pageParam;

        $sinceDt = null;
        if ($sinceParam !== null) {
            $sinceDt = $this->parseSinceTimestamp($sinceParam);
            if ($sinceDt === null) {
                return $this->badRequest('Parameter since tidak valid.');
            }
        }

        // Capture server time BEFORE querying so any write committed during or
        // after this request is guaranteed to be picked up by the next poll.
        $serverNow = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
        $conversationModel = new ConversationModel();

        if ($sinceDt !== null) {
            // 2-second overlap window avoids missing concurrent writes within the
            // same 1-second DATETIME precision; client deduplicates by id.
            $sinceCut = $sinceDt->modify('-2 seconds')->format('Y-m-d H:i:s');

            $conversations = $conversationModel
                ->groupStart()
                    ->where('updated_at >=', $sinceCut)
                    ->orWhere('last_message_at >=', $sinceCut)
                ->groupEnd()
                ->orderBy('last_message_at', 'DESC')
                ->findAll();

            $deletedRows = $conversationModel->db->table('conversations')
                ->select('id')
                ->where('deleted_at IS NOT NULL', null, false)
                ->groupStart()
                    ->where('deleted_at >=', $sinceCut)
                    ->orWhere('updated_at >=', $sinceCut)
                ->groupEnd()
                ->get()
                ->getResultArray();
            $deletedIds = array_map(static fn(array $r): int => (int) $r['id'], $deletedRows);

            $conversations = $this->enrichAndFilterConversations($conversations, $status, $q, false, 1);

            return $this->response->setJSON([
                'status'        => 'success',
                'conversations' => $conversations,
                'deleted_ids'   => $deletedIds,
                'server_time'   => $serverNow,
            ]);
        }

        $conversations = $conversationModel
            ->orderBy('last_message_at', 'DESC')
            ->findAll();

        $conversations = $this->enrichAndFilterConversations($conversations, $status, $q, true, $page);

        return $this->response->setJSON([
            'status'        => 'success',
            'conversations' => $conversations,
            'server_time'   => $serverNow,
        ]);
    }

    /**
     * Parse `since` query parameter in Asia/Jakarta timezone. Accepts strict
     * MySQL DATETIME (`Y-m-d H:i:s`) or ISO-8601; returns null for invalid values.
     */
    private function parseSinceTimestamp($raw): ?\DateTimeImmutable
    {
        if (!is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || strlen($trimmed) > 40) {
            return null;
        }

        $tz = new \DateTimeZone('Asia/Jakarta');

        $dt = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $trimmed, $tz);
        $errors = \DateTimeImmutable::getLastErrors();
        if ($dt !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
            return $dt;
        }

        if (str_contains($trimmed, 'T')) {
            foreach ([\DateTimeInterface::ATOM, 'Y-m-d\TH:i:s.uP', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s'] as $fmt) {
                $iso = \DateTimeImmutable::createFromFormat($fmt, $trimmed, $tz);
                $isoErrors = \DateTimeImmutable::getLastErrors();
                if ($iso !== false && ($isoErrors === false || ($isoErrors['warning_count'] === 0 && $isoErrors['error_count'] === 0))) {
                    return $iso->setTimezone($tz);
                }
            }
        }

        return null;
    }

    /**
     * Attach derived status/SLA/snippet fields and apply queue status + keyword
     * filters shared by paginated and changed-since conversation endpoints.
     *
     * @param array<int, array<string, mixed>> $conversations
     * @return array<int, array<string, mixed>>
     */
    private function enrichAndFilterConversations(
        array $conversations,
        string $status,
        string $q,
        bool $paginate,
        int $page
    ): array {
        $conversations = $this->attachResponseState($this->attachBisaDitutup($this->attachBisaDiambil($this->attachAssignedNames($conversations))));

        $slaService = new InboxSlaService();
        foreach ($conversations as &$conversation) {
            $conversation['sla_color'] = $slaService->hitung(
                $conversation['last_message_at'] ?? null,
                $conversation['queue_status'] ?? 'selesai'
            );
        }
        unset($conversation);

        if ($status !== '') {
            $conversations = array_values(array_filter(
                $conversations,
                static fn(array $conversation): bool => ($conversation['queue_status'] ?? null) === $status
            ));
        }

        // Fase 1e (Spec 4.4, REQ-014..REQ-016): `q` juga mencocokkan ISI
        // PESAN di seluruh riwayat, bukan cuma kolom identitas. Satu query
        // agregat di database untuk semua conversation (bukan satu query
        // per conversation) -- hasilnya dipakai dua kali: sebagai predikat
        // tambahan (OR dengan SEARCH_COLUMNS) dan sebagai sumber
        // `match_snippet`.
        $cocokPesan = [];
        $cocokIdentitas = [];

        if ($q !== '') {
            $cocokPesan = $this->cariPesanCocok($q);

            $conversations = array_values(array_filter(
                $conversations,
                static function (array $conversation) use ($q, $cocokPesan, &$cocokIdentitas): bool {
                    $id = (int) $conversation['id'];

                    foreach (self::SEARCH_COLUMNS as $column) {
                        if (mb_stripos((string) ($conversation[$column] ?? ''), $q) !== false) {
                            // Ditandai supaya `match_snippet` tetap null
                            // walau pesannya kebetulan juga memuat `q`
                            // (CL-018).
                            $cocokIdentitas[$id] = true;

                            return true;
                        }
                    }

                    return isset($cocokPesan[$id]);
                }
            ));
        }

        if ($paginate) {
            // Halaman di luar data terakhir = [] (CL-013), bukan 404/400.
            $conversations = array_slice($conversations, ($page - 1) * self::CONVERSATIONS_PER_PAGE, self::CONVERSATIONS_PER_PAGE);
        }

        // REQ-015: key ini SELALU ada di setiap conversation. null kalau
        // tidak ada `q`, dan null juga kalau conversation cocok lewat kolom
        // identitas (CL-018); objeknya cuma kalau conversation ditemukan
        // lewat isi pesan saja.
        foreach ($conversations as &$conversation) {
            $id = (int) $conversation['id'];

            $conversation['match_snippet'] = isset($cocokPesan[$id]) && !isset($cocokIdentitas[$id])
                ? $cocokPesan[$id]
                : null;
        }
        unset($conversation);

        return $conversations;
    }

    private function badRequest(string $message)
    {
        return $this->response->setStatusCode(400)->setJSON([
            'status'  => 'error',
            'message' => $message,
        ]);
    }

    /**
     * Ambil pesan COCOK TERBARU per conversation untuk keyword `q`
     * (REQ-016a, CL-017).
     *
     * Sengaja satu query agregat untuk SELURUH conversation, bukan satu
     * query per conversation: `ROW_NUMBER()` memberi peringkat di dalam
     * partisi `conversation_id` (terbaru dulu, `id` terbesar sebagai
     * tie-break) lalu cuma baris peringkat 1 yang dipakai, jadi `q` yang
     * cocok di pesan lama pun tetap terlihat walaupun conversation-nya
     * punya ratusan pesan baru.
     *
     * `%` dan `_` di `q` diperlakukan sebagai teks biasa (CL-008). Dua
     * urusan escaping di sini ditangani masing-masing TEPAT SEKALI:
     * metakarakter LIKE di-escape di baris `$pola`, sedangkan kutip string
     * SQL diserahkan sepenuhnya ke bind engine.
     *
     * JANGAN memakai `escapeLikeString()` untuk nilai ini. Fungsi itu
     * sudah meng-escape string SQL sekali, lalu bind engine meng-escape
     * hasilnya sekali lagi di `Query::matchSimpleBinds()`, sehingga keyword
     * yang memuat tanda petik atau backslash berubah menjadi pola yang
     * menuntut backslash literal di dalam `messages.text` -- tidak ada
     * pesan nyata yang seperti itu, jadi hasilnya selalu kosong tanpa error.
     *
     * `strtr()` dengan map adalah satu kali jalan dan tidak memindai ulang
     * hasilnya sendiri, jadi `!` -> `!!` tidak berlanjut menjadi `!!!!`.
     * Tiga `str_replace()` berurutan justru salah karena alasan itu.
     * `ESCAPE '!'` di SQL yang membuat `!%`, `!_`, dan `!!` jadi literal.
     *
     * `LIKE '%...%'` memang tidak memakai index -- itu batas yang sudah
     * disepakati di spec (tanpa FULLTEXT/index baru).
     *
     * @return array<int, array{text: string, is_internal: bool, message_timestamp: string|null}>
     *         Dipetakan per `conversation_id`; conversation tanpa pesan
     *         cocok tidak ada di array ini.
     */
    private function cariPesanCocok(string $q): array
    {
        $db = db_connect('inbox');

        // Escape metakarakter LIKE di sini; kutip string SQL dikerjakan
        // tepat sekali oleh bind engine. Lihat docblock: memakai
        // `escapeLikeString()` pada nilai ini akan meng-escape dua kali.
        $pola = '%' . strtr($q, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';

        $rows = $db->query(
            'SELECT `conversation_id`, `text`, `is_internal`, `message_timestamp` FROM ('
            . 'SELECT `conversation_id`, `text`, `is_internal`, `message_timestamp`, '
            . 'ROW_NUMBER() OVER (PARTITION BY `conversation_id` ORDER BY `message_timestamp` DESC, `id` DESC) AS `peringkat` '
            . 'FROM `messages` '
            . 'WHERE `deleted_at` IS NULL AND `text` IS NOT NULL AND `text` <> \'\' '
            . 'AND `text` LIKE ? ESCAPE \'!\''
            . ') AS `pesan_cocok` WHERE `peringkat` = 1',
            [$pola]
        )->getResultArray();

        $snippetService = new InboxMatchSnippetService();
        $hasil = [];

        foreach ($rows as $row) {
            $snippet = $snippetService->potong($row['text'] ?? null, $q);

            // `potong()` cuma null untuk teks kosong/berisi spasi, dan teks
            // seperti itu tidak mungkin memuat `q` -- guard ini murni
            // menjaga bentuk payload tetap sesuai CL-018.
            if ($snippet === null) {
                continue;
            }

            $hasil[(int) $row['conversation_id']] = [
                'text' => $snippet,
                'is_internal' => (bool) $row['is_internal'],
                'message_timestamp' => $row['message_timestamp'],
            ];
        }

        return $hasil;
    }

    /**
     * GET /inbox/api/conversations/(:num)/messages
     *
     * Riwayat pesan 1 conversation dalam JSON, dipakai polling
     * berkala saat kasir sedang membuka satu conversation, supaya
     * pesan masuk baru muncul tanpa refresh manual penuh (sesuai
     * spec bagian REALTIME).
     */
    public function apiMessages($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        // `before_id` opsional (AC-23): kursor pagination ke riwayat yang
        // lebih lama. Divalidasi di batas kepercayaan: hanya bilangan bulat
        // positif; selain itu 400 (AC-25).
        $beforeIdRaw = $this->request->getGet('before_id');
        $beforeId    = null;

        if ($beforeIdRaw !== null && $beforeIdRaw !== '') {
            if (!is_string($beforeIdRaw) || !ctype_digit($beforeIdRaw) || (int) $beforeIdRaw < 1) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'message' => 'before_id harus bilangan bulat positif.',
                ]);
            }

            $beforeId = (int) $beforeIdRaw;
        }

        $messageModel = new MessageModel();
        $page         = $messageModel->getPageByConversation($conversationId, self::MESSAGES_PER_PAGE, $beforeId);

        if ($page === null) {
            // Pesan tidak ada ATAU milik percakapan lain: satu jawaban yang
            // sama supaya endpoint tidak menjadi oracle keberadaan pesan
            // lintas-percakapan (AC-25).
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Pesan acuan tidak ditemukan.',
            ]);
        }

        // Grup Tahap 2 / TASK-007 (REQ-008): jid_type percakapan diteruskan
        // supaya pesan grup masuk diberi label identitas pengirim.
        $messages = $this->attachSenderNames($page['messages'], $conversation['jid_type']);

        // Task 2026-10-07: dibaca SEKALI per request, bukan per pesan.
        $pesanDihapusLocked = (new InboxConfig())->deletedMessageLocked;

        foreach ($messages as &$message) {
            $message['is_internal'] = (bool) ($message['is_internal'] ?? false);
            // CLN-402: penanda Teruskan ikut dinormalkan ke bool, supaya view
            // tidak perlu menebak true/1/"1" (pola yang sama dengan is_internal).
            $message['is_forwarded'] = (bool) ($message['is_forwarded'] ?? false);
            // TODO-F7: penanda lifecycle (pesan diedit/dihapus pelanggan) --
            // dinormalkan ke bool; sumbernya kolom DATETIME nullable.
            $message['is_edited']               = ! empty($message['edited_at']);
            $message['is_edited_text_resolved'] = ! empty($message['edited_text_resolved_at']);
            $message['is_revoked']               = ! empty($message['revoked_at']);
            // Task 2026-10-07: toggle admin (inbox.deletedMessageLocked) --
            // strip isi asli pesan terhapus dari RESPONS (bukan cuma UI).
            $this->terapkanKebijakanPesanDihapus($message, $pesanDihapusLocked);
        }
        unset($message);

        // Timeline bersifat additive: kontrak lama `messages` tetap message-only.
        // Handoff hanya diproyeksikan ke `timeline`, tanpa row baru di messages.
        $handoffs = (new ConversationHandoffModel())->forConversation($conversationId, 50);
        $timeline = array_map(
            static fn(array $message): array => array_merge(
                [
                    'item_type'    => 'message',
                    'timeline_key' => 'message:' . (int) $message['id'],
                ],
                $message
            ),
            $messages
        );

        foreach ($handoffs as $handoff) {
            $timeline[] = array_merge(
                [
                    'item_type'          => 'handoff',
                    'timeline_key'       => 'handoff:' . (int) $handoff['id'],
                    'message_timestamp' => $handoff['created_at'],
                ],
                $handoff
            );
        }

        usort($timeline, static function (array $a, array $b): int {
            $timeCompare = strcmp((string) $a['message_timestamp'], (string) $b['message_timestamp']);
            if ($timeCompare !== 0) return $timeCompare;

            $typeCompare = (($a['item_type'] === 'handoff') ? 1 : 0)
                <=> (($b['item_type'] === 'handoff') ? 1 : 0);
            if ($typeCompare !== 0) return $typeCompare;

            $idA = (int) ($a['id'] ?? $a['handoff_id'] ?? 0);
            $idB = (int) ($b['id'] ?? $b['handoff_id'] ?? 0);
            return $idA <=> $idB;
        });

        return $this->response->setJSON([
            'status'       => 'success',
            'conversation' => $this->attachResponseState($this->attachBisaDitutup($this->attachBisaDiambil($this->attachAssignedNames([$conversation]))))[0],
            'messages'     => $messages,
            'timeline'     => $timeline,
            'has_more'     => $page['has_more'],
        ]);
    }

    /**
     * GET /inbox/api/conversations/(:num)/suggestions
     *
     * Saran M.A.R.A yang masih layak ditampilkan kasir untuk satu
     * percakapan: status='active' dan belum lewat expires_at (requirements
     * AC-8/AC-9). Saran 'superseded'/'expired' TIDAK dikembalikan.
     *
     * Fail-safe: kalau tabel `mara_suggestions` belum dimigrasi (mis. deploy
     * kode sebelum menjalankan migrasi produksi via /migrasi-manual),
     * endpoint mengembalikan daftar KOSONG, bukan error 500 -- supaya
     * halaman Inbox kasir tidak rusak.
     *
     * Teks saran diperlakukan TIDAK DIPERCAYA; escaping dilakukan di sisi
     * klien (escapeHtmlInbox) saat render (AC-15).
     */
    public function apiSuggestions($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        if ($conversationModel->find($conversationId) === null) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        try {
            $suggestions = (new MaraSuggestionModel())->activeForConversation($conversationId);
        } catch (\Throwable $e) {
            log_message('error', 'Inbox::apiSuggestions() gagal membaca mara_suggestions conversation_id=' . $conversationId . ': ' . $e->getMessage());

            $suggestions = [];
        }

        // `items` disimpan sebagai JSON string; decode jadi array supaya kasir
        // bisa merender tiap langkah. NULL tetap NULL (bukan array kosong).
        foreach ($suggestions as &$suggestion) {
            $suggestion['conversation_id'] = (int) $suggestion['conversation_id'];
            $suggestion['items'] = (!empty($suggestion['items']))
                ? json_decode((string) $suggestion['items'], true)
                : null;

            // Baris produk dari M.A.R.A (hanya id + jumlah). Kasir tidak
            // membacanya langsung; dipakai untuk menandai tombol "Buka di Kasir".
            $suggestion['cart_items'] = (!empty($suggestion['cart_items']))
                ? json_decode((string) $suggestion['cart_items'], true)
                : null;
            $suggestion['ada_keranjang'] = is_array($suggestion['cart_items']) && $suggestion['cart_items'] !== [];
        }
        unset($suggestion);

        return $this->response->setJSON([
            'status'      => 'success',
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * GET /inbox/api/conversations/(:num)/tunggakan
     *
     * Cek (baca saja) apakah nomor pelanggan di percakapan ini punya
     * transaksi belum lunas atau mangkrak. Dipanggil sekali tiap kasir
     * membuka percakapan. Grup dan percakapan tanpa nomor terverifikasi
     * mengembalikan hasil kosong (bukan error). Kegagalan baca data
     * kasir juga dibalas kosong supaya inbox tidak terganggu.
     */
    public function apiTunggakan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversation = (new ConversationModel())->find($conversationId);
        if ($conversation === null) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $kosong = [
            'status'     => 'success',
            'ada'        => false,
            'jumlah'     => 0,
            'total_sisa' => 0,
            'transaksi'  => [],
        ];

        if (($conversation['jid_type'] ?? null) === 'group') {
            return $this->response->setJSON($kosong);
        }

        try {
            $pelangganModel = new \App\Models\PelangganModel();
            $ids            = [];

            // Tautan eksplisit (kasir pernah "Buat Pesanan"). Id menggantung
            // (pelanggan sudah dihapus) diabaikan.
            if (!empty($conversation['pelanggan_id'])) {
                $tertaut = $pelangganModel->find((int) $conversation['pelanggan_id']);
                if ($tertaut) {
                    $ids[] = (int) $tertaut['id'];
                }
            }

            $nomor = $this->nomorTerverifikasiPercakapan($conversation);
            if ($nomor !== null) {
                foreach ($pelangganModel->findAllByNomor($nomor) as $p) {
                    $ids[] = (int) $p['id'];
                }
            }

            $transaksi = (new \App\Models\TransaksiModel())->tunggakanPelanggan($ids);
        } catch (\Throwable $e) {
            log_message('error', 'Inbox::apiTunggakan() gagal conversation_id=' . $conversationId . ': ' . $e->getMessage());

            return $this->response->setJSON($kosong);
        }

        return $this->response->setJSON([
            'status'     => 'success',
            'ada'        => $transaksi !== [],
            'jumlah'     => count($transaksi),
            'total_sisa' => array_sum(array_column($transaksi, 'sisa')),
            'transaksi'  => $transaksi,
        ]);
    }

    /**
     * POST /inbox/api/conversations/(:num)/generate-saran
     *
     * Kasir menekan "Minta Saran AI": AiSuggestionService memanggil 9router,
     * hasilnya disimpan ke mara_suggestions dengan pola lock+supersede+insert
     * yang sama seperti MaraController::suggestions(). Grup diblok (403).
     * Desain: docs/design/2026-10-18-ai-saran-on-demand.md
     */
    public function generateSaran($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversation = (new ConversationModel())->find($conversationId);
        if ($conversation === null) {
            return $this->response->setStatusCode(404)->setJSON([
                'status' => 'error', 'message' => 'Conversation tidak ditemukan.', 'csrf' => csrf_hash(),
            ]);
        }
        if (($conversation['jid_type'] ?? null) === 'group') {
            return $this->response->setStatusCode(403)->setJSON([
                'status' => 'error', 'message' => 'Saran AI tidak tersedia untuk grup.', 'csrf' => csrf_hash(),
            ]);
        }

        // Cache cerdas (hemat token): bila sudah ada analisa aktif dan belum ada pesan baru,
        // gunakan kembali analisa tersimpan tanpa memanggil AI (0 token).
        $model = new MaraSuggestionModel();
        $aktif = $model->activeForConversation($conversationId);
        if ($aktif !== []) {
            $analisaTerbaru = $aktif[0];
            $waktuAnalisa   = $analisaTerbaru['created_at'] ?? '1970-01-01 00:00:00';
            $waktuPesan     = $conversation['last_message_at'] ?? '1970-01-01 00:00:00';

            if (strtotime($waktuPesan) <= strtotime($waktuAnalisa)) {
                return $this->response->setStatusCode(200)->setJSON([
                    'status'      => 'success',
                    'suggestions' => $aktif,
                    'message'     => 'Menampilkan analisis tersimpan (belum ada pesan baru).',
                    'csrf'        => csrf_hash(),
                ]);
            }
        }

        try {
            $baris = (new \App\Libraries\AiSuggestionService())->minta($conversationId);
        } catch (\RuntimeException $e) {
            return $this->response->setStatusCode(502)->setJSON([
                'status' => 'error', 'message' => $e->getMessage(), 'csrf' => csrf_hash(),
            ]);
        }

        if ($baris === []) {
            return $this->response->setStatusCode(200)->setJSON([
                'status' => 'success', 'suggestions' => [], 'message' => 'AI tidak punya saran untuk percakapan ini.',
                'csrf' => csrf_hash(),
            ]);
        }

        $model = new MaraSuggestionModel();
        $db    = $model->db;
        $now   = MaraSuggestionModel::nowWib();
        $exp   = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->modify('+30 minutes')->format('Y-m-d H:i:s');

        $db->transBegin();
        try {
            $model->lockConversation($conversationId);
            // Saran segar menggantikan SEMUA saran aktif (termasuk daftar-periksa/peringatan lama dari M.A.R.A).
            foreach (['balasan', 'daftar-periksa', 'peringatan'] as $tipe) {
                $model->supersedeSameType($conversationId, $tipe, $now);
            }
            foreach ($baris as $r) {
                $row = [
                    'conversation_id' => $conversationId,
                    'type'            => $r['type'],
                    'priority'        => $r['priority'],
                    'text'            => $r['text'],
                    'items'           => $r['items'] === null ? null : json_encode($r['items'], JSON_UNESCAPED_UNICODE),
                    'reason'          => $r['reason'],
                    'status'          => 'active',
                    'expires_at'      => $exp,
                    'created_at'      => $now,
                    'updated_at'      => $now,
                ];
                // Kolom action/cart_items hanya ditulis bila ada (pola MaraController::suggestions).
                if (($r['action'] ?? null) !== null) {
                    $row['action']     = $r['action'];
                    $row['cart_items'] = json_encode($r['cart_items'], JSON_UNESCAPED_UNICODE);
                }
                $model->insert($row);
            }
            if ($db->transStatus() === false) {
                throw new \RuntimeException('transaksi gagal');
            }
            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();
            log_message('error', 'Inbox::generateSaran() gagal conversation_id=' . $conversationId . ': ' . $e->getMessage());

            return $this->response->setStatusCode(500)->setJSON([
                'status' => 'error', 'message' => 'Gagal menyimpan saran.', 'csrf' => csrf_hash(),
            ]);
        }

        return $this->response->setJSON(['status' => 'success', 'csrf' => csrf_hash()]);
    }

    /**
     * GET /inbox/api/perlu-dibalas-count
     *
     * Hitung ringan jumlah conversation 'perlu_dibalas', dipakai badge
     * sidebar lintas halaman (bukan cuma /inbox). Reuse
     * attachResponseState() supaya tidak ada logic kedua (WHERE SQL
     * terpisah) yang bisa drift dari yang dipakai index()/apiConversations().
     */
    public function apiPerluDibalasCount()
    {
        $conversationModel = new ConversationModel();
        $conversations = $conversationModel
            ->select('status, last_message_direction, last_message_at, last_seen_by_assignee_at, snoozed_until, jid_type')
            ->where('status', 'open')
            ->findAll();

        $conversations = $this->attachResponseState($conversations);
        // REQ-004 -- percakapan grup dikecualikan dari badge perlu_dibalas,
        // terlepas dari response_state hasil hitungnya (grup punya tab
        // sendiri, tidak ikut antrean kerja kasir).
        $count = count(array_filter(
            $conversations,
            fn($c) => $c['response_state'] === 'perlu_dibalas' && ($c['jid_type'] ?? null) !== 'group'
        ));

        return $this->response->setJSON(['status' => 'success', 'count' => $count]);
    }

    /**
     * GET /inbox/api/notifikasi-ringkas
     *
     * Daftar ringan conversation 'perlu_dibalas' yang RELEVAN untuk user
     * yang sedang login, dipakai poller lintas halaman di `main.php`
     * (judul tab, favicon, suara, toast) -- beda dari
     * apiPerluDibalasCount() di atas, yang mengembalikan total TIM
     * (semua perlu_dibalas) dan tidak boleh diubah semantiknya karena
     * sudah dipakai badge sidebar yang ada.
     *
     * Filter kepemilikan di SINI (server-side), bukan di klien --
     * konsisten dengan cekOwnership(): admin melihat semuanya (boleh
     * membalas percakapan siapa pun), user lain hanya melihat percakapan
     * yang belum diambil siapa pun ATAU sudah diambil oleh dirinya
     * sendiri. Grup dikecualikan (REQ-004, sama seperti badge sidebar).
     */
    public function apiNotifikasiRingkas()
    {
        $userId = (int) session()->get('id_user');
        $role   = (string) session()->get('role');

        $conversationModel = new ConversationModel();
        $conversations = $conversationModel
            ->select('id, assigned_to, contact_name, whatsapp_name, group_name, phone, manual_phone, chat_id, jid_type, last_message_at, last_message_direction, last_seen_by_assignee_at, snoozed_until, status')
            ->where('status', 'open')
            ->findAll();

        $conversations = $this->attachResponseState($conversations);

        $items = [];
        foreach ($conversations as $c) {
            if (($c['jid_type'] ?? null) === 'group' || $c['response_state'] !== 'perlu_dibalas') {
                continue;
            }

            $assignedTo = $c['assigned_to'] ? (int) $c['assigned_to'] : null;
            $relevan = $role === 'admin' || $assignedTo === null || $assignedTo === $userId;

            if (!$relevan) {
                continue;
            }

            $items[] = [
                'id'              => (int) $c['id'],
                'label'           => $c['contact_name'] ?: $c['whatsapp_name'] ?: $c['manual_phone'] ?: $c['phone'] ?: $c['chat_id'],
                'last_message_at' => $c['last_message_at'],
                'assigned_to'     => $assignedTo,
            ];
        }

        return $this->response->setJSON(['status' => 'success', 'items' => $items]);
    }

    /**
     * GET /inbox/api/realtime-ticket
     *
     * Short-lived browser ticket untuk membuka WebSocket ke WA-Gateway.
     * Gateway token TIDAK pernah dikirim ke browser; ticket ditandatangani
     * dengan shared gatewayToken dan hanya berlaku 60 detik.
     */
    public function apiRealtimeTicket()
    {
        $config = new InboxConfig();
        $userId = (int) session()->get('id_user');

        if ($userId < 1 || $config->gatewayToken === '' || $config->gatewayBaseUrl === '') {
            return $this->response->setStatusCode(503)->setJSON([
                'status'  => 'error',
                'message' => 'Realtime Gateway belum dikonfigurasi.',
            ]);
        }

        $payload = rtrim(strtr(base64_encode(json_encode([
            'sub' => $userId,
            'exp' => time() + 60,
        ], JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');

        $signature = hash_hmac('sha256', $payload, $config->gatewayToken);
        // Halaman HTTPS memakai jalur same-origin `/realtime-ws` (di-proxy
        // Apache ke gateway) karena ws:// langsung diblokir browser sebagai
        // mixed content; halaman HTTP tetap langsung ke gateway.
        $request = service('request');
        $wsUrl = InboxRealtimeWs::url(
            $request->isSecure(),
            $request->getHeaderLine('Host'),
            $config->gatewayBaseUrl
        );

        return $this->response->setJSON([
            'status'    => 'success',
            'ticket'    => $payload . '.' . $signature,
            'expires_in' => 60,
            'ws_url'    => $wsUrl,
        ]);
    }

    /**
     * GET /inbox/api/gateway-status
     *
     * Status Gateway dalam JSON, dipakai polling berkala untuk badge
     * status (Terhubung/Menghubungkan/Terputus) di header halaman
     * Inbox.
     */
    public function apiGatewayStatus()
    {
        $gatewayStatusModel = new GatewayStatusModel();

        return $this->response->setJSON([
            'status'  => 'success',
            'gateway' => $this->buildGatewayStatusPayload($gatewayStatusModel),
        ]);
    }

    /**
     * GET /inbox/media/(:num)
     *
     * Streaming file gambar/dokumen ON-DEMAND ke browser kasir.
     *
     * PENTING (sesuai keputusan desain): file media TIDAK PERNAH
     * disimpan permanen di server AuliaPos -- yang tersimpan di
     * `messages.media_metadata` cuma REFERENSI (direct_path +
     * media_key). Method ini minta Gateway mengambil & mendekripsi
     * file itu dari server WhatsApp SAAT INI JUGA, lalu langsung
     * di-stream ke browser tanpa disimpan ke disk di CI4 juga.
     *
     * Konsekuensinya: kalau media sudah "basi"/kadaluarsa di server
     * WhatsApp (bisa terjadi untuk pesan yang cukup lama), method ini
     * akan gagal dengan pesan jelas -- itu keterbatasan yang disadari
     * sejak awal, bukan bug.
     */
    public function media($messageId = null)
    {
        $messageId = (int) $messageId;

        $messageModel = new MessageModel();
        $message = $messageModel->find($messageId);

        if (!$message) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Pesan tidak ditemukan.',
            ]);
        }

        // C-1: pemuatan percakapan DIPERTAHANKAN -- bukan sisa kode mati --
        // karena inilah yang menghasilkan 404 saat percakapan pemilik pesan
        // tidak ada (AC-007). Hanya blok cekOwnership() di bawahnya yang
        // dihapus.
        $conversation = (new ConversationModel())->find((int) $message['conversation_id']);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Pesan tidak ditemukan.',
            ]);
        }

        // REQ-002: baca terbuka -- TIDAK ada cekOwnership() di sini.
        // Semua staff yang sudah login (filter auth) boleh membaca media
        // percakapan mana pun; kepemilikan hanya membatasi operasi tulis.

        if (!in_array($message['message_type'], ['image', 'document', 'sticker'], true) || empty($message['media_metadata'])) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Pesan ini bukan gambar/dokumen/sticker, atau referensi media-nya tidak ada.',
            ]);
        }

        // 'private'/'immutable' HARUS jadi elemen array tanpa key (bukan
        // 'private' => true) -- Header::getValueLine() cuma menghasilkan
        // "key=value" untuk elemen ber-key string, elemen tanpa key
        // (numeric-indexed) ditulis apa adanya tanpa "=".
        $etag = '"inbox-media-' . $messageId . '"';
        $cacheOptions = ['private', 'immutable', 'max-age' => 604800, 'etag' => $etag];

        // Tahap C: cek disk lokal/HDD eksternal dulu SEBELUM live-fetch
        // ke Gateway (lihat InboxGatewayApi::messages(), yang prefetch
        // media ini saat pesan masuk). ETag tetap dicek dulu di sini
        // juga -- kalau match, 304 seperti biasa tanpa perlu baca file
        // dari disk sama sekali.
        if (!empty($message['media_local_filename'])) {
            $storage = new InboxMediaStorage((new InboxConfig())->mediaStoragePath);
            $binary = $storage->read($message['media_local_filename']);

            if ($binary !== null) {
                if ($this->request->getHeaderLine('If-None-Match') === $etag) {
                    return $this->terapkanCacheMedia($this->response->setStatusCode(304), $cacheOptions);
                }

                return $this->terapkanCacheMedia(
                    $this->response
                        ->setStatusCode(200)
                        ->setContentType($message['media_mime_type'] ?: 'application/octet-stream')
                        ->setHeader('Content-Disposition', $this->headerUnduhMedia($message, $messageId))
                        ->setHeader('X-Content-Type-Options', 'nosniff')
                        ->setBody($binary),
                    $cacheOptions
                );
            }
            // $binary === null: file HARUSNYA ada (filename tercatat)
            // tapi tidak terbaca -- HDD eksternal sedang tercabut.
            // JANGAN error, lanjut ke blok fallback live-fetch di bawah
            // seperti biasa.
        }

        if (empty($message['media_local_filename']) && !empty($message['media_confirmed_gone_at'])) {
            // Tahap E -- sudah pernah dipastikan gagal PERMANEN (410 dari
            // WhatsApp) -- jangan hubungi Gateway lagi sama sekali, balas
            // cepat. Beda dari media_download_attempted_at (Tahap C) yang
            // bisa gagal sementara dan masih layak dicoba ulang -- kolom
            // ini SENGAJA hanya diisi untuk 410 yang pasti final.
            return $this->response->setStatusCode(410)->setJSON([
                'status'  => 'error',
                'message' => 'Media sudah tidak tersedia (kedaluwarsa).',
            ]);
        }

        // Media per message_id TIDAK PERNAH berubah setelah pesan
        // tersimpan (tidak ada jalur kode yang UPDATE media_metadata) --
        // aman di-cache lama oleh browser via ETag berbasis ID saja.
        // Kalau browser masih menyimpan ETag ini (baik dari cache aktif
        // maupun revalidation setelah cache kedaluwarsa), balas 304
        // SEBELUM memanggil Gateway sama sekali -- mencegah polling
        // Inbox (setiap 4 detik, me-render ulang SELURUH thread) memicu
        // Gateway download+decrypt ulang media yang sudah pernah diambil.
        if ($this->request->getHeaderLine('If-None-Match') === $etag) {
            return $this->terapkanCacheMedia($this->response->setStatusCode(304), $cacheOptions);
        }

        $mediaRef = json_decode($message['media_metadata'], true);

        if (!is_array($mediaRef) || empty($mediaRef['direct_path']) || empty($mediaRef['media_key_base64'])) {
            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 'error',
                'message' => 'Referensi media rusak/tidak lengkap.',
            ]);
        }

        $config = new InboxConfig();

        if ($config->gatewayBaseUrl === '') {
            return $this->response->setStatusCode(503)->setJSON([
                'status'  => 'error',
                'message' => 'Gateway belum dikonfigurasi di server.',
            ]);
        }

        $result = $this->callGatewayMediaDownload($config, $mediaRef, $message['media_mime_type']);

        if (!$result['ok']) {
            // 410 Gone paling umum: media sudah kadaluarsa di server
            // WhatsApp. Dikembalikan sebagai JSON (bukan gambar rusak)
            // supaya UI bisa menampilkan pesan yang jelas, bukan ikon
            // "broken image" generik browser.
            //
            // Tahap E -- 410 SPESIFIK dicatat sebagai final (beda dari
            // timeout/502/dst yang tetap boleh dicoba lagi nanti) supaya
            // request berikutnya ke pesan ini short-circuit di blok
            // media_confirmed_gone_at di atas, tidak menghubungi Gateway
            // lagi sama sekali.
            if ((int) $result['status'] === 410) {
                $messageModel->update($messageId, [
                    'media_confirmed_gone_at' => date('Y-m-d H:i:s'),
                ]);
            }

            return $this->response->setStatusCode($result['status'] ?: 502)->setJSON([
                'status'  => 'error',
                'message' => $result['error'],
            ]);
        }

        return $this->terapkanCacheMedia(
            $this->response
                ->setStatusCode(200)
                ->setContentType($message['media_mime_type'] ?: 'application/octet-stream')
                ->setHeader('Content-Disposition', $this->headerUnduhMedia($message, $messageId))
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setBody($result['binary']),
            $cacheOptions
        );
    }

    /**
     * Terapkan header cache immutable untuk respons media Inbox.
     *
     * PHP session_start() otomatis menyisipkan `Pragma: no-cache` dan
     * `Expires: Thu, 19 Nov 1981 08:52:00 GMT` sehingga browser tetap
     * memvalidasi ulang (304) walau sudah diberi `Cache-Control: immutable`.
     *
     * @param \CodeIgniter\HTTP\ResponseInterface $response
     * @param array<int|string, mixed>            $cacheOptions
     *
     * @return \CodeIgniter\HTTP\ResponseInterface
     */
    private function terapkanCacheMedia($response, array $cacheOptions)
    {
        if (!headers_sent()) {
            header_remove('Pragma');
            header_remove('Expires');
        }

        $maxAge = isset($cacheOptions['max-age']) ? (int) $cacheOptions['max-age'] : 604800;

        return $response
            ->setCache($cacheOptions)
            ->removeHeader('Pragma')
            ->setHeader('Expires', gmdate('D, d M Y H:i:s', time() + $maxAge) . ' GMT');
    }

    /**
     * Header Content-Disposition untuk media(). `?unduh=1` memaksa
     * attachment (tombol Unduh di UI); tanpa itu, hanya gambar non-SVG yang
     * inline (dipakai <img>). Lihat InboxMediaDownload.
     *
     * @param array<string, mixed> $message
     */
    private function headerUnduhMedia(array $message, int $messageId): string
    {
        $mime = $message['media_mime_type'] ?: null;

        return InboxMediaDownload::contentDisposition(
            InboxMediaDownload::disposition($mime, (string) $message['message_type'], $this->request->getGet('unduh') === '1'),
            InboxMediaDownload::filename($message['media_filename'] ?: null, $mime, $messageId)
        );
    }

    /** @return array{ok: bool, binary?: string, status?: int, error?: string} */
    protected function callGatewayMediaDownload(InboxConfig $config, array $mediaRef, ?string $mimetype, int $timeoutSeconds = 30, ?int $maxBytes = null): array
    {
        return $this->gatewayClient($config)->mediaDownload($mediaRef, $mimetype, $timeoutSeconds, $maxBytes);
    }

    /**
     * Susun payload status Gateway yang siap ditampilkan UI --
     * termasuk "effective_status": kalau baris DB bilang 'connected'
     * tapi heartbeat sudah basi (lihat
     * GatewayStatusModel::isUsable()), effective_status diturunkan
     * jadi 'disconnected' supaya UI tidak menampilkan status
     * "Terhubung" yang menyesatkan.
     *
     * Pencegahan insiden 2026-09-29: 'usable'/'effective_status' di atas
     * HANYA mendeteksi Gateway proses mati/socket tertutup -- TIDAK
     * mendeteksi kasus sesi "connected" tapi diam-diam gagal memproses
     * SEMUA pesan (Signal Protocol session corrupt/desync). Untuk kasus
     * itu, Gateway melapor `session_health: 'degraded'` lewat heartbeat
     * (lihat WA-Gateway src/whatsapp/connectionManager.js
     * _recordDecryptFailure()); effective_status diturunkan jadi
     * 'degraded' (BUKAN 'disconnected' -- socket-nya memang masih hidup,
     * beda kondisi, beda tindakan yang perlu operator lakukan: Logout +
     * scan QR ulang, bukan sekadar tunggu reconnect).
     */
    private function buildGatewayStatusPayload(GatewayStatusModel $model): array
    {
        $status = $model->getStatus();
        $usable = $model->isUsable();

        $rawStatus = $status['status'] ?? 'disconnected';
        $sessionHealth = $status['session_health'] ?? 'ok';

        if ($rawStatus === 'connected' && !$usable) {
            $effectiveStatus = 'disconnected';
        } elseif ($rawStatus === 'connected' && $sessionHealth === 'degraded') {
            $effectiveStatus = 'degraded';
        } else {
            $effectiveStatus = $rawStatus;
        }

        return [
            'raw_status'        => $rawStatus,
            'session_health'    => $sessionHealth,
            'effective_status'  => $effectiveStatus,
            'phone'             => $status['phone'] ?? null,
            'last_heartbeat_at' => $status['last_heartbeat_at'] ?? null,
            'usable'            => $usable,
        ];
    }

    /**
     * Lengkapi setiap message dengan 'sender_name' (nama/username
     * dari aulia_kasirdb.users, koneksi DEFAULT -- bukan koneksi
     * inbox). Ini contoh nyata pola "logical reference" yang
     * didokumentasikan di ConversationModel/MessageModel: gabungkan
     * di PHP, bukan lewat JOIN SQL (tidak mungkin, beda database).
     *
     * `$conversationJidType` (Grup Tahap 2 / TASK-007, REQ-008): kalau
     * 'group', pesan MASUK dengan `sender_jid` terisi diberi label
     * identitas pengirim (nomor telepon / 'LID' / 'Pengirim'), bukan
     * nama staff. JID grup (`@g.us`, warisan Gateway lama) tidak
     * menghasilkan label -- `SenderIdentityFormatter` mengembalikan
     * `null` (REQ-011/AC-012). Pemanggil lama cukup mengabaikan parameter
     * ini (default null = perilaku persis seperti sebelumnya).
     */
    private function attachSenderNames(array $messages, ?string $conversationJidType = null): array
    {
        $userIds = array_values(array_unique(array_filter(array_column($messages, 'sent_by_user_id'))));

        $namesByUserId = [];
        if ($userIds) {
            $users = (new UserModel())->whereIn('id', $userIds)->findAll();
            foreach ($users as $user) {
                $namesByUserId[$user['id']] = $user['inisial'] ?: $user['username'];
            }
        }

        $identitasFormatter = new SenderIdentityFormatter();

        foreach ($messages as &$message) {
            if ($message['sent_by_user_id']) {
                $message['sender_name'] = $namesByUserId[$message['sent_by_user_id']] ?? ('User #' . $message['sent_by_user_id']);
            } elseif ($message['direction'] === 'outgoing') {
                // Balasan outgoing tanpa sent_by_user_id berarti dikirim
                // LANGSUNG dari WA Web/HP (di luar POS) -- Gateway tidak
                // tahu staff mana yang mengirim. Diberi label jelas supaya
                // kasir lain yang lihat Inbox tidak mengira ini dikirim
                // dari POS oleh seseorang yang tidak disebutkan namanya.
                $message['sender_name'] = 'Staff (WA Web/HP)';
            } elseif ($conversationJidType === 'group' && !empty($message['sender_jid'])) {
                // Grup Tahap 2 / TASK-007 (REQ-008): pesan grup MASUK diberi
                // label identitas pengirim dari messages.sender_jid. `sender_jid`
                // NULL pada pesan lama -> tanpa label (CON-003); cabang ini
                // hanya terpicu kalau sender_jid terisi.
                // JID grup `@g.us` (warisan Gateway lama) juga berakhir tanpa
                // label: formatter mengembalikan null (REQ-011/AC-012).
                // Aturan label tinggal di SenderIdentityFormatter (ARCH-01)
                // supaya dapat dipakai ulang Tahap 3.
                $message['sender_name'] = $identitasFormatter->labelFor((string) $message['sender_jid']);
            } else {
                $message['sender_name'] = null;
            }
        }

        return $messages;
    }

    /**
     * Task 2026-10-07: terapkan toggle GLOBAL `inbox.deletedMessageLocked`
     * pada SATU baris pesan yang sudah ber-`is_revoked` (dipanggil SETELAH
     * flag itu dihitung). Mengubah `$message` secara in-place (referensi).
     *
     * LOCKED (default): `text`/`media_metadata` DIBUANG dari respons --
     * bukan cuma disembunyikan UI. `expandable` selalu `false`.
     *
     * UNLOCKED: `text`/`media_metadata` dipertahankan APA ADANYA, TAPI
     * `expandable` hanya `true` untuk `message_type==='text'`. Media yang
     * dihapus tetap `expandable=false` -- WhatsApp/Gateway tidak pernah
     * mengirim byte media yang sudah dihapus, jadi tidak ada apa pun yang
     * bisa di-expand untuk tipe itu (Opsi A, cakupan teks saja).
     *
     * Pesan yang BUKAN revoked tidak tersentuh sama sekali (tidak diberi
     * `expandable` -- field itu HANYA relevan untuk pesan terhapus, supaya
     * payload pesan normal tidak berubah bentuk).
     *
     * @param bool $locked nilai `InboxConfig::$deletedMessageLocked`, dibaca
     *                      SEKALI oleh pemanggil (bukan per pesan).
     */
    private function terapkanKebijakanPesanDihapus(array &$message, bool $locked): void
    {
        if (empty($message['is_revoked'])) {
            return;
        }

        if ($locked) {
            $message['text']           = null;
            $message['media_metadata'] = null;
            $message['expandable']     = false;
            return;
        }

        $message['expandable'] = ($message['message_type'] ?? null) === 'text';
    }

    /**
     * Lengkapi setiap conversation dengan 'assigned_to_name' (nama
     * staff yang sedang menangani, dari aulia_kasirdb.users -- lihat
     * catatan pola "logical reference" yang sama di
     * attachSenderNames()). null kalau belum ada yang menangani.
     */
    private function attachAssignedNames(array $conversations): array
    {
        $userIds = array_values(array_unique(array_filter(array_column($conversations, 'assigned_to'))));

        $namesByUserId = [];
        if ($userIds) {
            $users = (new UserModel())->whereIn('id', $userIds)->findAll();
            foreach ($users as $user) {
                $namesByUserId[$user['id']] = $user['inisial'] ?: $user['username'];
            }
        }

        foreach ($conversations as &$conversation) {
            $conversation['assigned_to_name'] = $conversation['assigned_to']
                ? ($namesByUserId[$conversation['assigned_to']] ?? ('User #' . $conversation['assigned_to']))
                : null;
        }

        return $conversations;
    }

    /**
     * Lengkapi setiap conversation dengan flag `bisa_diambil` (bool) --
     * dipakai UI untuk menampilkan tombol "Ambil"/"Ambil Alih". Satu
     * sumber kebenaran dengan guard server `ambilPercakapan()` lewat
     * bisaAmbilPercakapan(), supaya tombol tidak pernah menampilkan
     * aksi yang bakal ditolak 403.
     */
    private function attachBisaDiambil(array $conversations): array
    {
        $userId = (int) session()->get('id_user');
        $role   = (string) session()->get('role');

        foreach ($conversations as &$conversation) {
            $conversation['bisa_diambil'] = $this->bisaAmbilPercakapan($userId, $role, $conversation);
        }

        return $conversations;
    }

    /**
     * Lengkapi setiap conversation dengan flag `bisa_ditutup` (bool) --
     * dipakai UI untuk menampilkan tombol "Tutup". Satu sumber kebenaran
     * dengan guard server `tutupPercakapan()` lewat
     * bisaTutupPercakapan(), supaya tombol tidak pernah menampilkan aksi
     * yang bakal ditolak 403.
     */
    private function attachBisaDitutup(array $conversations): array
    {
        $userId = (int) session()->get('id_user');
        $role   = (string) session()->get('role');

        foreach ($conversations as &$conversation) {
            $conversation['bisa_ditutup'] = $this->bisaTutupPercakapan($userId, $role, $conversation);
        }

        return $conversations;
    }

    /**
     * Hitung Response State per conversation -- COMPUTED, tidak pernah
     * disimpan sebagai kolom fisik (lihat review Section 5: kalau jadi
     * kolom yang ditulis manual di banyak endpoint, risiko "kebalik"/lupa
     * update jauh lebih tinggi). Satu-satunya tempat logic ini boleh ada.
     *
     * @return array Conversation dengan tambahan key 'response_state':
     *   'selesai' | 'follow_up' | 'perlu_dibalas' | 'menunggu_customer'
     */
    private function attachResponseState(array $conversations): array
    {
        return (new ConversationModel())->withComputedStatus($conversations);
    }

    /**
     * Aturan kepemilikan TUNGGAL (predikat murni) -- boleh kalau
     * conversation belum ditangani siapa pun (assigned_to NULL), ATAU
     * ditangani oleh user ini sendiri, ATAU user ini admin (selalu
     * boleh, untuk supervisi/override). Dipakai bersama oleh
     * `cekOwnership()` (guard endpoint) dan `bisaTutupPercakapan()`
     * (flag UI) supaya kedua sisi tidak bisa menyimpang saat aturan
     * berubah.
     */
    private function userBerhakAtasPercakapan(int $userId, string $role, ?int $assignedTo): bool
    {
        return $assignedTo === null || $assignedTo === $userId || $role === 'admin';
    }

    /**
     * Cek apakah user yang sedang login boleh membalas/mengirim
     * media/menghapus sebuah conversation -- SATU-SATUNYA aturan
     * pembatasan yang ditambahkan sekarang bahwa assignment sudah ada
     * (sebelumnya sengaja tidak ada pembatasan apa pun, lihat catatan
     * lama di kirim()/hapusPercakapan()).
     *
     * Aturan: boleh kalau conversation belum ditangani siapa pun
     * (assigned_to NULL), ATAU ditangani oleh user ini sendiri, ATAU
     * user ini admin (admin selalu boleh, untuk supervisi/override).
     *
     * @return string|null Pesan error kalau DITOLAK, null kalau BOLEH.
     */
    private function cekOwnership(array $conversation, int $userId, string $role): ?string
    {
        $assignedTo = $conversation['assigned_to'] ? (int) $conversation['assigned_to'] : null;

        if ($this->userBerhakAtasPercakapan($userId, $role, $assignedTo)) {
            return null;
        }

        $penangan = (new UserModel())->find($assignedTo);
        $namaPenangan = $penangan ? ($penangan['inisial'] ?: $penangan['username']) : ('User #' . $assignedTo);

        return "Percakapan ini sedang ditangani oleh {$namaPenangan}. Hanya {$namaPenangan} atau admin yang bisa membalas/menghapusnya.";
    }

    /**
     * Apakah user ini = Shift Leader saat ini (hasil EffectiveShiftLeader
     * Service, dihitung dari users.priority + jadwal + jam sekarang).
     * Dibungkus Authority::isCurrentShiftLeader() yang sudah fail-closed
     * (skema belum termigrasi -> dianggap bukan leader, bukan exception).
     * Hasil di-cache per-request.
     */
    private function userAdalahShiftLeaderSaatIni(int $userId): bool
    {
        if (!array_key_exists($userId, $this->shiftLeaderCache)) {
            $this->shiftLeaderCache[$userId] = \App\Services\Authority::isCurrentShiftLeader($userId);
        }

        return $this->shiftLeaderCache[$userId];
    }

    /**
     * Apakah owner percakapan SUDAH di luar jam shift-nya sehingga
     * percakapan boleh diambil alih (takeover) oleh staf lain.
     *
     * Off-shift bila: tidak ada row `jadwal` hari ini, shift = 'L'
     * (Libur), atau jam sekarang di luar seluruh sesi shift-nya.
     *
     * Grace `GRACE_TAKEOVER_MENIT`: kalau owner masih terlihat aktif
     * (`last_seen_by_assignee_at`) dalam rentang grace terakhir, dia
     * dianggap MASIH memegang percakapan (belum off-shift) walau jam
     * shiftnya sudah habis -- mencegah chat lepas saat lembur.
     *
     * `jadwal`/`users` ada di DB group `default` (kasir), BUKAN `inbox`
     * -- query wajib eksplisit ke koneksi default.
     */
    private function ownerOffShift(?int $assignedTo, ?string $lastSeen): bool
    {
        if ($assignedTo === null) {
            return false;
        }

        if ($lastSeen !== null && $lastSeen !== '') {
            $batas = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))
                ->modify('-' . self::GRACE_TAKEOVER_MENIT . ' minutes')
                ->format('Y-m-d H:i:s');

            if ($lastSeen >= $batas) {
                return false;
            }
        }

        // Fail-closed (mirror Authority::isCurrentShiftLeader): kalau tabel
        // `jadwal`/skema belum ada di DB yang dipakai (mis. env testing
        // SQLite), anggap owner TIDAK off-shift -- jangan melempar ke atas,
        // supaya aksi yang sama sekali tidak butuh jawaban ini tetap jalan.
        try {
            $jadwal = \Config\Database::connect()
                ->table('jadwal')
                ->where('karyawan_id', $assignedTo)
                ->where('tanggal', date('Y-m-d'))
                ->get()->getRowArray();
        } catch (\Throwable $e) {
            log_message('error', 'Gagal cek jadwal owner untuk takeover (Inbox): ' . $e->getMessage());

            return false;
        }

        if ($jadwal === null || $jadwal['shift'] === 'L') {
            return true;
        }

        return !\App\Services\EvaluasiJendelaKerjaShift::sedangBekerja((string) $jadwal['shift'], date('H:i'));
    }

    /**
     * Boleh-tidaknya user ini mengambil (atau mengambil alih) percakapan.
     * Satu sumber kebenaran, dipakai `ambilPercakapan()` DAN flag
     * `bisa_diambil` di daftar chat supaya tombol UI dan guard server
     * tidak bisa menyimpang.
     *
     * Aturan: grup tidak pernah bisa diambil (CON-004); admin selalu
     * boleh; user sendiri yang memang sudah memegang -> tidak perlu
     * (dianggap tidak butuh tombol); assignment kosong -> boleh;
     * owner off-shift -> boleh; Shift Leader saat ini -> boleh.
     */
    private function bisaAmbilPercakapan(int $userId, string $role, array $conversation): bool
    {
        if (($conversation['jid_type'] ?? null) === 'group') {
            return false;
        }

        if ($role === 'admin') {
            return true;
        }

        $assignedTo = !empty($conversation['assigned_to']) ? (int) $conversation['assigned_to'] : null;

        if ($assignedTo === null || $assignedTo === $userId) {
            return true;
        }

        if ($this->ownerOffShift($assignedTo, $conversation['last_seen_by_assignee_at'] ?? null)) {
            return true;
        }

        return $this->userAdalahShiftLeaderSaatIni($userId);
    }

    /**
     * Apakah user ini boleh menampilkan / mengeksekusi tombol "Tutup"
     * pada sebuah conversation -- satu sumber kebenaran, dipakai
     * `tutupPercakapan()` DAN flag `bisa_ditutup` di daftar chat supaya
     * tombol UI dan guard server tidak bisa menyimpang.
     *
     * Aturan (sama persis dengan guard server di tutupPercakapan):
     * - grup tidak pernah bisa ditutup (CON-004)
     * - status harus 'open' (tutup hanya untuk conversation aktif)
     * - kepemilikan: userBerhakAtasPercakapan() -- assigned_to NULL/self,
     *   atau admin; milik staff lain -> tidak boleh
     */
    private function bisaTutupPercakapan(int $userId, string $role, array $conversation): bool
    {
        if (($conversation['jid_type'] ?? null) === 'group') {
            return false;
        }

        if (($conversation['status'] ?? null) !== 'open') {
            return false;
        }

        $assignedTo = $conversation['assigned_to'] ? (int) $conversation['assigned_to'] : null;

        return $this->userBerhakAtasPercakapan($userId, $role, $assignedTo);
    }

    /**
     * CON-004 (Grup Tahap 1 + SEC-01) -- percakapan grup tidak pernah boleh
     * Ambil/Lepas/Tutup/Snooze/Konfirmasi Nomor/Edit Profil/Handoff/Tandai
     * Dibaca, sekalipun request datang LANGSUNG ke endpoint (melewati UI
     * yang sudah menyembunyikan/men-disable tombolnya per CON-001/CON-002).
     * Defense in depth, pola yang sama dengan cekOwnership().
     *
     * @return string|null Pesan error kalau DITOLAK, null kalau BOLEH.
     */
    private function cekBukanGrup(array $conversation): ?string
    {
        if (($conversation['jid_type'] ?? null) === 'group') {
            return 'Aksi ini tidak berlaku untuk percakapan grup.';
        }

        return null;
    }

    /**
     * GET /inbox/test
     *
     * Halaman TEST SEMENTARA -- bukan UI Inbox final (itu Phase 4).
     * Tujuannya cuma supaya Phase 3 (outgoing) bisa diverifikasi
     * lewat browser (pakai session yang sudah login otomatis),
     * tanpa perlu curl manual + copy cookie session.
     *
     * Menampilkan daftar conversation apa adanya (tanpa styling
     * bagus, tanpa polling, tanpa riwayat pesan) + form kirim text
     * yang manggil endpoint kirim() di atas lewat AJAX.
     *
     * DIBIARKAN TETAP ADA setelah Phase 4 selesai (tidak
     * mengganggu), tapi sudah tidak diperlukan lagi -- silakan hapus
     * kalau mau, halaman utama sekarang ada di index() / GET /inbox.
     */
    public function testPage()
    {
        $conversationModel = new ConversationModel();
        $conversations = $conversationModel->orderBy('last_message_at', 'DESC')->findAll(50);

        $data = [
            'title'         => 'Test Inbox (Sementara) | AULIA',
            'content'       => 'inbox/test',
            'conversations' => $conversations,
        ];

        return view('layout/main', $data);
    }

    /**
     * POST /inbox/mulai-percakapan
     *
     * Fitur baru: mulai chat ke NOMOR yang belum pernah masuk sama
     * sekali (belum ada baris conversation-nya). Sebelum fitur ini,
     * kasir cuma bisa MEMBALAS conversation yang sudah ada -- tidak
     * bisa memulai kontak duluan ke nomor customer.
     *
     * Kalau nomor itu SUDAH punya conversation (customer ini pernah
     * chat sebelumnya), pesan otomatis masuk ke conversation yang
     * sudah ada tsb (bukan bikin duplikat).
     */
    public function mulaiPercakapan()
    {
        $phoneRaw = trim((string) ($this->request->getPost('phone') ?? ''));
        $text     = trim((string) ($this->request->getPost('text') ?? ''));

        if ($phoneRaw === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Nomor telepon wajib diisi.',
            ]);
        }

        if ($text === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Teks pesan tidak boleh kosong.',
            ]);
        }

        if (strlen($text) > 4096) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Teks pesan terlalu panjang (maksimal 4096 karakter).',
            ]);
        }

        $normalized = $this->normalizePhoneToJid($phoneRaw);

        if ($normalized === null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Format nomor telepon tidak dikenali. Gunakan format 08xx, 62xx, atau +62xx.',
            ]);
        }

        [$chatId, $phoneClean] = $normalized;

        // resolveConversationId() (Task Group 1.5) -- chat_id di sini
        // SELALU jid_type='pn' (dibentuk langsung dari nomor yang
        // diketik kasir), jadi $phoneClean aman dipakai sebagai
        // canonicalPhone: kalau nomor ini SUDAH pernah dikenal sebagai
        // `phone` ter-verifikasi milik conversation lain (mis. yang
        // tadinya cuma dikenal lewat @lid, lalu nomornya terbukti sama
        // persis ini), kasir langsung diarahkan ke conversation yang
        // SAMA -- bukan bikin duplikat baru.
        //
        // $allowManualPhoneMatch=true SENGAJA hanya di sini (bukan di
        // InboxGatewayApi::messages()) -- "+ Chat Baru" adalah tindakan
        // SADAR kasir mengetik nomor tujuan sendiri, jadi aman juga
        // mencocokkan ke conversation yang nomornya baru tersimpan di
        // `manual_phone` (mis. dari fitur Edit Profil biasa, belum
        // pernah dikonfirmasi/terverifikasi via WhatsApp) -- mencegah
        // duplicate persis kasus "AAN XL 2" (nomor cuma di manual_phone).
        $conversationModel = new ConversationModel();
        $resolved = $conversationModel->resolveConversationId($chatId, 'pn', $phoneClean, null, null, true);
        $conversation = $conversationModel->find($resolved['conversation_id']);

        return $this->kirimKeConversation($conversation, $text);
    }

    /**
     * POST /inbox/kirim
     *
     * Kasir/admin kirim balasan text ke satu conversation YANG SUDAH
     * ADA. Untuk mulai chat ke nomor baru, lihat mulaiPercakapan().
     *
     * Ownership: boleh dibalas siapa saja SELAMA belum ada yang
     * menangani (assigned_to NULL, auto-assign ke pengirim pertama),
     * ditangani oleh user ini sendiri, atau oleh admin -- lihat
     * cekOwnership().
     */
    public function kirim()
    {
        $conversationId = (int) ($this->request->getPost('conversation_id') ?? 0);
        $text           = trim((string) ($this->request->getPost('text') ?? ''));

        if (!$conversationId) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'conversation_id wajib diisi.',
            ]);
        }

        // Teruskan (Tahap 4, spec Section 4.3): ID LOKAL `messages.id` pesan
        // yang mau diteruskan ke percakapan ini. Mode Teruskan TIDAK mengirim
        // `text` dari browser -- teks diambil server dari baris sumber
        // (Section 9 "Always do": mencegah kasir memalsukan isi pesan) --
        // jadi validasi `text` kosong/terlalu panjang di bawah sengaja
        // dilewati, dan teks aslinya diisi `kirimTeruskanTeks()` dari DB.
        $forwardFromMessageId = (int) ($this->request->getPost('forward_from_message_id') ?? 0);
        $forwardFromMessageId = $forwardFromMessageId > 0 ? $forwardFromMessageId : null;

        if ($forwardFromMessageId === null) {
            if ($text === '') {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'message' => 'Teks pesan tidak boleh kosong.',
                ]);
            }

            if (strlen($text) > 4096) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'message' => 'Teks pesan terlalu panjang (maksimal 4096 karakter).',
                ]);
            }
        }

        $conversationModel = new ConversationModel();
        $conversation       = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        // PRN-302: dua aksi = dua entry point. Mode Teruskan TIDAK PERNAH
        // menerima `$text` dari browser (isi diambil server dari DB sumber),
        // jadi jalurnya dipisah supaya tidak ada input yang diterima-lalu-
        // dibuang.
        if ($forwardFromMessageId !== null) {
            return $this->kirimTeruskanTeks($conversation, $forwardFromMessageId);
        }

        return $this->kirimKeConversation($conversation, $text);
    }

    /**
     * POST /inbox/kirim-media
     *
     * Kasir/admin kirim gambar/dokumen dari POS ke satu conversation
     * YANG SUDAH ADA (belum ada versi "mulai chat baru" untuk media --
     * kalau perlu, ketik teks dulu lewat mulaiPercakapan(), baru
     * lanjut kirim media ke conversation yang sudah terbentuk).
     *
     * PENTING (konsisten dengan prinsip media MASUK): file yang
     * di-upload di sini TIDAK PERNAH ditulis ke disk CI4 -- hanya
     * dipegang di memory (dibaca isinya, di-base64-encode, dikirim ke
     * Gateway), lalu dibuang begitu request selesai. Kalau Gateway
     * mengembalikan referensi WhatsApp untuk file yang baru diunggah
     * (media_ref -- direct_path + media_key, sama seperti media
     * MASUK), referensi itu yang disimpan ke media_metadata supaya
     * media ini bisa dibuka ulang lewat GET /inbox/media/(:num) yang
     * sudah ada, TANPA endpoint/logic baru untuk itu. Kalau Gateway
     * tidak mengembalikan referensi (mediaRef null), pesan tetap
     * tersimpan (sudah terlanjur terkirim ke WhatsApp), hanya saja
     * tidak bisa dibuka ulang nanti dari Inbox.
     */
    public function kirimMedia()
    {
        $conversationId = (int) ($this->request->getPost('conversation_id') ?? 0);
        $caption        = trim((string) ($this->request->getPost('caption') ?? ''));
        $file           = $this->request->getFile('media');

        // Teruskan lampiran (Tahap 4, TASK-006): ID LOKAL `messages.id` pesan
        // sumber. Mode ini TIDAK menerima unggahan kasir -- byte diambil server
        // dari baris sumber (disk lokal, lalu live-fetch Gateway,
        // ASSUMPTION-011) -- jadi `text`/`caption` kiriman browser diabaikan
        // dan hanya `media_type`/`mimetype`/`file_name` dari sumber yang dipakai.
        $forwardFromMessageId = (int) ($this->request->getPost('forward_from_message_id') ?? 0);
        $forwardFromMessageId = $forwardFromMessageId > 0 ? $forwardFromMessageId : null;
        $isForward            = $forwardFromMessageId !== null;

        if (!$conversationId) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'conversation_id wajib diisi.',
            ]);
        }

        // Validasi unggahan DILEWATI di mode Teruskan: berkas tidak datang
        // dari kasir, jadi tidak ada yang perlu divalidasi di sini.
        if (!$isForward && (!$file || !$file->isValid())) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'File media wajib diupload.',
            ]);
        }

        // Validasi caption browser DILEWATI di mode Teruskan: caption diambil
        // server dari baris sumber (lihat catatan di bawah), jadi nilai
        // kiriman browser tidak pernah dipakai. Caption sumber divalidasi
        // ulang terpisah di jalur media (SEC-202).
        if (!$isForward && $caption !== '' && strlen($caption) > 1024) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => self::PESAN_CAPTION_TERLALU_PANJANG,
            ]);
        }

        $config = new InboxConfig();
        $maxBytes = InboxMediaBound::mbKeByte($config->maxMediaUploadMb);

        // Batas ukuran hanya relevan untuk unggahan kasir; byte Teruskan sudah
        // tersimpan sebagai pesan (batasnya sudah dijaga saat pesan itu masuk).
        if (!$isForward && $file->getSize() > $maxBytes) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Ukuran file melebihi batas maksimum (' . InboxMediaBound::batasEfektifMb($config->maxMediaUploadMb) . 'MB).',
            ]);
        }

        $conversationModel = new ConversationModel();
        $conversation       = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        // Balas Pesan (Tahap 3, TASK-006) dan Teruskan (Tahap 4) memakai
        // RESOLUSI masing-masing yang sama dengan jalur teks (resolveKutipan /
        // resolveTeruskan), jadi guard F-A (lintas percakapan) dan taksonomi
        // F-D (sumber tidak ada / `local-` / soft-deleted) tidak pernah
        // berbeda antar dua jalur.
        //
        // Diletakkan SESUDAH cekOwnership() dengan sengaja: kalau kasir tidak
        // berhak atas percakapan tujuan, jawabannya 403 dan dia tidak boleh
        // ikut diberi tahu apakah sebuah pesan di percakapan lain itu ada.
        $quotedMessageId = (int) ($this->request->getPost('quoted_message_id') ?? 0);
        $quotedMessageId = $quotedMessageId > 0 ? $quotedMessageId : null;

        // Teruskan (Tahap 4, CON-001): menjawab-dengan-kutipan dan meneruskan
        // adalah dua aksi terpisah -- satu request tidak boleh jadi keduanya,
        // sama seperti jalur teks. Ditolak sebelum resolusi apa pun.
        if ($isForward && $quotedMessageId !== null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => self::PESAN_TERUSKAN_DAN_KUTIPAN,
            ]);
        }

        // PRN-304: dua use case dipisah -- kirim media biasa/Balas vs Teruskan
        // lampiran. Masing-masing merakit `$media`-nya sendiri, lalu keduanya
        // memakai jalur eksekusi bersama di bawah.
        if ($isForward) {
            return $this->kirimTeruskanMedia($conversation, $forwardFromMessageId, $config);
        }

        return $this->kirimMediaBiasa($conversation, $file, $caption, $quotedMessageId, $config);
    }

    /**
     * Kirim media BIASA (tanpa Teruskan) atau Balas Pesan dengan lampiran:
     * resolusi kutipan -> rakit atribut dari berkas unggahan kasir -> jalur
     * eksekusi bersama. (PRN-304)
     *
     * @param \CodeIgniter\HTTP\Files\UploadedFile $file
     */
    private function kirimMediaBiasa(array $conversation, $file, string $caption, ?int $quotedMessageId, InboxConfig $config)
    {
        $conversationId = (int) $conversation['id'];

        // Taksonomi F-D: sumber tidak ada / lintas percakapan / soft-deleted
        // ditolak 400 tanpa menulis kolom snapshot apa pun.
        $kutipan = $this->resolveKutipan($conversationId, $quotedMessageId);

        if ($kutipan['error'] !== null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => $kutipan['error'],
            ]);
        }

        $gagal = $this->pastikanGatewaySiap($config, 'kirimMedia');
        if ($gagal !== null) {
            return $gagal;
        }

        // Mimetype asli dari isi file (bukan dari nama/ekstensi, supaya
        // tidak mudah dikelabui) -- CodeIgniter sudah pakai fileinfo di
        // baliknya. image/webp dianggap 'sticker' (WhatsApp sticker
        // SELALU WebP -- foto kamera normal tidak pernah WebP, jadi
        // deteksi otomatis dari mimetype ini aman tanpa perlu tombol/
        // toggle terpisah di UI). image/* lain dianggap 'image', sisanya
        // 'document' -- konsisten dengan VALID_MEDIA_TYPES Gateway.
        $mimetype  = $file->getMimeType();
        $mediaType = $mimetype === 'image/webp'
            ? 'sticker'
            : (str_starts_with((string) $mimetype, 'image/') ? 'image' : 'document');

        $media = [
            'type'     => $mediaType,
            'mimetype' => $mimetype,
            'fileName' => $file->getClientName(),
            'size'     => $file->getSize(),
            'caption'  => $caption,
            'base64'   => base64_encode(file_get_contents($file->getTempName())),
        ];

        return $this->kirimMediaViaGateway($config, $conversation, $media, $kutipan['snapshot'], $kutipan['quotedPayload'], false);
    }

    /**
     * Teruskan LAMPIRAN (Tahap 4): resolve sumber -> resolusi atribut + byte
     * (disk lokal lalu live-fetch) -> jalur eksekusi bersama. Di mode ini
     * atribut media TIDAK PERNAH ditebak dari berkas kasir (tidak ada berkas)
     * -- semuanya disalin apa adanya dari baris sumber. (PRN-304)
     */
    private function kirimTeruskanMedia(array $conversation, int $forwardFromMessageId, InboxConfig $config)
    {
        $conversationId = (int) $conversation['id'];

        $teruskan = $this->resolveTeruskan($conversationId, $forwardFromMessageId);

        if ($teruskan['error'] !== null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => $teruskan['error'],
            ]);
        }

        // Jalur ini khusus lampiran: sumber teks (walau forwardable di jalur
        // teks) tidak boleh dipaksa lewat /send-media. GUD-001: aturan
        // ditegakkan server, bukan hanya oleh rute otomatis di UI. Guard
        // diletakkan SEBELUM cek Gateway supaya cermin dengan urutan lama.
        if (!in_array((string) ($teruskan['source']['message_type'] ?? ''), self::TIPE_TERUSKAN_LAMPIRAN, true)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => self::PESAN_TERUSKAN_TIPE_TIDAK_DIDUKUNG,
            ]);
        }

        $gagal = $this->pastikanGatewaySiap($config, 'kirimMedia');
        if ($gagal !== null) {
            return $gagal;
        }

        $resolved = $this->resolveForwardMediaSource($config, $teruskan['source']);

        if ($resolved['error'] !== null) {
            // CON-002 all-or-nothing: media tidak bisa diperoleh -> seluruh
            // aksi dibatalkan, TIDAK pernah mengirim caption tanpa lampiran.
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => $resolved['error'],
            ]);
        }

        return $this->kirimMediaViaGateway($config, $conversation, $resolved['media'], null, null, true);
    }

    /**
     * Resolusi sumber media Teruskan: atribut media dari baris sumber, caption
     * (divalidasi ulang SEC-202), dan byte (disk lokal lalu live-fetch,
     * SEC-201) -- TIDAK menulis berkas apa pun (PRD 8.2). Memindahkan
     * pembacaan detail sumber ke satu tempat supaya `kirimMedia()` tidak lagi
     * menangani dua use case bercampur. (PRN-304)
     *
     * @param array<string, mixed> $sumber
     *
     * @return array{error: ?string, media: ?array{type: string, mimetype: ?string, fileName: ?string, size: mixed, caption: string, base64: string}}
     */
    private function resolveForwardMediaSource(InboxConfig $config, array $sumber): array
    {
        $caption = trim((string) ($sumber['text'] ?? ''));

        // SEC-202/REQ-101: caption turunan pesan sumber WAJIB divalidasi
        // ulang -- jalur Teruskan melewati validasi `$caption` kiriman browser.
        if (strlen($caption) > 1024) {
            return ['error' => self::PESAN_CAPTION_TERLALU_PANJANG, 'media' => null];
        }

        $baca = $this->bacaByteMediaTeruskan($config, $sumber);

        if ($baca['error'] !== null) {
            return ['error' => $baca['error'], 'media' => null];
        }

        return ['error' => null, 'media' => [
            'type'     => (string) $sumber['message_type'],
            'mimetype' => $sumber['media_mime_type'] ?: null,
            'fileName' => $sumber['media_filename'] ?: null,
            'size'     => $sumber['media_size'] ?? null,
            'caption'  => $caption,
            'base64'   => base64_encode($baca['binary']),
        ]];
    }

    /**
     * Eksekusi bersama jalur MEDIA (kirim biasa/Balas dan Teruskan): kirim ke
     * Gateway -> replay lookup `operation_id` -> simpan bila sukses -> rakit
     * respons. (PRN-304)
     *
     * @param array{type: string, mimetype: ?string, fileName: ?string, size: mixed, caption: string, base64: string} $media
     * @param array<string, mixed>|null $quoteSnapshot
     * @param array<string, mixed>|null $quotedPayload
     */
    private function kirimMediaViaGateway(InboxConfig $config, array $conversation, array $media, ?array $quoteSnapshot, ?array $quotedPayload, bool $isForward)
    {
        $conversationId = (int) $conversation['id'];

        // Dibaca dari request AJAX kasir, TIDAK dibuat/diubah di sini.
        $operationId = (string) ($this->request->getPost('operation_id') ?? '');
        $operationId = $operationId === '' ? null : $operationId;

        $mediaType = (string) $media['type'];
        $mimetype  = $media['mimetype'];
        $fileName  = $media['fileName'];
        $fileSize  = $media['size'];

        // Sticker TIDAK PERNAH punya caption di protokol WhatsApp (sama
        // seperti sisi masuk -- lihat InboxGatewayApi::messages()) --
        // caption yang mungkin diisi kasir diabaikan, tidak dikirim ke
        // Gateway maupun disimpan sebagai text pesan, supaya tidak
        // menyesatkan (terisi di form tapi diam-diam hilang).
        $captionUntukGateway = $mediaType === 'sticker' ? '' : (string) $media['caption'];

        // Aditif (CON-001/REQ-001a): `forward` hanya ikut saat Teruskan dan
        // TIDAK PERNAH bersama `quoted` -- kombinasinya ditolak 400 di entry
        // point masing-masing. Tanpa Teruskan, `forward=false` membuat payload
        // Gateway tidak berubah.
        $result = $this->callGatewaySendMedia(
            $config,
            InboxOutgoingRequest::media(
                $conversation['chat_id'],
                $mediaType,
                (string) $media['base64'],
                $mimetype,
                $fileName,
                $captionUntukGateway,
                $operationId,
                $quotedPayload,
                $isForward
            )
        );

        if (!$result['ok']) {
            return $this->gatewayFailureResponse($result, $conversationId, 'kirimMedia', 'Gagal mengirim media: ', $operationId, null, [
                'text'            => $captionUntukGateway !== '' ? $captionUntukGateway : null,
                'media_type'      => $mediaType,
                'media_file_name' => $fileName,
                'media_size'      => $fileSize,
            ]);
        }

        // M1 Wave 2 (TASK-017 perluasan / F-03): sama seperti jalur teks,
        // percobaan ulang media dengan kunci yang sama TIDAK BOLEH menulis
        // baris kedua. Tanpa ini, replay Gateway menabrak indeks UNIQUE
        // (HTTP 500) padahal medianya sudah terkirim ke pelanggan -- dan
        // kasir tidak punya jalan keluar selain mengirim ulang sebagai
        // operasi baru (media terkirim dua kali). ARCH-001: lookup tinggal di
        // Model dan di-scope ke percakapan ini (cegah replay lintas percakapan).
        $existingMessage = (new MessageModel())->findByOperationIdIncludingDeleted($operationId, $conversationId);

        if ($existingMessage !== null) {
            log_message('info', "Inbox::kirimMedia replay (operation_id sama). conversation_id={$conversationId}, operation_id={$operationId}");

            $replayBody = [
                'status'          => 'success',
                'conversation_id' => $conversationId,
                'message'         => $this->attachSenderNames([$existingMessage])[0],
                'replayed'        => true,
            ];

            // Sama seperti jalur teks: replay melaporkan indikator kutipan
            // yang sama, karena ini hasil kirim yang sama (REQ-003), plus
            // penanda Teruskan bila operasi ini memang aksi Teruskan.
            return $this->response->setStatusCode(200)->setJSON(
                $this->withForwardMarker(
                    $this->withQuoteApplied($replayBody, $quoteSnapshot, $result),
                    $isForward,
                    $result
                )
            );
        }

        $userId = (int) session()->get('id_user');
        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        $mediaMetadata = null;
        if ($result['media_ref']) {
            $mediaMetadata = json_encode([
                'media_type'       => $mediaType,
                'direct_path'      => $result['media_ref']['direct_path'],
                'media_key_base64' => $result['media_ref']['media_key_base64'],
            ]);
        }

        $messageModel = new MessageModel();
        $messageModel->insert([
            'conversation_id'   => $conversationId,
            'wa_message_id'     => $result['wa_message_id'] ?: ('local-' . bin2hex(random_bytes(8))),
            'direction'         => 'outgoing',
            'message_type'      => $mediaType,
            'sender_jid'        => null,
            'text'              => $captionUntukGateway !== '' ? $captionUntukGateway : null,
            'media_path'        => null, // SENGAJA selalu NULL -- tidak pernah menyimpan file lokal.
            'media_mime_type'   => $mimetype,
            'media_filename'    => $fileName,
            'media_size'        => $fileSize,
            'media_metadata'    => $mediaMetadata,
            'message_timestamp' => $now,
            'sent_by_user_id'   => $userId,
            'send_status'       => 'sent',
            'gateway_operation_id' => $operationId,
            // Snapshot kutipan (REQ-007): aturan & nilai berasal dari
            // resolveKutipan() yang sama dengan jalur teks, jadi kolom
            // media_available di sini juga ikuti aturan tiga-nilai REQ-008.
            'quoted_wa_message_id'     => $quoteSnapshot['quoted_wa_message_id'] ?? null,
            'quoted_sender_label'      => $quoteSnapshot['quoted_sender_label'] ?? null,
            'quoted_snippet'           => $quoteSnapshot['quoted_snippet'] ?? null,
            'quoted_media_available'   => $quoteSnapshot['quoted_media_available'] ?? null,
            // v1.6 (REQ-008b): ID lokal sumber, target `GET /inbox/media/:id`.
            'quoted_source_message_id' => $quoteSnapshot['quoted_source_message_id'] ?? null,
            // v1.7 (REQ-008c): tipe media sumber, dipakai UI untuk memilih
            // representasi kutipan (thumbnail/tautan/label).
            'quoted_media_type'        => $quoteSnapshot['quoted_media_type'] ?? null,

            // Teruskan (Tahap 4, REQ-008): penanda TUNGGAL, bukan penghitung.
            // `0` ditulis eksplisit pada jalur biasa supaya tidak bergantung
            // pada nilai default kolom.
            'is_forwarded'             => $isForward ? 1 : 0,

        ]);

        $newMessageId = $messageModel->getInsertID();

        // `last_message_at`/`last_message_direction` dijaga monoton di sini
        // juga: pengiriman bisa "backdated" relatif terhadap ringkasan yang
        // sudah lebih baru (mis. retry lambat / clock skew), jadi
        // updateLastMessageIfNewer() yang menentukan apakah 2 kolom itu
        // benar-benar maju; kolom lain tetap ditulis tanpa syarat.
        $conversationUpdate = $this->updateSetelahKirimSukses($conversation, $userId, $now);
        $conversationModel = new ConversationModel();
        $conversationModel->updateLastMessageIfNewer($conversationId, $now, 'outgoing', $conversationUpdate);

        log_message('info', "Inbox::kirimMedia sukses. conversation_id={$conversationId}, user_id={$userId}, media_ref=" . ($mediaMetadata ? 'ada' : 'tidak ada'));

        $newMessage = $messageModel->find($newMessageId);

        // --- M.A.R.A webhook realtime (TODO-MARA1): best-effort, sama
        // posisi/alasan dengan hook di InboxGatewayApi::messages().
        MaraWebhookDispatcher::fromConfig()->dispatchAfterInsert(
            $newMessage,
            $conversationModel->find($conversationId) ?? $conversation
        );

        // Kasir sudah mengirim pesan keluar di percakapan ini -> saran
        // M.A.R.A untuk percakapan itu tidak relevan lagi (requirements
        // AC-10). Baris TIDAK dihapus, hanya di-expire (jejak audit).
        $this->expireMaraSuggestions($conversationId);

        $newMessage = $this->attachSenderNames([$newMessage])[0];

        $body = [
            'status'          => 'success',
            'conversation_id' => $conversationId,
            'message'         => $newMessage,
        ];

        // Reaksi (a) REQ-006 pada jalur media: identik dengan jalur teks --
        // media tetap terkirim, kasir diberi tahu kutipannya tidak sampai
        // (penanda "Terkirim tanpa kutipan", ASSUMPTION-008). Teruskan
        // melaporkan `forward_marker_applied` lewat helper yang sama dengan
        // jalur teks (TASK-006 (h)).
        return $this->response->setStatusCode(200)->setJSON(
            $this->withForwardMarker(
                $this->withQuoteApplied($body, $quoteSnapshot, $result),
                $isForward,
                $result
            )
        );
    }


    /**
     * POST /inbox/percakapan/(:num)/catatan
     *
     * Simpan catatan internal staff ke conversation tanpa mengirim
     * apa pun ke Gateway dan tanpa mengubah denormalized last-message
     * fields di conversations. Endpoint ini sengaja tidak memakai
     * cekOwnership(): semua staff yang sudah login boleh menulis note.
     */
    public function catatanInternal($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $text = trim((string) ($this->request->getPost('teks') ?? ''));

        if ($text === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Teks catatan tidak boleh kosong.',
            ]);
        }

        if (strlen($text) > 4096) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Teks catatan terlalu panjang (maksimal 4096 byte).',
            ]);
        }

        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
        $userId = (int) session()->get('id_user');

        $messageModel = new MessageModel();
        $messageModel->insert([
            'conversation_id'   => $conversationId,
            'wa_message_id'     => 'internal-' . $conversationId . '-' . bin2hex(random_bytes(8)),
            'direction'         => 'outgoing',
            'message_type'      => 'text',
            'sender_jid'        => null,
            'text'              => $text,
            'message_timestamp' => $now,
            'sent_by_user_id'   => $userId,
            'send_status'       => 'sent',
            'is_internal'       => true,
        ]);

        $messageId = $messageModel->getInsertID();
        $conversationModel->touchUpdatedAt($conversationId, $now);
        $message = $messageModel->find($messageId);
        $message = $this->attachSenderNames([$message])[0];

        return $this->response->setStatusCode(200)->setJSON([
            'status'          => 'success',
            'conversation_id' => $conversationId,
            'message'         => $message,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/nudge-unduh
     *
     * Log keputusan kasir yang memilih "[Unduh saja]" pada percakapan
     * `belum_diambil` TANPA mengambilnya (Nudge 2). Ditulis sebagai note
     * internal di tabel `messages` (is_internal=1) -- TIDAK menyentuh kolom
     * `conversations` sama sekali, sehingga tidak memicu auto-assign, tidak
     * menggeser `last_message_at`, dan tidak menambah `perlu_dibalas`/unread.
     * Ditolak 409 `{ok:false, reason:'already_assigned'}` bila percakapan
     * sudah punya pemilik (state klien boleh stale; server yang menegakkan).
     *
     * Teks note dibangun SERVER-SIDE (klien tidak pernah mengirim teks note),
     * prefix "[auto] " agar bisa dibedakan dari note manual. Coalesce 30 menit
     * per (conversation_id, sent_by_user_id): klik berulang tidak menumpuk
     * note. Batas waktu dihitung di PHP dengan zona Asia/Jakarta -- konsisten
     * dengan `message_timestamp` yang ditulis aplikasi (bukan `NOW()` MySQL
     * yang bergantung zona timezone server database).
     */
    public function catatNudgeUnduh($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        if (($conversation['status'] ?? null) === 'closed') {
            return $this->response->setStatusCode(409)->setJSON([
                'status'  => 'error',
                'message' => 'Percakapan sudah ditutup.',
            ]);
        }

        // Note [auto] hanya valid untuk percakapan belum_diambil. Klien bisa
        // stale (kasir lain sudah meng-klaim, tab ini masih melihat
        // queue_status lama), jadi server yang harus menegakkan -- bukan
        // bergantung pada state klien.
        if (!empty($conversation['assigned_to'])) {
            return $this->response->setStatusCode(409)->setJSON([
                'ok'     => false,
                'reason' => 'already_assigned',
            ]);
        }

        $userId = (int) session()->get('id_user');

        $batas = (new \DateTime('-30 minutes', new \DateTimeZone('Asia/Jakarta')))
            ->format('Y-m-d H:i:s');

        $sudahAda = db_connect('inbox')->query(
            'SELECT 1 FROM `messages`
              WHERE `conversation_id` = ? AND `is_internal` = 1 AND `sent_by_user_id` = ?
                AND `message_timestamp` > ?
                AND `text` LIKE ?
              LIMIT 1',
            [$conversationId, $userId, $batas, '[auto]%']
        )->getRowArray();

        if ($sudahAda) {
            return $this->response->setJSON(['ok' => false, 'reason' => 'duplicate']);
        }

        $user = (new UserModel())->find($userId);
        $nama = $user ? ($user['inisial'] ?: $user['username']) : ('User #' . $userId);

        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        (new MessageModel())->insert([
            'conversation_id'   => $conversationId,
            'wa_message_id'     => 'internal-' . $conversationId . '-' . bin2hex(random_bytes(8)),
            'direction'         => 'outgoing',
            'message_type'      => 'text',
            'sender_jid'        => null,
            'text'              => '[auto] ' . $nama . ' mengunduh lampiran tanpa mengambil percakapan.',
            'message_timestamp' => $now,
            'sent_by_user_id'   => $userId,
            'send_status'       => 'sent',
            'is_internal'       => true,
        ]);

        return $this->response->setJSON(['ok' => true]);
    }

    /**
     * POST /inbox/percakapan/(:num)/handoff
     *
     * M3 Phase 2a (TB-01) -- serah-terima (Handoff) percakapan antar
     * kasir aktif. Method BARU: tujuh method lama (ambil, lepas, tutup,
     * snooze, tandai-dibaca, hapus, catatan) TIDAK diubah -- hanya pola
     * dipinjam (DEP-04 conditional write, DEP-05 envelope, DEP-06
     * dual-read form/JSON).
     *
     * Urutan normatif (Plan TASK-003, Q3 locked):
     *  (1) 404 conversation tak dikenal;
     *  (2) withComputedStatus() -> 'selesai' = 409 (P-01, bukan 403);
     *  (3) validasi payload 400: summary/next_action wajib non-blank &
     *      maks 4096 (P-02), note opsional maks 4096, to_user_id valid,
     *      self-Handoff = 400, expected_owner ABSEN = 400 / null atau
     *      string-kosong = klaim sah 'saw unassigned' (Q5);
     *  (4) gerbang inisiator P-05/Q1: inisiator = assignee saat ini,
     *      ATAU pada percakapan 'belum_diambil' inisiator wajib kasir
     *      aktif (Q6); selain itu 403 (AC-H08);
     *  (5) target wajib anggota daftarKasirAktif (P-03);
     *  (6) transaksi grup inbox: conditional write NULL-safe
     *      `assigned_to <=> expected` + insert riwayat; 0 affected rows
     *      = rollback + 409 bernama + current_owner_id; insert gagal =
     *      rollback, ownership utuh (REQ-H09).
     *
     * Tanpa menulis `messages`, tanpa memanggil Gateway, tanpa
     * presence/notifikasi/unread (CON-H01/CON-H03/REQ-H10).
     */
    public function handoffPercakapan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        // (1) 404 -- id tak dikenal.
        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        // (1b) CON-004/AC-013 (Grup Tahap 1) -- percakapan grup TIDAK PERNAH
        // boleh di-handoff, sekalipun request datang langsung ke endpoint.
        // Ditaruh SETELAH 404 dan SEBELUM eligibility, supaya jawabannya
        // 403 (bukan 409 'selesai') dan TIDAK ada penulisan sama sekali:
        // assigned_to maupun baris conversation_handoffs tetap utuh.
        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        // (2) Eligibility dari sumber tunggal queue_status (DEP-01).
        // 'selesai' = 409 keluarga state-reload (P-01 memperbaiki 403
        // pada teks Spec v1.0 -- plan menang per RISK-01).
        $assignedTo = $conversation['assigned_to'] !== null
            ? (int) $conversation['assigned_to']
            : null;

        $computed = $conversationModel->withComputedStatus([$conversation])[0];
        if (($computed['queue_status'] ?? null) === 'selesai') {
            // REQ-004 (CR-06): the two 409 families now share one shape;
            // current_owner_id is nullable (null when the thread is unowned).
            return $this->response->setStatusCode(409)->setJSON([
                'status'           => 'error',
                'message'          => 'Percakapan sudah selesai dan tidak bisa diserahkan.',
                'current_owner_id' => $assignedTo,
            ]);
        }

        // (3) Dual-read form-encoded ATAU JSON (DEP-06).
        $body = $this->request->getPost();
        if (!is_array($body) || $body === []) {
            $json = $this->request->getJSON(true);
            $body = is_array($json) ? $json : [];
        }

        $userId = (int) session()->get('id_user');

        // Handoff baru memakai satu catatan opsional. Kolom legacy
        // next_action tetap diisi string kosong agar tidak perlu migration.
        $summaryRaw = $body['summary'] ?? '';
        if (!is_string($summaryRaw)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Catatan Handoff harus berupa teks.',
            ]);
        }

        $summary = trim($summaryRaw);
        $nextAction = '';
        $note = null;

        if (mb_strlen($summary) > 4096) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Catatan Handoff maksimal 4096 karakter.',
            ]);
        }

        $rawTo    = $body['to_user_id'] ?? null;
        $toUserId = is_int($rawTo)
            ? $rawTo
            : (is_string($rawTo) && ctype_digit($rawTo) ? (int) $rawTo : null);
        if ($toUserId === null || $toUserId <= 0) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Target Handoff (to_user_id) tidak valid.',
            ]);
        }

        // REQ-H05 -- Handoff ke diri sendiri selalu 400, tanpa
        // pengecualian role (termasuk admin).
        if ($toUserId === $userId) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Tidak bisa menyerahkan percakapan ke diri sendiri.',
            ]);
        }

        // Q5 -- field expected_owner WAJIB ada; null / string-kosong =
        // klaim sah 'belum diambil siapa pun' yang diteruskan ke
        // conditional write `<=>`. Nilai lain harus integer valid.
        if (!array_key_exists('expected_owner', $body)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Field expected_owner wajib dikirim.',
            ]);
        }
        $expectedRaw = $body['expected_owner'];
        if ($expectedRaw === null || $expectedRaw === '') {
            $expectedOwner = null;
        } elseif (
            is_int($expectedRaw)
            || (is_string($expectedRaw) && ctype_digit($expectedRaw) && (int) $expectedRaw > 0)
        ) {
            $expectedOwner = (int) $expectedRaw;
        } else {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Field expected_owner tidak valid.',
            ]);
        }

        // (4)+(5) Daftar kasir aktif = satu sumber kebenaran (Q6):
        // dipakai untuk gerbang inisiator 'belum_diambil', validasi
        // target, dan penamaan pemenang pada 409.
        $daftarKasir  = (new UserModel())->daftarKasirAktif();
        $idKasirAktif = array_map('intval', array_column($daftarKasir, 'id'));

        // (4) Gerbang inisiator (P-05/Q1). TASK-202 (REQ-007/CR-03 = A,
        // LOCKED): pengecualian tanpa pemilik dipersempit ke tab
        // `belum_diambil` (queue_status), BUKAN sekadar `assigned_to IS NULL`
        // -- supaya percakapan tanpa pemilik di tab lain (mis. `menunggu`/
        // `ditunda` akibat lepasPercakapan) tidak bisa diserahkan diam-diam.
        // `$computed` sudah tersedia (DEP-01), tanpa query tambahan.
        $inisiatorDiizinkan = $assignedTo !== null
            ? ($assignedTo === $userId)
            : (($computed['queue_status'] ?? null) === 'belum_diambil' && in_array($userId, $idKasirAktif, true));
        if (!$inisiatorDiizinkan) {
            // Pesan 403 punya TIGA cabang (mengikuti state SERVER, bukan
            // klaim klien). Cabang (i)/(ii) verbatim (locked E04(c)/E04(b));
            // cabang (iii) baru agar kasir aktif di tab non-belum_diambil
            // tidak disesatkan pesan (ii).
            if ($assignedTo !== null) {
                $pesan403 = 'Hanya staff yang sedang menangani percakapan ini yang bisa menyerahkannya.';
            } elseif (($computed['queue_status'] ?? null) === 'belum_diambil') {
                $pesan403 = 'Hanya kasir aktif yang bisa menyerahkan percakapan yang belum diambil.';
            } else {
                $pesan403 = 'Percakapan tanpa pemilik hanya bisa diserahkan dari tab Belum Diambil. Ambil dulu percakapan ini.';
            }

            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $pesan403,
            ]);
        }

        // (5) Target wajib kasir aktif (P-03): admin, unknown, inactive
        // semuanya 403.
        if (!in_array($toUserId, $idKasirAktif, true)) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => 'Target Handoff harus kasir aktif.',
            ]);
        }
        $target = null;
        foreach ($daftarKasir as $kandidat) {
            if ((int) $kandidat['id'] === $toUserId) {
                $target = $kandidat;
                break;
            }
        }

        // (6) Fail-fast 409 (REQ-008/CR-04 = A1, LOCKED): bila klaim klien
        // `expected_owner` TIDAK sama dengan `assigned_to` yang dibaca server
        // saat ini, conditional write MUSTAHIL menang -- jadi jawab 409 di
        // sini, SEBELUM transaksi, tanpa menulis apa pun. Diletakkan SETELAH
        // kedua gerbang 403 (Q3) supaya non-assignee tetap 403 dan nama
        // pemilik tidak bocor ke non-assignee.
        if ($expectedOwner !== $assignedTo) {
            return $this->balas409KepemilikanBasi($assignedTo);
        }

        // (7) Transaksi grup inbox (REQ-H09): conditional write + insert
        // riwayat atomik. ConversationHandoffModel juga memakai grup
        // 'inbox', jadi transBegin() mencakup kedua langkah.
        $db  = \Config\Database::connect('inbox');
        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        $db->transBegin();

        try {
            // Conditional write NULL-safe (REQ-C01): hanya menang bila
            // pemilik SAAT INI == expected_owner yang dilihat klien.
            $db->query(
                'UPDATE `conversations`
                    SET `assigned_to` = ?, `updated_at` = ?
                  WHERE `id` = ? AND `assigned_to` <=> ?',
                [$toUserId, $now, $conversationId, $expectedOwner]
            );
            $affected = $db->affectedRows();

            if ($affected === 0) {
                // Kalah race/state-reload (REQ-C02): tanpa perubahan,
                // tanpa insert, 409 menyebut pemilik sah + id-nya.
                $db->transRollback();

                $conversationTerkini = $conversationModel->find($conversationId);
                $currentOwnerId = $conversationTerkini['assigned_to'] !== null
                    ? (int) $conversationTerkini['assigned_to']
                    : null;

                return $this->balas409KepemilikanBasi($currentOwnerId);
            }

            // Riwayat Handoff (REQ-H07): from = pemilik sebelum write
            // (NULL bila sebelumnya belum diambil, K-06); initiated_by
            // SELALU id sesi -- boleh beda dari from pada kasus unassigned.
            $handoffId = (new ConversationHandoffModel())->insertHandoff([
                'conversation_id'      => $conversationId,
                'from_user_id'         => $assignedTo,
                'to_user_id'           => $toUserId,
                'initiated_by_user_id' => $userId,
                'summary'              => $summary,
                'next_action'          => $nextAction,
                'note'                 => $note,
                'created_at'           => $now,
            ]);

            // TB-02/TASK-006 hardening residual: dengan DBDebug=false
            // (produksi) CI4 mengembalikan false alih-alih melempar
            // exception, sehingga insert yang gagal akan lolos diam-diam
            // sebagai "sukses" tanpa baris riwayat. id <= 0 berarti TIDAK
            // ada baris tersimpan -- perlakukan sama seperti insert gagal
            // supaya jaminan AC-C03/REQ-H09 tidak bergantung pada konfigurasi.
            if ($handoffId <= 0) {
                throw new \RuntimeException('insertHandoff tidak menyimpan baris riwayat.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            // Insert riwayat gagal -> rollback, ownership tetap utuh
            // (REQ-H09 / AC-C03).
            $db->transRollback();
            log_message('error', "Inbox::handoffPercakapan gagal, transaksi di-rollback. conversation_id={$conversationId}, error={$e->getMessage()}");

            return $this->response->setStatusCode(500)->setJSON([
                'status'  => 'error',
                'message' => 'Gagal menyimpan riwayat Handoff, percakapan tidak berpindah.',
            ]);
        }

        $targetNama = ($target['inisial'] ?? null) ?: ('Kasir #' . $toUserId);
        log_message('info', "Inbox::handoffPercakapan sukses. conversation_id={$conversationId}, from={$assignedTo}, to={$toUserId}, initiated_by={$userId}, handoff_id={$handoffId}");

        // Sukses = envelope tutupPercakapan() (DEP-05/GUD-H01) + id
        // pemilik baru & id riwayat (Spec Section 4.3).
        $updated = $this->attachAssignedNames([$conversationModel->find($conversationId)])[0];
        $updated = $conversationModel->withComputedStatus([$updated])[0];

        return $this->response->setStatusCode(200)->setJSON([
            'status'       => 'success',
            'message'      => "Percakapan berhasil diserahkan ke {$targetNama}.",
            'conversation' => $updated,
            'to_user_id'   => $toUserId,
            'handoff_id'   => $handoffId,
        ]);
    }

    /**
     * Bangun respons 409 "kepemilikan basi" (REQ-C02) dari id pemilik yang
     * SUDAH dibaca pemanggil -- helper ini TIDAK melakukan query ulang
     * kepemilikan (tanpa ConversationModel::find() di dalamnya). Nama
     * pemilik diresolusi via UserModel dengan fallback 'User #{id}' supaya
     * body 409 tetap byte-identical dengan jalur kalah conditional write.
     *
     * Dua pemanggil: jalur kalah conditional write (race, TASK-108) dan
     * jalur fail-fast (Fase 2, TASK-201).
     */
    private function balas409KepemilikanBasi(?int $currentOwnerId)
    {
        $pemilik = $currentOwnerId !== null ? (new UserModel())->find($currentOwnerId) : null;
        $namaPemilik = $pemilik
            ? ($pemilik['inisial'] ?: $pemilik['username'])
            : 'User #' . $currentOwnerId;

        return $this->response->setStatusCode(409)->setJSON([
            'status'           => 'error',
            'message'          => $currentOwnerId !== null
                ? "Percakapan ini sudah ditangani oleh {$namaPemilik}."
                : 'Percakapan ini sudah berpindah, silakan muat ulang daftar.',
            'current_owner_id' => $currentOwnerId,
        ]);
    }

    /**
     * GET /inbox/percakapan/(:num)/handoff
     *
     * Riwayat penyerahan (Handoff) satu percakapan -- TERBARU DULU, cap
     * 50 entri (REQ-H08/P-04). Endpoint KHUSUS: `GET /inbox/api/
     * conversations/(:num)/messages` sengaja TIDAK diubah supaya thread
     * pesan tidak pernah tercampur riwayat Handoff.
     *
     * Gerbang baca cukup filter `auth` (Q7/PRD GH-006: riwayat "bisa
     * dibaca kembali oleh staff") -- BEDA dari jalur TULIS
     * (handoffPercakapan) yang mensyaratkan assignee/`belum_diambil`.
     * 404 hanya untuk id percakapan yang tidak dikenal.
     */
    /**
     * GET /inbox/api/balasan-template (TODO-R1)
     *
     * Daftar Template Balasan Cepat untuk composer Inbox -- read-only,
     * admin+kasir (bukan route CRUD, lihat Routes.php). gambar_url
     * dibangun di sini (bukan bare filename) karena ini JSON API
     * dikonsumsi JavaScript, bukan view PHP yang punya base_url()
     * inline -- lihat desain §8 poin 3.
     */
    public function apiBalasanTemplate()
    {
        $templates = (new BalasanTemplateModel())->orderBy('nama', 'ASC')->findAll();

        return $this->response->setJSON([
            'status'    => 'success',
            'templates' => array_map(function ($t) {
                return [
                    'id'         => $t['id'],
                    'nama'       => $t['nama'],
                    'teks'       => $t['teks'],
                    'gambar_url' => $t['gambar_filename']
                        ? base_url('/foto-template/' . $t['gambar_filename'])
                        : null,
                ];
            }, $templates),
        ]);
    }

    public function apiHandoffs($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();

        if (!$conversationModel->find($conversationId)) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $limit = 50;

        return $this->response->setJSON([
            'status'   => 'success',
            'handoffs' => (new ConversationHandoffModel())->forConversation($conversationId, $limit),
            'limit'    => $limit,
        ]);
    }





    /**
     * POST /inbox/percakapan/(:num)/hapus
     *
     * Hapus satu conversation dari aulia_inboxdb -- TIDAK
     * menghapus/mempengaruhi apa pun di WhatsApp maupun di Gateway
     * (Gateway tidak menyimpan riwayat percakapan sama sekali, jadi
     * tidak ada yang perlu disinkronkan ke sana).
     *
     * Tahap D -- SOFT delete (bukan lagi hard delete): identitas
     * customer yang sudah dikonfirmasi (nomor asli, nama benar) hidup
     * di baris `conversations` itu sendiri (tidak ada tabel
     * `customers` terpisah), jadi hard delete permanen menghilangkan
     * identitas itu tanpa bisa dipulihkan. deleted_at diisi
     * ($useSoftDeletes=true di ConversationModel), baris `messages`
     * TIDAK ikut disentuh (tetap ada, cuma "tersembunyi" karena induk
     * conversation-nya soft-deleted). Kalau customer yang sama kirim
     * pesan baru, ConversationModel::resolveConversationId() otomatis
     * menghidupkan kembali lewat revive() -- lihat catatan di sana.
     *
     * Guard admin-only + wajib status='closed' -- sesuai kesepakatan
     * sejak docs/CHAT.md awal, baru ditegakkan di kode sekarang
     * (Tahap D). Soft-delete di atas adalah jaring pengaman kalau ini
     * tetap terjadi, tapi guard ini mencegah dari awal.
     */
    public function hapusPercakapan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        if ((string) session()->get('role') !== 'admin') {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => 'Hanya admin yang bisa menghapus percakapan.',
            ]);
        }

        // REQ-007 -- grup dikecualikan dari syarat "harus closed": grup
        // tidak pernah bisa mencapai status='closed' (Tutup tidak
        // dirender/CON-001, endpoint tutupPercakapan() menolak 403/CON-004,
        // tidak ada reopen manual), jadi syarat ini akan membuat Hapus
        // SELALU gagal 409 untuk grup kalau tidak dikecualikan. Gate
        // admin-only di atas TIDAK berubah.
        if (($conversation['jid_type'] ?? null) !== 'group' && $conversation['status'] !== 'closed') {
            return $this->response->setStatusCode(409)->setJSON([
                'status'  => 'error',
                'message' => 'Percakapan harus ditutup (Selesai) dulu sebelum bisa dihapus.',
            ]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        $conversationModel->delete($conversationId); // sekarang SOFT delete (Tahap D)

        $userId = (int) session()->get('id_user');
        log_message('info', "Inbox::hapusPercakapan sukses. conversation_id={$conversationId}, chat_id={$conversation['chat_id']}, dihapus_oleh_user_id={$userId}");

        return $this->response->setStatusCode(200)->setJSON([
            'status'          => 'success',
            'conversation_id' => $conversationId,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/ambil
     *
     * Kasir/admin secara eksplisit "mengambil" satu conversation --
     * menandai dirinya sebagai penanggung jawab (assigned_to), supaya
     * staff lain tahu percakapan ini sedang ditangani dan (lewat
     * cekOwnership()) tidak bisa ikut membalas/menghapusnya tanpa
     * sepengetahuan. Beda dari auto-assign di kirimKeConversation()/
     * kirimMedia() (yang baru assign SETELAH benar-benar membalas) --
     * ini dipakai untuk "klaim duluan" sebelum sempat membalas apa pun,
     * mis. supaya tidak ada 2 kasir mengetik balasan bersamaan.
     *
     * Kalau sudah ditangani orang lain: admin boleh mengambil alih
     * (override), kasir non-admin ditolak dengan pesan jelas siapa
     * yang sedang menangani.
     *
     * --- Tahap 2: race condition (dua staff menekan "Ambil" hampir
     * bersamaan) ---
     * Versi lama cuma find() lalu update() terpisah -- dua request yang
     * datang nyaris bersamaan bisa SAMA-SAMA lolos pengecekan
     * "assigned_to masih NULL" (dibaca sebelum salah satu sempat
     * menyimpan), lalu SAMA-SAMA menganggap dirinya berhasil mengambil.
     * Diperbaiki dengan SATU UPDATE ber-syarat (`WHERE assigned_to IS
     * NULL`, atau tanpa syarat untuk admin/override) -- MySQL mengunci
     * baris per statement UPDATE, jadi kalau dua request bentrok, hanya
     * SATU yang benar-benar mengubah baris (`affectedRows() === 1`);
     * yang kalah otomatis dapat 0 baris berubah, TANPA perlu locking
     * aplikasi tambahan.
     */
    public function ambilPercakapan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        $userId = (int) session()->get('id_user');
        $role   = (string) session()->get('role');
        $assignedTo = $conversation['assigned_to'] ? (int) $conversation['assigned_to'] : null;

        // Idempotent: sudah milik sendiri -- tidak perlu race-check,
        // langsung sukses (mis. klik "Ambil" dobel karena koneksi lambat).
        if ($assignedTo === $userId) {
            return $this->response->setStatusCode(200)->setJSON([
                'status'          => 'success',
                'conversation_id' => $conversationId,
            ]);
        }

        // Non-admin: cek izin dulu -- klaim biasa (unassigned) ATAU
        // takeover (owner off-shift / user = Shift Leader saat ini).
        // Admin selalu boleh (override), tanpa cek tambahan.
        if ($role !== 'admin' && !$this->bisaAmbilPercakapan($userId, $role, $conversation)) {
            $penangan = $assignedTo ? (new UserModel())->find($assignedTo) : null;
            $namaPenangan = $penangan ? ($penangan['inisial'] ?: $penangan['username']) : ('User #' . $assignedTo);

            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => "Percakapan ini sedang ditangani oleh {$namaPenangan}. Hanya {$namaPenangan}, Shift Leader, atau admin yang bisa mengambil alih.",
            ]);
        }

        $db = \Config\Database::connect('inbox');
        $builder = $db->table('conversations')->where('id', $conversationId);

        // Guard race berbasis nilai owner LAMA (dibaca dari find() di
        // atas): non-admin HANYA menang kalau baris masih persis seperti
        // yang dia lihat -- `assigned_to IS NULL` untuk klaim, atau
        // `assigned_to = <owner lama>` untuk takeover. Admin sengaja
        // tanpa syarat (override/take over selalu diizinkan).
        if ($role !== 'admin') {
            if ($assignedTo === null) {
                $builder->where('assigned_to', null);
            } else {
                $builder->where('assigned_to', $assignedTo);
            }
        }

        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
        $builder->update([
            'assigned_to' => $userId,
            'updated_at'  => $now,
        ]);
        $affected = $db->affectedRows();

        if ($affected === 0) {
            // Kalah race (atau memang sudah dipegang orang lain sejak
            // awal) -- re-fetch untuk kasih tahu siapa yang menangani.
            $conversationTerkini = $conversationModel->find($conversationId);
            $assignedTerkini = $conversationTerkini['assigned_to'] ? (int) $conversationTerkini['assigned_to'] : null;

            $penangan = $assignedTerkini ? (new UserModel())->find($assignedTerkini) : null;
            $namaPenangan = $penangan ? ($penangan['inisial'] ?: $penangan['username']) : ('User #' . $assignedTerkini);

            return $this->response->setStatusCode(409)->setJSON([
                'status'  => 'error',
                'message' => $assignedTerkini
                    ? "Percakapan ini sudah diambil oleh {$namaPenangan}."
                    : 'Gagal mengambil percakapan, silakan coba lagi.',
            ]);
        }

        log_message('info', "Inbox::ambilPercakapan sukses. conversation_id={$conversationId}, user_id={$userId}");

        return $this->response->setStatusCode(200)->setJSON([
            'status'          => 'success',
            'conversation_id' => $conversationId,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/lepas
     *
     * Kebalikan dari ambilPercakapan() -- kosongkan assigned_to
     * supaya conversation ini kembali "bebas" (boleh diambil/dibalas
     * siapa saja lagi). Aturan siapa yang boleh melepas SAMA dengan
     * cekOwnership() (diri sendiri yang menangani, atau admin).
     */
    public function lepasPercakapan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        $conversationModel->update($conversationId, ['assigned_to' => null]);

        log_message('info', "Inbox::lepasPercakapan sukses. conversation_id={$conversationId}, user_id=" . (int) session()->get('id_user'));

        return $this->response->setStatusCode(200)->setJSON([
            'status'          => 'success',
            'conversation_id' => $conversationId,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/tandai-dibaca
     *
     * Tandai conversation sudah dilihat oleh yang menangani -- dipakai
     * tombol "Tandai Dibaca" di header thread, supaya response_state
     * tidak lagi 'perlu_dibalas' walau belum ada balasan outgoing baru.
     */
    public function tandaiDibaca($conversationId = null)
    {
        $conversationId = (int) $conversationId;
        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON(['status' => 'error', 'message' => 'Conversation tidak ditemukan.']);
        }

        // CON-004/AC-013 (Grup Tahap 1) -- percakapan grup TIDAK PERNAH boleh
        // ditandai dibaca. Ditaruh SETELAH 404 dan SEBELUM cekOwnership,
        // supaya jawabannya 403 (konsisten dengan endpoint aksi lain) dan
        // last_seen_by_assignee_at TIDAK pernah ditulis.
        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON(['status' => 'error', 'message' => $grupError]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON(['status' => 'error', 'message' => $ownershipError]);
        }

        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
        $conversationModel->update($conversationId, ['last_seen_by_assignee_at' => $now]);

        return $this->response->setStatusCode(200)->setJSON(['status' => 'success', 'conversation_id' => $conversationId]);
    }

    /**
     * POST /inbox/percakapan/(:num)/whatsapp-dibaca
     *
     * WhatsApp read receipt (Arah 1): minta Gateway/Evolution menandai pesan
     * MASUK pelanggan pada percakapan ini sebagai sudah dibaca, supaya WhatsApp
     * mengirim blue tick ke pelanggan.
     *
     * Dipicu klien saat kasir MEMBUKA percakapan dan saat menekan tombol
     * "Tandai Dibaca" -- BUKAN dari polling, supaya tidak spam.
     *
     * BEDA dari `tandaiDibaca()` (state INTERNAL `last_seen_by_assignee_at`):
     * endpoint ini murni untuk WA read receipt dan TIDAK mengubah state internal.
     *
     * FAIL-SOFT: kegagalan Gateway/Evolution TIDAK menggagalkan apa pun --
     * selalu balas 200. Percakapan grup dan chat `@lid` dilewati (Evolution
     * tidak mendukung read untuk keduanya).
     */
    public function whatsappDibaca($conversationId = null)
    {
        $conversationId = (int) $conversationId;
        $conversation = (new ConversationModel())->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON(['status' => 'error', 'message' => 'Conversation tidak ditemukan.']);
        }

        if (($conversation['jid_type'] ?? null) === 'group') {
            return $this->response->setStatusCode(200)->setJSON(['status' => 'success', 'skipped' => 'group', 'requested' => 0]);
        }

        // Otorisasi sama dengan aksi percakapan lain (tandaiDibaca/ambil/tutup).
        // cekOwnership() masih mengizinkan percakapan BELUM diambil
        // (assigned_to NULL), jadi alur "buka percakapan belum diambil" tetap jalan.
        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON(['status' => 'error', 'message' => $ownershipError]);
        }

        $chatId = (string) ($conversation['chat_id'] ?? '');
        // Sinyal LID kanonik = `jid_type === 'lid'` (dipakai UI/ConversationModel);
        // suffix `@lid` dipertahankan sebagai jaring pengaman. Evolution tidak
        // mendukung read untuk LID, jadi keduanya di-skip.
        if (($conversation['jid_type'] ?? null) === 'lid' || str_ends_with($chatId, '@lid')) {
            return $this->response->setStatusCode(200)->setJSON(['status' => 'success', 'skipped' => 'lid', 'requested' => 0]);
        }

        $ids = (new MessageModel())->incomingWaMessageIdsForConversation($conversationId);
        if ($ids === []) {
            return $this->response->setStatusCode(200)->setJSON(['status' => 'success', 'requested' => 0]);
        }

        $config = new InboxConfig();
        if ($config->gatewayBaseUrl === '' || $config->gatewayToken === '') {
            return $this->response->setStatusCode(200)->setJSON(['status' => 'success', 'requested' => 0, 'whatsapp_read' => false]);
        }

        $result = $this->callGatewayMarkRead($config, $chatId, $ids);

        return $this->response->setStatusCode(200)->setJSON([
            'status'        => 'success',
            'requested'     => count($ids),
            'whatsapp_read' => $result['ok'],
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/snooze
     *
     * Follow-up sementara: sembunyikan conversation dari 'perlu_dibalas'
     * sampai waktu tertentu. Body: { "menit": 120 } (0/kosong = batalkan
     * snooze). Otomatis di-reset ke null saat ada incoming baru masuk
     * (lihat InboxGatewayApi::messages()).
     */
    public function snoozePercakapan($conversationId = null)
    {
        $conversationId = (int) $conversationId;
        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON(['status' => 'error', 'message' => 'Conversation tidak ditemukan.']);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON(['status' => 'error', 'message' => $grupError]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON(['status' => 'error', 'message' => $ownershipError]);
        }

        $menit = (int) ($this->request->getJSON(true)['menit'] ?? 0);
        $snoozedUntil = $menit > 0
            ? (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->modify("+{$menit} minutes")->format('Y-m-d H:i:s')
            : null;

        $conversationModel->update($conversationId, ['snoozed_until' => $snoozedUntil]);

        return $this->response->setStatusCode(200)->setJSON(['status' => 'success', 'conversation_id' => $conversationId]);
    }

    /**
     * POST /inbox/percakapan/(:num)/tutup
     *
     * Tahap 1 lifecycle status conversation (docs/aturan-bisnis-CHAT.md
     * Section 12) -- kasir/admin menutup conversation yang sedang OPEN.
     * `status`/`closed_at`/`closed_by` SUDAH ADA di skema sejak Phase 1
     * (migration 2026-09-07-000001_CreateInboxTables.php), tidak ada
     * migration baru.
     *
     * Klik "Tutup" = menutup conversation + MELEPAS kepemilikan. Tidak
     * ada konsep PIC tetap/VIP: `assigned_to` cuma menandai siapa yang
     * sedang menangani percakapan AKTIF, jadi begitu conversation
     * selesai, ownership aktif itu berakhir (`assigned_to = NULL`).
     * Riwayat pesan TETAP UTUH (tidak ada yang dihapus), dan `closed_by`
     * tetap mencatat siapa yang menutup.
     *
     * Reopen (CLOSED -> OPEN) TIDAK punya tombol manual di sini, sesuai
     * spec. Pemicu reopen ada dua:
     *  1. Pesan masuk baru dari customer (lihat InboxGatewayApi::messages(),
     *     memaksa status='open' untuk direction='incoming' TANPA
     *     mengembalikan assigned_to -- percakapan kembali 'belum diambil').
     *  2. Balasan kasir dari POS (teks/balasan/Teruskan/media) lewat
     *     updateSetelahKirimSukses() -- membuka kembali + auto-assign ke
     *     pengirim (keputusan bisnis 2026-10-07).
     * Balasan outgoing yang disinkronkan dari WA Web/HP TIDAK membuka
     * kembali (tetap sync pesan saja).
     *
     * Idempotent: kalau sudah closed, kembalikan sukses apa adanya
     * tanpa menimpa closed_at/closed_by yang sudah tercatat.
     */
    public function tutupPercakapan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        if ($conversation['status'] !== 'closed') {
            $userId = (int) session()->get('id_user');
            $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

            $conversationModel->update($conversationId, [
                'status'      => 'closed',
                'closed_at'   => $now,
                'closed_by'   => $userId,
                // Menutup = mengakhiri kepemilikan aktif (bukan PIC tetap).
                'assigned_to' => null,
            ]);

            log_message('info', "Inbox::tutupPercakapan sukses. conversation_id={$conversationId}, user_id={$userId}");
        }

        $updated = $this->attachResponseState($this->attachBisaDitutup($this->attachBisaDiambil($this->attachAssignedNames([$conversationModel->find($conversationId)]))))[0];

        return $this->response->setStatusCode(200)->setJSON([
            'status'       => 'success',
            'conversation' => $updated,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/profil
     *
     * Task Group 1.5 -- kasir/admin mengubah profil customer secara
     * manual: nama pelanggan (`contact_name`) dan/atau nomor telepon
     * (`manual_phone`). KEDUANYA field informasional/manual -- TIDAK
     * PERNAH ditimpa otomatis oleh event WhatsApp berikutnya (lihat
     * catatan contact_name vs whatsapp_name, phone vs manual_phone di
     * ConversationModel), dan `manual_phone` TIDAK PERNAH dipakai
     * untuk reconciliation/pencarian conversation (nomor yang diketik
     * manusia belum tentu benar-benar nomor WhatsApp yang valid).
     *
     * Boleh mengosongkan salah satu/kedua field (kirim string kosong)
     * untuk menghapus data yang salah -- bukan wajib diisi keduanya.
     */
    public function updateCustomerProfile($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        $customerNameRaw = trim((string) ($this->request->getPost('customer_name') ?? ''));
        $phoneRaw        = trim((string) ($this->request->getPost('phone') ?? ''));

        if (strlen($customerNameRaw) > 255) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Nama pelanggan terlalu panjang (maksimal 255 karakter).',
            ]);
        }

        $manualPhone = null;
        if ($phoneRaw !== '') {
            $manualPhone = PhoneNumber::normalize($phoneRaw);

            if ($manualPhone === null) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'message' => 'Format nomor telepon tidak dikenali. Gunakan format 08xx, 62xx, atau +62xx.',
                ]);
            }
        }

        $userId = (int) session()->get('id_user');
        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        $conversationModel->update($conversationId, [
            'contact_name'       => $customerNameRaw !== '' ? $customerNameRaw : null,
            'manual_phone'       => $manualPhone,
            'profile_updated_at' => $now,
            'profile_updated_by' => $userId,
        ]);

        log_message('info', "Inbox::updateCustomerProfile sukses. conversation_id={$conversationId}, user_id={$userId}");

        $updated = $this->attachAssignedNames([$conversationModel->find($conversationId)])[0];

        return $this->response->setStatusCode(200)->setJSON([
            'status'       => 'success',
            'conversation' => $updated,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/konfirmasi-nomor
     *
     * Revisi LID-FIRST -> PN-LATER (Task Group 1.5) -- jalur FALLBACK
     * MANUAL untuk kasus @lid yang belum bisa direkonsiliasi otomatis
     * (Gateway tidak berhasil resolve LID lewat onWhatsApp(), atau
     * belum ada pesan PN yang masuk sama sekali dari nomor itu).
     * Kasir/admin secara SADAR & EKSPLISIT mengkonfirmasi "nomor ini
     * benar-benar nomor WhatsApp customer di percakapan ini".
     *
     * BEDA PENTING dari updateCustomerProfile() (edit nama/nomor
     * biasa): endpoint itu menulis ke `manual_phone` (informasional,
     * TIDAK PERNAH dipakai reconciliation). Endpoint INI menulis ke
     * `phone` (kolom yang SAMA dipakai reconciliation otomatis) --
     * begitu dikonfirmasi, PESAN PN BERIKUTNYA dengan nomor yang sama
     * akan otomatis nyambung ke conversation ini (lewat
     * ConversationModel::resolveConversationId() langkah 3), TANPA
     * perlu logic baru -- endpoint ini murni "isi phone dengan sengaja
     * oleh manusia", bukan mekanisme merge terpisah.
     *
     * SENGAJA TIDAK menggabungkan/memindahkan message dari conversation
     * lain mana pun -- kalau nomor ini KEBETULAN sudah terpakai di
     * conversation lain, request ini DITOLAK (409) dengan info
     * conversation itu, supaya kasir bisa pindah ke sana sendiri
     * (mencegah 2 conversation punya `phone` yang sama, yang akan
     * membuat pencarian nomor jadi ambigu).
     */
    public function konfirmasiNomorWhatsapp($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $grupError,
            ]);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        $phoneRaw = trim((string) ($this->request->getPost('phone') ?? ''));

        if ($phoneRaw === '') {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Nomor telepon wajib diisi untuk konfirmasi.',
            ]);
        }

        $canonicalPhone = PhoneNumber::normalize($phoneRaw);

        if ($canonicalPhone === null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Format nomor telepon tidak dikenali. Gunakan format 08xx, 62xx, atau +62xx.',
            ]);
        }

        // Cegah 2 conversation punya `phone` ter-verifikasi yang sama --
        // kalau sudah dipakai conversation LAIN, tolak & arahkan ke sana
        // (bukan menggabungkan otomatis -- kasir yang putuskan sendiri).
        $existingWithPhone = $conversationModel->where('phone', $canonicalPhone)
            ->where('id !=', $conversationId)
            ->first();

        if ($existingWithPhone) {
            $namaLain = $existingWithPhone['contact_name'] ?: $existingWithPhone['whatsapp_name'] ?: $existingWithPhone['chat_id'];

            return $this->response->setStatusCode(409)->setJSON([
                'status'  => 'error',
                'message' => "Nomor ini sudah terhubung ke percakapan lain ({$namaLain}, #{$existingWithPhone['id']}). Pindah ke percakapan itu, jangan konfirmasi dobel.",
                'conversation_id_lain' => (int) $existingWithPhone['id'],
            ]);
        }

        $userId = (int) session()->get('id_user');
        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        $conversationModel->update($conversationId, [
            'phone'              => $canonicalPhone,
            'profile_updated_at' => $now,
            'profile_updated_by' => $userId,
        ]);

        log_message('info', "Inbox::konfirmasiNomorWhatsapp sukses (KONFIRMASI MANUAL). conversation_id={$conversationId}, phone={$canonicalPhone}, user_id={$userId}");

        $updated = $this->attachAssignedNames([$conversationModel->find($conversationId)])[0];

        return $this->response->setStatusCode(200)->setJSON([
            'status'       => 'success',
            'conversation' => $updated,
        ]);
    }

    /**
     * POST /inbox/percakapan/(:num)/buat-pesanan
     *
     * Inbox -> Kasir. Menautkan percakapan ke satu baris `pelanggan` (DB
     * default) -- memakai yang sudah ada (tautan lama atau nomor sama) atau
     * membuat baru -- lalu mengembalikan URL Kasir yang dipahami
     * restorePelangganFromUrl() (kasir-shared.js).
     *
     * Sejak 2026-10-18 endpoint ini DUA FASE (opsional `nama`):
     * - fase 1 (tanpa `nama`): hanya mencari. Bila pelanggan sudah ada dan
     *   namanya sudah sesuai format `NAMA 4DIGIT`, langsung sukses seperti
     *   dulu. Bila belum, jawab `butuh_nama` TANPA MENULIS APA PUN (itu yang
     *   membuat tombol Batal di browser benar-benar tidak berefek).
     * - fase 2 (dengan `nama`): validasi + tulis. Baru dibuat (INSERT) atau
     *   diperbarui (UPDATE nama, dan no_hp hanya bila masih kosong).
     * Lihat docs/requirements/2026-10-18-buat-pesanan-konfirmasi-nama-dan-tab-utama.md
     * dan docs/design/2026-10-18-buat-pesanan-konfirmasi-nama-dan-tab-utama.md.
     *
     * Aturan identitas (keputusan Gate 2, opsi A): tautan
     * `conversations.pelanggan_id` yang sudah ada SELALU menang, walau
     * nomornya beda dengan nomor percakapan. Nomor yang berbeda hanya berarti
     * "orang lain" saat pencarian lewat nomor, bukan untuk memutus tautan.
     *
     * Dua DB berbeda, jadi tidak bisa atomik. Baris conversation dikunci
     * (SELECT ... FOR UPDATE, grup inbox) selama cari-atau-buat + tautkan,
     * supaya klik ganda / dua kasir tidak membuat pelanggan ganda. Kalau
     * penulisan tautan gagal setelah pelanggan baru dibuat, pelanggan itu
     * dihapus lagi (best-effort).
     */
    public function buatPesanan($conversationId = null)
    {
        $conversationId = (int) $conversationId;

        $conversationModel = new ConversationModel();
        $conversation = $conversationModel->find($conversationId);

        if (!$conversation) {
            return $this->buatPesananError(404, 'Conversation tidak ditemukan.');
        }

        $grupError = $this->cekBukanGrup($conversation);
        if ($grupError) {
            return $this->buatPesananError(403, $grupError);
        }

        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->buatPesananError(403, $ownershipError);
        }

        // `nama` kosong = fase 1 (hanya cek). Field ini SENGAJA tidak pernah
        // dianggap "nama final" kalau hanya berisi spasi.
        $namaInput = $this->request->getPost('nama');
        $namaInput = is_string($namaInput) ? $namaInput : null;

        $pelangganModel = new \App\Models\PelangganModel();
        $db             = $conversationModel->db;
        $pelangganBaruId = null;

        $db->transBegin();

        try {
            $row = $db->query(
                'SELECT * FROM conversations WHERE id = ? AND deleted_at IS NULL FOR UPDATE',
                [$conversationId]
            )->getRowArray();

            if (!$row) {
                $db->transRollback();

                return $this->buatPesananError(404, 'Conversation tidak ditemukan.');
            }

            $pelanggan = null;

            // 1. Tautan yang sudah ada; id yang menggantung (pelanggan sudah
            // dihapus) dianggap belum tertaut. Tautan menang atas nomor.
            if (!empty($row['pelanggan_id'])) {
                $pelanggan = $pelangganModel->find((int) $row['pelanggan_id']);
            }

            // 2. Nomor sama dengan pelanggan yang sudah ada. Nomor @lid yang
            // belum terverifikasi (phone & manual_phone kosong) tidak pernah
            // ditebak.
            $nomor = $this->nomorTerverifikasiPercakapan($row);

            if (!$pelanggan && $nomor !== null) {
                $pelanggan = $pelangganModel->findByNomor($nomor);
            }

            // Digit acuan: nomor pelanggan itu sendiri bila sudah punya
            // (jangan pernah menimpa no_hp orang lain), kalau tidak ada pakai
            // nomor percakapan.
            $digit = null;
            if ($pelanggan) {
                $nomorPelanggan = PhoneNumber::normalize((string) ($pelanggan['no_hp'] ?? ''));
                $digit          = $nomorPelanggan !== null ? substr($nomorPelanggan, -4) : null;
            }
            if ($digit === null && $nomor !== null) {
                $digit = substr($nomor, -4);
            }

            // --- Fase 1: belum ada nama dari kasir -----------------------
            if ($namaInput === null) {
                if ($pelanggan && $this->namaPelangganSesuaiFormat((string) ($pelanggan['nama'] ?? ''), $digit)) {
                    // Nama sudah standar: tidak ada yang perlu dikoreksi,
                    // tetapi tautan tetap disimpan (perilaku lama: percakapan
                    // yang ketemu pelanggannya lewat nomor harus tertaut).
                    if ((int) ($row['pelanggan_id'] ?? 0) !== (int) $pelanggan['id']) {
                        if (!$conversationModel->update($conversationId, ['pelanggan_id' => (int) $pelanggan['id']])) {
                            throw new \RuntimeException('Gagal menautkan pelanggan ke percakapan.');
                        }
                    }

                    if ($db->transStatus() === false) {
                        throw new \RuntimeException('Transaksi inbox gagal.');
                    }

                    $db->transCommit();

                    log_message('info', "Inbox::buatPesanan sukses (tanpa koreksi nama). conversation_id={$conversationId}, pelanggan_id={$pelanggan['id']}, user_id=" . (int) session()->get('id_user'));

                    return $this->buatPesananSukses($conversationId, $pelanggan, false, $row);
                }

                $db->transRollback(); // tidak ada yang ditulis, lepaskan kunci

                if ($digit === null) {
                    return $this->buatPesananError(422, 'Nomor WhatsApp pelanggan ini belum terverifikasi. Konfirmasi nomornya dulu sebelum membuat pesanan.');
                }

                $namaAcuan = $pelanggan ? (string) ($pelanggan['nama'] ?? '') : '';
                if ($namaAcuan === '') {
                    $namaAcuan = (string) ($row['contact_name'] ?? '');
                }
                if (trim($namaAcuan) === '') {
                    $namaAcuan = (string) ($row['whatsapp_name'] ?? '');
                }

                $usulan = mb_substr($this->bersihkanNamaPelanggan($namaAcuan, $digit), 0, 95);

                // Nama profil terlalu pendek (mis. "A") bukan saran yang
                // layak -- kolom nama dibiarkan kosong agar kasir mengetik.
                if (mb_strlen($usulan) < 2) {
                    $usulan = '';
                }

                // Nama chat sama dengan pelanggan lama TANPA nomor: bisa orang
                // yang sama. Jangan menebak -- kasir yang memutuskan.
                if (!$pelanggan && $usulan !== '') {
                    $kandidat = $pelangganModel->findTanpaNomorByNama($usulan);
                    if ($kandidat) {
                        return $this->response->setStatusCode(200)->setJSON([
                            'status'      => 'butuh_tautan',
                            'kandidat'    => ['id' => (int) $kandidat['id'], 'nama' => (string) $kandidat['nama']],
                            'nama_usulan' => $usulan,
                            'digit'       => $digit,
                            'csrf'        => csrf_hash(),
                        ]);
                    }
                }

                return $this->response->setStatusCode(200)->setJSON([
                    'status'        => 'butuh_nama',
                    'pelanggan_id'  => $pelanggan ? (int) $pelanggan['id'] : null,
                    'nama_usulan'   => $usulan,
                    'digit'         => $digit,
                    'csrf'          => csrf_hash(),
                ]);
            }

            // --- Fase 2: nama dari kasir --------------------------------
            if ($digit === null) {
                $db->transRollback();

                return $this->buatPesananError(422, 'Nomor WhatsApp pelanggan ini belum terverifikasi. Konfirmasi nomornya dulu sebelum membuat pesanan.');
            }

            // Kasir memilih "orang yang sama": pakai pelanggan lama itu, tapi
            // HANYA bila memang masih tanpa nomor (tidak menimpa nomor orang).
            $tautkanId = filter_var($this->request->getPost('tautkan_id'), FILTER_VALIDATE_INT);
            if (!$pelanggan && $tautkanId !== false && $tautkanId > 0) {
                $lama = $pelangganModel->find($tautkanId);
                if (!$lama || trim((string) ($lama['no_hp'] ?? '')) !== '') {
                    $db->transRollback();

                    return $this->buatPesananError(409, 'Pelanggan itu sudah berubah (kini punya nomor atau terhapus). Ulangi dari awal.');
                }
                $pelanggan = $lama;
            }

            $namaBersih = $this->bersihkanNamaPelanggan($namaInput, $digit);

            if (mb_strlen($namaBersih) < 2) {
                $db->transRollback();

                return $this->buatPesananError(422, 'Nama pelanggan minimal 2 karakter (huruf/angka).');
            }

            if (mb_strlen($namaBersih) > 95) {
                $db->transRollback();

                return $this->buatPesananError(422, 'Nama pelanggan maksimal 95 karakter (4 digit nomor ditambahkan otomatis).');
            }

            // Digit SELALU dari server, tidak pernah dari input browser.
            $namaFinal = $namaBersih . ' ' . $digit;

            $bentrok = $pelangganModel->findByName($namaFinal, $pelanggan ? (int) $pelanggan['id'] : null);
            if ($bentrok) {
                $db->transRollback();

                return $this->buatPesananError(409, "Sudah ada pelanggan bernama \"{$namaFinal}\" dengan nomor berbeda. Ubah namanya, atau pilih pelanggan itu langsung di halaman Kasir.");
            }

            if (!$pelanggan) {
                $baruId = $pelangganModel->insert([
                    'nama'   => $namaFinal,
                    'no_hp'  => $nomor !== null ? '0' . substr($nomor, 2) : null,
                    'diskon' => 0,
                ]);

                if (!$baruId) {
                    throw new \RuntimeException('Insert pelanggan tidak menyimpan baris.');
                }

                $pelangganBaruId = (int) $baruId;
                $pelanggan       = $pelangganModel->find($pelangganBaruId);

                if (!$pelanggan) {
                    throw new \RuntimeException('Pelanggan baru tidak terbaca setelah insert.');
                }
            } else {
                // Pelanggan lama: nama selalu dikoreksi. `no_hp` HANYA diisi
                // kalau masih kosong -- nomor orang lain tidak pernah ditimpa.
                $ubah = ['nama' => $namaFinal];

                if (trim((string) ($pelanggan['no_hp'] ?? '')) === '' && $nomor !== null) {
                    $ubah['no_hp'] = '0' . substr($nomor, 2);
                }

                if (!$pelangganModel->update((int) $pelanggan['id'], $ubah)) {
                    throw new \RuntimeException('Gagal memperbarui nama pelanggan.');
                }

                $pelanggan = $pelangganModel->find((int) $pelanggan['id']);

                if (!$pelanggan) {
                    throw new \RuntimeException('Pelanggan tidak terbaca setelah update.');
                }
            }

            if ((int) ($row['pelanggan_id'] ?? 0) !== (int) $pelanggan['id']) {
                if (!$conversationModel->update($conversationId, ['pelanggan_id' => (int) $pelanggan['id']])) {
                    throw new \RuntimeException('Gagal menautkan pelanggan ke percakapan.');
                }
            }

            if ($db->transStatus() === false) {
                throw new \RuntimeException('Transaksi inbox gagal.');
            }

            $db->transCommit();
        } catch (\Throwable $e) {
            $db->transRollback();

            if ($pelangganBaruId !== null) {
                $pelangganModel->delete($pelangganBaruId);
            }

            log_message('error', "Inbox::buatPesanan gagal. conversation_id={$conversationId}, error={$e->getMessage()}");

            return $this->buatPesananError(500, 'Gagal menyiapkan pesanan. Silakan coba lagi.');
        }

        $userId = (int) session()->get('id_user');
        log_message('info', "Inbox::buatPesanan sukses. conversation_id={$conversationId}, pelanggan_id={$pelanggan['id']}, baru=" . ($pelangganBaruId !== null ? '1' : '0') . ", nama=\"{$pelanggan['nama']}\", user_id={$userId}");

        return $this->buatPesananSukses($conversationId, $pelanggan, $pelangganBaruId !== null, $row);
    }

    /**
     * Balasan sukses endpoint buat-pesanan. `dari_inbox=1` memberi tahu Kasir
     * bahwa keranjang tersimpan (sessionStorage) harus DIBUANG, karena kasir
     * datang dengan pesanan baru -- lihat kasir-shared.js.
     */
    private function buatPesananSukses(int $conversationId, array $pelanggan, bool $pelangganBaru, array $row = [])
    {
        $query = [
            'pelanggan_id'     => (int) $pelanggan['id'],
            'pelanggan_nama'   => $pelanggan['nama'],
            'pelanggan_telp'   => $pelanggan['no_hp'] ?? '',
            'pelanggan_diskon' => $pelanggan['diskon'] ?? 0,
            'dari_inbox'       => 1,
        ];

        // Atas nama: nama chat (kontak, lalu profil WA) bila beda dari nama dasar
        // pelanggan -- mis. chat "Alby" tapi nomor milik SUHERMAN 1234.
        $namaChat = trim((string) ($row['contact_name'] ?? ''));
        if ($namaChat === '') {
            $namaChat = trim((string) ($row['whatsapp_name'] ?? ''));
        }
        $namaChat = mb_substr($this->bersihkanNamaPelanggan($namaChat, null), 0, 95);
        if (mb_strlen($namaChat) >= 2
            && \App\Libraries\PelangganResolver::namaDasar($namaChat) !== \App\Libraries\PelangganResolver::namaDasar((string) $pelanggan['nama'])) {
            $query['atas_nama'] = mb_convert_case(mb_strtolower($namaChat), MB_CASE_TITLE);
        }

        // Isi keranjang dari saran M.A.R.A: hanya id saran yang ikut URL.
        // Kasir membaca ulang + memvalidasi sendiri, jadi ini cuma penyaring awal.
        $saranId = $this->saranIdUntukKasir($conversationId);
        if ($saranId !== null) {
            $query['saran_id'] = $saranId;
        }

        $query = http_build_query($query);

        return $this->response->setStatusCode(200)->setJSON([
            'status'         => 'success',
            'pelanggan_id'   => (int) $pelanggan['id'],
            'pelanggan_baru' => $pelangganBaru,
            'redirect_url'   => base_url('kasir') . '?' . $query,
            'csrf'           => csrf_hash(),
        ]);
    }

    /**
     * `saran_id` dari POST bila saran itu milik percakapan ini, aktif, belum
     * kedaluwarsa dan punya `cart_items`; selain itu null.
     */
    private function saranIdUntukKasir(int $conversationId): ?int
    {
        $saranId = filter_var($this->request->getPost('saran_id'), FILTER_VALIDATE_INT);
        if ($saranId === false || $saranId <= 0) {
            return null;
        }

        $ada = db_connect('inbox')->table('mara_suggestions')
            ->select('id')
            ->where('id', $saranId)
            ->where('conversation_id', $conversationId)
            ->where('status', 'active')
            ->where('cart_items IS NOT NULL', null, false)
            ->groupStart()
                ->where('expires_at', null)
                ->orWhere('expires_at >', MaraSuggestionModel::nowWib())
            ->groupEnd()
            ->get()
            ->getRowArray();

        return $ada ? $saranId : null;
    }

    /**
     * Nomor percakapan yang TERVERIFIKASI ("62xxx"), atau null.
     *
     * Hanya dua sumber: (a) `phone` (diisi Gateway dari JID asli, atau kasir
     * lewat konfirmasiNomorWhatsapp()), (b) chat_id `pn` berbentuk
     * "<digit>@s.whatsapp.net". `manual_phone` SENGAJA tidak dipakai: itu
     * nomor yang diketik bebas di Edit Profil dan bisa salah. Dipakai untuk
     * mencari pelanggan (perilaku lama), tetapi TIDAK untuk membentuk 4 digit.
     */
    private function nomorTerverifikasiPercakapan(array $row): ?string
    {
        foreach ([$row['phone'] ?? null, $row['manual_phone'] ?? null] as $kandidat) {
            if ($kandidat !== null && $kandidat !== '') {
                $nomor = PhoneNumber::normalize((string) $kandidat);
                if ($nomor !== null) {
                    return $nomor;
                }
            }
        }

        // Fallback untuk percakapan pribadi (`pn`) yang `phone`-nya belum
        // terisi: chat_id berbentuk "<digit>@s.whatsapp.net". Pola dibuat
        // ketat supaya JID dengan sufiks perangkat ("628...:12@...") tidak
        // terbaca sebagai nomor yang salah.
        if (($row['jid_type'] ?? null) === 'pn'
            && preg_match('/^(\d{8,15})@s\.whatsapp\.net$/', (string) ($row['chat_id'] ?? ''), $cocok) === 1
        ) {
            return PhoneNumber::normalize($cocok[1]);
        }

        return null;
    }

    /**
     * Rapikan nama dari kasir/profil menjadi bagian nama saja: buang akhiran
     * 4 digit yang sama dengan nomor (supaya "RULY 7890" tidak jadi
     * "RULY 7890 7890"), HURUF BESAR, spasi dipadatkan, dan hanya karakter
     * yang wajar untuk nama (huruf, angka, spasi, titik, strip, apostrof).
     * Emoji dan simbol dibuang, bukan ditolak -- nama profil WA penuh emoji
     * harus tetap bisa dikoreksi kasir.
     */
    private function bersihkanNamaPelanggan(string $nama, ?string $digit): string
    {
        $nama = preg_replace('/[^\p{L}\p{N} .\-\']+/u', ' ', $nama) ?? '';
        $nama = preg_replace('/\s+/u', ' ', $nama) ?? '';
        $nama = trim($nama, " .-'");

        if ($digit !== null && $digit !== '' && preg_match('/^(.*?)[\s.\-\']*' . preg_quote($digit, '/') . '$/u', $nama, $cocok) === 1) {
            $nama = trim($cocok[1], " .-'");
        }

        return mb_strtoupper($nama);
    }

    /**
     * Nama pelanggan sudah memenuhi standar toko: `NAMA 4DIGIT` huruf besar,
     * dan 4 digit terakhirnya sama dengan nomor HP pelanggan itu.
     */
    private function namaPelangganSesuaiFormat(string $nama, ?string $digit): bool
    {
        if ($digit === null || $digit === '') {
            return false;
        }

        if ($nama !== mb_strtoupper($nama)) {
            return false;
        }

        return preg_match('/^(.+?)[\s.\-\']' . preg_quote($digit, '/') . '$/u', $nama) === 1;
    }

    /**
     * Token CSRF berputar setiap POST yang lolos filter 'csrf'
     * (Security::$regenerate = true), jadi SEMUA balasan endpoint ini --
     * termasuk error -- membawa token baru supaya klik berikutnya tidak 403.
     */
    private function buatPesananError(int $kode, string $pesan)
    {
        return $this->response->setStatusCode($kode)->setJSON([
            'status'  => 'error',
            'message' => $pesan,
            'csrf'    => csrf_hash(),
        ]);
    }

    /**
     * Logic inti kirim pesan (dipakai bersama oleh kirim() dan
     * mulaiPercakapan(), supaya tidak duplikat kode).
     *
     * Alur (persis sesuai spec): cek ownership -> cek Gateway usable
     * -> panggil Gateway HTTP -> HANYA simpan sebagai outgoing 'sent'
     * & update conversation KALAU Gateway konfirmasi sukses. Kalau
     * gagal di titik manapun, TIDAK ada yang disimpan ke database
     * sama sekali -- browser cukup diberi tahu gagal, silakan retry
     * (tidak ada outgoing queue, sesuai spec: "Gateway offline =>
     * reject segera", "tidak boleh membuat outgoing queue").
     *
     * M1 Wave 2 (TASK-017): `operation_id` milik FRONTEND diteruskan apa
     * adanya ke Gateway supaya kirim ulang setelah timeout tidak
     * menggandakan pesan pelanggan (REQ-039), dan baris `messages` hasil
     * kirim di-dedupe lewat `gateway_operation_id` (AC-041). Kunci TIDAK
     * PERNAH dibuat di server (A-4) -- kalau kasir tidak mengirimkannya
     * (mis. halaman dimuat ulang), alur kirim berjalan seperti sebelumnya.
     *
     * Teruskan (Tahap 4, PRN-302): dipecah ke entry point sendiri
     * `kirimTeruskanTeks()` -- method ini HANYA melayani kirim biasa/Balas
     * Pesan, jadi tidak ada `$text` yang diterima-lalu-dibuang. Isi pesan
     * Teruskan SELALU diambil server dari DB pesan sumber (Section 9).
     */
    private function kirimKeConversation(array $conversation, string $text)
    {
        $conversationId = (int) $conversation['id'];

        // Otorisasi DIJALANKAN DULU, sebelum `quoted_message_id` apa pun
        // dibaca -- urutan yang sama persis dengan `kirimMedia()`. Kalau kasir
        // tidak berhak atas percakapan tujuan, jawabannya 403 dan dia TIDAK
        // boleh ikut diberi tahu apakah sebuah pesan di percakapan lain itu
        // ada (SEC-001: endpoint teks tidak boleh menjadi oracle keberadaan
        // pesan lintas-percakapan).
        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        // Balas Pesan (Tahap 3): ID LOKAL `messages.id` pesan yang
        // dikutip -- bukan `wa_message_id`. Client tidak pernah mengirim isi
        // kutipan; server ambil sendiri dari DB (ALT-002, spec Section 4.3).
        $quotedMessageId = (int) ($this->request->getPost('quoted_message_id') ?? 0);
        $quotedMessageId = $quotedMessageId > 0 ? $quotedMessageId : null;

        $kutipan = $this->resolveKutipan($conversationId, $quotedMessageId);

        if ($kutipan['error'] !== null) {
            // 400, bukan 403/404: permintaan tidak valid, dan TIDAK ada kolom
            // snapshot yang ditulis (taksonomi F-D). Kasus gabungan "tidak
            // berhak DAN kutipan tidak valid" sudah dijawab 403 di atas --
            // otorisasi menang (RISK-001).
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => $kutipan['error'],
            ]);
        }

        return $this->kirimTeksViaGateway($conversation, $text, $kutipan['snapshot'], $kutipan['quotedPayload'], false);
    }

    /**
     * Teruskan teks (Tahap 4, REQ-006/REQ-101, PRN-302): entry point khusus
     * aksi Teruskan. Isi pesan SELALU diambil server dari baris sumber
     * (`resolveTeruskan()`), jadi TIDAK PERNAH ada `text` dari browser di sini.
     *
     * Guard `message_type !== 'text'` adalah cermin dari guard
     * `TIPE_TERUSKAN_LAMPIRAN` di `kirimMedia()`: jalur teks hanya menerima
     * sumber teks, lampiran hanya lewat `/inbox/kirim-media` (penegakan dua
     * arah di server, bukan hanya rute UI).
     */
    private function kirimTeruskanTeks(array $conversation, int $forwardFromMessageId)
    {
        $conversationId = (int) $conversation['id'];

        // Otorisasi dulu -- sama seperti kirimKeConversation(), supaya 403
        // tetap menang atas validasi Teruskan (SEC-001).
        $ownershipError = $this->cekOwnership($conversation, (int) session()->get('id_user'), (string) session()->get('role'));
        if ($ownershipError) {
            return $this->response->setStatusCode(403)->setJSON([
                'status'  => 'error',
                'message' => $ownershipError,
            ]);
        }

        // Teruskan (Tahap 4, CON-001): menjawab-dengan-kutipan dan meneruskan
        // adalah dua aksi terpisah -- satu request tidak boleh jadi keduanya.
        $quotedMessageId = (int) ($this->request->getPost('quoted_message_id') ?? 0);
        $quotedMessageId = $quotedMessageId > 0 ? $quotedMessageId : null;

        if ($quotedMessageId !== null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => self::PESAN_TERUSKAN_DAN_KUTIPAN,
            ]);
        }

        $teruskan = $this->resolveTeruskan($conversationId, $forwardFromMessageId);

        if ($teruskan['error'] !== null) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => $teruskan['error'],
            ]);
        }

        // REQ-101/GUD-001: jalur teks ini HANYA untuk sumber `text`.
        // Sumber lampiran (image/document/sticker) tidak boleh diteruskan
        // lewat `/inbox/kirim` walau punya caption -- itu tugas
        // `/inbox/kirim-media`. Ditolak sebelum teks apa pun dipakai/ditulis.
        if ((string) ($teruskan['source']['message_type'] ?? '') !== 'text') {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => self::PESAN_TERUSKAN_HARUS_MEDIA,
            ]);
        }

        // Isi pesan diambil dari DB SERVER, bukan dari kiriman browser.
        $text = (string) ($teruskan['source']['text'] ?? '');

        if (trim($text) === '') {
            // Melindungi dari pengiriman pesan kosong (CON-002 spirit):
            // sumber tanpa teks tidak boleh jadi pesan teks kosong.
            log_message('info', "Inbox::kirimKeConversation sumber Teruskan tanpa teks. conversation_id={$conversationId}, forward_from_message_id={$forwardFromMessageId}");

            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => self::PESAN_TERUSKAN_TANPA_TEKS,
            ]);
        }

        if (strlen($text) > 4096) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Teks pesan terlalu panjang (maksimal 4096 karakter).',
            ]);
        }

        // Teruskan tidak pernah membawa kutipan: snapshot & payload `quoted`
        // selalu null (REQ-009 + CON-001), sehingga seluruh kolom `quoted_*`
        // pada baris baru terisi NULL tanpa logika tambahan.
        return $this->kirimTeksViaGateway($conversation, $text, null, null, true);
    }

    /**
     * Satu sumber kebenaran untuk kolom conversation yang diperbarui
     * SETELAH kiriman OUTGOING dari POS benar-benar sukses (teks, balasan,
     * Teruskan, maupun media). Dipakai bersama oleh jalur teks dan media
     * supaya aturan reopen/auto-assign tidak terduplikasi dan tidak bisa
     * menyimpang (kirimKeConversation/kirimMedia sebelumnya menyalin blok
     * yang sama).
     *
     * Aturan (keputusan bisnis 2026-10-07):
     * - `last_replied_by`/`last_seen_by_assignee_at` selalu ditulis.
     * - Balasan POS ke percakapan `closed` MEMBUKA kembali (status='open',
     *   snooze direset) + auto-assign ke pengirim: model `assigned_to`
     *   = penangan aktif, jadi `closed` tidak boleh punya penangan aktif.
     * - Percakapan `open` tanpa pemilik -> auto-assign ke pengirim
     *   (perilaku lama). Pemilik lain TIDAK pernah dioverride di sini.
     * - Grup DIKECUALIKAN total (tidak reopen, tidak auto-assign) --
     *   konsisten dengan guard Tutup/lepasPercakapan yang menolak grup.
     *
     * SENGAJA tidak menyentuh `closed_at`/`closed_by`: keduanya tetap
     * berarti "terakhir ditutup" (tanpa audit reopen, keputusan Q-A).
     *
     * @param array<string, mixed> $conversation baris conversation SEBELUM update
     *
     * @return array<string, mixed> kolom untuk updateLastMessageIfNewer()
     */
    private function updateSetelahKirimSukses(array $conversation, int $userId, string $now): array
    {
        $update = [
            'last_replied_by'          => $userId,
            'last_seen_by_assignee_at' => $now,
        ];

        if (($conversation['jid_type'] ?? null) === 'group') {
            return $update;
        }

        if (($conversation['status'] ?? null) === 'closed') {
            $update['status']        = 'open';
            $update['snoozed_until'] = null;
            $update['assigned_to']   = $userId;

            return $update;
        }

        if (empty($conversation['assigned_to'])) {
            $update['assigned_to'] = $userId;
        }

        return $update;
    }

    /**
     * Eksekusi bersama jalur TEKS (kirim biasa/Balas dan Teruskan): cek
     * Gateway siap -> kirim -> simpan -> rakit respons. Dipisah dari validasi
     * masing-masing aksi supaya orkestrasinya tidak terduplikasi
     * (PRN-302/PRN-304).
     *
     * @param array<string, mixed>|null $quoteSnapshot
     * @param array<string, mixed>|null $quotedPayload
     */
    private function kirimTeksViaGateway(array $conversation, string $text, ?array $quoteSnapshot, ?array $quotedPayload, bool $isForward)
    {
        $conversationId = (int) $conversation['id'];
        $chatId         = $conversation['chat_id'];

        // Dibaca dari request AJAX kasir, TIDAK dibuat/diubah di sini.
        // Nilai ini juga tidak divalidasi polanya di AuliaPos: Gateway
        // yang memvalidasi (REQ-020) dan menolak dengan 400
        // INVALID_OPERATION_ID, sehingga payload ditolak sebelum apa pun
        // ditulis ke database.
        $operationId = (string) ($this->request->getPost('operation_id') ?? '');
        $operationId = $operationId === '' ? null : $operationId;

        // --- Cek Gateway usable DULU, sebelum mencoba HTTP call ------------
        // Supaya kalau Gateway jelas-jelas offline, kasir langsung tahu
        // dalam waktu singkat -- tidak menunggu timeout HTTP penuh.
        $config = new InboxConfig();
        // Konteks log mengikuti aksi pemanggil (CLN-602): jalur Teruskan teks
        // harus terbaca sebagai `kirimTeruskanTeks`, bukan jalur kirim biasa.
        $konteks = $isForward ? 'kirimTeruskanTeks' : 'kirimKeConversation';
        $gagal   = $this->pastikanGatewaySiap($config, $konteks);
        if ($gagal !== null) {
            return $gagal;
        }

        // Aditif (CON-001/REQ-001): `forward` HANYA ikut saat Teruskan, dan
        // TIDAK PERNAH bersama `quoted` -- kombinasi itu ditolak 400 di
        // masing-masing entry point. Tanpa Teruskan, `forward=false` membuat
        // payload Gateway tidak berubah.
        $result = $this->callGatewaySend(
            $config,
            InboxOutgoingRequest::teks($chatId, $text, $operationId, $quotedPayload, $isForward)
        );

        if (!$result['ok']) {
            return $this->gatewayFailureResponse($result, $conversationId, $konteks, 'Gagal mengirim pesan: ', $operationId, null, ['text' => $text]);
        }

        // --- Sukses: BARU sekarang simpan sebagai outgoing 'sent' ----------
        $userId = (int) session()->get('id_user');
        // Eksplisit Asia/Jakarta, TIDAK bergantung setting timezone
        // default PHP di server (lihat catatan bug jam di
        // InboxGatewayApi::parseTimestamp()).
        $now = (new \DateTime('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        $messageModel = new MessageModel();
        $db           = db_connect('inbox');

        // M1 Wave 2 (TASK-017/AC-041; perluasan TASK-017 for F-03): a
        // replayed Gateway response may arrive after AuliaPos already
        // stored the outgoing message. Return that existing row instead of
        // inserting a duplicate. The lookup is shared with kirimMedia() so
        // the two send paths cannot drift apart again. ARCH-001: lookup di
        // Model, di-scope ke percakapan ini (cegah replay lintas percakapan).
        $existingMessage = $messageModel->findByOperationIdIncludingDeleted($operationId, $conversationId);

        if ($existingMessage !== null) {
            log_message('info', "Inbox::kirimKeConversation replay (operation_id sama). conversation_id={$conversationId}, operation_id={$operationId}");

            $replayBody = [
                'status'          => 'success',
                'conversation_id' => $conversationId,
                'message'         => $this->attachSenderNames([$existingMessage])[0],
                'replayed'        => true,
            ];

            // Replay adalah hasil kirim yang sama, jadi indikator kutipan
            // dilaporkan lagi -- Gateway menyimpannya pada baris operasinya
            // supaya tidak perlu mengira ulang atau mengirim ulang.
            $replayBody = $this->withForwardMarker(
                $this->withQuoteApplied($replayBody, $quoteSnapshot, $result),
                $isForward,
                $result
            );

            return $this->response->setStatusCode(200)->setJSON($replayBody);
        }

        $db->table('messages')->insert([
            'conversation_id'     => $conversationId,
            'wa_message_id'       => $result['wa_message_id'] ?: ('local-' . bin2hex(random_bytes(8))),
            'direction'           => 'outgoing',
            'message_type'        => 'text',
            'sender_jid'          => null,
            'text'                => $text,
            'message_timestamp'   => $now,
            'sent_by_user_id'     => $userId,
            'send_status'         => 'sent',
            'gateway_operation_id' => $operationId,
            // Snapshot kutipan (REQ-007): beku sejak pesan ini dibuat, tidak
            // pernah ditulis ulang. Tanpa kutipan semuanya NULL (GUD-001).
            'quoted_wa_message_id'     => $quoteSnapshot['quoted_wa_message_id'] ?? null,
            'quoted_sender_label'      => $quoteSnapshot['quoted_sender_label'] ?? null,
            'quoted_snippet'           => $quoteSnapshot['quoted_snippet'] ?? null,
            'quoted_media_available'   => $quoteSnapshot['quoted_media_available'] ?? null,
            // v1.6 (REQ-008b): ID lokal sumber, target `GET /inbox/media/:id`.
            'quoted_source_message_id' => $quoteSnapshot['quoted_source_message_id'] ?? null,
            // v1.7 (REQ-008c): tipe media sumber, dipakai UI untuk memilih
            // representasi kutipan (thumbnail/tautan/label).
            'quoted_media_type'        => $quoteSnapshot['quoted_media_type'] ?? null,
            // Teruskan (Tahap 4, REQ-008): penanda TUNGGAL, bukan penghitung.
            // `0` ditulis eksplisit pada jalur biasa supaya tidak bergantung
            // pada nilai default kolom.
            'is_forwarded'             => $isForward ? 1 : 0,
            'created_at'            => $now,
        ]);

        $newMessageId = (int) $db->insertID();

        // `last_message_at`/`last_message_direction` dijaga monoton --
        // lihat catatan sama di Inbox::kirimMedia().
        $conversationUpdate = $this->updateSetelahKirimSukses($conversation, $userId, $now);

        $conversationModel = new ConversationModel();
        $conversationModel->updateLastMessageIfNewer($conversationId, $now, 'outgoing', $conversationUpdate);

        log_message('info', "Inbox::kirimKeConversation sukses. conversation_id={$conversationId}, user_id={$userId}");

        // --- M.A.R.A webhook realtime (TODO-MARA1): best-effort, sama
        // posisi/alasan dengan hook di InboxGatewayApi::messages().
        $newMessageRow = $messageModel->find($newMessageId);
        if ($newMessageRow !== null) {
            MaraWebhookDispatcher::fromConfig()->dispatchAfterInsert(
                $newMessageRow,
                $conversationModel->find($conversationId) ?? $conversation
            );
        }

        // Kasir sudah mengirim pesan keluar (balasan ATAU teruskan) di
        // percakapan ini -> saran M.A.R.A di-expire (requirements AC-10;
        // keputusan user: SEMUA pesan keluar sukses menutup saran).
        $this->expireMaraSuggestions($conversationId);

        // Sertakan data pesan yang baru dibuat + conversation_id, supaya
        // UI bisa langsung menampilkannya di thread tanpa menunggu
        // siklus polling berikutnya -- sesuai spec: "outgoing langsung
        // terlihat setelah sukses". conversation_id penting terutama
        // untuk mulaiPercakapan(), di mana browser belum tahu ID
        // conversation yang baru dibuat sebelum request ini.
        $newMessage = $messageModel->find($newMessageId);
        $newMessage = $this->attachSenderNames([$newMessage])[0];

        $body = [
            'status'          => 'success',
            'conversation_id' => $conversationId,
            'message'         => $newMessage,
        ];

        // Reaksi (a) REQ-006: kutipan DITOLAK Gateway tidak menggagalkan
        // pengiriman (isi pesan sudah sampai), tapi kasir diberi tahu lewat
        // `quote_applied:false` agar UI menampilkan "Terkirim tanpa kutipan"
        // -- bukan berpura-pura kutipan berhasil (ASSUMPTION-008: penanda ini
        // EPHEMERAL, tidak disimpan sebagai kolom).
        $successBody = $this->withForwardMarker(
            $this->withQuoteApplied($body, $quoteSnapshot, $result),
            $isForward,
            $result
        );

        return $this->response->setStatusCode(200)->setJSON($successBody);
    }

    /**
     * PRN-303: satu tempat yang menegakkan "Gateway siap menerima perintah"
     * (status usable + base URL terkonfigurasi), supaya jalur teks dan media
     * tidak menyalin urutan cek `503` yang sama. Mengembalikan respons `503`
     * bila belum siap, `null` bila aman dilanjutkan.
     */
    private function pastikanGatewaySiap(InboxConfig $config, string $konteks): ?\CodeIgniter\HTTP\ResponseInterface
    {
        if (!(new GatewayStatusModel())->isUsable()) {
            return $this->response->setStatusCode(503)->setJSON([
                'status'  => 'error',
                'message' => 'Gateway WhatsApp sedang tidak terhubung. Coba lagi setelah Gateway online.',
            ]);
        }

        if ($config->gatewayBaseUrl === '') {
            log_message('critical', "Inbox::{$konteks} -- inbox.gatewayBaseUrl belum dikonfigurasi di .env.");

            return $this->response->setStatusCode(503)->setJSON([
                'status'  => 'error',
                'message' => 'Gateway belum dikonfigurasi di server.',
            ]);
        }

        return null;
    }

    /**
     * Tandai semua saran M.A.R.A yang masih 'active' pada satu percakapan
     * sebagai 'expired' (requirements AC-10): kasir sudah mengirim pesan
     * keluar, jadi saran tidak relevan lagi. Baris TIDAK dihapus (keputusan
     * user: tetap ada sebagai jejak audit).
     *
     * Best-effort murni: kegagalan di sini TIDAK PERNAH menggagalkan
     * pengiriman pesan yang sudah sukses (sama pola dengan hook webhook
     * M.A.R.A di atas) -- hanya dicatat ke log.
     */
    private function expireMaraSuggestions(int $conversationId): void
    {
        try {
            (new MaraSuggestionModel())->expireForConversation($conversationId);
        } catch (\Throwable $e) {
            log_message('error', 'Inbox::expireMaraSuggestions() gagal expire saran conversation_id=' . $conversationId . ': ' . $e->getMessage());
        }
    }

    /**
     * Lengkapi body respons kirim dengan indikator `quote_applied` (REQ-006):
     * HANYA ketika permintaan membawa kutipan (`$quoteSnapshot !== null`),
     * supaya respons tanpa kutipan tidak berubah (selaras perilaku lama;
     * `$result['quote_applied']` yang hilang diperlakukan `false`).
     *
     * Satu tempat untuk empat lokasi (dua jalur kirim x sukses/replay) supaya
     * perakitan indikator kutipan tidak terduplikasi (PRN-001, Fowler).
     *
     * @param array<string, mixed>      $body
     * @param array<string, mixed>|null $quoteSnapshot
     * @param array<string, mixed>      $result
     *
     * @return array<string, mixed>
     */
    private function withQuoteApplied(array $body, ?array $quoteSnapshot, array $result): array
    {
        if ($quoteSnapshot !== null) {
            $body['quote_applied'] = (bool) ($result['quote_applied'] ?? false);
        }

        return $body;
    }

    /**
     * Teruskan (Tahap 4, REQ-003): lengkapi body respons dengan
     * `forward_marker_applied` yang dilaporkan Gateway (`native` |
     * `text_fallback`) -- HANYA ketika permintaan memang meminta Teruskan,
     * supaya respons kirim biasa tidak berubah satu byte pun.
     *
     * Satu tempat untuk dua lokasi di `kirimKeConversation()` (sukses &
     * replay `operation_id`), sama seperti `withQuoteApplied()` di atas.
     *
     * Field ini untuk log/debug saja: label "Diteruskan" di UI dibangun dari
     * kolom `is_forwarded` (REQ-008), bukan dari nilai di sini -- jadi nilai
     * yang hilang tidak boleh mengubah apa pun yang dilihat kasir.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $result
     *
     * @return array<string, mixed>
     */
    private function withForwardMarker(array $body, bool $forwardDiminta, array $result): array
    {
        if (! $forwardDiminta) {
            return $body;
        }

        $marker = $result['forward_marker_applied'] ?? null;

        if ($marker === null) {
            // Rollout parsial (EXT-001): Gateway versi lama tidak mengirim
            // field ini sama sekali. Dilaporkan apa adanya ke log; pesan
            // tetap terkirim dan label AuliaPos tetap tampil.
            log_message('warning', 'Inbox::withForwardMarker Gateway tidak melaporkan forward_marker_applied (Gateway versi lama?).');
        }

        $body['forward_marker_applied'] = $marker;

        return $body;
    }

    /**
     * Teruskan (Tahap 4, spec Section 4.3): resolve pesan sumber dari
     * `forward_from_message_id` milik kasir, lalu pastikan pesan itu memang
     * BOLEH diteruskan sebelum Gateway dipanggil (GUD-001: aturan forwardability
     * ditegakkan di server, bukan hanya di UI).
     *
     * Berbeda dengan `resolveKutipan()`, pesan sumber DI BOLEH berada di
     * percakapan lain -- itulah justru arti aksi Teruskan (REQ-007: ownership
     * diperiksa HANYA pada percakapan tujuan, dan `cekOwnership()` sudah
     * menjalankannya sebelum method ini dipanggil). Karena itu tidak ada guard
     * lintas-percakapan di sini.
     *
     * Aturan REQ-006 per `message_type`:
     *  - catatan internal          -> 400 (ASSUMPTION-012: isi untuk toko,
     *    bukan pesan pelanggan; meneruskannya membocorkan isi internal).
     *  - outgoing belum terkirim   -> 400 (cermin aturan tombol "Balas":
     *    pesan yang tidak pernah sampai ke siapa pun tidak boleh ikut
     *    diteruskan).
     *  - audio / video             -> 400, tidak berlaku apa pun status filenya
     *    (limitasi permanen `docs/CHAT.md` §6.2).
     *  - tipe di luar teks/gambar/dokumen/stiker -> 400.
     *  - teks, gambar, dokumen, stiker -> LULUS; ketersediaan byte media
     *    diperiksa terpisah di jalur media (CON-002).
     *
     * @return array{error: ?string, source: ?array<string, mixed>}
     */
    private function resolveTeruskan(int $conversationIdTujuan, ?int $forwardFromMessageId): array
    {
        if ($forwardFromMessageId === null) {
            return ['error' => null, 'source' => null];
        }

        // Lookup WAJIB soft-delete-inclusive, pola yang sama seperti
        // resolveKutipan() -- `MessageModel::find()` polos DILARANG karena
        // `useSoftDeletes` menyaring baris itu tanpa suara (ARCH-001,
        // Dependency Rule). Pesan sumber yang sudah di-soft-delete tetap
        // bisa diteruskan, persis seperti masih bisa dikutip (AC-004).
        $sumber = (new MessageModel())->findByIdIncludingDeleted($forwardFromMessageId);

        if ($sumber === null) {
            log_message('info', "Inbox::resolveTeruskan sumber tidak ditemukan. conversation_id={$conversationIdTujuan}, forward_from_message_id={$forwardFromMessageId}");

            return ['error' => self::PESAN_TERUSKAN_TIDAK_DITEMUKAN, 'source' => null];
        }

        $tipe     = (string) ($sumber['message_type'] ?? 'text');
        $internal = ! empty($sumber['is_internal']);
        $gagal    = ($sumber['direction'] ?? null) === 'outgoing' && ($sumber['send_status'] ?? null) !== 'sent';

        if ($internal) {
            $error = self::PESAN_TERUSKAN_CATATAN_INTERNAL;
        } elseif ($gagal) {
            $error = self::PESAN_TERUSKAN_BELUM_TERKIRIM;
        } elseif ($tipe === 'audio' || $tipe === 'video') {
            $error = self::PESAN_TERUSKAN_AUDIO_VIDEO;
        } elseif (! in_array($tipe, self::TIPE_TERUSKAN_DIIZINKAN, true)) {
            $error = self::PESAN_TERUSKAN_TIPE_TIDAK_DIDUKUNG;
        } else {
            $error = null;
        }

        if ($error !== null) {
            log_message('warning', "Inbox::resolveTeruskan ditolak. conversation_id={$conversationIdTujuan}, forward_from_message_id={$forwardFromMessageId}, message_type={$tipe}, is_internal=" . ($internal ? '1' : '0') . ", send_status=" . ($sumber['send_status'] ?? '-') . ", alasan={$error}");

            return ['error' => $error, 'source' => null];
        }

        return ['error' => null, 'source' => $sumber];
    }

    /**
     * Teruskan lampiran (Tahap 4, TASK-006 (e)/ASSUMPTION-011/CON-002):
     * peroleh byte media pesan sumber dengan urutan disk lokal dulu, baru
     * live-fetch dari Gateway -- TIDAK PERNAH menulis berkas ke disk
     * (PRD 8.2: byte hanya dibaca, di-base64, lalu dibuang).
     *
     * Disk lokal dicoba lebih dulu karena murah dan sudah tersimpan
     * (Tahap C). Kegagalan lokal BUKAN alasan menolak selama byte masih bisa
     * diambil dari WhatsApp: kalau `media_metadata` (referensi Gateway) masih
     * ada, file yang hilang karena HDD eksternal tercabut tetap bisa
     * diselamatkan. Sebaliknya, media yang sudah PASTI hilang
     * (`media_confirmed_gone_at`) atau yang tidak punya referensi sama sekali
     * TIDAK dihubungi lagi -- dinyatakan tidak tersedia (all-or-nothing,
     * bukan dikirim tanpa lampiran).
     *
     * @param array<string, mixed> $sumber
     *
     * @return array{error: ?string, binary: ?string}
     */
    private function bacaByteMediaTeruskan(InboxConfig $config, array $sumber): array
    {
        // SEC-201/SEC-701: byte Teruskan (disk maupun live-fetch) WAJIB
        // dibatasi SEBELUM di-base64-encode, supaya tidak ada jalur memori
        // tak terbatas. Batas di jalur KIRIM ini tetap batas unggahan
        // KELUAR (`maxMediaUploadMb`), BUKAN batas unduh/tampilan -- supaya
        // Teruskan tidak pernah mengirim lampiran yang akan ditolak Gateway
        // (CON-703). Batas yang sama dipasok ke `callGatewayMediaDownload()`
        // agar transfer dibatalkan saat mengalir (SEC-602), dan cek panjang
        // pasca-fetch di bawah tetap dipertahankan sebagai pertahanan
        // berlapis.
        $maxBytes = InboxMediaBound::mbKeByte($config->maxMediaUploadMb);

        // 1. Disk lokal dulu (murah). read() fail-safe: null kalau tidak ada.
        if (!empty($sumber['media_local_filename'])) {
            $storage = new InboxMediaStorage($config->mediaStoragePath);
            $binary  = $storage->read($sumber['media_local_filename']);

            if ($binary !== null) {
                if (strlen($binary) > $maxBytes) {
                    log_message('warning', "Inbox::bacaByteMediaTeruskan byte disk melebihi batas. message_id={$sumber['id']} size=" . strlen($binary) . " max={$maxBytes}");

                    return ['error' => self::PESAN_TERUSKAN_MEDIA_TERLALU_BESAR, 'binary' => null];
                }

                return ['error' => null, 'binary' => $binary];
            }
        }

        // 2. Byte lokal tidak ada. Gagal PERMANEN (410 sudah dicatat) atau
        //    tanpa referensi apa pun -> tidak tersedia; jangan hubungi Gateway.
        if (!empty($sumber['media_confirmed_gone_at']) || empty($sumber['media_metadata'])) {
            log_message('info', "Inbox::bacaByteMediaTeruskan media tidak tersedia. message_id={$sumber['id']}");

            return ['error' => self::PESAN_TERUSKAN_MEDIA_TIDAK_TERSEDIA, 'binary' => null];
        }

        // 3. Referensi Gateway masih ada -> live-fetch (jalur yang sama dengan
        //    GET /inbox/media, TANPA penulisan disk).
        $mediaRef = json_decode($sumber['media_metadata'], true);

        if (!is_array($mediaRef) || empty($mediaRef['direct_path']) || empty($mediaRef['media_key_base64'])) {
            log_message('warning', "Inbox::bacaByteMediaTeruskan referensi media rusak. message_id={$sumber['id']}");

            return ['error' => self::PESAN_TERUSKAN_MEDIA_TIDAK_TERSEDIA, 'binary' => null];
        }

        $hasil = $this->callGatewayMediaDownload($config, $mediaRef, $sumber['media_mime_type'] ?: null, maxBytes: $maxBytes);

        if (!$hasil['ok']) {
            // CON-002: live-fetch gagal -> seluruh aksi dibatalkan. 410 (media
            // kadaluarsa) dibedakan dari kegagalan sementara supaya pesannya
            // jujur ke kasir.
            $status = (int) ($hasil['status'] ?? 0);
            log_message('warning', "Inbox::bacaByteMediaTeruskan live-fetch gagal. message_id={$sumber['id']} status={$status} error=" . ($hasil['error'] ?? '-'));

            return [
                'error'  => match ($status) {
                    410     => self::PESAN_TERUSKAN_MEDIA_TIDAK_TERSEDIA,
                    413     => self::PESAN_TERUSKAN_MEDIA_TERLALU_BESAR,
                    default => self::PESAN_TERUSKAN_MEDIA_GAGAL_DIAMBIL,
                },
                'binary' => null,
            ];
        }

        // SEC-201: batasi byte hasil live-fetch SEBELUM base64_encode di
        // kirimMedia(), memakai batas yang sama dengan unggahan kasir.
        $binaryLive = (string) ($hasil['binary'] ?? '');

        if (strlen($binaryLive) > $maxBytes) {
            log_message('warning', "Inbox::bacaByteMediaTeruskan byte live-fetch melebihi batas. message_id={$sumber['id']} size=" . strlen($binaryLive) . " max={$maxBytes}");

            return ['error' => self::PESAN_TERUSKAN_MEDIA_TERLALU_BESAR, 'binary' => null];
        }

        return ['error' => null, 'binary' => $hasil['binary']];
    }

    /**
     * Balas Pesan (Tahap 3, spec Section 4.3): resolve kutipan dari
     * `quoted_message_id` milik kasir, lalu ambil snapshot dari DB SERVER --
     * bukan dari data yang dikirim browser (ALT-002: mencegah manipulasi).
     *
     * Mel manoeuvre dua guard yang TIDAK ada di `cekOwnership()`: yang itu
     * hanya memvalidasi percakapan TUJUAN, bukan keterkaitan pesan sumber,
     * sehingga tanpa guard di bawah endpoint ini jadi celah IDOR -- kutipan
     * lintas percakapan (jalur yang secara semantik adalah "Teruskan", lihat
     * Out of Scope spec Section 1.1).
     *
     * - Sumber tidak ada         -> `400` (taksonomi F-D).
     * - Sumber di percakapan lain -> `400` (F-A).
     * - Sumber soft-deleted       -> DITERIMA, kutipan tetap snapshot (AC-004).
     * - `wa_message_id` placeholder lokal (`local-…`) -> DITERIMA; Gateway
     *   yang akan mendegradasinya ke `quote_applied:false` (F-D).
     *
     * Kedua cabang `400` di atas memakai pesan generik yang SAMA
     * (`PESAN_KUTIPAN_TIDAK_VALID`) supaya endpoint tidak menjadi oracle
     * keberadaan pesan lintas-percakapan (SEC-001 review ronde-2); penyebab
     * aslinya hanya tercatat di log server.
     *
     * @return array{error: ?string, snapshot: ?array<string, mixed>, quotedPayload: ?array<string, mixed>}
     */
    private function resolveKutipan(int $conversationId, ?int $quotedMessageId): array
    {
        if ($quotedMessageId === null) {
            return ['error' => null, 'snapshot' => null, 'quotedPayload' => null];
        }

        // Lookup WAJIB soft-delete-inclusive: kutipan dari pesan yang sudah
        // di-soft-delete tetap harus terbentuk (AC-004). Pengetahuan akses
        // data tinggal di Model (ARCH-001, Dependency Rule) -- method itu
        // memakai query builder tanpa filter `deleted_at`, sedangkan
        // `MessageModel::find()` polos DILARANG karena menyaring baris
        // tersebut tanpa suara (spec REQ-008b/REQ-011, Section 12).
        $sumber = (new MessageModel())->findByIdIncludingDeleted($quotedMessageId);

        // SEC-001 (review ronde-2): KEDUA cabang di bawah memakai pesan `400`
        // generik yang SAMA PERSIS. Pesan yang berbeda membuat pemanggil yang
        // berhak atas percakapan TUJUAN tetap bisa membedakan "pesan ada di
        // percakapan lain" dari "ID tidak ada" -- oracle keberadaan pesan
        // lintas-percakapan yang tidak perlu. Perbedaan penyebab tetap tercatat
        // hanya di log server.
        if ($sumber === null) {
            log_message('info', "Inbox::resolveKutipan sumber tidak ditemukan. conversation_id={$conversationId}, quoted_message_id={$quotedMessageId}");

            return ['error' => self::PESAN_KUTIPAN_TIDAK_VALID, 'snapshot' => null, 'quotedPayload' => null];
        }

        if ((int) $sumber['conversation_id'] !== $conversationId) {
            log_message('warning', "Inbox::resolveKutipan lintas percakapan ditolak (F-A). conversation_id={$conversationId}, quoted_message_id={$quotedMessageId}, sumber_conversation_id={$sumber['conversation_id']}");

            return ['error' => self::PESAN_KUTIPAN_TIDAK_VALID, 'snapshot' => null, 'quotedPayload' => null];
        }

        return [
            'error'         => null,
            'snapshot'      => (new InboxQuoteSnapshotService())->rakitSnapshot(
                $sumber,
                $this->labelPengirimKutipan($sumber)
            ),
            'quotedPayload' => $this->quotedPayloadGateway($sumber),
        ];
    }

    /**
     * Label pengirim pesan yang dikutip untuk disimpan pada
     * `quoted_sender_label` (AC-007: pada grup tampil identitas anggota,
     * bukan nama grup).
     *
     * WAJIB non-null selama pesan sumber DITEMUKAN: entah `null` inilah
     * penanda TUNGGAL status "tidak ditemukan" (F-B). Karena itu nilai null
     * dari `SenderIdentityFormatter::labelFor()` (mis. baris legacy ber-JID
     * grup `@g.us`) diganti `LABEL_FALLBACK` di sini, bukan di UI.
     */
    private function labelPengirimKutipan(array $sumber): string
    {
        if (! empty($sumber['sent_by_user_id'])) {
            $user = (new UserModel())->find($sumber['sent_by_user_id']);

            if ($user !== null) {
                $nama = trim((string) ($user['inisial'] ?: ($user['username'] ?? '')));

                if ($nama !== '') {
                    return $nama;
                }
            }
        }

        $label = (new SenderIdentityFormatter())->labelFor($sumber['sender_jid'] ?? null);

        return $label ?? SenderIdentityFormatter::LABEL_FALLBACK;
    }

    /**
     * Bentuk objek `quoted` untuk payload Gateway (spec Section 4.1).
     *
     * `fromMe` HANYA diturunkan dari kolom `direction` (outgoing -> true,
     * incoming -> false) -- DILARANG memakai `sender_jid` sebagai dasar,
     * karena baris incoming pun bisa punya `sender_jid` NULL (pesan grup
     * pra-Tahap-2, dan validasi `sender_jid` hanya berlaku untuk grup), jadi
     * NULL bukan bukti pesan keluar (spec REQ-001, F2-1..F2-4).
     *
     * `sender_jid` boleh null untuk sumber outgoing (baris outgoing memang
     * menyimpannya NULL by design); untuk `fromMe: true` Gateway mengisi
     * `key.participant` dari JID akun-bot-nya sendiri.
     */
    private function quotedPayloadGateway(array $sumber): array
    {
        $tipe   = (string) ($sumber['message_type'] ?? 'text');
        $fromMe = ($sumber['direction'] ?? 'incoming') === 'outgoing';

        // REQ-001: `sender_jid` TIDAK PERNAH disertakan untuk sumber outgoing
        // (`fromMe: true`), sekalipun baris legacy kebetulan punya nilai di
        // kolom itu -- Gateway mengisi `key.participant` dari JID akun-bot-nya
        // sendiri untuk kasus ini (spec Section 4.1), bukan dari data kita.
        $payload = [
            'wa_message_id' => $sumber['wa_message_id'] ?? null,
            'sender_jid'    => $fromMe ? null : (($sumber['sender_jid'] ?? null) ?: null),
            'message_type'  => $tipe,
            'fromMe'        => $fromMe,
        ];

        // Teks ATAU tipe media -- sesuai bentuk yang dibaca Gateway
        // (`quoted.text` untuk teks, `quoted.media_type` untuk media).
        if ($tipe === 'text') {
            $payload['text'] = (string) ($sumber['text'] ?? '');

            return $payload;
        }

        $payload['media_type'] = $tipe;

        return $payload;
    }

    /**
     * Normalisasi nomor telepon Indonesia (format umum: 08xx, 8xx,
     * 62xx, +62xx, boleh ada spasi/strip) menjadi JID WhatsApp.
     * Mengembalikan null kalau formatnya tidak bisa dikenali dengan
     * yakin -- SENGAJA tidak menebak-nebak nomor yang ambigu.
     *
     * @return array{0: string, 1: string}|null [chat_id, phone_bersih]
     */
    private function normalizePhoneToJid(string $input): ?array
    {
        $normalized = PhoneNumber::normalize($input);

        if ($normalized === null) {
            return null;
        }

        return [$normalized . '@s.whatsapp.net', $normalized];
    }

    /**
     * POST /inbox/pesan/(:num)/edit
     *
     * Kasir mengedit TEKS pesan KELUAR yang sudah terkirim. `(:num)` = id
     * lokal `messages.id`; server memetakan ke `wa_message_id` yang dikirim
     * ke adapter. Batas: hanya `message_type='text'`, hanya bila pesan belum
     * dihapus, dan hanya dalam `EDIT_WINDOW_SECONDS` (15 menit). `operation_id`
     * WAJIB (adapter menolaknya bila kosong) dan diteruskan apa adanya supaya
     * retry manual memakai kunci yang sama (idempoten).
     */
    public function editPesan($messageId = null)
    {
        return $this->aksiPesanKeluar($messageId, 'edit');
    }

    /**
     * POST /inbox/pesan/(:num)/hapus
     *
     * Kasir menghapus pesan KELUAR untuk semua (teks maupun media). `(:num)` =
     * id lokal `messages.id`; server memetakan ke `wa_message_id`. Idempoten:
     * pesan yang sudah `revoked_at` terisi dijawab sukses tanpa memanggil
     * adapter lagi. `operation_id` opsional (adapter opsional).
     */
    public function hapusPesan($messageId = null)
    {
        return $this->aksiPesanKeluar($messageId, 'delete');
    }

    /**
     * Orkestrasi bersama edit/hapus pesan keluar: validasi batas kepercayaan,
     * cek Gateway siap, panggil adapter, lalu tandai baris lokal pada sukses.
     * Dipisah supaya kedua aksi tidak menyalin urutan validasi (pola yang sama
     * dengan `kirimTeksViaGateway()`).
     *
     * @param mixed  $messageId id lokal `messages.id` dari segmen URL
     * @param string $aksi      'edit' | 'delete'
     */
    private function aksiPesanKeluar($messageId, string $aksi)
    {
        $messageId = (int) $messageId;
        if ($messageId < 1) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'ID pesan tidak valid.',
            ]);
        }

        $messageModel = new MessageModel();
        $message      = $messageModel->find($messageId);
        if (! $message) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Pesan tidak ditemukan.',
            ]);
        }

        // IDOR: hanya pesan KELUAR. Pesan MASUK tidak pernah bisa diedit/dihapus
        // dari POS (itu ranah pelanggan di WhatsApp).
        if (($message['direction'] ?? null) !== 'outgoing') {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'message' => 'Hanya pesan keluar yang bisa diedit atau dihapus.',
            ]);
        }

        // Baris tanpa ID WhatsApp nyata (placeholder `local-…`, lihat insert di
        // kirimTeksViaGateway) tidak punya target di WhatsApp -> tolak jelas,
        // jangan kirim `undefined` ke adapter.
        $waMessageId = trim((string) ($message['wa_message_id'] ?? ''));
        if ($waMessageId === '' || str_starts_with($waMessageId, self::WA_MESSAGE_ID_LOCAL_PREFIX)) {
            return $this->response->setStatusCode(400)->setJSON([
                'status'  => 'error',
                'error_code' => 'MESSAGE_NOT_SYNCED',
                'message' => 'Pesan ini belum punya ID WhatsApp (belum tersinkron), jadi tidak bisa diedit/dihapus.',
            ]);
        }

        $conversationModel = new ConversationModel();
        $conversation      = $conversationModel->find((int) $message['conversation_id']);
        if (! $conversation) {
            return $this->response->setStatusCode(404)->setJSON([
                'status'  => 'error',
                'message' => 'Conversation tidak ditemukan.',
            ]);
        }

        $sudahDihapus = ! empty($message['revoked_at']);

        if ($aksi === 'delete') {
            // Idempoten: sudah ditandai dihapus -> jawab sukses tanpa adapter.
            if ($sudahDihapus) {
                return $this->response->setStatusCode(200)->setJSON([
                    'status'   => 'success',
                    'state'    => 'deleted',
                    'replayed' => true,
                    'already'  => true,
                ]);
            }
        } else {
            if ($sudahDihapus) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'error_code' => 'MESSAGE_DELETED',
                    'message' => 'Pesan yang sudah dihapus tidak bisa diedit.',
                ]);
            }

            if (($message['message_type'] ?? null) !== 'text') {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'error_code' => 'EDIT_MEDIA_UNSUPPORTED',
                    'message' => 'WhatsApp hanya mengizinkan edit pada pesan teks.',
                ]);
            }

            if ($this->pesanDiLuarJendelaEdit((string) $message['created_at'])) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'error_code' => 'EDIT_WINDOW_EXPIRED',
                    'message' => 'Batas waktu edit WhatsApp adalah 15 menit.',
                ]);
            }
        }

        $operationId = trim((string) ($this->request->getPost('operation_id') ?? ''));
        $operationId = $operationId === '' ? null : $operationId;

        $newText = null;
        if ($aksi === 'edit') {
            // Edit WAJIB punya operation_id (idempotensi; target bisa berbeda
            // dengan teks yang sama) -- sama dengan kontrak adapter.
            if ($operationId === null) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'error_code' => 'MISSING_OPERATION_ID',
                    'message' => 'operation_id wajib diisi untuk edit pesan.',
                ]);
            }

            $newText = trim((string) ($this->request->getPost('new_text') ?? ''));
            if ($newText === '') {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'error_code' => 'INVALID_TEXT',
                    'message' => 'Teks pesan tidak boleh kosong.',
                ]);
            }
            if (strlen($newText) > 4096) {
                return $this->response->setStatusCode(400)->setJSON([
                    'status'  => 'error',
                    'error_code' => 'TEXT_TOO_LONG',
                    'message' => 'Teks pesan terlalu panjang (maksimal 4096 karakter).',
                ]);
            }
        }

        $config = new InboxConfig();
        $konteks = $aksi === 'edit' ? 'editPesan' : 'hapusPesan';
        $gagal   = $this->pastikanGatewaySiap($config, $konteks);
        if ($gagal !== null) {
            return $gagal;
        }

        $chatId = (string) $conversation['chat_id'];

        $result = $aksi === 'edit'
            ? $this->callGatewayEdit($config, $chatId, $waMessageId, $newText, $operationId)
            : $this->callGatewayDelete($config, $chatId, $waMessageId, $operationId);

        if (! $result['ok']) {
            // Hapus TIDAK membawa preview (tidak ada "konten baru" yang
            // gagal -- yang gagal adalah aksi hapus pesan LAMA; isi pesan
            // lama itu sudah ada sebagai baris `messages` tersendiri).
            return $this->gatewayFailureResponse(
                $result,
                (int) $conversation['id'],
                $konteks,
                $aksi === 'edit' ? 'Gagal mengedit pesan: ' : 'Gagal menghapus pesan: ',
                $operationId,
                null,
                $aksi === 'edit' ? ['text' => $newText] : null
            );
        }

        // Sukses: tandai baris lokal SEKARANG supaya UI (dan polling) akurat
        // tanpa menunggu webhook Evolution menyusul. Kedua model method
        // idempoten (first-seen), jadi webhook yang sama tidak merusak nilai.
        if ($aksi === 'delete') {
            $messageModel->markLifecycle($waMessageId, 'deleted');
        } else {
            $messageModel->updateEditedText($waMessageId, $newText);
        }
        $conversationModel->touchUpdatedAt((int) $conversation['id']);

        log_message('info', "Inbox::{$konteks} sukses. conversation_id={$conversation['id']} message_id={$messageId}");

        return $this->response->setStatusCode(200)->setJSON([
            'status'   => 'success',
            'state'    => $aksi === 'edit' ? 'edited' : 'deleted',
            'replayed' => (bool) ($result['replayed'] ?? false),
        ]);
    }

    /**
     * Umur pesan (dalam detik, wall-clock Asia/Jakarta) melebihi jendela edit?
     * Memakai waktu server; adapter/Evolution tetap penentu akhir.
     */
    private function pesanDiLuarJendelaEdit(string $createdAt): bool
    {
        try {
            $zona   = new \DateTimeZone('Asia/Jakarta');
            $dibuat = new \DateTime($createdAt, $zona);
            $now    = new \DateTime('now', $zona);
        } catch (\Exception $e) {
            // Timestamp rusak -> jangan blokir dengan tebakan; biar adapter
            // yang memutuskan (akan menjawab EDIT_WINDOW_EXPIRED bila memang).
            return false;
        }

        return ($now->getTimestamp() - $dibuat->getTimestamp()) > self::EDIT_WINDOW_SECONDS;
    }

    /**
     * Gateway seams (TODO-Q5c): the HTTP calls live in InboxGatewayClient.
     * These thin wrappers stay `protected` because feature tests override
     * them in controller subclasses to fake Gateway responses.
     */
    protected function gatewayClient(InboxConfig $config): InboxGatewayClient
    {
        return new InboxGatewayClient($config);
    }

    /** @return array{ok: bool, state?: ?string, replayed?: bool, error?: string, error_code?: ?string, http_code?: int} */
    protected function callGatewayDelete(InboxConfig $config, string $chatId, string $waMessageId, ?string $operationId): array
    {
        return $this->gatewayClient($config)->delete($chatId, $waMessageId, $operationId);
    }

    /** @return array{ok: bool, state?: ?string, replayed?: bool, error?: string, error_code?: ?string, http_code?: int} */
    protected function callGatewayEdit(InboxConfig $config, string $chatId, string $waMessageId, string $newText, ?string $operationId): array
    {
        return $this->gatewayClient($config)->edit($chatId, $waMessageId, $newText, $operationId);
    }

    /** @return array{ok: bool, wa_message_id?: ?string, timestamp?: ?string, quote_applied?: bool, forward_marker_applied?: ?string, error?: string} */
    protected function callGatewaySend(InboxConfig $config, InboxOutgoingRequest $request): array
    {
        return $this->gatewayClient($config)->send($request);
    }

    /**
     * @param array<int, string> $waMessageIds
     * @return array{ok: bool, requested?: int, error?: ?string}
     */
    protected function callGatewayMarkRead(InboxConfig $config, string $chatId, array $waMessageIds): array
    {
        return $this->gatewayClient($config)->markRead($chatId, $waMessageIds);
    }

    /** @return array{ok: bool, wa_message_id?: ?string, timestamp?: ?string, media_ref?: ?array, quote_applied?: bool, forward_marker_applied?: ?string, error?: string} */
    protected function callGatewaySendMedia(InboxConfig $config, InboxOutgoingRequest $request): array
    {
        return $this->gatewayClient($config)->sendMedia($request);
    }

    /**
     * @param array{text?: ?string, media_type?: ?string, media_file_name?: ?string, media_size?: ?int}|null $preview
     *        TODO-L3: pratinjau RINGAN isi yang gagal dikirim (teks penuh
     *        pemanggil ATAU metadata media, bukan byte-nya) -- diambil dari
     *        data yang pemanggil SUDAH punya sebelum memanggil Gateway,
     *        BUKAN diminta balik dari Gateway. `null` berarti pemanggil
     *        tidak punya konten baru untuk di-preview (mis. hapus pesan --
     *        yang gagal adalah AKSI-nya, bukan konten pesan baru).
     */
    private function gatewayFailureResponse(array $result, int $conversationId, string $context, string $prefix, ?string $operationId = null, ?int $userId = null, ?array $preview = null)
    {
        $errorCode = $result['error_code'] ?? null;

        // L3: catat audit SETIAP kegagalan kirim. insertAudit() menelan error
        // (hanya log_message) sehingga kegagalan audit TIDAK mengubah respons.
        // Bentuk respons JSON di bawah tetap identik dengan sebelum perubahan.
        // operation_id diambil dari parameter, atau dari respons Gateway bila
        // pemanggil tidak menyuplainya. user_id dari parameter, atau sesi.
        $operationId = $operationId ?: ($result['operation_id'] ?? null);
        $userId      = $userId ?? (session()->get('id_user') !== null ? (int) session()->get('id_user') : null);

        if (in_array($errorCode, ['SEND_IN_PROGRESS', 'SEND_UNRESOLVED', 'DELETE_UNRESOLVED', 'EDIT_UNRESOLVED'], true)) {
            $outcomeKind = 'unresolved';
        } elseif ($errorCode !== null) {
            // Termasuk OPERATION_ID_REUSED dan seluruh error_code definitif lain.
            $outcomeKind = 'definitive';
        } else {
            // Tanpa error_code machine-readable (mis. gagal menghubungi Gateway).
            $outcomeKind = 'network';
        }

        (new MessageSendAuditModel())->insertAudit([
            'operation_id'    => $operationId,
            'conversation_id' => $conversationId ?: null,
            'direction'       => 'outgoing',
            'outcome_kind'    => $outcomeKind,
            'error_code'      => $errorCode,
            'error_message'   => $result['error'] ?? null,
            'http_code'       => $result['http_code'] ?? null,
            'context'         => $context,
            'user_id'         => $userId,
            'preview_text'     => $preview['text'] ?? null,
            'media_type'       => $preview['media_type'] ?? null,
            'media_file_name'  => $preview['media_file_name'] ?? null,
            'media_size'       => $preview['media_size'] ?? null,
            'created_at'      => date('Y-m-d H:i:s'),
        ]);

        if (in_array($errorCode, ['SEND_IN_PROGRESS', 'SEND_UNRESOLVED', 'DELETE_UNRESOLVED', 'EDIT_UNRESOLVED'], true)) {
            log_message('warning', "Inbox::{$context} hasil belum pasti. conversation_id={$conversationId} error_code={$errorCode} state=" . ($result['state'] ?? 'unknown'));
            return $this->response->setStatusCode((int) ($result['http_code'] ?? 409))->setJSON([
                'status' => 'error', 'error_code' => $errorCode,
                'state' => $result['state'] ?? null,
                'replayed' => (bool) ($result['replayed'] ?? false),
                'uncertain' => true,
                'message' => 'Hasil belum pasti, jangan kirim ulang dulu. Periksa status pengiriman terlebih dahulu.',
            ]);
        }

        if ($errorCode === 'OPERATION_ID_REUSED') {
            log_message('error', "Inbox::{$context} operation_id dipakai ulang. conversation_id={$conversationId}");
            return $this->response->setStatusCode(409)->setJSON([
                'status' => 'error', 'error_code' => $errorCode,
                'state' => $result['state'] ?? null,
                'replayed' => (bool) ($result['replayed'] ?? false),
                'new_key_required' => true,
                'message' => 'Kunci pengiriman tidak valid. Gunakan kunci baru sebelum mengirim ulang.',
            ]);
        }

        log_message('warning', "Inbox::{$context} gagal mengirim ke Gateway. conversation_id={$conversationId} error=" . ($result['error'] ?? 'unknown'));

        // TODO-Q2b: a failure must never reach the browser as 2xx/3xx (e.g.
        // Gateway answered HTTP 200 with success:false). Gateway error codes
        // (>= 400) pass through unchanged; the audit row above keeps the
        // original http_code.
        $httpCode = (int) ($result['http_code'] ?? 0);

        return $this->response->setStatusCode($httpCode >= 400 ? $httpCode : 502)->setJSON([
            'status' => 'error', 'error_code' => $errorCode,
            'state' => $result['state'] ?? null,
            'replayed' => (bool) ($result['replayed'] ?? false),
            'message' => $prefix . ($result['error'] ?? 'Gateway menolak permintaan.'),
        ]);
    }
}
