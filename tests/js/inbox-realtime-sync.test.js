// Tests for Tahap 5 Realtime Inbox UX (Opsi A + E + UX1-UX7):
// - A5: muatUlangDaftarSejak(), gabungPerubahanDaftar(), server_time tracking, deleted_ids, fallback
// - E1: ambilSemuaConversation() parallel batches (5), out-of-order resolution, single-page fail abort
// - UX1-UX5 & UX7: optimistic update + double-click guard + rollback, snooze alert/retry,
//   send progress status, scrollTop preservation.
// - UX6: edit/delete message optimistic update + rollback in inbox-thread.js
//
// Run: node --test tests/js/inbox-realtime-sync.test.js
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const PAGE_SOURCE = fs.readFileSync(path.join(__dirname, '../../public/assets/js/inbox-page.js'), 'utf8');
const THREAD_SOURCE = fs.readFileSync(path.join(__dirname, '../../public/assets/js/inbox-thread.js'), 'utf8');

const flush = async () => {
    for (let i = 0; i < 12; i++) await new Promise((resolve) => setImmediate(resolve));
};

function sliceBetween(src, startMarker, endMarker) {
    const a = src.indexOf(startMarker);
    const b = src.indexOf(endMarker);
    assert.ok(a !== -1, `marker awal tidak ditemukan: ${startMarker}`);
    assert.ok(b > a, `marker akhir tidak ditemukan: ${endMarker}`);
    return src.slice(a, b);
}

function sliceFunction(src, name) {
    const regex = new RegExp(`(?:async\\s+)?function\\s+${name}\\s*\\(`);
    const match = regex.exec(src);
    assert.ok(match, `fungsi ${name} tidak ditemukan`);
    const a = match.index;
    const braceStart = src.indexOf('{', a);
    let depth = 0;
    for (let i = braceStart; i < src.length; i++) {
        if (src[i] === '{') depth++;
        else if (src[i] === '}') {
            depth--;
            if (depth === 0) return src.slice(a, i + 1);
        }
    }
    throw new Error(`kurung fungsi ${name} tidak seimbang`);
}

function buatSyncContext(daftarAwal, serverTimeAwal) {
    const panggilan = [];
    let renderCount = 0;
    let kosongCount = 0;
    const blok = sliceBetween(PAGE_SOURCE, 'const CONVERSATIONS_PER_PAGE = 50;', '// Whitespace-only counts as empty');

    const ctx = {
        INBOX_PAGE_CONFIG: { serverTime: serverTimeAwal || null },
        INBOX_URL: { conversations: '/inbox/api/conversations' },
        conversationAktif: null,
        salinanConversationAktif: null,
        renderDaftarConversation() { renderCount++; },
        renderThreadHeader() {},
        kosongkanThreadPanel() { kosongCount++; ctx.conversationAktif = null; },
        fetch(url) {
            return new Promise((resolve, reject) => {
                const req = {
                    url,
                    jawab(body, status = 200) {
                        resolve({
                            ok: status >= 200 && status < 300,
                            status,
                            json: () => body,
                        });
                    },
                    gagal(msg = 'network') {
                        reject(new Error(msg));
                    },
                };
                panggilan.push(req);
            });
        },
        encodeURIComponent,
    };

    vm.createContext(ctx);
    vm.runInContext('let daftarConversation = ' + JSON.stringify(daftarAwal) + ';\n' + blok, ctx);

    return {
        ctx,
        panggilan,
        renderCount: () => renderCount,
        kosongCount: () => kosongCount,
        jalankan: (kode) => vm.runInContext(kode, ctx),
        daftar: () => JSON.parse(vm.runInContext('JSON.stringify(daftarConversation)', ctx)),
    };
}

