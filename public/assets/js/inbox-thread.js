/*
 * Inbox thread (panel pesan): rendering per pesan, kutipan, aksi, dan state media.
 * Dipindahkan dari app/Views/inbox/index.php (docs/requirements/2026-10-02-perbaikan-thread-inbox.md, P2/P3).
 *
 * Script biasa (bukan module): fungsi dan state di bawah sengaja global karena
 * dipakai handler inline pada HTML yang dirender (onclick/onerror/onload) dan
 * oleh index.php. Nilai dari PHP datang lewat satu objek konfigurasi:
 *   window.INBOX_THREAD_CONFIG = { mediaBaseUrl: '.../inbox/media/', maxMediaDownloadMb: 20 };
 * Dimuat SEBELUM script inline index.php.
 */
const threadConfig = (typeof globalThis.INBOX_THREAD_CONFIG === 'object' && globalThis.INBOX_THREAD_CONFIG) || {};

// ================================================================
// STATE
// ================================================================
// id pesan yang medianya sudah dipastikan PERMANEN gagal (410 dari
// Gateway) -- tidak pernah dicoba lagi selama halaman ini terbuka.
// Kunci SELALU String(id) supaya konsisten dengan nilai yang dibaca
// ulang dari atribut DOM setelah kegagalan (lihat tanganiMediaGagal()).
// Reset tiap reload halaman (cukup untuk 1 sesi kerja, tidak perlu
// persisten di frontend).
const mediaGagal = new Set();

// Kegagalan SEMENTARA per id pesan: { kategori, cobaan, terakhirMs }.
// Dipisah dari mediaGagal supaya foto yang cuma kesulitan sesaat tetap
// dicoba lagi (plan-bugfix-inbox-media-unavailable-v1.0, REQ-003/REQ-004),
// dengan jumlah percobaan DAN jeda waktu dibatasi supaya media yang
// benar-benar rusak tidak memicu request tiap siklus polling 4 detik.
const mediaSementara = new Map();
const MEDIA_COBAAN_MAKS = 3;
const MEDIA_JEDA_COBAAN_MS = 30000;
let gatewayTerhubung = true; // Tahap F -- optimistic default sebelum poll pertama datang

/* Pesan yang terkirim tapi kutipannya tidak sampai ke penerima
   (reaksi (a) REQ-006, `quote_applied:false`). Sengaja disimpan di
   memori saja, TIDAK kolom di database: penanda ini menggambarkan
   hasil percobaan kirim yang sedang berjalan, dan menghilang saat
   halaman dimuat ulang (ASSUMPTION-008). */
const pesanTerkirimTanpaKutipan = new Set();

/* Data pesan hasil render terakhir, dipakai pilihKutipan() agar kotak
   kutipan bisa ditampilkan tanpa request tambahan. Direset setiap
   renderPesan() supaya tidak menahan baris lama. */
let pesanCached = {};

// ================================================================
// UNDUH MEDIA (gambar, dokumen, sticker)
// ================================================================
// Mode pilih untuk unduh massal. Disimpan di memori klien dan ikut masuk ke
// HTML bubble (checkbox), jadi diffing polling tidak menghapus pilihan.
let modePilih = false;
const pilihanUnduh = new Set(); // String(id pesan)

// ponytail: unduhan massal berurutan dengan batas per aksi; upgrade path:
// endpoint server yang mengemas banyak file bila batas ini terasa sempit.
const UNDUH_MAKS_SEKALIGUS = 100;
const UNDUH_JEDA_MS = 300;

function pesanBisaDiunduh(m) {
    return !!m && (m.message_type === 'image' || m.message_type === 'document' || m.message_type === 'sticker') &&
        m.is_internal !== true && m.is_internal !== 1 && m.is_internal !== '1' &&
        !mediaGagal.has(String(m.id));
}

// Nama file dari header Content-Disposition (filename* lebih diutamakan).
function namaFileDariHeader(header, cadangan) {
    const h = String(header || '');
    const utf8 = h.match(/filename\*\s*=\s*UTF-8''([^;]+)/i);

    if (utf8) {
        try { return decodeURIComponent(utf8[1].trim()); } catch (e) { /* jatuh ke filename */ }
    }

    const biasa = h.match(/filename\s*=\s*"([^"]*)"/i);

    return biasa && biasa[1] ? biasa[1] : cadangan;
}

function formatUkuranFile(byte) {
    const n = Number(byte);
    if (!isFinite(n) || n <= 0) return '';
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return Math.round(n / 1024) + ' KB';

    return (n / (1024 * 1024)).toFixed(1).replace('.', ',') + ' MB';
}

function ekstensiNama(nama) {
    const m = String(nama || '').match(/\.([A-Za-z0-9]{1,6})$/);

    return m ? m[1].toLowerCase() : '';
}

function ikonDokumen(nama) {
    const peta = {
        pdf: 'fa-file-pdf', doc: 'fa-file-word', docx: 'fa-file-word', xls: 'fa-file-excel', xlsx: 'fa-file-excel', csv: 'fa-file-csv',
        ppt: 'fa-file-powerpoint', pptx: 'fa-file-powerpoint', zip: 'fa-file-zipper', rar: 'fa-file-zipper',
        jpg: 'fa-file-image', jpeg: 'fa-file-image', png: 'fa-file-image', webp: 'fa-file-image', txt: 'fa-file-lines'
    };

    return peta[ekstensiNama(nama)] || 'fa-file-alt';
}

function pesanKegagalanUnduh(kategori) {
    if (kategori === 'kadaluarsa') return 'Media sudah kadaluarsa di WhatsApp, tidak bisa diunduh.';
    if (kategori === 'terlalu_besar') return 'Lampiran terlalu besar untuk diunduh (batas ' + threadConfig.maxMediaDownloadMb + 'MB).';
    if (kategori === 'sementara') return 'Gateway belum bisa dihubungi, coba lagi sebentar lagi.';

    return 'Gagal mengunduh media.';
}

/* Unduh satu media: fetch ?unduh=1 -> blob -> <a download>. Kegagalan
   (410/413/502/jaringan) menjadi toast, bukan tab berisi JSON. Mengembalikan
   Promise<{ok, kategori}> dan tidak pernah reject.
   CATATAN (dicoba lalu DIBATALKAN -- ponytail): sempat diganti jadi HEAD-check
   + navigasi <a href> langsung ke URL server supaya download manager pihak
   ketiga (IDM) mencegat request jaringan asli alih-alih blob: URL -- tujuannya
   supaya nama file tetap benar walau IDM dibatalkan di tengah proses. Terbukti
   SALAH di uji nyata: saat IDM dibatalkan pada pendekatan itu, unduhan gagal
   TOTAL ("File wasn't available on site", 2026-10-04) -- lebih buruk dari
   masalah semula (nama file salah tapi file tetap tersimpan). Kembali ke
   fetch+blob: body sudah di memori SEBELUM IDM sempat ikut campur, jadi
   browser selalu punya fallback simpan walau IDM membatalkan -- nama file
   kadang salah (fallback 'media-<id>') saat IDM ikut campur lalu batal,
   tapi file selalu berhasil tersimpan, yang lebih penting. */
function unduhMedia(id, opsi) {
    opsi = opsi || {};
    const kunci = String(id);

    return fetch(threadConfig.mediaBaseUrl + kunci + '?unduh=1')
        .then(function(res) {
            if (!res.ok) {
                return { ok: false, kategori: kategoriStatusMedia(res.status) };
            }

            return res.blob().then(function(blob) {
                const nama = namaFileDariHeader(res.headers.get('Content-Disposition'), 'media-' + kunci);
                const url = URL.createObjectURL(blob);
                const a = document.createElement('a');
                a.href = url;
                a.download = nama;
                a.style.display = 'none';
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function() { URL.revokeObjectURL(url); }, 10000);

                return { ok: true, kategori: null };
            });
        })
        .catch(function() {
            return { ok: false, kategori: 'sementara' };
        })
        .then(function(hasil) {
            if (!hasil.ok && !opsi.senyap) tampilkanToastThread(pesanKegagalanUnduh(hasil.kategori), 'warning');

            return hasil;
        });
}

// Tombol unduh di bubble/lightbox: spinner + nonaktif selama proses.
// `opsi.skipGate` dipakai unduhDariLightbox() yang sudah melewati Nudge 2
// sendiri, supaya modal konfirmasi tidak muncul dua kali.
function unduhSatu(id, tombol, opsi) {
    opsi = opsi || {};
    if (tombol && tombol.disabled) return Promise.resolve(null);

    const gate = (opsi.skipGate || typeof nudgeUnduhGate !== 'function')
        ? Promise.resolve(true)
        : nudgeUnduhGate();

    return gate.then(function(lanjut) {
        if (!lanjut) return null;

        const html = tombol ? tombol.innerHTML : '';
        if (tombol) {
            tombol.disabled = true;
            tombol.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
        }

        return unduhMedia(id).then(function(hasil) {
            if (tombol) {
                tombol.disabled = false;
                tombol.innerHTML = html;
            }

            return hasil;
        });
    });
}

/* Antrean unduhan berurutan (fungsi murni; `unduhFn`/`jedaFn` disuntikkan
   agar bisa dites). Mengembalikan Promise<{berhasil, gagal, perKategori}>. */
function unduhBeruntun(ids, unduhFn, jedaFn) {
    const hasil = { berhasil: 0, gagal: 0, perKategori: {} };

    return ids.reduce(function(rantai, id, i) {
        return rantai
            .then(function() { return i > 0 ? jedaFn(UNDUH_JEDA_MS) : null; })
            .then(function() { return unduhFn(id); })
            .then(function(r) {
                if (r && r.ok) {
                    hasil.berhasil += 1;
                } else {
                    hasil.gagal += 1;
                    const k = (r && r.kategori) || 'lain';
                    hasil.perKategori[k] = (hasil.perKategori[k] || 0) + 1;
                }
            });
    }, Promise.resolve()).then(function() { return hasil; });
}

function ringkasanUnduhan(hasil) {
    let teks = hasil.berhasil + ' berhasil diunduh';

    if (hasil.gagal > 0) {
        const nama = { kadaluarsa: 'kadaluarsa', terlalu_besar: 'terlalu besar', sementara: 'Gateway belum terhubung', lain: 'gagal' };
        const rinci = Object.keys(hasil.perKategori).map(function(k) { return hasil.perKategori[k] + ' ' + (nama[k] || k); });
        teks += ', ' + hasil.gagal + ' gagal (' + rinci.join(', ') + ')';
    }

    return teks + '.';
}

// ---- mode pilih ------------------------------------------------------
function pesanBisaDipilih(m) {
    return modePilih && pesanBisaDiunduh(m);
}

function alihkanModePilih(aktif) {
    modePilih = typeof aktif === 'boolean' ? aktif : !modePilih;
    if (!modePilih) pilihanUnduh.clear();
    perbaruiBarPilih();
    if (threadKonvId !== null) gambarUlangThread();
}

function alihkanPilihan(id, dipilih) {
    const kunci = String(id);

    if (dipilih) {
        pilihanUnduh.add(kunci);
    } else {
        pilihanUnduh.delete(kunci);
    }
    perbaruiBarPilih();
}

function perbaruiBarPilih() {
    const bar = document.getElementById('barPilihUnduh');
    const tombol = document.getElementById('btnModePilih');
    if (tombol) {
        const adaMedia = Array.from(threadDikenal.values()).some(pesanBisaDiunduh);
        tombol.style.display = (threadKonvId !== null && adaMedia) ? 'inline-flex' : 'none';
        tombol.classList.toggle('aktif', modePilih);
    }
    if (!bar) return;

    bar.style.display = modePilih ? 'flex' : 'none';
    const jumlah = bar.querySelector('.inbox-pilih-jumlah');
    if (jumlah) jumlah.textContent = String(pilihanUnduh.size);
    const aksi = bar.querySelector('.inbox-pilih-unduh');
    if (aksi) aksi.disabled = pilihanUnduh.size === 0;
}

let sedangUnduhMassal = false;