// ================================================================
// A5: changed-since merge, deleted_ids, same-second dedupe, fallback
// ================================================================
test('A5: muatUlangDaftarSejak memakai server_time, menggabung Object.assign, menghapus deleted_ids, dan urut terbaru', async () => {
    const awal = [
        { id: 1, last_message_at: '2026-10-01 09:00:00', assigned_to: null, sla_color: 'hijau', match_snippet: { text: 'kept' } },
        { id: 2, last_message_at: '2026-10-01 08:00:00', assigned_to: 11 },
        { id: 3, last_message_at: '2026-10-01 07:00:00', assigned_to: null },
    ];
    const h = buatSyncContext(awal, '2026-10-01 09:00:00');
    h.ctx.conversationAktif = 3;

    h.jalankan('muatUlangDaftarSejak()');
    assert.equal(h.panggilan.length, 1);
    assert.equal(h.panggilan[0].url, '/inbox/api/conversations?since=2026-10-01%2009%3A00%3A00');

    // Simulasi: id=1 diambil kasir 12 (sla_color tidak dikirim di respon parsial -> dipertahankan dari lama),
    // id=99 percakapan baru, id=3 di-soft-delete.
    h.panggilan[0].jawab({
        status: 'success',
        conversations: [
            { id: 1, last_message_at: '2026-10-01 09:00:00', assigned_to: 12 },
            { id: 99, last_message_at: '2026-10-01 09:05:00', assigned_to: null },
        ],
        deleted_ids: [3],
        server_time: '2026-10-01 09:05:01',
    });
    await flush();

    const d = h.daftar();
    assert.deepEqual(d.map((c) => c.id), [99, 1, 2]);
    assert.equal(d.find((c) => c.id === 1).assigned_to, 12);
    assert.equal(d.find((c) => c.id === 1).sla_color, 'hijau');
    assert.equal(h.kosongCount(), 1, 'percakapan aktif yang terhapus harus mengosongkan thread');
    assert.equal(h.jalankan('waktuSyncDaftarServer'), '2026-10-01 09:05:01');
});

test('A5: overlap 2 detik / dua perubahan dalam detik sama tidak menghasilkan duplikat saat gabung berulang', async () => {
    const h = buatSyncContext([
        { id: 10, last_message_at: '2026-10-01 10:00:00', assigned_to: null },
        { id: 11, last_message_at: '2026-10-01 09:59:00', assigned_to: null },
    ], '2026-10-01 10:00:00');

    // Poll 1: id=10 diubah dua kali dalam detik 10:00:00 -> dikembalikan
    h.jalankan('muatUlangDaftarSejak()');
    h.panggilan[0].jawab({
        status: 'success',
        conversations: [{ id: 10, last_message_at: '2026-10-01 10:00:00', assigned_to: 5 }],
        deleted_ids: [],
        server_time: '2026-10-01 10:00:01',
    });
    await flush();

    // Poll 2 (overlap 2s mengembalikan id=10 lagi + id=11 baru berubah)
    h.jalankan('muatUlangDaftarSejak()');
    h.panggilan[1].jawab({
        status: 'success',
        conversations: [
            { id: 10, last_message_at: '2026-10-01 10:00:00', assigned_to: 5 },
            { id: 11, last_message_at: '2026-10-01 10:00:01', assigned_to: 6 },
        ],
        deleted_ids: [],
        server_time: '2026-10-01 10:00:02',
    });
    await flush();

    const d = h.daftar();
    assert.equal(d.length, 2);
    assert.equal(d.filter((c) => c.id === 10).length, 1);
    assert.equal(d.find((c) => c.id === 11).assigned_to, 6);
});

test('A5: HTTP 400 atau since kosong fallback ke putaran penuh', async () => {
    const h = buatSyncContext([{ id: 1, last_message_at: '2026-10-01 09:00:00' }], 'bad-ts');

    h.jalankan('muatUlangDaftarSejak()');
    assert.equal(h.panggilan[0].url, '/inbox/api/conversations?since=bad-ts');

    h.panggilan[0].jawab({ status: 'error', message: 'Parameter since tidak valid.' }, 400);
    await flush();

    assert.equal(h.panggilan.length, 2);
    assert.equal(h.panggilan[1].url, '/inbox/api/conversations?page=1');
    h.panggilan[1].jawab({ status: 'success', conversations: [{ id: 2, last_message_at: '2026-10-01 09:10:00' }], server_time: '2026-10-01 09:10:05' });
    await flush();

    assert.deepEqual(h.daftar(), [{ id: 2, last_message_at: '2026-10-01 09:10:00' }]);
    assert.equal(h.jalankan('waktuSyncDaftarServer'), '2026-10-01 09:10:05');
});

// ================================================================
// E1: parallel batches, out-of-order responses, single-page failure
// ================================================================
test('E1: ambilSemuaConversation paralel batch 5, tetap urut walau halaman datang acak', async () => {
    const pageRows = (start, count) => Array.from({ length: count }, (_, i) => ({
        id: start + i,
        last_message_at: '2026-10-01 08:00:00',
    }));
    const h = buatSyncContext([], null);

    let resolved = null;
    h.ctx.ambilSemuaConversation('').then((res) => { resolved = res; });

    // Page 1 dulu (50 baris -> lanjut batch paralel 2..6)
    assert.equal(h.panggilan.length, 1);
    assert.equal(h.panggilan[0].url, '/inbox/api/conversations?page=1');
    h.panggilan[0].jawab({ status: 'success', conversations: pageRows(1, 50), server_time: '2026-10-01 10:00:00' });
    await flush();

    // Batch 2..6 dikirim bersamaan (total panggilan = 1 + 5 = 6)
    assert.equal(h.panggilan.length, 6);
    assert.deepEqual(
        h.panggilan.slice(1).map((r) => r.url),
        [2, 3, 4, 5, 6].map((p) => '/inbox/api/conversations?page=' + p)
    );

    // Jawab TIDAK BERURUTAN: page 6, 4, 2, 5, 3 (page 4 punya < 50 baris -> selesai di page 4)
    h.panggilan[5].jawab({ status: 'success', conversations: [] });
    h.panggilan[3].jawab({ status: 'success', conversations: pageRows(151, 10) });
    h.panggilan[1].jawab({ status: 'success', conversations: pageRows(51, 50) });
    h.panggilan[4].jawab({ status: 'success', conversations: [] });
    h.panggilan[2].jawab({ status: 'success', conversations: pageRows(101, 50) });
    await flush();

    assert.ok(Array.isArray(resolved));
    assert.equal(resolved.length, 160);
    assert.deepEqual(JSON.parse(JSON.stringify(resolved.map((c) => c.id))), Array.from({ length: 160 }, (_, i) => i + 1));
    assert.equal(resolved._serverTime, '2026-10-01 10:00:00');
});

test('E1: satu halaman gagal dalam batch -> seluruh putaran ditolak dan daftar lama utuh', async () => {
    const pageRows = (start, count) => Array.from({ length: count }, (_, i) => ({ id: start + i }));
    const h = buatSyncContext([{ id: 999, tanda: 'lama' }], '2026-10-01 09:00:00');

    h.jalankan('muatUlangDaftarConversation()');
    h.panggilan[0].jawab({ status: 'success', conversations: pageRows(1, 50), server_time: '2026-10-01 10:00:00' });
    await flush();

    assert.equal(h.panggilan.length, 6);
    h.panggilan[1].jawab({ status: 'success', conversations: pageRows(51, 50) });
    h.panggilan[2].gagal('timeout');
    h.panggilan[3].jawab({ status: 'success', conversations: pageRows(101, 50) });
    h.panggilan[4].jawab({ status: 'success', conversations: [] });
    h.panggilan[5].jawab({ status: 'success', conversations: [] });
    await flush();

    assert.deepEqual(h.daftar(), [{ id: 999, tanda: 'lama' }]);
    assert.equal(h.jalankan('putaranDaftarBerjalan'), false);
    assert.equal(h.jalankan('waktuSyncDaftarServer'), '2026-10-01 09:00:00');
});