function unduhTerpilih() {
    if (sedangUnduhMassal || pilihanUnduh.size === 0) return Promise.resolve(null);

    // Nudge 2 (Fase 2): tanya SEKALI sebelum seluruh batch dimulai.
    // [Batal] membatalkan seluruh batch -- tidak ada file yang diunduh,
    // pilihan tetap utuh.
    const gate = (typeof nudgeUnduhGate === 'function')
        ? nudgeUnduhGate()
        : Promise.resolve(true);

    return gate.then(function(lanjut) {
        if (!lanjut) return null;

        // Urutan thread (lama -> baru), hanya yang masih ada dan layak diunduh.
        let ids = urutkanPesan(threadDikenal).filter(function(m) { return pilihanUnduh.has(String(m.id)) && pesanBisaDiunduh(m); })
            .map(function(m) { return m.id; });
        let terpotong = 0;

        if (ids.length > UNDUH_MAKS_SEKALIGUS) {
            terpotong = ids.length - UNDUH_MAKS_SEKALIGUS;
            ids = ids.slice(0, UNDUH_MAKS_SEKALIGUS);
        }

        sedangUnduhMassal = true;
        const bar = document.getElementById('barPilihUnduh');
        const aksi = bar && bar.querySelector('.inbox-pilih-unduh');
        if (aksi) aksi.disabled = true;

        return unduhBeruntun(ids, function(id) { return unduhMedia(id, { senyap: true }); }, function(ms) {
            return new Promise(function(resolve) { setTimeout(resolve, ms); });
        }).then(function(hasil) {
            sedangUnduhMassal = false;
            let teks = ringkasanUnduhan(hasil);
            if (terpotong > 0) teks += ' ' + terpotong + ' file lain belum diunduh (batas ' + UNDUH_MAKS_SEKALIGUS + ' per aksi).';
            tampilkanToastThread(teks, hasil.gagal > 0 ? 'warning' : 'success');

            // Yang berhasil dilepas dari pilihan; yang gagal tetap tercentang untuk dicoba lagi.
            if (hasil.gagal === 0) {
                alihkanModePilih(false);
            } else {
                perbaruiBarPilih();
            }

            return hasil;
        });
    });
}

// ---- lightbox gambar -------------------------------------------------
let lightboxIdAktif = null;
let lightboxDaftarId = [];
let lightboxToken = 0;

function daftarIdGambarThread() {
    if (typeof document === 'undefined' || !document.querySelectorAll) return [];
    const seen = new Set();
    const ids = [];
    document.querySelectorAll('#threadMessages img.inbox-media-image').forEach(function(img) {
        const pemilik = img.closest('.inbox-album-tile[data-id], .inbox-bubble[data-id]');
        if (!pemilik) return;
        const val = Number(pemilik.getAttribute('data-id'));
        if (Number.isInteger(val) && val > 0 && !seen.has(val)) {
            seen.add(val);
            ids.push(val);
        }
    });
    return ids.length > 1 ? ids : [];
}

function perbaruiKontrolLightbox(modalEl) {
    const prevBtn = modalEl.querySelector('.inbox-lightbox-prev');
    const nextBtn = modalEl.querySelector('.inbox-lightbox-next');
    const posisi = modalEl.querySelector('.inbox-lightbox-posisi');
    const idx = lightboxDaftarId.indexOf(Number(lightboxIdAktif));
    const adaNav = lightboxDaftarId.length > 1 && idx >= 0;

    if (prevBtn) {
        prevBtn.hidden = !adaNav;
        prevBtn.disabled = !adaNav || idx <= 0;
    }
    if (nextBtn) {
        nextBtn.hidden = !adaNav;
        nextBtn.disabled = !adaNav || idx >= lightboxDaftarId.length - 1;
    }
    if (posisi) {
        posisi.hidden = !adaNav;
        posisi.textContent = adaNav ? ('(' + (idx + 1) + ' / ' + lightboxDaftarId.length + ')') : '';
    }
}

function setStatusLightbox(statusEl, mode) {
    if (!statusEl) return;
    if (mode === 'loading') {
        statusEl.hidden = false;
        statusEl.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i> Memuat gambar...';
    } else if (mode === 'error') {
        statusEl.hidden = false;
        statusEl.innerHTML = '<i class="fas fa-exclamation-triangle me-1"></i> Gambar gagal dimuat.';
    } else {
        statusEl.hidden = true;
    }
}

function tampilkanMediaLightbox(modalEl, m) {
    const img = modalEl.querySelector('.inbox-lightbox-img');
    const nama = modalEl.querySelector('.inbox-lightbox-nama');
    const status = modalEl.querySelector('.inbox-lightbox-status');
    const url = threadConfig.mediaBaseUrl + m.id;
    const token = ++lightboxToken;

    lightboxIdAktif = m.id;
    if (nama) nama.textContent = m.media_filename || ('media-' + m.id);
    perbaruiKontrolLightbox(modalEl);

    if (!img) return;
    img.onload = function() {
        if (token !== lightboxToken) return;
        img.hidden = false;
        setStatusLightbox(status, 'hidden');
    };
    img.onerror = function() {
        if (token !== lightboxToken) return;
        img.hidden = true;
        setStatusLightbox(status, 'error');
    };

    // Kosongkan gambar sebelumnya dan tampilkan status memuat sampai selesai.
    img.hidden = true;
    img.removeAttribute('src');
    setStatusLightbox(status, 'loading');
    img.src = url;

    // Jika sudah ada di cache browser, event onload bisa terlewat; cek langsung.
    if (img.complete && img.naturalWidth > 0) {
        img.hidden = false;
        setStatusLightbox(status, 'hidden');
    }
}