// ================================================================
// UX1-UX5 + UX7: optimistic, loading/guard, rollback, scroll
// ================================================================
function buatUxContext() {
    const calls = [];
    const toasts = [];
    const elements = {};
    const mkEl = (id, extra = {}) => {
        const el = {
            id,
            innerHTML: '',
            textContent: '',
            value: '',
            className: '',
            style: {},
            disabled: false,
            scrollTop: 0,
            scrollHeight: 1000,
            clientHeight: 300,
            classList: {
                _set: new Set(['d-none']),
                add(c) { this._set.add(c); },
                remove(c) { this._set.delete(c); },
                toggle(c, on) { on ? this._set.add(c) : this._set.delete(c); },
                contains(c) { return this._set.has(c); },
            },
            querySelectorAll: () => [],
            focus() {},
            ...extra,
        };
        elements[id] = el;
        return el;
    };

    ['inboxListPanel', 'threadHeader', 'perluDibalasBadge', 'teksBalasan', 'btnKirimBalasan',
     'btnLampirkanMedia', 'btnTemplateBalasan', 'btnEmojiBalasan', 'statusKirimBalasan',
     'snoozeAlert', 'snoozeAlertMessage', 'btnCobaLagiSnooze', 'btnCobaSimpanAlasanSnooze',
     'snoozeLabelDurasi', 'snoozeAlasan', 'btnKirimSnooze', 'modalSnooze', 'nudgeAmbilBanner',
     'formBalas'].forEach((id) => mkEl(id));

    const modalState = { hidden: false };

    const codeParts = [
        'const QUEUE_STATUS_LABEL = { belum_diambil: "Belum Diambil", open: "Open", menunggu: "Menunggu", ditunda: "Ditunda", selesai: "Selesai", grup: "Grup" };',
        'const RESPONSE_STATE_LABEL = { perlu_dibalas: { text: "Perlu Dibalas", kelas: "bg-danger" }, menunggu_customer: { text: "Menunggu Customer", kelas: "bg-info" }, follow_up: { text: "Follow-up", kelas: "bg-warning" }, selesai: { text: "Selesai", kelas: "bg-secondary" } };',
        'const SLA_WARNA = {};',
        'const AVATAR_WARNA = ["#0d6efd"];',
        'let buatPesananBerjalan = false;',
        'let gatewayTerhubung = true;',
        'let antrianMediaBalasan = [];',
        'let kutipanAktif = null;',
        'let pesanTerkirimTanpaKutipan = new Set();',
        'const namaKasirById = { "11": "U11", "12": "U12" };',
        'const currentUserId = 11;',
        'const currentUserRole = "kasir";',
        'let conversationAktif = 5;',
        'let salinanConversationAktif = null;',
        'let daftarConversation = [{ id: 5, jid_type: "pn", status: "open", assigned_to: null, assigned_to_name: null, response_state: "perlu_dibalas", queue_status: "belum_diambil", bisa_diambil: true, bisa_ditutup: true, phone: "62812" }];',
        'let filterAktif = "belum_diambil";',
        'let kataKunciAktif = "";',
        sliceFunction(PAGE_SOURCE, 'cariConversation'),
        sliceFunction(PAGE_SOURCE, 'conversationAktifSaatIni'),
        sliceFunction(PAGE_SOURCE, 'renderFilterButtons'),
        sliceFunction(PAGE_SOURCE, 'renderTabCounts'),
        sliceFunction(PAGE_SOURCE, 'renderBadgePerluDibalas'),
        sliceFunction(PAGE_SOURCE, 'renderTitikSla'),
        sliceFunction(PAGE_SOURCE, 'renderSnippetCocok'),
        sliceFunction(PAGE_SOURCE, 'renderAvatarConversation'),
        sliceFunction(PAGE_SOURCE, 'renderDaftarConversation'),
        sliceFunction(PAGE_SOURCE, 'formatIdentitasCustomer'),
        sliceFunction(PAGE_SOURCE, 'menitSampaiBesokPagi'),
        sliceFunction(PAGE_SOURCE, 'renderThreadHeader'),
        sliceBetween(PAGE_SOURCE, 'let aksiHeaderBerjalan =', 'function panggilWhatsappDibaca('),
        sliceBetween(PAGE_SOURCE, 'const SNOOZE_ALASAN_MAKS_BYTE = 4096;', '// CATATAN INTERNAL'),
        sliceFunction(PAGE_SOURCE, 'tutupPercakapan'),
        sliceFunction(PAGE_SOURCE, 'ambilPercakapan'),
        sliceFunction(PAGE_SOURCE, 'lepasPercakapan'),
        sliceFunction(PAGE_SOURCE, 'tampilkanStatusKirimBalasan'),
        sliceFunction(PAGE_SOURCE, 'sembunyikanStatusKirimBalasan'),
        sliceFunction(PAGE_SOURCE, 'tanganiKegagalanKirimBalasan'),
        sliceFunction(PAGE_SOURCE, 'kirimBalasan'),
        sliceFunction(PAGE_SOURCE, 'kirimSatuMediaBalasan'),
        sliceFunction(PAGE_SOURCE, 'kirimAntrianMediaBalasan'),
    ].join('\n');

    const ctx = {
        INBOX_URL: { percakapan: '/inbox/percakapan/', kirim: '/inbox/kirim', kirimMedia: '/inbox/kirim-media' },
        document: {
            getElementById: (id) => elements[id] || mkEl(id),
            querySelector: () => null,
            querySelectorAll: () => [],
            createElement: () => ({ className: '', title: '', style: {}, appendChild() {}, addEventListener() {} }),
            createTextNode: (t) => ({ textContent: t }),
        },
        bootstrap: {
            Modal: {
                getOrCreateInstance: () => ({
                    show() { modalState.hidden = false; },
                    hide() { modalState.hidden = true; },
                }),
            },
        },
        TextEncoder,
        URLSearchParams,
        FormData: class { constructor() { this.d = []; } append(k, v) { this.d.push([k, v]); } },
        escapeHtmlInbox: (s) => String(s || ''),
        formatWaktuInbox: () => '10:00',
        showToast: (m, t) => toasts.push({ m, t }),
        segarkanSetelahAksi: (id) => calls.push({ url: 'segarkan:' + id }),
        segarkanPercakapanSetelahAksi: (id) => calls.push({ url: 'segarkanOne:' + id }),
        muatUlangDaftarCepat: () => {},
        panggilWhatsappDibaca: () => {},
        tutupNudgeAmbil: () => {},
        muatUlangPesan: () => {},
        tutupEmojiPanel: () => {},
        ambilOperationIdBalasan: () => 'op-1',
        buangOperationIdBalasan: () => {},
        autoResizeTeksBalasan: () => {},
        batalkanKutipan: () => {},
        tampilkanBubbleOutgoing: (m) => calls.push({ url: 'bubble:' + m.id }),
        renderAntrianMediaBalasan: () => {},
        buatOperationId: () => 'op-media',
        fetch(url, opts) {
            return new Promise((resolve, reject) => {
                calls.push({
                    url,
                    opts,
                    jawab: (body) => resolve({ json: () => body }),
                    gagal: (msg = 'network') => reject(new Error(msg)),
                });
            });
        },
        encodeURIComponent,
    };

    vm.createContext(ctx);
    vm.runInContext(codeParts, ctx);
    return { ctx, calls, toasts, elements, modalState, jalankan: (k) => vm.runInContext(k, ctx) };
}

test('UX1+UX2: ambilPercakapan optimistic instan, cegah klik ganda, dan rollback pada 409', async () => {
    const u = buatUxContext();
    u.jalankan('ambilPercakapan()');
    u.jalankan('ambilPercakapan()'); // klik kedua saat berjalan -> diabaikan

    assert.equal(u.calls.length, 1, 'klik ganda harus dicegah');
    assert.equal(u.jalankan('daftarConversation[0].assigned_to'), 11, 'optimistic langsung terpasang');
    assert.match(u.elements.threadHeader.innerHTML, /Dipegang: U11/);
    assert.match(u.elements.threadHeader.innerHTML, /Menyimpan\.\.\./);

    u.calls[0].jawab({ status: 'error', message: 'Percakapan ini sudah diambil oleh U12.' });
    await flush();

    assert.equal(u.jalankan('daftarConversation[0].assigned_to'), null, 'rollback ke pemilik semula');
    assert.equal(u.jalankan('daftarConversation[0].queue_status'), 'belum_diambil');
    assert.equal(u.toasts[0].m, 'Percakapan ini sudah diambil oleh U12.');
});

test('UX1+UX2: tutupPercakapan optimistic closed + lock composer, rollback jika gagal', async () => {
    const u = buatUxContext();
    u.jalankan('tutupPercakapan()');

    assert.equal(u.jalankan('daftarConversation[0].status'), 'closed');
    assert.equal(u.elements.teksBalasan.disabled, true);
    assert.match(u.elements.threadHeader.innerHTML, /CLOSED/);
    assert.match(u.elements.threadHeader.innerHTML, /Menutup\.\.\./);

    u.calls[0].gagal('offline');
    await flush();

    assert.equal(u.jalankan('daftarConversation[0].status'), 'open');
    assert.equal(u.elements.teksBalasan.disabled, false);
    assert.match(u.toasts[0].m, /Gagal menghubungi server/);
});