function bukaLightbox(id) {
    const m = pesanCached[id];
    const modalEl = document.getElementById('lightboxMedia');
    if (!m || !modalEl) return;

    lightboxDaftarId = daftarIdGambarThread();
    tampilkanMediaLightbox(modalEl, m);

    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

function navigasiLightbox(delta) {
    if (lightboxDaftarId.length < 2) return;
    const idx = lightboxDaftarId.indexOf(Number(lightboxIdAktif));
    if (idx < 0) return;
    const targetIdx = idx + delta;
    if (targetIdx < 0 || targetIdx >= lightboxDaftarId.length) return;
    const nextId = lightboxDaftarId[targetIdx];
    const m = pesanCached[nextId];
    const modalEl = document.getElementById('lightboxMedia');
    if (!m || !modalEl) return;
    tampilkanMediaLightbox(modalEl, m);
}

if (typeof document !== 'undefined' && document.addEventListener) {
    document.addEventListener('keydown', function(ev) {
        const modalEl = document.getElementById('lightboxMedia');
        if (!modalEl || !modalEl.classList.contains('show')) return;
        if (ev.key === 'ArrowLeft') {
            ev.preventDefault();
            navigasiLightbox(-1);
        } else if (ev.key === 'ArrowRight') {
            ev.preventDefault();
            navigasiLightbox(1);
        }
    });
}

function unduhDariLightbox(tombol) {
    if (lightboxIdAktif === null) return Promise.resolve(null);

    // Nudge 2 (Fase 2): konfirmasi sekali di sini; unduhSatu() dipanggil
    // dengan skipGate agar tidak menampilkan modal dua kali.
    const gate = (typeof nudgeUnduhGate === 'function')
        ? nudgeUnduhGate()
        : Promise.resolve(true);

    return gate.then(function(lanjut) {
        if (!lanjut) return null;
        return unduhSatu(lightboxIdAktif, tombol, { skipGate: true });
    });
}

// ================================================================
// UTIL
// ================================================================
function escapeHtmlInbox(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}

function formatWaktuInbox(iso) {
    if (!iso) return '';
    const d = new Date(iso.replace(' ', 'T'));
    if (isNaN(d.getTime())) return iso;
    return d.toLocaleString('id-ID', {
        day: '2-digit',
        month: '2-digit',
        hour: '2-digit',
        minute: '2-digit'
    });
}

// Untuk nilai di dalam atribut HTML ber-kutip: escapeHtmlInbox() tidak
// meng-escape kutip, jadi nilai dari server tidak boleh langsung masuk atribut.
function escapeAttrInbox(str) {
    return escapeHtmlInbox(str).replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

/* Format teks WhatsApp (P6/AC-20..AC-22, AC-31).
   URUTAN WAJIB: escape HTML dulu, baru penanda. Kode (``` dan `) dan tautan
   disisihkan ke penampung lebih dulu supaya isinya tidak ikut diformat.
   Penanda *tebal*, _miring_, ~coret~ hanya berlaku bila menempel pada teks
   (tidak ada spasi di tepi dalamnya) dan tidak menempel pada huruf/angka di
   luarnya, jadi `2*3*4`, `snake_case_name` dan `* bukan *` tidak berubah.
   Penanda tanpa pasangan dibiarkan. Hanya http(s) yang menjadi tautan. */
function penandaWa(teks, c, tag) {
    const pola = new RegExp(
        '(?<![\\p{L}\\p{N}_' + c + '])[' + c + '](?![\\s' + c + '])([^' + c + '\\n]*[^\\s' + c + '])[' + c + '](?![\\p{L}\\p{N}_' + c + '])',
        'gu'
    );
    return teks.replace(pola, '<' + tag + '>$1</' + tag + '>');
}

function formatTeksWa(teks) {
    const penampung = [];
    const simpan = function(html) { return '\u0000' + (penampung.push(html) - 1) + '\u0000'; };
    // \u0000 dipakai sebagai pembatas penampung: buang dari masukan supaya tidak bisa dipalsukan.
    let s = escapeHtmlInbox(String(teks ?? '').replace(/\u0000/g, ''));

    s = s.replace(/```([\s\S]+?)```/g, function(_, isi) {
        return simpan('<pre class="inbox-kode-blok">' + isi.replace(/^\n|\n$/g, '') + '</pre>');
    });
    s = s.replace(/`([^`\n]+)`/g, function(_, isi) { return simpan('<code>' + isi + '</code>'); });
    s = s.replace(/https?:\/\/(?:(?!&lt;|&gt;)[^\s"'])+/gi, function(url) {
        const ekor = (url.match(/[.,;:!?)\]}]+$/) || [''])[0];
        const bersih = ekor ? url.slice(0, -ekor.length) : url;
        return simpan('<a href="' + bersih + '" target="_blank" rel="noopener noreferrer">' + bersih + '</a>') + ekor;
    });

    s = penandaWa(s, '*', 'strong');
    s = penandaWa(s, '_', 'em');
    s = penandaWa(s, '~', 'del');

    return s.replace(/\u0000(\d+)\u0000/g, function(_, n) { return penampung[Number(n)]; });
}

function adaKutipan(m) {
    return m && m.quoted_wa_message_id !== null && m.quoted_wa_message_id !== undefined && m.quoted_wa_message_id !== '';
}

/**
 * Kotak kutipan pada satu bubble. SATU komponen dipakai untuk balasan
 * kasir (REQ-005) dan pesan masuk pelanggan (REQ-013), supaya keduanya
 * dijamin tampil sama.
 *
 * Penentuan "kutipan tidak ditemukan" HANYA lewat `quoted_sender_label`
 * yang null -- itulah penanda tunggalnya (F-B). UI dilarang menyimpulkan
 * status itu dengan membandingkan isi cuplikan terhadap teks generik
 * mana pun, karena cuplikan itu isinya pesan asli, bukan penanda.
 */
function renderKotakKutipan(m) {
    if (!adaKutipan(m)) return '';

    const tidakDitemukan = (m.quoted_sender_label === null || m.quoted_sender_label === undefined || m.quoted_sender_label === '');

    // Fallback tampilan kutipan media (REQ-008/REQ-008c, AC-005 v1.7),
    // lima cabang -- representasi dipilih oleh `quoted_media_type`, BUKAN
    // ditebak dari `quoted_snippet` (caption bisa menggantikan label jenis):
    //  (a) `quoted_media_available = 0` -> "[Media tidak tersedia]"
    //      langsung, tanpa live-fetch (berlaku semua tipe).
    //  (b) tipe image/sticker + snapshot 1 + id sumber terisi -> <img>
    //      live-fetch GET /inbox/media/:id; 404/410/error jatuh ke
    //      placeholder yang sama TANPA menulis ulang DB (snapshot beku,
    //      REQ-007) dan kegagalannya diingat di `mediaGagal` supaya tidak
    //      di-fetch ulang tiap siklus polling (PERF-001).
    //  (c) tipe document + snapshot 1 + id sumber terisi -> tautan, bukan
    //      <img>, tanpa fetch saat render.
    //  (d) tipe audio/video -> label jenis tanpa fetch/player/unduhan.
    //  (e) id sumber NULL (legacy / sumber tidak ditemukan) ATAU
    //      `quoted_media_type` NULL (legacy / sumber teks) -> tanpa
    //      live-fetch; pakai snapshot tersimpan apa adanya.
    const angkaMedia = (m.quoted_media_available === null || m.quoted_media_available === undefined)
        ? null
        : String(m.quoted_media_available);
    const mediaTidakTersedia = (angkaMedia === '0');

    const sumberId = m.quoted_source_message_id;
    const adaSumberId = (sumberId !== null && sumberId !== undefined && sumberId !== '');
    const tipeMedia = (m.quoted_media_type === null || m.quoted_media_type === undefined)
        ? null
        : String(m.quoted_media_type);
    const adaSumberMedia = (angkaMedia === '1') && adaSumberId && (tipeMedia !== null);

    // Kunci memori kegagalan DIPISAH dari `mediaGagal.has(m.id)` milik
    // renderIsiPesan(): satu pesan bisa sekaligus punya media sendiri DAN
    // membawa kutipan, jadi kunci mentah `m.id` akan salah menandai media
    // pesan itu sendiri sebagai gagal.
    const kunciKutipanGagal = 'kutipan:' + m.id;

    let isiKutipan;
    if (mediaTidakTersedia) {
        isiKutipan = '<div class="inbox-kutipan-snippet inbox-kutipan-tak-ada">[Media tidak tersedia]</div>';
    } else if (adaSumberMedia && (tipeMedia === 'image' || tipeMedia === 'sticker')) {
        if (mediaGagal.has(kunciKutipanGagal)) {
            isiKutipan = '<div class="inbox-kutipan-snippet inbox-kutipan-tak-ada">[Media tidak tersedia]</div>';
        } else {
            const urlMediaKutipan = threadConfig.mediaBaseUrl + sumberId;
            const kelasMedia = tipeMedia === 'sticker' ? 'inbox-kutipan-media inbox-kutipan-sticker' : 'inbox-kutipan-media';
            isiKutipan = '<img src="' + urlMediaKutipan + '" alt="Media kutipan" class="' + kelasMedia + '" ' +
                'onerror="mediaGagal.add(\'' + kunciKutipanGagal + '\'); this.outerHTML=\'<div class=&quot;inbox-kutipan-snippet inbox-kutipan-tak-ada&quot;>[Media tidak tersedia]</div>\'">';
        }
    } else if (adaSumberMedia && tipeMedia === 'document') {
        const urlMediaKutipan = threadConfig.mediaBaseUrl + sumberId;
        const labelDokumen = m.quoted_snippet || '[Dokumen]';
        isiKutipan = '<a href="' + urlMediaKutipan + '" target="_blank" class="inbox-kutipan-dokumen" onclick="event.stopPropagation()">' +
            '<i class="fas fa-file-alt"></i> ' + escapeHtmlInbox(labelDokumen) + '</a>';
    } else if (adaSumberMedia && (tipeMedia === 'audio' || tipeMedia === 'video')) {
        const labelTipe = tipeMedia === 'audio' ? '[Audio]' : '[Video]';
        isiKutipan = '<div class="inbox-kutipan-snippet">' + labelTipe + '</div>';
    } else {
        isiKutipan = '<div class="inbox-kutipan-snippet">' + escapeHtmlInbox(m.quoted_snippet || 'Pesan tidak ditemukan') + '</div>';
    }

    const judul = tidakDitemukan
        ? '<div class="inbox-kutipan-pengirim">Pesan tidak ditemukan</div>'
        : '<div class="inbox-kutipan-pengirim">' + escapeHtmlInbox(m.quoted_sender_label) + '</div>';

    // P5: kotak kutipan bisa diklik untuk meloncat ke pesan asal, kecuali
    // "Pesan tidak ditemukan" (tidak ada tujuan; AC-19).
    const kelasKlik = tidakDitemukan ? '' :
        ' inbox-kutipan-klik" role="button" tabindex="0" title="Lihat pesan asal"' +
        ' data-kutipan-wa="' + escapeAttrInbox(m.quoted_wa_message_id) + '"' +
        ' onclick="loncatKeKutipan(this)" onkeydown="if (event.key === \'Enter\') loncatKeKutipan(this)';

    return '<div class="inbox-kutipan' + kelasKlik + '">' + '<i class="fas fa-reply align-self-center text-success"></i>' +
        '<div class="inbox-kutipan-isi">' + judul + isiKutipan + '</div>' +
        '</div>';
}

/* Aksi per-pesan (REQ-004): tombol "Balas". Tidak dirender untuk
   Internal Note (bukan percakapan dengan pelanggan) dan untuk pesan
   outgoing yang belum terkirim (tidak ada yang bisa dibalas).
   Mengembalikan satu <li> saja -- tombol panah + <ul> dirakit
   renderAksiPesan() supaya semua aksi berada di satu menu dropdown. */
function itemAksiBalas(m) {
    if (!aksiPesanTersedia(m)) return '';

    return '<li><button type="button" class="dropdown-item" onclick="pilihKutipan(' + m.id + ')">' +
        '<i class="fas fa-reply"></i> Balas</button></li>';
}

/* Aksi per-pesan (REQ-004/REQ-006): tombol "Teruskan". Sama seperti
   Balas, tidak dirender untuk Internal Note dan outgoing belum terkirim.
   Untuk audio/video tombol tetap DIRENDER tetapi disabled + alasan
   (AC-002/GH-016) -- bukan disembunyikan; server tetap menolak percobaan
   langsung ke endpoint (GUD-001). */
function itemAksiTeruskan(m) {
    if (!aksiPesanTersedia(m)) return '';

    if (m.message_type === 'audio' || m.message_type === 'video'
        || m.message_type === 'location' || m.message_type === 'contact') {
        const jenis = (m.message_type === 'audio' || m.message_type === 'video')
            ? 'audio/video' : 'lokasi/kontak';
        return '<li><button type="button" class="dropdown-item" disabled' +
            ' title="Teruskan — ' + jenis + ' tidak dapat diteruskan">' +
            '<i class="fas fa-share"></i> Teruskan — ' + jenis + ' tidak dapat diteruskan</button></li>';
    }

    return '<li><button type="button" class="dropdown-item" onclick="bukaPemilihTeruskan(' + m.id + ')">' +
        '<i class="fas fa-share"></i> Teruskan</button></li>';
}

/* Satu menu aksi per bubble (pola WhatsApp Web: panah kecil di pojok balon
   yang membuka daftar aksi). Wadah `.bubble-aksi` tidak dirender sama sekali
   bila tidak ada aksi yang tersedia, supaya bubble tampil seperti semula.
   Bootstrap dropdown dipakai karena bundle-nya sudah dimuat halaman ini
   (dipakai tombol Follow-up) -- tidak ada library baru. */
function renderAksiPesan(m) {
    if (modePilih) return '';

    const item = itemAksiBalas(m) + itemAksiTeruskan(m) + itemAksiEdit(m) + itemAksiHapus(m);

    if (item === '') return '';

    return '<div class="bubble-aksi">' +
        '<button type="button" class="inbox-bubble-menu-btn" data-bs-toggle="dropdown"' +
        ' aria-expanded="false" title="Aksi pesan" aria-label="Aksi pesan">' +
        '<i class="fas fa-chevron-down"></i></button>' +
        '<ul class="dropdown-menu dropdown-menu-end">' + item + '</ul>' +
        '</div>';
}

// ================================================================
// AKSI EDIT / HAPUS PESAN KELUAR (WhatsApp: edit <=15 menit, teks saja)
// ================================================================
/* Server MENEGAKKAN aturan yang sama (lihat Inbox::aksiPesanKeluar); predikat
   di sini hanya untuk UX (menyembunyikan tombol), bukan batas keamanan. */
function parseWaktuServer(ts) {
    // 'YYYY-MM-DD HH:MM:SS' dari server (Asia/Jakarta). Diurai sebagai waktu
    // LOKAL browser; server tetap penentu akhir jendela edit.
    const m = String(ts || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/);
    if (!m) return null;
    return new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]);
}

function dalamJendelaEdit(m) {
    const waktu = parseWaktuServer(m.created_at || m.message_timestamp);
    if (!waktu) return false;
    return (Date.now() - waktu.getTime()) <= 15 * 60 * 1000;
}

function pesanBisaDiedit(m) {
    if (m.direction !== 'outgoing' || m.message_type !== 'text' || m.send_status !== 'sent') return false;
    if (m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1') return false;
    return dalamJendelaEdit(m);
}

function pesanBisaDihapus(m) {
    if (m.direction !== 'outgoing' || m.send_status !== 'sent') return false;
    return !(m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1');
}

function itemAksiEdit(m) {
    if (!pesanBisaDiedit(m)) return '';

    return '<li><button type="button" class="dropdown-item" onclick="bukaEditPesan(' + m.id + ')"' +
        ' title="Edit pesan (batas WhatsApp 15 menit)"><i class="fas fa-pen"></i> Edit</button></li>';
}

function itemAksiHapus(m) {
    if (!pesanBisaDihapus(m)) return '';

    return '<li><button type="button" class="dropdown-item text-danger" onclick="bukaKonfirmasiHapus(' + m.id + ')"' +
        ' title="Hapus untuk semua orang"><i class="fas fa-trash"></i> Hapus</button></li>';
}

// ================================================================
// AKSI TERUSKAN / LABEL (dipakai bubble)
// ================================================================
/* Kelayakan aksi per-pesan (CLN-401/CLN-604) -- dipakai bersama oleh Balas
   dan Teruskan supaya tidak ada dua salinan predikat yang bisa menyimpang.
   Namanya sengaja netral (`aksiPesanTersedia`), bukan nama salah satu aksi
   saja, karena predikat yang sama menggerbangi "Balas" DAN "Teruskan".
   Sumber yang tidak layak: catatan internal (isi untuk toko), pesan yang
   sudah dihapus (tidak ada lagi isi untuk dibalas/diteruskan), dan outgoing
   yang belum terkirim (tidak pernah sampai ke siapa pun). Aturan yang sama
   ditegakkan server (GUD-001). */
function aksiPesanTersedia(m) {
    const internal = m.is_internal === true || m.is_internal === 1 || m.is_internal === '1';
    const revoked = m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1';
    const belumTerkirim = m.direction === 'outgoing' && m.send_status !== 'sent';

    return !internal && !revoked && !belumTerkirim;
}

/* REQ-008/AC-008: label "Diteruskan" dibangun dari kolom `is_forwarded`
   SAJA -- tidak pernah dari `forward_marker_applied` milik Gateway, supaya
   label tetap konsisten apa pun metode penanda yang dipakai Gateway.
   Nilainya bisa datang sebagai true/1/"1" lewat json_encode (pola yang
   sama dipakai is_internal). */
function renderLabelDiteruskan(m) {
    const forwarded = m.is_forwarded === true || m.is_forwarded === 1 || m.is_forwarded === '1';

    if (!forwarded) return '';

    return '<div class="inbox-forward-label"><i class="fas fa-share"></i> Diteruskan</div>';
}

/* TODO-F7: label "Diedit" / "Dihapus" dibangun dari kolom `is_edited` /
   `is_revoked` (dinormalkan ke bool di server). PENTING (AC-1b): kata "diedit"
   sendirian MENYESATKAN -- di WhatsApp Web badge "diedit" berarti teks yang
   tampil = versi TERBARU, sedangkan di sini yang tampil justru versi LAMA
   (isi edit tidak bisa dibaca gateway). Karena itu label WAJIB menegaskan
   "versi ini belum tentu terbaru". `display: block` (lihat CSS) supaya label
   berdiri di barisnya sendiri di atas isi pesan, bukan mengalir sebaris.
   Label TIDAK menyebut pelaku ("pelanggan") karena event edit/hapus ini juga
   terjadi pada pesan KELUAR yang staf kirim & edit sendiri lewat WA Web/HP
   (direction=outgoing) -- menyebut "pelanggan" pada kasus itu menyesatkan.
   2026-10-11: a revoked message always renders renderPlaceholderDihapus()
   ("Pesan ini telah dihapus"), so the separate delete label was dropped and
   the edit label is suppressed once is_revoked -- both only repeated it. */
function pesanSudahDihapus(m) {
    return m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1';
}

function renderLabelDiedit(m) {
    const edited = m.is_edited === true || m.is_edited === 1 || m.is_edited === '1';
    if (!edited || pesanSudahDihapus(m)) return '';

    const resolved = m.is_edited_text_resolved === true
        || m.is_edited_text_resolved === 1
        || m.is_edited_text_resolved === '1';

    return resolved
        ? '<div class="inbox-edit-label"><i class="fas fa-pen"></i> Pesan diedit \u2014 teks terbaru</div>'
        : '<div class="inbox-edit-label"><i class="fas fa-pen"></i> Pesan diedit \u2014 versi ini belum tentu terbaru</div>';
}

// ================================================================
// KEGAGALAN MEDIA (plan-bugfix-inbox-media-unavailable-v1.0)
// ================================================================
// Sebelum ini SATU latch (mediaGagal) menandai media gagal SELAMANYA dan
// SELALU menyebut "kemungkinan sudah kadaluarsa" -- padahal <img onerror>
// tidak bisa membedakan "Gateway tidak bisa dihubungi" dari "media
// kadaluarsa". Fungsi-fungsi di bawah memisahkan keduanya:
//   - 'kadaluarsa' (410)                -> latch permanen, tanpa percobaan ulang
//   - 'sementara'  (502/503/504/jaringan) -> dicoba lagi, jumlah + jeda dibatasi
//   - 'lain'                            -> pesan generik, tetap dicoba (dibatasi)
// Jalur sukses TIDAK tersentuh: pemeriksaan status hanya jalan SETELAH error.

function kategoriStatusMedia(status) {
    if (status === 410) return 'kadaluarsa';
    // CLN-701 (opsi B): 413 = lampiran melebihi batas unduh/tampilan --
    // kategori eksplisit supaya kasir tahu ADA lampiran besar yang tidak
    // bisa ditampilkan, bukan "tidak tersedia" generik.
    if (status === 413) return 'terlalu_besar';
    if (status === 502 || status === 503 || status === 504) return 'sementara';
    return 'lain';
}

function htmlMediaTidakTersedia(kategori, jenis) {
    const ikon = jenis === 'sticker' ? 'fa-icons' : 'fa-image';
    const label = jenis === 'sticker' ? 'Sticker' : 'Gambar';

    if (kategori === 'kadaluarsa') {
        // Teks lama dipertahankan apa adanya (REQ-002/CON-002).
        return '<div class="inbox-media-unavailable"><i class="fas ' + ikon + '"></i> ' +
            label + ' tidak tersedia (kemungkinan sudah kadaluarsa)</div>';
    }

    if (kategori === 'terlalu_besar') {
        return '<div class="inbox-media-unavailable"><i class="fas fa-file-circle-exclamation"></i> ' +
            'Lampiran terlalu besar untuk ditampilkan (batas ' + threadConfig.maxMediaDownloadMb + 'MB)</div>';
    }

    if (kategori === 'sementara') {
        return '<div class="inbox-media-unavailable"><i class="fas fa-wifi"></i> ' +
            'Gateway belum bisa dihubungi — akan dicoba lagi</div>';
    }

    return '<div class="inbox-media-unavailable"><i class="fas ' + ikon + '"></i> ' +
        label + ' tidak tersedia</div>';
}

// Masih boleh dicoba lagi? Dibatasi JUMLAH dan JEDA (REQ-004) -- tanpa
// jeda, siklus polling 4 detik akan menembak request terus-menerus.
function bolehCobaLagiMedia(entri) {
    if (entri.nonRetryable === true) {
        return false;
    }

    return entri.cobaan < MEDIA_COBAAN_MAKS &&
        (Date.now() - entri.terakhirMs) >= MEDIA_JEDA_COBAAN_MS;
}

// 'kadaluarsa' pindah ke latch permanen; kategori lain masuk buku
// percobaan terbatas. 'terlalu_besar' (413) DETERMINISTIK: habiskan
// jatah percobaan supaya tidak ditembak ulang tiap siklus polling,
// tapi TETAP di buku sementara agar label eksplisit "terlalu besar"
// muncul lewat entriSementara.kategori (CLN-801).
// CLN-902: makna "non-retryable" dinyatakan EKSPLISIT lewat field
// nonRetryable -- bukan dipinjam dari sentinel cobaan = MEDIA_COBAAN_MAKS,
// supaya perubahan MEDIA_COBAAN_MAKS kelak tidak diam-diam mengubah
// semantik retry. Sentinel tetap sebagai pengaman kedua.
function catatKegagalanMedia(kunci, kategori) {
    if (kategori === 'kadaluarsa') {
        mediaGagal.add(kunci);
        mediaSementara.delete(kunci);
        return;
    }

    const lama = mediaSementara.get(kunci);

    mediaSementara.set(kunci, {
        kategori: kategori,
        nonRetryable: kategori === 'terlalu_besar',
        cobaan: kategori === 'terlalu_besar' ? MEDIA_COBAAN_MAKS : (lama ? lama.cobaan : 0),
        terakhirMs: Date.now()
    });
}

// SEC-1002: saat reconnect, lupakan kegagalan SEMENTARA supaya foto
// langsung dicoba lagi tanpa menunggu jeda 30 detik (REQ-003). Entri
// `nonRetryable` (413 deterministik, "terlalu besar") TIDAK boleh ikut
// dibuang -- itu permanen, jadi akan langsung gagal lagi tiap polling.
function bersihkanSementaraSetelahReconnect() {
    mediaSementara.forEach(function(entri, kunci) {
        if (entri.nonRetryable !== true) {
            mediaSementara.delete(kunci);
        }
    });
}

// Dipanggil dari <img onerror>. Ganti gambar yang gagal dengan placeholder
// SEKARANG (supaya tidak muncul ikon gambar rusak), lalu periksa status
// HTTP-nya sekali lewat fetch() untuk mengetahui penyebab sebenarnya
// (REQ-002), baru perbarui teksnya.
function tanganiMediaGagal(imgEl, kunci) {
    const jenis = (imgEl && imgEl.getAttribute('data-media-jenis')) || 'image';
    const entri = mediaSementara.get(kunci);

    // Kategori belum diketahui pada detik pertama kegagalan, jadi pakai
    // kategori terakhir yang sudah terbukti kalau ada, atau pesan generik
    // ('lain') -- JANGAN mengklaim "Gateway belum bisa dihubungi" sebelum
    // diperiksa. Teks yang benar muncul begitu probe di bawah selesai.
    gantiMediaDenganPlaceholder(imgEl, kunci, jenis, entri ? entri.kategori : 'lain');

    // Hanya SATU request tambahan, dan hanya di jalur gagal (RISK-002) --
    // jalur sukses beserta caching ETag-nya tidak tersentuh (CON-004).
    fetch(threadConfig.mediaBaseUrl + kunci, {
            method: 'GET'
        })
        .then(function(res) {
            catatKegagalanMedia(kunci, kategoriStatusMedia(res.status));
            // Isinya tidak dibutuhkan -- hentikan unduhannya.
            if (res.body && typeof res.body.cancel === 'function') res.body.cancel();
        })
        .catch(function() {
            // Jaringan mati / Gateway tidak menjawab sama sekali.
            catatKegagalanMedia(kunci, 'sementara');
        })
        .then(function() {
            perbaruiPlaceholderMedia(kunci, jenis);
        });
}

function gantiMediaDenganPlaceholder(imgEl, kunci, jenis, kategori) {
    if (!imgEl || !imgEl.parentNode) return;

    const pembungkus = document.createElement('div');
    pembungkus.innerHTML = htmlMediaTidakTersedia(kategori, jenis);

    const pengganti = pembungkus.firstChild;
    pengganti.setAttribute('data-media-pesan', kunci);
    imgEl.parentNode.replaceChild(pengganti, imgEl);
}

function perbaruiPlaceholderMedia(kunci, jenis) {
    const el = document.querySelector('[data-media-pesan="' + kunci + '"]');
    if (!el) return;

    let kategori = 'lain';
    if (mediaGagal.has(kunci)) {
        kategori = 'kadaluarsa';
    } else {
        const entri = mediaSementara.get(kunci);
        if (entri) kategori = entri.kategori;
    }

    el.outerHTML = htmlMediaTidakTersedia(kategori, jenis);
}

// Tahap 4: `extra_json` datang sebagai string JSON dari API; parse aman
// (data lama/tipe lain tidak punya kolom ini).
function parseExtraJson(m) {
    if (!m || !m.extra_json) return null;
    try { return JSON.parse(m.extra_json); } catch (e) { return null; }
}

// Ambil nomor telepon dari vCard kontak WhatsApp (baris TEL;...:+62...).
function nomorDariVcard(vcard) {
    if (!vcard) return null;
    const hasil = String(vcard).match(/TEL[^:]*:\s*([+0-9()\-.\s]+)/i);
    if (!hasil) return null;
    const digit = hasil[1].replace(/[^0-9]/g, '');
    return digit.length >= 8 ? digit : null;
}

/* Tombol unduh yang muncul saat hover pada gambar/sticker. Dibuang di mode
   pilih (klik gambar dipakai untuk mencentang, bukan membuka lightbox). */
function htmlTombolUnduhHover(m) {
    if (modePilih) return '';

    return '<button type="button" class="inbox-media-unduh" title="Unduh" onclick="event.stopPropagation(); unduhSatu(' + m.id + ', this)">' +
        '<i class="fas fa-download"></i></button>';
}

/* Mode pilih (AC-5b): klik langsung pada gambar/sticker/dokumen juga
   mencentang/membuka-centang, bukan cuma lewat kotak centang kecil.
   Menggambar ulang thread supaya kotak centang ikut berubah (sama pola
   dengan alihkanModePilih()). Tanpa efek di luar mode pilih. */
function klikMediaPilih(id) {
    if (!modePilih) return;

    alihkanPilihan(id, !pilihanUnduh.has(String(id)));
    gambarUlangThread();
}

// ================================================================
// TOGGLE ADMIN: EXPAND ISI PESAN DIHAPUS (task 2026-10-07)
// ================================================================
/* `m.expandable` HANYA dikirim server untuk pesan `is_revoked` (lihat
   Inbox::terapkanKebijakanPesanDihapus()):
   - locked (default)         -> field absen/false, `m.text` sudah null.
   - unlocked, message_type lain dari 'text' (media) -> false.
   - unlocked, message_type==='text'                 -> true, `m.text` ASLI.
   UI hanya membaca flag ini -- tidak ada logic privasi di sisi klien;
   server adalah satu-satunya penjaga kebijakan (fail-closed di Config). */
function pesanDihapusBisaDiexpand(m) {
    return m.expandable === true || m.expandable === 1 || m.expandable === '1';
}

function renderPlaceholderDihapus(m) {
    if (!pesanDihapusBisaDiexpand(m)) {
        return '<div class="inbox-pesan-dihapus" data-expandable="false">' +
            '<span class="inbox-pesan-dihapus__icon">\u{1F6AB}</span> Pesan ini telah dihapus</div>';
    }

    const waktuHapus = formatWaktuInbox(m.revoked_at || m.message_timestamp);

    return '<div class="inbox-pesan-dihapus" data-expandable="true" data-id="' + escapeAttrInbox(String(m.id)) + '">' +
        '<button type="button" class="inbox-pesan-dihapus__toggle" aria-expanded="false" onclick="togglePesanDihapus(this)">' +
        '<span class="inbox-pesan-dihapus__icon">\u{1F6AB}</span> Pesan ini telah dihapus' +
        '<span class="inbox-pesan-dihapus__chevron">\u25BC</span>' +
        '</button>' +
        '<div class="inbox-pesan-dihapus__isi" hidden>' +
        '<p class="inbox-pesan-dihapus__teks">' + formatTeksWa(m.text) + '</p>' +
        '<small class="inbox-pesan-dihapus__meta">Dihapus di WhatsApp pada ' + escapeHtmlInbox(waktuHapus) + '</small>' +
        '</div></div>';
}

/* Dipasang via onclick inline (pola yang sama dengan bukaEditPesan/
   bukaKonfirmasiHapus di index.php) -- bubble di-render ulang tiap
   polling/terapkanRencanaThread(), jadi listener addEventListener yang
   dipasang terpisah akan lenyap begitu node diganti. onclick inline aman
   dari masalah itu, konsisten dengan pola lain di file ini. */
function togglePesanDihapus(btn) {
    const container = btn.closest('.inbox-pesan-dihapus');
    const isi = container.querySelector('.inbox-pesan-dihapus__isi');
    const expanded = btn.getAttribute('aria-expanded') === 'true';
    btn.setAttribute('aria-expanded', String(!expanded));
    isi.hidden = expanded;
}

function renderIsiPesan(m) {
    // Task 2026-10-07: pesan REVOKED diperiksa DI SINI, SEBELUM cabang per
    // message_type media (image/sticker/document/audio/video) -- bug
    // pra-eksisting: tanpa guard ini, pesan media yang dihapus tetap
    // merender <img>/kartu dokumen penuh (fallback ke urlMedia), padahal
    // seharusnya SELALU placeholder permanen untuk media, terlepas dari
    // locked/unlocked (lihat tabel cakupan Opsi A di requirements).
    if (m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1') {
        return renderPlaceholderDihapus(m);
    }

    const urlMedia = threadConfig.mediaBaseUrl + m.id;

    if (m.message_type === 'image') {
        const kunci = String(m.id);
        const caption = m.text ? '<div class="inbox-media-caption">' + formatTeksWa(m.text) + '</div>' : '';

        // Tahap E: permanen (410) -- JANGAN buat tag <img> lagi untuk
        // pesan ini sama sekali, mencegah polling 4 detik terus meminta
        // ulang media yang sudah dipastikan kadaluarsa.
        if (mediaGagal.has(kunci)) {
            return htmlMediaTidakTersedia('kadaluarsa', 'image') + caption;
        }
        // Kegagalan sementara: tampilkan placeholder yang jujur,
        // KECUALI jatah percobaan ulangnya sudah waktunya (REQ-003/REQ-004).
        const entriSementara = mediaSementara.get(kunci);
        if (entriSementara && !bolehCobaLagiMedia(entriSementara)) {
            return htmlMediaTidakTersedia(entriSementara.kategori, 'image') + caption;
        }
        // Tahap F -- jangan buat <img> sama sekali kalau sudah TAHU
        // bakal gagal (belum ada di disk lokal DAN Gateway terputus)
        // -- beda dari mediaGagal (baru tahu SETELAH gagal request).
        // Pesan placeholder SENGAJA beda dari yang di atas (410
        // kadaluarsa, Tahap E) supaya kasir tidak bingung 2 penyebab
        // berbeda dikira sama.
        if (!gatewayTerhubung && !m.media_local_filename) {
            return '<div class="inbox-media-unavailable"><i class="fas fa-wifi"></i> Gateway terputus -- gambar belum bisa dimuat, coba lagi nanti</div>' + caption;
        }
        // Percobaan ulang: hitung + catat waktunya SEKARANG, supaya
        // kegagalan berikutnya tidak memicu request tiap 4 detik.
        if (entriSementara) {
            entriSementara.cobaan += 1;
            entriSementara.terakhirMs = Date.now();
        }
        // onerror: penyebab sebenarnya BELUM diketahui -- <img> tidak
        // membawa status HTTP apa pun. tanganiMediaGagal() yang
        // memeriksanya sekali dan memilih pesan yang jujur.
        return '<div class="inbox-media-wrap">' +
            '<img src="' + urlMedia + '" alt="Gambar" class="inbox-media-image" data-media-jenis="image" ' +
            (modePilih ? 'onclick="klikMediaPilih(' + m.id + ')" ' : 'onclick="bukaLightbox(' + m.id + ')" ') +
            'onload="mediaSementara.delete(\'' + kunci + '\')" ' +
            'onerror="tanganiMediaGagal(this, \'' + kunci + '\')">' +
            htmlTombolUnduhHover(m) + '</div>' + caption;
    }

    if (m.message_type === 'sticker') {
        // Sticker TIDAK PERNAH punya caption di WhatsApp -- beda dari
        // image/document, tidak perlu render m.text sama sekali.
        const kunci = String(m.id);

        if (mediaGagal.has(kunci)) {
            return htmlMediaTidakTersedia('kadaluarsa', 'sticker');
        }
        const entriSementara = mediaSementara.get(kunci);
        if (entriSementara && !bolehCobaLagiMedia(entriSementara)) {
            return htmlMediaTidakTersedia(entriSementara.kategori, 'sticker');
        }
        // Tahap F -- lihat catatan sama di blok image di atas.
        if (!gatewayTerhubung && !m.media_local_filename) {
            return '<div class="inbox-media-unavailable"><i class="fas fa-wifi"></i> Gateway terputus -- sticker belum bisa dimuat, coba lagi nanti</div>';
        }
        if (entriSementara) {
            entriSementara.cobaan += 1;
            entriSementara.terakhirMs = Date.now();
        }
        return '<div class="inbox-media-wrap">' +
            '<img src="' + urlMedia + '" alt="Sticker" class="inbox-media-sticker" data-media-jenis="sticker" ' +
            (modePilih ? 'onclick="klikMediaPilih(' + m.id + ')" ' : '') +
            'onload="mediaSementara.delete(\'' + kunci + '\')" ' +
            'onerror="tanganiMediaGagal(this, \'' + kunci + '\')">' +
            htmlTombolUnduhHover(m) + '</div>';
    }

    if (m.message_type === 'document') {
        const namaFile = m.media_filename || 'Dokumen';
        const ekstensi = ekstensiNama(namaFile).toUpperCase();
        const ukuran = formatUkuranFile(m.media_size);
        const meta = [ekstensi, ukuran].filter(Boolean).join(' · ');
        return '<div class="inbox-media-document" ' +
            (modePilih ? 'onclick="klikMediaPilih(' + m.id + ')"' : '') + '>' +
            '<i class="fas ' + ikonDokumen(namaFile) + ' inbox-media-document-ikon"></i>' +
            '<div class="inbox-media-document-info"><div class="inbox-media-document-nama">' + escapeHtmlInbox(namaFile) + '</div>' +
            (meta ? '<div class="inbox-media-document-meta">' + escapeHtmlInbox(meta) + '</div>' : '') + '</div>' +
            '<button type="button" class="btn btn-outline-secondary btn-sm inbox-media-document-unduh" title="Unduh" ' +
            'onclick="event.stopPropagation(); unduhSatu(' + m.id + ', this)"><i class="fas fa-download"></i></button>' +
            '</div>' +
            (m.text ? '<div class="inbox-media-caption">' + formatTeksWa(m.text) + '</div>' : '');
    }

    // Audio (termasuk voice note -- tidak dibedakan, lihat catatan
    // desain di InboxGatewayApi::messages()) dan video: SENGAJA TIDAK
    // ADA player/download sama sekali -- binary-nya tidak pernah
    // diambil AuliaPos maupun Gateway, cukup placeholder yang jelas
    // + caption (kalau ada). Kasir yang perlu dengar/lihat isinya
    // buka langsung dari WhatsApp Web/HP toko.
    if (m.message_type === 'audio' || m.message_type === 'video') {
        const label = m.message_type === 'audio' ? 'audio' : 'video';
        const icon = m.message_type === 'audio' ? 'fa-microphone' : 'fa-video';
        return '<div class="inbox-media-unavailable" style="font-style:normal;">' +
            '<i class="fas ' + icon + '"></i> Customer mengirim ' + label + ' — cek WhatsApp Web.' +
            '</div>' +
            (m.text ? '<div class="inbox-media-caption">' + formatTeksWa(m.text) + '</div>' : '');
    }

    // Tahap 4 -- lokasi: kartu berisi nama/alamat + tautan peta.
    if (m.message_type === 'location') {
        const extra = parseExtraJson(m);
        if (extra && extra.kind === 'location') {
            const koordinat = extra.latitude + ', ' + extra.longitude;
            const peta = 'https://www.google.com/maps?q=' + encodeURIComponent(koordinat);
            const judul = extra.name ? escapeHtmlInbox(extra.name) : 'Lokasi';
            const alamat = extra.address
                ? '<div style="font-size:12px;opacity:.75;">' + escapeHtmlInbox(extra.address) + '</div>'
                : '';
            const langsung = extra.live
                ? ' <span style="font-size:11px;opacity:.75;">(langsung)</span>'
                : '';
            return '<a href="' + peta + '" target="_blank" rel="noopener" style="display:block;text-decoration:none;color:inherit;">' +
                '<i class="fas fa-map-marker-alt" style="color:#e11d48;"></i> <strong>' + judul + '</strong>' + langsung +
                '<div style="font-size:12px;opacity:.75;">' + escapeHtmlInbox(koordinat) + '</div>' + alamat +
                '</a>';
        }
        return '<div class="inbox-media-unavailable" style="font-style:normal;"><i class="fas fa-map-marker-alt"></i> Lokasi</div>';
    }

    // Tahap 4 -- kontak: daftar nama + nomor (dari vCard).
    if (m.message_type === 'contact') {
        const extra = parseExtraJson(m);
        const daftar = extra && Array.isArray(extra.contacts) ? extra.contacts : [];
        if (!daftar.length) {
            return '<div class="inbox-media-unavailable" style="font-style:normal;"><i class="fas fa-address-card"></i> Kontak</div>';
        }
        const baris = daftar.map(function (c) {
            const nama = c && c.display_name ? escapeHtmlInbox(c.display_name) : 'Kontak';
            const nomor = c ? nomorDariVcard(c.vcard) : null;
            const telp = nomor ? ' <span style="opacity:.75;">+' + escapeHtmlInbox(nomor) + '</span>' : '';
            return '<div style="font-size:13px;"><i class="fas fa-user"></i> ' + nama + telp + '</div>';
        }).join('');
        return '<div style="font-style:normal;">' + baris + '</div>';
    }

    // Penanda teks (`unsupported`): samakan FORMAT dengan placeholder
    // audio/video -- kotak abu-abu + ikon + teks, bukan bubble teks biasa.
    // Ikon dipilih dari kata kunci penanda; default ikon netral.
    if (m.message_type === 'unsupported') {
        const teks = (m.text || '').trim();
        let ikon = 'fa-comment-slash';
        if (/lihat-sekali/i.test(teks)) ikon = 'fa-eye-slash';
        else if (/video singkat/i.test(teks)) ikon = 'fa-video';
        else if (/polling/i.test(teks)) ikon = 'fa-poll';
        else if (/undangan acara/i.test(teks)) ikon = 'fa-calendar-day';
        else if (/katalog produk/i.test(teks)) ikon = 'fa-box-open';
        else if (/file besar/i.test(teks)) ikon = 'fa-file';
        else if (/album/i.test(teks)) ikon = 'fa-images';
        else if (/tombol|daftar/i.test(teks)) ikon = 'fa-reply';

        return '<div class="inbox-media-unavailable" style="font-style:normal;">' +
            '<i class="fas ' + ikon + '"></i> ' + escapeHtmlInbox(teks || '[Pesan belum didukung]') +
            '</div>';
    }

    // Task 2026-10-07: is_revoked sudah ditangani di AWAL fungsi ini (guard
    // tunggal, sebelum cabang media) -- baris ini sengaja TIDAK diulang di
    // sini supaya hanya ada SATU tempat yang memutuskan placeholder vs expand.

    const edited = m.is_edited === true || m.is_edited === 1 || m.is_edited === '1';
    const resolved = m.is_edited_text_resolved === true
        || m.is_edited_text_resolved === 1
        || m.is_edited_text_resolved === '1';
    const teksBasi = edited && !resolved;
    const isiTeks = formatTeksWa(m.text);

    return teksBasi ? '<span class="inbox-teks-basi">' + isiTeks + '</span>' : isiTeks;
}

// ================================================================
// RENDER THREAD (per pesan, P3)
// ================================================================

/* HTML satu bubble. Penanda `data-id` memberi kunci per pesan. HTML inilah
   yang dibandingkan antar polling: apa pun yang memengaruhi tampilan
   (data server DAN state sisi klien seperti mediaGagal, mediaSementara,
   gatewayTerhubung, pesanTerkirimTanpaKutipan) sudah ikut di dalamnya,
   jadi tidak ada "tanda tangan" terpisah yang bisa lupa satu state. */
function isHandoffTimelineItem(m) {
    return !!m && m.item_type === 'handoff';
}

function timelineKey(m) {
    if (isHandoffTimelineItem(m)) return 'handoff:' + String(m.handoff_id || m.id);
    return String(m.id);
}

function labelStaffHandoffTimeline(id) {
    if (typeof namaStaffHandoff === 'function') return namaStaffHandoff(id);
    if (id === null || id === undefined || id === '') return 'Belum diambil';
    return 'Kasir #' + id;
}

function renderHandoffTimelineHtml(h) {
    const dari = labelStaffHandoffTimeline(h.from_user_id);
    const ke = labelStaffHandoffTimeline(h.to_user_id);
    const oleh = labelStaffHandoffTimeline(h.initiated_by_user_id);

    return '<div class="inbox-handoff-timeline" data-id="' + escapeHtmlInbox(timelineKey(h)) + '">' +
        '<div class="inbox-handoff-timeline-title"><i class="fas fa-share-square"></i> Handoff: ' +
        '<strong>' + escapeHtmlInbox(dari) + '</strong> &rarr; <strong>' + escapeHtmlInbox(ke) + '</strong></div>' +
        '<div class="inbox-handoff-timeline-meta">oleh ' + escapeHtmlInbox(oleh) + ', ' +
        escapeHtmlInbox(formatWaktuInbox(h.message_timestamp)) + '</div>' +
        (h.summary ? '<div class="inbox-handoff-timeline-note">' + escapeHtmlInbox(h.summary) + '</div>' : '') +
        '</div>';
}

function renderBubbleHtml(m) {
    const internal = m.is_internal === true || m.is_internal === 1 || m.is_internal === '1';
    const arah = internal ? 'internal-note' : (m.direction === 'outgoing' ? 'outgoing' : 'incoming');
    const senderLabel = (m.sender_name) ?
        '<div class="bubble-sender">' + escapeHtmlInbox(m.sender_name) + '</div>' :
        '';
    const internalLabel = internal ?
        '<div class="inbox-internal-label"><i class="fas fa-sticky-note"></i> Internal</div>' :
        '';
    // Penanda "Terkirim tanpa kutipan" hanya untuk pesan yang
    // terkirim BARU SESAJA di sesi ini (lihat pesanTerkirimTanpaKutipan).
    const penandaKutipan = pesanTerkirimTanpaKutipan.has(m.id) ?
        '<div class="penanda-tanpa-kutipan"><i class="fas fa-exclamation-triangle"></i> Terkirim tanpa kutipan</div>' :
        '';

    const bisaDipilih = pesanBisaDipilih(m);
    const kotakPilih = bisaDipilih ?
        '<label class="inbox-pilih" title="Pilih untuk diunduh"><input type="checkbox" aria-label="Pilih untuk diunduh" onchange="alihkanPilihan(' + m.id + ', this.checked)"' +
        (pilihanUnduh.has(String(m.id)) ? ' checked' : '') + '></label>' :
        '';

    return '<div class="inbox-bubble ' + arah + (bisaDipilih ? ' inbox-bubble-pilih' : '') + '" data-id="' + escapeHtmlInbox(m.id) + '">' +
        kotakPilih +
        internalLabel +
        senderLabel +
        renderLabelDiteruskan(m) +
        renderLabelDiedit(m) +
        renderKotakKutipan(m) +
        renderIsiPesan(m) +
        penandaKutipan +
        renderAksiPesan(m) +
        '<div class="bubble-meta">' + renderCentangKirim(m) + formatWaktuInbox(m.message_timestamp) + '</div>' +
        '</div>';
}

/* Penanda kirim pada pesan keluar (AC-30): satu centang untuk `sent`,
   centang ganda untuk `delivered`, centang ganda "biru" (read) untuk `read`,
   dan ikon "!" untuk `failed`. `delivered_at`/`read_at` berasal dari WhatsApp
   read receipt (Evolution MESSAGES_UPDATE); centang ganda biru HANYA untuk
   `read`. Catatan internal tidak pernah dikirim ke pelanggan. */
function renderCentangKirim(m) {
    const internal = m.is_internal === true || m.is_internal === 1 || m.is_internal === '1';

    if (m.direction !== 'outgoing' || internal) return '';
    if (m.read_at) return '<i class="fas fa-check-double inbox-centang-read" title="Dibaca"></i> ';
    if (m.delivered_at) return '<i class="fas fa-check-double inbox-centang" title="Terkirim ke HP"></i> ';
    if (m.send_status === 'sent') return '<i class="fas fa-check inbox-centang" title="Terkirim"></i> ';
    if (m.send_status === 'failed') return '<i class="fas fa-exclamation-circle inbox-gagal" title="Gagal terkirim"></i> ';

    return '';
}

/* Rencana pembaruan thread (fungsi murni, dites di tests/js/inbox-thread.test.js).
   - `htmlLama`: Map kunci -> HTML yang sedang tampil.
   - `itemsBaru`: [{key, html}] urut tampil.
   - `adaDiDom(key)`: false bila elemen kunci itu sudah tidak ada di thread
     (mis. kontainer ditimpa kode lain); item itu digambar ulang.
   Hasil: `remove` = kunci yang dibuang; `ops` = satu aksi per item baru:
   'tambah' (belum ada), 'ganti' (HTML berubah), 'tetap' (tidak disentuh). */
function rencanaPembaruanThread(htmlLama, itemsBaru, adaDiDom) {
    const kunciBaru = new Set(itemsBaru.map(function(it) { return it.key; }));
    const remove = [];

    htmlLama.forEach(function(_html, key) {
        if (!kunciBaru.has(key)) remove.push(key);
    });

    const ops = itemsBaru.map(function(it) {
        let action = 'tambah';

        if (htmlLama.has(it.key) && (!adaDiDom || adaDiDom(it.key))) {
            action = htmlLama.get(it.key) === it.html ? 'tetap' : 'ganti';
        }

        return { key: it.key, html: it.html, action: action };
    });

    return { remove: remove, ops: ops };
}

// kunci -> { html, el }: bubble yang saat ini dikelola thread.
const threadEntries = new Map();

function elemenDariHtml(html) {
    const tpl = document.createElement('template');
    tpl.innerHTML = html;
    return tpl.content.firstElementChild;
}

function htmlThreadSaatIni() {
    const peta = new Map();
    threadEntries.forEach(function(entri, key) { peta.set(key, entri.html); });
    return peta;
}

function terapkanRencanaThread(container, rencana) {
    rencana.remove.forEach(function(key) {
        const entri = threadEntries.get(key);
        if (entri && entri.el.parentNode) entri.el.remove();
        threadEntries.delete(key);
    });

    // Apa pun di kontainer yang bukan bubble kelolaan (placeholder
    // "Belum ada pesan", dsb.) dibuang sebelum bubble digambar.
    const dikelola = new Set();
    threadEntries.forEach(function(entri) { dikelola.add(entri.el); });
    Array.from(container.children).forEach(function(anak) {
        if (!dikelola.has(anak)) anak.remove();
    });

    let sebelumnya = null;
    rencana.ops.forEach(function(op) {
        let el;

        if (op.action === 'tetap') {
            el = threadEntries.get(op.key).el;
        } else {
            el = elemenDariHtml(op.html);
            const lama = threadEntries.get(op.key);
            if (op.action === 'ganti' && lama && lama.el.parentNode) lama.el.replaceWith(el);
            threadEntries.set(op.key, { html: op.html, el: el });
        }

        // Urutan DOM mengikuti urutan data; elemen yang sudah di tempatnya
        // tidak disentuh (gambar yang termuat tetap node yang sama).
        const seharusnyaDi = sebelumnya ? sebelumnya.nextSibling : container.firstChild;
        if (el !== seharusnyaDi) container.insertBefore(el, seharusnyaDi);
        sebelumnya = el;
    });
}

// ================================================================
// TANGGAL, PENGGABUNGAN, PAGINATION (P1b, P4, P5, P7)
// ================================================================

const BATAS_HALAMAN_KUTIPAN = 5; // maks. halaman lama yang dimuat untuk mencari pesan asal kutipan (AC-18)

function waktuPesan(ts) {
    return new Date(String(ts).replace(' ', 'T'));
}

function awalHari(d) {
    return new Date(d.getFullYear(), d.getMonth(), d.getDate());
}

/* Kunci hari (zona waktu browser, sama dengan formatWaktuInbox). '' bila
   timestamp tidak valid: pesan itu tidak memulai pemisah baru. */
function kunciHari(ts) {
    const d = waktuPesan(ts);
    if (isNaN(d.getTime())) return '';
    const dua = function(n) { return (n < 10 ? '0' : '') + n; };

    return d.getFullYear() + '-' + dua(d.getMonth() + 1) + '-' + dua(d.getDate());
}

function labelTanggal(ts, sekarang) {
    const d = waktuPesan(ts);
    const selisih = Math.round((awalHari(sekarang) - awalHari(d)) / 86400000);

    if (selisih === 0) return 'Hari ini';
    if (selisih === 1) return 'Kemarin';

    return d.toLocaleDateString('id-ID', { day: 'numeric', month: 'long', year: 'numeric' });
}

// Urutan tampil yang sama dengan server: message_timestamp, lalu id.
function urutPesan(a, b) {
    if (a.message_timestamp !== b.message_timestamp) return a.message_timestamp < b.message_timestamp ? -1 : 1;

    const typeCompare = (isHandoffTimelineItem(a) ? 1 : 0) - (isHandoffTimelineItem(b) ? 1 : 0);
    if (typeCompare !== 0) return typeCompare;

    return Number(a.id || a.handoff_id) - Number(b.id || b.handoff_id);
}

function urutkanPesan(peta) {
    return Array.from(peta.values()).sort(urutPesan);
}

/* Gabungkan pesan yang sudah dikenal dengan jendela TERBARU dari polling
   (fungsi murni). Pesan di dalam rentang jendela tetapi tidak ada di respons
   dianggap dihapus (AC-10). Pesan yang lebih tua dari jendela dipertahankan:
   mereka dimuat lewat "Muat pesan lama", atau baru saja bergeser keluar
   jendela karena pesan baru masuk (AC-27). */
function gabungPesanThread(dikenal, terbaru, adaLagi) {
    const hasil = new Map();

    if (!terbaru.length) return hasil;

    const pesanTerbaru = terbaru.filter(function(m) { return !isHandoffTimelineItem(m); });
    const batasPesan = pesanTerbaru.length ? urutkanPesan(new Map(
        pesanTerbaru.map(function(m) { return [timelineKey(m), m]; })
    ))[0] : null;

    dikenal.forEach(function(m, key) {
        if (isHandoffTimelineItem(m)) {
            hasil.set(key, m);
            return;
        }

        const didalamJendela = !adaLagi || !batasPesan || urutPesan(m, batasPesan) >= 0;
        if (!didalamJendela) hasil.set(key, m);
    });

    terbaru.forEach(function(m) { hasil.set(timelineKey(m), m); });

    return hasil;
}

function htmlTombolMuatLama(memuat) {
    return '<div class="inbox-muat-lama"><button type="button" class="btn btn-outline-secondary btn-sm"' +
        (memuat ? ' disabled' : ' onclick="muatPesanLama()"') + '>' +
        (memuat ? '<i class="fas fa-spinner fa-spin"></i> Memuat...' : '<i class="fas fa-history"></i> Muat pesan lama') +
        '</button></div>';
}

function albumInfoDariPesan(m) {
    if (!m || isHandoffTimelineItem(m)) return null;
    if (m.is_internal === true || m.is_internal === 1 || m.is_internal === '1') return null;
    if (m.message_type !== 'image' && m.message_type !== 'video' && m.message_type !== 'document' && m.message_type !== 'unsupported') return null;

    const extra = parseExtraJson(m);
    if (!extra || extra.kind !== 'album_item') return null;
    const albumId = typeof extra.album_id === 'string' ? extra.album_id.trim() : '';
    if (!albumId) return null;

    const exp = Number(extra.expected_count);
    const expectedCount = Number.isInteger(exp) && exp >= 1 && exp <= 200 ? exp : null;

    return { albumId: albumId, expectedCount: expectedCount };
}

function renderAlbumBubbleHtml(group, expectedCount, albumId) {
    const first = group[0];
    const last = group[group.length - 1];
    const arah = first.direction === 'outgoing' ? 'outgoing' : 'incoming';
    const senderLabel = first.sender_name
        ? '<div class="bubble-sender">' + escapeHtmlInbox(first.sender_name) + '</div>'
        : '';
    const forwarded = group.some(function(m) { return m.is_forwarded === true || m.is_forwarded === 1 || m.is_forwarded === '1'; });
    const forwardedLabel = forwarded ? renderLabelDiteruskan({ is_forwarded: true }) : '';
    const editedTarget = group.find(function(m) { return m.is_edited === true || m.is_edited === 1 || m.is_edited === '1'; });
    const editedLabel = editedTarget ? renderLabelDiedit(editedTarget) : '';
    const tanpaKutipan = group.some(function(m) { return pesanTerkirimTanpaKutipan.has(m.id); })
        ? '<div class="penanda-tanpa-kutipan"><i class="fas fa-exclamation-triangle"></i> Terkirim tanpa kutipan</div>'
        : '';

    const adaNonFoto = group.some(function(m) { return m.message_type !== 'image'; });
    const unit = adaNonFoto ? 'item' : 'foto';
    const countLabel = (expectedCount && group.length < expectedCount)
        ? ('Album · ' + group.length + '/' + expectedCount + ' ' + unit)
        : ('Album · ' + group.length + ' ' + unit);

    const captions = [];
    group.forEach(function(m, idx) {
        const isRevoked = m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1';
        if (isRevoked || m.message_type === 'unsupported') return;
        const txt = String(m.text || '').trim();
        if (txt !== '') captions.push({ idx: idx + 1, text: txt });
    });
    const multiCaption = captions.length > 1;
    const gridClass = group.length >= 5
        ? 'inbox-album-grid-3'
        : (group.length === 1 ? 'inbox-album-grid-1' : 'inbox-album-grid-2');

    const quoteKeys = new Set();
    const quotesHtml = group.map(function(m) {
        if (!adaKutipan(m)) return '';
        const qk = m.quoted_wa_message_id || ('id:' + m.id);
        if (quoteKeys.has(qk)) return '';
        quoteKeys.add(qk);
        return renderKotakKutipan(m);
    }).join('');

    const tiles = group.map(function(m, idx) {
        const isRevoked = m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1';
        const bisaDipilih = !isRevoked && pesanBisaDipilih(m);
        const isDoc = !isRevoked && m.message_type === 'document';
        const kotakPilih = bisaDipilih
            ? '<label class="inbox-album-pilih" title="Pilih untuk diunduh"><input type="checkbox" aria-label="Pilih untuk diunduh" onchange="alihkanPilihan(' + m.id + ', this.checked)"' +
              (pilihanUnduh.has(String(m.id)) ? ' checked' : '') + '></label>'
            : '';
        const tombolBalasTile = (!modePilih && !isRevoked && aksiPesanTersedia(m))
            ? '<button type="button" class="inbox-album-tile-balas" title="Balas item ini" aria-label="Balas item ini" onclick="event.stopPropagation(); pilihKutipan(' + m.id + ')">' +
              '<i class="fas fa-reply"></i></button>'
            : '';
        const nomorBadge = multiCaption
            ? '<span class="inbox-album-tile-num">' + (idx + 1) + '</span>'
            : '';
        const kontenMedia = renderIsiPesan(
            m.message_type === 'unsupported' ? m : Object.assign({}, m, { text: '' })
        );
        return '<div class="inbox-album-tile' + (bisaDipilih ? ' inbox-album-tile-pilih' : '') + (isDoc ? ' inbox-album-tile-doc' : '') + '" data-id="' + escapeHtmlInbox(m.id) + '">' +
            kotakPilih +
            tombolBalasTile +
            nomorBadge +
            kontenMedia +
            '</div>';
    }).join('');

    let captionHtml = '';
    if (captions.length === 1) {
        captionHtml = '<div class="inbox-album-caption">' + formatTeksWa(captions[0].text) + '</div>';
    } else if (captions.length > 1) {
        captionHtml = '<div class="inbox-album-caption">' + captions.map(function(c) {
            return '<div><strong>#' + c.idx + ':</strong> ' + formatTeksWa(c.text) + '</div>';
        }).join('') + '</div>';
    }

    const aksiTarget = group.find(aksiPesanTersedia) || null;
    const key = 'album:' + albumId + ':' + first.id;

    return '<div class="inbox-bubble ' + arah + ' inbox-bubble-album" data-id="' + escapeHtmlInbox(key) + '" data-album-id="' + escapeHtmlInbox(albumId) + '">' +
        senderLabel +
        forwardedLabel +
        editedLabel +
        '<div class="inbox-album-badge"><i class="fas fa-images"></i> ' + escapeHtmlInbox(countLabel) + '</div>' +
        quotesHtml +
        '<div class="inbox-album-grid ' + gridClass + '">' + tiles + '</div>' +
        captionHtml +
        tanpaKutipan +
        (aksiTarget ? renderAksiPesan(aksiTarget) : '') +
        '<div class="bubble-meta">' + renderCentangKirim(last) + formatWaktuInbox(last.message_timestamp) + '</div>' +
        '</div>';
}

const ALBUM_VISUAL_MIN_ITEMS = 4;
const ALBUM_VISUAL_MAX_GAP_MS = 10000;

function kandidatAlbumVisual(m) {
    if (!m || isHandoffTimelineItem(m)) return null;
    if (m.is_internal === true || m.is_internal === 1 || m.is_internal === '1') return null;
    if (m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1') return null;
    if (m.message_type !== 'image') return null;
    if (albumInfoDariPesan(m)) return null;

    const hari = kunciHari(m.message_timestamp);
    const d = waktuPesan(m.message_timestamp);
    if (!hari || isNaN(d.getTime())) return null;

    const direction = m.direction === 'outgoing' ? 'outgoing' : 'incoming';
    const isForwarded = m.is_forwarded === true || m.is_forwarded === 1 || m.is_forwarded === '1';
    const senderKey = [
        m.sender_jid ? String(m.sender_jid) : '',
        m.sent_by_user_id !== null && m.sent_by_user_id !== undefined ? String(m.sent_by_user_id) : '',
        m.sender_name ? String(m.sender_name) : ''
    ].join('|');

    return { direction: direction, isForwarded: isForwarded, senderKey: senderKey, hari: hari, timeMs: d.getTime() };
}

/* Daftar item thread urut tampil (fungsi murni): tombol "Muat pesan lama"
   bila masih ada riwayat, pemisah tanggal (kapsul) sebelum pesan pertama
   tiap hari, dan bubble pesan. Item album berurutan (same album_id, hari,
   arah) digabung menjadi satu kartu grid. Cadangan visual ala WhatsApp Web:
   4+ foto berurutan tanpa album_id (arah, pengirim, status diteruskan sama,
   jeda <= 10 detik) ikut digabung jadi kartu grid tanpa mengubah DB. */
function susunItemThread(messages, opsi) {
    const items = [];
    let hariTerakhir = '';

    if (opsi.olderHasMore) items.push({ key: 'muat-lama', html: htmlTombolMuatLama(opsi.memuatLama) });

    let i = 0;
    while (i < messages.length) {
        const m = messages[i];
        const hari = kunciHari(m.message_timestamp);

        if (hari && hari !== hariTerakhir) {
            items.push({ key: 'tgl:' + hari, html: '<div class="inbox-tanggal"><span>' + escapeHtmlInbox(labelTanggal(m.message_timestamp, opsi.now)) + '</span></div>' });
            hariTerakhir = hari;
        }

        const album = albumInfoDariPesan(m);
        if (album) {
            const group = [m];
            let expectedCount = album.expectedCount;
            let j = i + 1;

            while (j < messages.length) {
                const next = messages[j];
                const nextAlbum = albumInfoDariPesan(next);
                const nextHari = kunciHari(next.message_timestamp);
                if (!nextAlbum || nextAlbum.albumId !== album.albumId || next.direction !== m.direction || nextHari !== hari) {
                    break;
                }
                if (!expectedCount && nextAlbum.expectedCount) expectedCount = nextAlbum.expectedCount;
                group.push(next);
                j += 1;
            }

            if (group.length >= 2 || (expectedCount && expectedCount > 1)) {
                items.push({
                    key: 'album:' + album.albumId + ':' + group[0].id,
                    html: renderAlbumBubbleHtml(group, expectedCount, album.albumId)
                });
                i = j;
                continue;
            }
        }

        const visual = kandidatAlbumVisual(m);
        if (visual) {
            const group = [m];
            let prevTimeMs = visual.timeMs;
            let j = i + 1;

            while (j < messages.length) {
                const nextVisual = kandidatAlbumVisual(messages[j]);
                if (!nextVisual
                    || nextVisual.direction !== visual.direction
                    || nextVisual.isForwarded !== visual.isForwarded
                    || nextVisual.senderKey !== visual.senderKey
                    || nextVisual.hari !== visual.hari) {
                    break;
                }
                const gapMs = nextVisual.timeMs - prevTimeMs;
                if (gapMs < 0 || gapMs > ALBUM_VISUAL_MAX_GAP_MS) break;
                group.push(messages[j]);
                prevTimeMs = nextVisual.timeMs;
                j += 1;
            }

            if (group.length >= ALBUM_VISUAL_MIN_ITEMS) {
                const visualId = 'visual-' + group[0].id;
                items.push({
                    key: 'album:' + visualId + ':' + group[0].id,
                    html: renderAlbumBubbleHtml(group, null, visualId)
                });
                i = j;
                continue;
            }
        }

        items.push({
            key: timelineKey(m),
            html: isHandoffTimelineItem(m) ? renderHandoffTimelineHtml(m) : renderBubbleHtml(m)
        });
        i += 1;
    }

    return items;
}

// State per percakapan yang sedang dibuka.
let threadKonvId = null;
let threadDikenal = new Map();      // String(id) -> pesan (jendela terbaru + halaman lama)
let threadOlderHasMore = false;     // masih ada riwayat yang lebih lama di server
let threadOlderDimuat = false;      // sudah pernah memuat halaman lama di percakapan ini
let threadMemuatLama = false;
let threadKunciAkhir = null;        // id pesan terakhir pada render sebelumnya
let threadJumlahBaru = 0;           // pesan baru yang masuk selagi kasir membaca ke atas

/* Akses baca satu pesan yang sedang tampil (task edit/hapus 2026-10-07):
   dipakai skrip halaman (index.php) untuk mengisi form edit tanpa harus
   menyalin daftar pesan. Null bila pesan belum dimuat di layar. */
function pesanDikenal(id) {
    return threadDikenal.get(String(id)) || null;
}

/* Kosongkan state thread. `htmlKosong` (opsional) menjadi isi kontainer,
   mis. placeholder "Belum ada percakapan dipilih". */
function resetThread(htmlKosong) {
    threadEntries.clear();
    pesanCached = {};
    threadDikenal = new Map();
    threadOlderHasMore = false;
    threadOlderDimuat = false;
    threadMemuatLama = false;
    threadKunciAkhir = null;
    threadJumlahBaru = 0;
    modePilih = false;
    pilihanUnduh.clear();
    perbaruiBarPilih();
    perbaruiTombolGulung();
    document.getElementById('threadMessages').innerHTML = htmlKosong || '';
}

function perbaruiTombolGulung() {
    const tombol = document.getElementById('btnGulungBaru');
    if (!tombol) return;

    tombol.style.display = threadJumlahBaru > 0 ? 'flex' : 'none';
    const jumlah = tombol.querySelector('.inbox-gulung-jumlah');
    if (jumlah) jumlah.textContent = String(threadJumlahBaru);
}

function gulungKeTerbaru() {
    const container = document.getElementById('threadMessages');
    container.scrollTop = container.scrollHeight;
    threadJumlahBaru = 0;
    perbaruiTombolGulung();
}

let internalNoteStripExpanded = true;

function internalNoteMessages(messages) {
    return (messages || []).filter(function(m) {
        if (isHandoffTimelineItem(m)) return false;
        if (!(m.is_internal === true || m.is_internal === 1 || m.is_internal === '1')) return false;
        // Catatan yang sudah dihapus (revoked) atau tanpa isi tidak boleh
        // muncul sebagai baris kosong di strip.
        if (m.is_revoked === true || m.is_revoked === 1 || m.is_revoked === '1') return false;
        return String(m.text || '').trim() !== '';
    });
}

function renderInternalNoteStrip(messages) {
    const notes = internalNoteMessages(messages);
    const thread = document.getElementById('threadMessages');
    const strip = document.getElementById('internalNoteStrip');

    if (!notes.length) {
        if (strip) { strip.innerHTML = ''; strip.style.display = 'none'; }
        if (thread) thread.internalNoteStripHtml = '';
        return;
    }

    const html = '<div class="internal-note-strip internal-note-strip-expanded">' +
        '<div class="internal-note-strip-head">' +
        '<strong><i class="fas fa-sticky-note"></i> Catatan internal (' + notes.length + ')</strong>' +
        '<button type="button" class="btn btn-sm btn-link internal-note-strip-toggle" onclick="toggleCatatanInternal()">' +
        (internalNoteStripExpanded ? 'Sembunyikan' : 'Tampilkan') + '</button></div>' +
        (internalNoteStripExpanded ? '<div class="internal-note-strip-list">' + notes.map(function(note) {
            return '<div class="internal-note-strip-item"><span>' + escapeHtmlInbox(note.text) + '</span>' +
                '<button type="button" class="btn btn-sm btn-outline-warning" onclick="lompatKeCatatanInternal(' + Number(note.id) + ')">Ke catatan</button></div>';
        }).join('') + '</div>' : '') + '</div>';

    if (strip) { strip.innerHTML = html; strip.style.display = ''; }
    if (thread) thread.internalNoteStripHtml = html;
}

function toggleCatatanInternal() {
    internalNoteStripExpanded = !internalNoteStripExpanded;
    renderInternalNoteStrip(urutkanPesan(threadDikenal));
}

function lompatKeCatatanInternal(messageId) {
    const entry = threadEntries.get(String(messageId));
    if (!entry) {
        tampilkanToastThread('Catatan internal belum termuat di riwayat.', 'warning');
        return Promise.resolve(false);
    }
    entry.el.scrollIntoView({ behavior: 'smooth', block: 'center' });
    sorotBubble(entry.el);
    return Promise.resolve(true);
}

function renderPesan(messages, paksaScroll, opsi) {
    const container = document.getElementById('threadMessages');
    renderInternalNoteStrip(messages);
    opsi = opsi || {};

    // Tentukan SEBELUM DOM berubah -- scrollHeight/scrollTop
    // lama masih relevan di sini. Toleransi 80px: kasir yang sudah
    // scroll ke atas membaca pesan lama TIDAK boleh diseret balik
    // ke bawah oleh polling (setiap 4 detik); tapi kalau memang
    // sudah dekat bawah (baru geser dikit / belum sempat scroll),
    // tetap auto-scroll seperti biasa supaya pesan baru terlihat.
    const dekatBawah = (container.scrollHeight - container.scrollTop - container.clientHeight) <= 80;
    const harusScroll = !!paksaScroll || dekatBawah;

    if (!container.__gulungDipasang && container.addEventListener) {
        container.__gulungDipasang = true;
        container.addEventListener('scroll', function() {
            if ((container.scrollHeight - container.scrollTop - container.clientHeight) <= 80 && threadJumlahBaru > 0) {
                threadJumlahBaru = 0;
                perbaruiTombolGulung();
            }
        });
    }

    if (!messages.length) {
        resetThread('<div class="inbox-thread-empty"><i class="fas fa-comment-dots fa-2x me-2"></i> Belum ada pesan di percakapan ini.</div>');
        if (harusScroll) container.scrollTop = container.scrollHeight;
        return;
    }

    // Cache untuk Balas/Teruskan HANYA pesan nyata. Handoff tidak boleh
    // masuk ke pesanCached porque bukan message.
    pesanCached = {};
    messages.forEach(function(m) {
        if (!isHandoffTimelineItem(m)) pesanCached[m.id] = m;
    });

    const pesanNyata = messages.filter(function(m) { return !isHandoffTimelineItem(m); });
    const kunciAkhirBaru = pesanNyata.length ? String(pesanNyata[pesanNyata.length - 1].id) : null;
    if (harusScroll) {
        threadJumlahBaru = 0;
    } else if (!opsi.dariMuatLama && threadKunciAkhir !== null) {
        const idx = messages.findIndex(function(m) { return String(m.id) === threadKunciAkhir; });
        if (idx >= 0) threadJumlahBaru += messages.length - 1 - idx;
    }
    threadKunciAkhir = kunciAkhirBaru;
    perbaruiTombolGulung();

    const items = susunItemThread(messages, { now: new Date(), olderHasMore: threadOlderHasMore, memuatLama: threadMemuatLama });
    const rencana = rencanaPembaruanThread(htmlThreadSaatIni(), items, function(key) {
        const entri = threadEntries.get(key);
        return !!entri && entri.el.parentNode === container;
    });
    terapkanRencanaThread(container, rencana);
    perbaruiBarPilih();

    if (harusScroll) {
        container.scrollTop = container.scrollHeight;
    }
}

/* Hasil polling "pesan terbaru" untuk satu percakapan. Berganti percakapan
   mengosongkan semuanya (AC-10); selain itu jendela terbaru digabung dengan
   halaman lama yang sudah dimuat. */
function terimaPesanTerbaru(konvId, json, paksaScroll) {
    if (konvId !== threadKonvId) {
        resetThread('');
        internalNoteStripExpanded = true;
        threadKonvId = konvId;
    }

    const terbaru = json.timeline || json.messages || [];
    threadDikenal = gabungPesanThread(threadDikenal, terbaru, !!json.has_more);

    // Sebelum ada halaman lama yang dimuat, "ada riwayat lama" persis
    // has_more jendela terbaru; sesudahnya hanya bisa menjadi false.
    if (!threadOlderDimuat) threadOlderHasMore = !!json.has_more;
    else if (!json.has_more) threadOlderHasMore = false;

    renderPesan(urutkanPesan(threadDikenal), paksaScroll);
}

function gambarUlangThread() {
    renderPesan(urutkanPesan(threadDikenal), false, { dariMuatLama: true });
}

function terapkanEditPesanOptimistic(id, newText) {
    const key = String(id);
    const lama = threadDikenal.get(key);
    if (!lama) return null;
    const snapshot = Object.assign({}, lama);
    const diperbarui = Object.assign({}, lama, {
        text: newText,
        is_edited: true,
        is_edited_text_resolved: true
    });
    threadDikenal.set(key, diperbarui);
    pesanCached[id] = diperbarui;
    gambarUlangThread();
    return snapshot;
}

function terapkanHapusPesanOptimistic(id) {
    const key = String(id);
    const lama = threadDikenal.get(key);
    if (!lama) return null;
    const snapshot = Object.assign({}, lama);
    const diperbarui = Object.assign({}, lama, {
        is_revoked: true,
        expandable: false,
        text: null
    });
    threadDikenal.set(key, diperbarui);
    pesanCached[id] = diperbarui;
    gambarUlangThread();
    return snapshot;
}

function pulihkanPesanOptimistic(id, snapshot) {
    if (!snapshot) return;
    const key = String(id);
    threadDikenal.set(key, snapshot);
    pesanCached[id] = snapshot;
    gambarUlangThread();
}

function tampilkanToastThread(teks, jenis) {
    if (typeof showToast === 'function') showToast(teks, jenis);
}

/* "Muat pesan lama": ambil halaman sebelum pesan tertua yang tampil
   (GET .../messages?before_id=). Posisi baca dijaga: tinggi yang bertambah
   di atas ditambahkan ke scrollTop (AC-27). Mengembalikan Promise<boolean>. */
function muatPesanLama() {
    const urut = urutkanPesan(threadDikenal);
    const oldestMessage = urut.find(function(m) { return !isHandoffTimelineItem(m); });

    if (threadMemuatLama || !threadOlderHasMore || threadKonvId === null || !oldestMessage) {
        return Promise.resolve(false);
    }

    const konv = threadKonvId;
    threadMemuatLama = true;
    gambarUlangThread();

    return fetch(threadConfig.apiMessagesUrl + '/' + konv + '/messages?before_id=' + encodeURIComponent(oldestMessage.id))
        .then(function(res) { return res.json(); })
        .then(function(json) {
            if (konv !== threadKonvId) return false;
            if (json.status !== 'success') throw new Error(json.message || 'gagal');

            const container = document.getElementById('threadMessages');
            const tinggiSebelum = container.scrollHeight;
            const posisiSebelum = container.scrollTop;

            (json.messages || []).forEach(function(m) { threadDikenal.set(String(m.id), m); });
            threadOlderHasMore = !!json.has_more;
            threadOlderDimuat = true;
            threadMemuatLama = false;

            gambarUlangThread();
            container.scrollTop = posisiSebelum + (container.scrollHeight - tinggiSebelum);

            return true;
        })
        .catch(function() {
            if (konv === threadKonvId) {
                threadMemuatLama = false;
                gambarUlangThread();
            }
            tampilkanToastThread('Gagal memuat pesan lama.', 'warning');
            return false;
        });
}

function sorotBubble(el) {
    el.classList.add('inbox-bubble-sorot');
    setTimeout(function() { el.classList.remove('inbox-bubble-sorot'); }, 1600);
}

function cariDanLoncat(waId, halaman) {
    let sumber = null;
    threadDikenal.forEach(function(m) { if (m.wa_message_id === waId) sumber = m; });

    if (sumber) {
        const entri = threadEntries.get(String(sumber.id));
        if (entri) {
            entri.el.scrollIntoView({ behavior: 'smooth', block: 'center' });
            sorotBubble(entri.el);
            return Promise.resolve(true);
        }
        if (typeof document.querySelector === 'function') {
            const tile = document.querySelector('#threadMessages .inbox-album-tile[data-id="' + String(sumber.id) + '"]');
            if (tile) {
                tile.scrollIntoView({ behavior: 'smooth', block: 'center' });
                const kartu = tile.closest ? (tile.closest('.inbox-bubble-album') || tile) : tile;
                sorotBubble(kartu);
                return Promise.resolve(true);
            }
        }
    }

    if (threadOlderHasMore && halaman < BATAS_HALAMAN_KUTIPAN) {
        return muatPesanLama().then(function(berhasil) {
            return berhasil ? cariDanLoncat(waId, halaman + 1) : false;
        });
    }

    tampilkanToastThread('Pesan asal tidak ada di riwayat yang dimuat', 'warning');
    return Promise.resolve(false);
}

/* Klik pada kotak kutipan (P5): gulung ke pesan asal dan sorot sebentar.
   Pesan asal dicari lewat quoted_wa_message_id = wa_message_id; bila belum
   dimuat, halaman lama dimuat berurutan (maks. BATAS_HALAMAN_KUTIPAN). */
function loncatKeKutipan(el) {
    const waId = el && el.getAttribute ? el.getAttribute('data-kutipan-wa') : null;
    if (!waId) return Promise.resolve(false);

    return cariDanLoncat(waId, 0);
}

/* Bubble pesan keluar yang baru dikirim, tampil tanpa menunggu polling.
   Memakai kunci dan HTML yang sama dengan jalur polling, jadi polling
   berikutnya mengganti bubble ini (bila datanya berbeda) alih-alih
   menggandakannya (AC-12). */
function tampilkanBubbleOutgoing(m) {
    const container = document.getElementById('threadMessages');
    const emptyState = container.querySelector('.inbox-thread-empty');
    if (emptyState) container.innerHTML = '';

    pesanCached[m.id] = m;

    const key = String(m.id);
    const baru = Object.assign({ direction: 'outgoing' }, m);
    threadDikenal.set(key, baru);
    threadKunciAkhir = key;

    // Bila hari berganti atau tombol "muat lama"/pemisah belum ada, gambar
    // ulang lewat jalur yang sama dengan polling supaya pemisah ikut benar.
    renderPesan(urutkanPesan(threadDikenal), true);
}