test('UX3: modal snooze tetap terbuka saat gagal, alasan utuh, dan retry note tidak memanggil /snooze lagi', async () => {
    const u = buatUxContext();
    u.jalankan('bukaModalSnooze(60, "1 jam")');
    u.elements.snoozeAlasan.value = 'Tunggu transfer DP';
    u.jalankan('kirimSnoozeDariModal({ preventDefault() {} })');

    assert.equal(u.modalState.hidden, false, 'modal tidak boleh tutup sebelum server jawab');
    assert.equal(u.calls[0].url, '/inbox/percakapan/5/snooze');

    // 1) Snooze sukses, note alasan gagal
    u.calls[0].jawab({ status: 'success' });
    await flush();
    const noteCall = u.calls.find((c) => c.url === '/inbox/percakapan/5/catatan');
    assert.ok(noteCall);
    noteCall.jawab({ status: 'error', message: 'DB sibuk' });
    await flush();

    assert.equal(u.modalState.hidden, false, 'modal tetap terbuka saat note gagal');
    assert.equal(u.elements.snoozeAlasan.value, 'Tunggu transfer DP');
    assert.equal(u.elements.btnCobaSimpanAlasanSnooze.classList.contains('d-none'), false);

    // 2) Klik "Coba simpan alasan lagi" -> hanya memanggil /catatan, bukan /snooze
    const jumlahSebelum = u.calls.length;
    u.jalankan('cobaSimpanAlasanSnooze()');
    const panggilanBaru = u.calls.slice(jumlahSebelum);
    assert.equal(panggilanBaru.length, 1);
    assert.equal(panggilanBaru[0].url, '/inbox/percakapan/5/catatan');
    panggilanBaru[0].jawab({ status: 'success' });
    await flush();

    assert.equal(u.modalState.hidden, true);
});

test('UX4+UX5: statusKirimBalasan tampil "Mengirim…" saat kirim teks dan progres per file saat kirim media', async () => {
    const u = buatUxContext();
    const fetchCalls = () => u.calls.filter((c) => typeof c.jawab === 'function');
    u.elements.teksBalasan.value = 'Halo kak';
    u.jalankan('kirimBalasan({ preventDefault() {} })');

    assert.equal(u.elements.statusKirimBalasan.style.display, 'block');
    assert.equal(u.elements.statusKirimBalasan.textContent, 'Mengirim\u2026');
    assert.equal(u.elements.btnKirimBalasan.disabled, true);

    fetchCalls()[0].jawab({ status: 'success', message: { id: 77, text: 'Halo kak' } });
    await flush();
    assert.equal(u.elements.statusKirimBalasan.style.display, 'none');

    // Gagal kirim teks -> draft tetap dipertahankan, status error tampil
    u.elements.teksBalasan.value = 'Draft penting';
    u.jalankan('kirimBalasan({ preventDefault() {} })');
    fetchCalls()[1].jawab({ status: 'error', message: 'Gateway sibuk' });
    await flush();
    assert.equal(u.elements.teksBalasan.value, 'Draft penting');
    assert.equal(u.elements.statusKirimBalasan.style.display, 'block');
    assert.equal(u.elements.statusKirimBalasan.textContent, 'Gateway sibuk');

    // Kirim media 2 file
    u.jalankan('antrianMediaBalasan = [{ id: 1, file: { name: "a.jpg" }, status: "pending" }, { id: 2, file: { name: "b.jpg" }, status: "pending" }];');
    u.jalankan('kirimAntrianMediaBalasan()');
    assert.equal(u.elements.statusKirimBalasan.textContent, 'Mengirim 1 dari 2\u2026');
    fetchCalls()[2].jawab({ status: 'success', message: { id: 78 } });
    await flush();
    assert.equal(u.elements.statusKirimBalasan.textContent, 'Mengirim 2 dari 2\u2026');
    fetchCalls()[3].jawab({ status: 'success', message: { id: 79 } });
    await flush();
    assert.equal(u.elements.statusKirimBalasan.style.display, 'none');
});

test('UX7: renderDaftarConversation mempertahankan scrollTop', () => {
    const u = buatUxContext();
    u.elements.inboxListPanel.scrollTop = 240;
    u.elements.inboxListPanel.scrollHeight = 1200;
    u.elements.inboxListPanel.clientHeight = 400;

    u.jalankan('renderDaftarConversation()');
    assert.equal(u.elements.inboxListPanel.scrollTop, 240);

    // Clamp bila daftar memendek
    u.elements.inboxListPanel.scrollTop = 900;
    u.elements.inboxListPanel.scrollHeight = 500;
    u.elements.inboxListPanel.clientHeight = 400;
    u.jalankan('renderDaftarConversation()');
    assert.equal(u.elements.inboxListPanel.scrollTop, 100);
});

// ================================================================
// UX6: optimistic edit / hapus pesan di inbox-thread.js + rollback
// ================================================================
test('UX6: terapkanEditPesanOptimistic / terapkanHapusPesanOptimistic + pulihkanPesanOptimistic', () => {
    const msg = { id: 42, direction: 'outgoing', message_type: 'text', text: 'Asli', is_edited: false, is_revoked: false };
    let renderCalls = 0;
    const ctx = {
        threadDikenal: new Map([['42', msg]]),
        pesanCached: { 42: msg },
        urutkanPesan: (m) => Array.from(m.values()),
        renderPesan: () => { renderCalls++; },
    };
    vm.createContext(ctx);
    vm.runInContext(
        [
            sliceFunction(THREAD_SOURCE, 'gambarUlangThread'),
            sliceFunction(THREAD_SOURCE, 'terapkanEditPesanOptimistic'),
            sliceFunction(THREAD_SOURCE, 'terapkanHapusPesanOptimistic'),
            sliceFunction(THREAD_SOURCE, 'pulihkanPesanOptimistic'),
        ].join('\n'),
        ctx
    );

    const snapEdit = vm.runInContext('terapkanEditPesanOptimistic(42, "Revisi")', ctx);
    assert.equal(ctx.threadDikenal.get('42').text, 'Revisi');
    assert.equal(ctx.threadDikenal.get('42').is_edited, true);
    assert.equal(renderCalls, 1);

    vm.runInContext('pulihkanPesanOptimistic(42, ' + JSON.stringify(snapEdit) + ')', ctx);
    assert.equal(ctx.threadDikenal.get('42').text, 'Asli');
    assert.equal(ctx.threadDikenal.get('42').is_edited, false);

    const snapHapus = vm.runInContext('terapkanHapusPesanOptimistic(42)', ctx);
    assert.equal(ctx.threadDikenal.get('42').is_revoked, true);
    assert.equal(ctx.threadDikenal.get('42').text, null);

    vm.runInContext('pulihkanPesanOptimistic(42, ' + JSON.stringify(snapHapus) + ')', ctx);
    assert.equal(ctx.threadDikenal.get('42').is_revoked, false);
    assert.equal(ctx.threadDikenal.get('42').text, 'Asli');
});

// ================================================================
// Regresi: simpanProfilPelanggan, tutupPercakapan, simpanKonfirmasiNomor
// menggabung ke entri lama (tidak menimpa queue_status/sla_color/match_snippet)
// ================================================================
test('simpanProfilPelanggan mempertahankan queue_status, sla_color, response_state, match_snippet dan memanggil muatUlangDaftarSejak', async () => {
    const reqs = [];
    let sejakCalls = 0;
    let renderListCalls = 0;
    let renderHeaderCalls = 0;
    const domValues = {
        editProfilNama: 'Nama Baru',
        editProfilTelepon: '08123456789',
        btnSimpanProfil: { disabled: false, innerHTML: '' },
        modalEditProfil: {},
    };
    const ctx = {
        conversationAktif: 55,
        daftarConversation: [{
            id: 55,
            contact_name: 'Nama Lama',
            queue_status: 'open',
            sla_color: 'green',
            response_state: 'perlu_balas',
            match_snippet: 'cetak foto',
        }],
        INBOX_URL: { percakapan: '/inbox/percakapan/' },
        document: { getElementById: (id) => ({ value: domValues[id] || '', disabled: false, innerHTML: '' }) },
        bootstrap: { Modal: { getOrCreateInstance: () => ({ hide() {} }) } },
        showToast() {},
        renderDaftarConversation() { renderListCalls++; },
        renderThreadHeader() { renderHeaderCalls++; },
        muatUlangDaftarSejak() { sejakCalls++; },
        encodeURIComponent,
        fetch(url, opts) {
            return new Promise((resolve) => reqs.push({ url, opts, resolve }));
        },
    };
    vm.createContext(ctx);
    vm.runInContext(sliceFunction(PAGE_SOURCE, 'simpanProfilPelanggan'), ctx);

    const ret = vm.runInContext('simpanProfilPelanggan({ preventDefault() {} })', ctx);
    assert.equal(ret, false);
    assert.equal(reqs.length, 1);

    reqs[0].resolve({
        json: async () => ({
            status: 'success',
            conversation: { id: 55, contact_name: 'Nama Baru', manual_phone: '628123456789' },
        }),
    });
    await flush();

    assert.equal(ctx.daftarConversation[0].contact_name, 'Nama Baru');
    assert.equal(ctx.daftarConversation[0].queue_status, 'open');
    assert.equal(ctx.daftarConversation[0].sla_color, 'green');
    assert.equal(ctx.daftarConversation[0].response_state, 'perlu_balas');
    assert.equal(ctx.daftarConversation[0].match_snippet, 'cetak foto');
    assert.equal(renderListCalls, 1);
    assert.equal(renderHeaderCalls, 1);
    assert.equal(sejakCalls, 1);
});

test('tutupPercakapan menggabung respons ke daftarConversation dan salinanConversationAktif', () => {
    let capturedOpts = null;
    const convAwal = {
        id: 77,
        status: 'open',
        jid_type: 'pn',
        queue_status: 'selesai',
        sla_color: 'green',
        match_snippet: 'halo',
    };
    const ctx = {
        INBOX_URL: { percakapan: '/inbox/percakapan/' },
        daftarConversation: [Object.assign({}, convAwal)],
        salinanConversationAktif: Object.assign({}, convAwal),
        showToast() {},
        renderDaftarConversation() {},
        renderThreadHeader() {},
        jalankanAksiHeader(opts) { capturedOpts = opts; },
    };
    vm.createContext(ctx);
    vm.runInContext(sliceFunction(PAGE_SOURCE, 'tutupPercakapan'), ctx);
    vm.runInContext('tutupPercakapan()', ctx);

    capturedOpts.saatSukses(77, {
        status: 'success',
        conversation: { id: 77, status: 'closed', assigned_to: null },
    });

    assert.equal(ctx.daftarConversation[0].status, 'closed');
    assert.equal(ctx.daftarConversation[0].queue_status, 'selesai');
    assert.equal(ctx.daftarConversation[0].sla_color, 'green');
    assert.equal(ctx.daftarConversation[0].match_snippet, 'halo');
    assert.equal(ctx.salinanConversationAktif.status, 'closed');
    assert.equal(ctx.salinanConversationAktif.sla_color, 'green');
});

test('simpanKonfirmasiNomor mempertahankan queue_status, sla_color, response_state, match_snippet', async () => {
    const reqs = [];
    const ctx = {
        conversationAktif: 88,
        daftarConversation: [{
            id: 88,
            phone: null,
            queue_status: 'open',
            sla_color: 'yellow',
            response_state: 'perlu_balas',
            match_snippet: 'frame',
        }],
        INBOX_URL: { percakapan: '/inbox/percakapan/' },
        document: { getElementById: (id) => ({ value: id === 'konfirmasiNomorInput' ? '081122334455' : '', disabled: false, innerHTML: '' }) },
        bootstrap: { Modal: { getOrCreateInstance: () => ({ hide() {} }) } },
        showToast() {},
        renderDaftarConversation() {},
        renderThreadHeader() {},
        encodeURIComponent,
        fetch(url, opts) {
            return new Promise((resolve) => reqs.push({ url, opts, resolve }));
        },
    };
    vm.createContext(ctx);
    vm.runInContext(sliceFunction(PAGE_SOURCE, 'simpanKonfirmasiNomor'), ctx);

    vm.runInContext('simpanKonfirmasiNomor({ preventDefault() {} })', ctx);
    assert.equal(reqs.length, 1);

    reqs[0].resolve({
        json: async () => ({
            status: 'success',
            conversation: { id: 88, phone: '6281122334455' },
        }),
    });
    await flush();

    assert.equal(ctx.daftarConversation[0].phone, '6281122334455');
    assert.equal(ctx.daftarConversation[0].queue_status, 'open');
    assert.equal(ctx.daftarConversation[0].sla_color, 'yellow');
    assert.equal(ctx.daftarConversation[0].response_state, 'perlu_balas');
    assert.equal(ctx.daftarConversation[0].match_snippet, 'frame');
});
