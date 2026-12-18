<link rel="stylesheet" href="<?= base_url('assets/css/pages/kasir.css') ?>?v=<?= filemtime(FCPATH . 'assets/css/pages/kasir.css') ?>">

<!-- INFO TRANSAKSI YANG SEDANG DIEDIT -->
<div class="alert alert-warning d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <i class="fas fa-edit"></i>
        Mengedit transaksi <strong><?= esc($transaksi['kode_invoice'] ?? ('#' . $transaksi_id)) ?></strong>
        &mdash; status pembayaran saat ini:
        <strong class="text-uppercase"><?= esc($transaksi['status_pembayaran'] ?? 'belum_bayar') ?></strong>,
        sudah dibayar <strong>Rp <?= number_format((float) ($transaksi['total_dibayar'] ?? 0), 0, ',', '.') ?></strong>.
        Jika total baru lebih kecil dari yang sudah dibayar, sistem akan meminta konfirmasi
        apakah selisihnya dikembalikan ke pelanggan dan langsung dicatat ke
        <strong>Kas Keluar &rarr; Refund Penjualan</strong>.
    </div>
    <a href="<?= base_url('/transaksi/detail/' . $transaksi_id) ?>" class="btn btn-sm btn-outline-secondary">
        <i class="fas fa-arrow-left"></i> Kembali ke Detail
    </a>
</div>

<div class="row">

    <div class="col-md-8">

        <!-- DATA PELANGGAN DAN NO ORDER -->
        <div class="row g-2 mb-3">

            <!-- Baris 1 -->
            <div class="col-md-6">
                <div class="input-group">
                    <span class="input-group-text">
                        <i class="fas fa-user"></i>
                    </span>

                    <input
                        type="text"
                        id="namaPelanggan"
                        class="form-control"
                        autocomplete="off"
                        value="<?= esc($pelanggan['nama'] ?? '') ?>"
                        placeholder="Cari atau masukkan pelanggan baru"
                        oninput="handleCustomerNameInput(this.value)">
                </div>

                <small class="text-muted">Pelanggan baru akan disimpan saat perubahan disimpan.</small>

                <div
                    id="listPelanggan"
                    class="list-group mt-1"
                    style="display:none; position:absolute; z-index:1000; width:100%; max-height:200px; overflow-y:auto;">
                </div>
            </div>

            <div class="col-md-3">
                <div class="input-group">
                    <input
                        type="text"
                        id="telpPelanggan"
                        class="form-control"
                        value="<?= esc($pelanggan['no_hp'] ?? '') ?>"
                        placeholder="No. Telp (opsional)">

                    <button
                        type="button"
                        id="btnEditTelpPelanggan"
                        class="btn btn-outline-secondary"
                        style="display:<?= !empty($pelanggan) ? 'inline-block' : 'none' ?>;"
                        onclick="editTelpPelanggan()"
                        title="Edit data pelanggan">
                        Edit
                    </button>
                </div>
            </div>

            <!-- Atas nama (opsional): hanya tampil saat pelanggan terpilih -->
            <div class="col-md-3" id="atasNamaWrap" style="display:none;">
                <input
                    type="text"
                    id="atasNama"
                    class="form-control"
                    maxlength="100"
                    autocomplete="off"
                    value=""
                    placeholder="Atas nama (opsional)">
            </div>

            <!-- Baris 2 -->
            <div class="col-md-9">
                <div class="row g-2 align-items-center">

                    <!-- Pilih No Order -->
                    <div class="col-md-5">
                        <div class="input-group">
                            <span class="input-group-text">
                                <i class="fas fa-hashtag"></i>
                            </span>

                            <select
                                name="no_order_input2"
                                id="no_order_input2"
                                class="form-select"
                                onchange="gantiNo()">

                                <option value="">Pilih No. Order</option>

                                <?php foreach ($available_no_orders as $orderNumber): ?>
                                    <option
                                        value="<?= $orderNumber ?>"
                                        <?= ($orderNumber == $selected_no_order) ? 'selected' : '' ?>>
                                        <?= format_no_order($orderNumber) ?>
                                    </option>
                                <?php endforeach; ?>

                            </select>

                            <button
                                class="btn btn-outline-secondary"
                                type="button"
                                onclick="generateNewOrder()"
                                title="Buat No. Order Baru">
                                <i class="fas fa-sync-alt"></i>
                            </button>
                        </div>
                    </div>

                    <!-- No Order Manual -->
                    <div class="col-md-4">
                        <input
                            type="text"
                            id="noOrderInput"
                            class="form-control"
                            placeholder="No. Order manual"
                            disabled
                            autocomplete="off">

                        <input
                            type="hidden"
                            id="noOrderAsli"
                            value="<?= !empty($selected_no_order) ? (int) $selected_no_order : '' ?>">
                    </div>

                    <!-- Checkbox -->
                    <div class="col-md-3">
                        <div class="form-check">
                            <input
                                class="form-check-input"
                                type="checkbox"
                                id="manual_order_checkbox"
                                onchange="toggleManualOrder()">

                            <label
                                class="form-check-label"
                                for="manual_order_checkbox">
                                Input No. Order Manual
                            </label>
                        </div>
                    </div>

                </div>
            </div>

        </div>

        <div class="row mb-3">
            <div class="col-12">
                <div class="input-group produk-search-box">
                    <span class="input-group-text"><i class="fas fa-search"></i></span>
                    <input type="text" id="searchProduk" class="form-control"
                        placeholder="Cari nama atau barcode..."
                        autocomplete="off">
                    <button class="btn btn-primary" type="button" onclick="terapkanFilterProduk()" title="Cari produk">
                        Cari
                    </button>
                    <button class="btn btn-outline-secondary d-none" id="resetSearchProduk" type="button" onclick="resetFilterProduk()" title="Reset filter">
                        <i class="fas fa-times"></i>
                    </button>
                </div>
            </div>
        </div>

        <div class="d-flex justify-content-between align-items-center mb-2 flex-wrap gap-2">
            <h5 class="mb-0"><i class="fas fa-boxes"></i> Pilih Produk</h5>
            <div class="d-flex gap-1 flex-wrap" id="filterKategoriProduk">
                <button class="btn btn-sm btn-filter-kategori btn-primary active"
                    type="button" data-kategori="" onclick="filterProdukByKategori('')">
                    <i class="fas fa-th"></i> Semua
                </button>
                <?php foreach ($kategori as $k): ?>
                    <button class="btn btn-sm btn-filter-kategori btn-outline-secondary"
                        type="button" data-kategori="<?= $k['id'] ?>" onclick="filterProdukByKategori('<?= $k['id'] ?>')">
                        <?= esc($k['nama']) ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- ========================================== -->
        <!-- AKSI KHUSUS (bukan produk — jangan dimasukkan -->
        <!-- ke #produkList / SEMUA_PRODUK_KASIR)          -->
        <!-- ========================================== -->
        <div class="mb-3">
            <h6 class="text-muted mb-2"><i class="fas fa-bolt"></i> Aksi Khusus</h6>
            <div id="aksiKhususList" class="produk-grid">
                <div class="produk-card-wrap">
                    <div class="card card-kasir p-2 text-center border-primary h-100 aksi-khusus-banner"
                        onclick="bukaModalBanner()"
                        >
                        <div class="card-body p-1 d-flex flex-column justify-content-center">
                            <h6 class="card-title mb-1">
                                <i class="fas fa-ruler-combined text-primary"></i> Banner
                            </h6>
                            <small class="text-muted">Input ukuran banner</small>
                            <span class="badge bg-primary mt-1">📐 Banner</span>
                        </div>
                    </div>
                </div>

                <div class="produk-card-wrap">
                    <div class="card card-kasir p-2 text-center border-warning h-100 aksi-khusus-manual"
                        onclick="showManualInput()"
                        >
                        <div class="card-body p-1 d-flex flex-column justify-content-center">
                            <h6 class="card-title mb-1">
                                <i class="fas fa-pencil-alt text-warning"></i> Manual Input
                            </h6>
                            <small class="text-muted">Input total harga</small>
                            <span class="badge bg-warning text-dark mt-1">✏️ Manual</span>
                        </div>
                    </div>
                </div>

                <div class="produk-card-wrap">
                    <div class="card card-kasir p-2 text-center border-danger h-100 aksi-khusus-custom"
                        onclick="showModalCustomSize()"
                        >
                        <div class="card-body p-1 d-flex flex-column justify-content-center">
                            <h6 class="card-title mb-1">
                                <i class="fas fa-vector-square text-success"></i> Ukuran Custom
                            </h6>
                            <small class="text-muted">Hitung harga</small>
                            <span class="badge bg-success mt-1">Custom</span>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <h6 class="text-muted mb-2"><i class="fas fa-boxes"></i> Daftar Produk</h6>
        <div id="produkScroll" class="produk-scroll-container">
            <div id="produkList" class="produk-grid">
            </div>
        </div>

        <div id="produkKosong" class="alert alert-warning text-center d-none mt-2">
            Produk tidak ditemukan.
        </div>

        <div class="small text-muted mt-1" id="produkInfo"></div>
    </div>

    <!-- KERANJANG DAN TOTAL -->
    <div class="col-md-4">
        <div class="card card-kasir">
            <div class="card-header bg-warning d-flex justify-content-between align-items-center">
                <span>
                    <i class="fas fa-shopping-cart"></i> Item Transaksi
                </span>

                <div>
                    <span class="badge bg-light text-dark" id="jumlahItem">0</span>

                    <button
                        class="btn btn-danger btn-sm ms-2"
                        onclick="clearKeranjang()"
                        title="Kosongkan Semua Item">
                        <i class="fas fa-trash"></i>
                    </button>

                    <button
                        class="btn btn-info btn-sm ms-2"
                        type="button"
                        onclick="kelolaBanner()"
                        title="Kelola Banner">
                        <i class="fas fa-ruler-combined"></i>
                    </button>
                </div>
            </div>
            <div class="card-body" style="max-height: 500px; overflow-y: auto;" id="keranjangContainer">
                <p class="text-muted text-center" id="keranjangKosong">Belum ada item</p>
                <div id="keranjangList"></div>
            </div>
            <div class="card-footer bg-light cart-footer">
                <div id="detailPembulatan" style="display: none;">

                    <div class="d-flex justify-content-between text-muted">
                        <span>Subtotal</span>
                        <span id="previewSubtotal">Rp 0</span>
                    </div>

                    <!-- 🔥 DISKON PELANGGAN OTOMATIS (lihat kasir/index.php) -->
                    <div class="d-flex justify-content-between align-items-center mt-1 cart-sub"
                        id="diskonPelangganBox" style="display: none;">
                        <label class="d-flex align-items-center gap-1 mb-0" style="cursor: pointer;">
                            <input type="checkbox" id="diskonPelangganCheckbox" onchange="toggleDiskonPelanggan()">
                            <span class="text-muted">Diskon Pelanggan</span>
                        </label>
                        <span id="diskonPelangganPersenLabel" class="text-muted">0%</span>
                    </div>

                    <div class="d-flex justify-content-between align-items-center mt-1">
                        <span class="text-muted">Diskon</span>
                        <div class="d-flex align-items-center gap-1">
                            <input type="number" id="diskonInput" class="form-control form-control-sm"
                                style="width: 80px; height: 28px;" placeholder="0" min="0"
                                value="<?= (float) ($transaksi['diskon'] ?? 0) ?>"
                                oninput="hitungDiskon()">
                            <select id="diskonTipe" class="form-select form-select-sm" style="width: 55px; height: 28px;" onchange="hitungDiskon()">
                                <option value="percent">%</option>
                                <option value="nominal" selected>Rp</option>
                            </select>
                            <button class="btn btn-outline-danger btn-sm" type="button" onclick="resetDiskon()" title="Reset Diskon" style="padding: 0px 6px; height: 28px;">
                                <i class="fas fa-times"></i>
                            </button>
                            <span id="diskonInfo" class="text-danger" style="min-width: 70px; text-align: right;">Rp 0</span>
                        </div>
                    </div>

                    <div class="d-flex justify-content-between text-danger" id="previewPembulatanRow">
                        <span>Pembulatan</span>
                        <span id="previewPembulatan">-Rp 0</span>
                    </div>

                    <hr class="my-1">
                </div>

                <div class="d-flex justify-content-between">
                    <strong>Total:</strong>
                    <span id="totalBayar">Rp 0</span>
                </div>

                <?php $sudahDibayarEdit = (float) ($transaksi['total_dibayar'] ?? 0); ?>
                <?php if ($sudahDibayarEdit > 0): ?>
                    <?php // Indikator LIVE: sisa vs LEBIH BAYAR mengikuti total keranjang.
                    // Kondisi "lebih bayar" TIDAK disamarkan sebagai "Lunas". ?>
                    <div class="d-flex justify-content-between text-muted cart-sub">
                        <span>Sudah dibayar</span>
                        <span id="editSudahDibayar" data-nilai="<?= $sudahDibayarEdit ?>">Rp <?= number_format($sudahDibayarEdit, 0, ',', '.') ?></span>
                    </div>
                    <div class="d-flex justify-content-between fw-bold" id="editSelisihRow">
                        <span id="editSelisihLabel">Sisa</span>
                        <span id="editSelisihNilai">Rp 0</span>
                    </div>
                <?php endif; ?>

                <div class="d-grid gap-2 mt-2">
                    <button class="btn btn-success" id="btnSimpanPerubahanEdit" onclick="simpanPerubahanTransaksi()">
                        <i class="fas fa-save"></i> Simpan Perubahan
                    </button>
                    <a class="btn btn-outline-secondary" href="<?= base_url('/transaksi/detail/' . $transaksi_id) ?>">
                        <i class="fas fa-times"></i> Batal
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<?= $this->include('kasir/modal_banner') ?>

<?= $this->include('kasir/modal_produk') ?>

<!-- MODAL KONFIRMASI REFUND KELEBIHAN BAYAR SAAT EDIT -->
<div class="modal fade" id="modalKonfirmasiRefundEdit" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-warning text-dark">
                <h5 class="modal-title">
                    <i class="fas fa-hand-holding-usd"></i> Konfirmasi Refund Kelebihan Bayar
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <p class="mb-2">Total tagihan baru lebih kecil dari pembayaran yang sudah masuk.</p>
                <div class="border rounded p-2 bg-light mb-3 small">
                    <div class="d-flex justify-content-between">
                        <span>Sudah Dibayar</span>
                        <strong id="refundEditSudahDibayar">Rp 0</strong>
                    </div>
                    <div class="d-flex justify-content-between">
                        <span>Tagihan Baru</span>
                        <strong id="refundEditTagihanBaru">Rp 0</strong>
                    </div>
                    <hr class="my-1">
                    <div class="d-flex justify-content-between text-danger">
                        <span>Tambahan Kelebihan Bayar</span>
                        <strong id="refundEditSelisih">Rp 0</strong>
                    </div>
                </div>
                <div class="alert alert-info py-2 px-3 small mb-3 d-none" id="refundEditMetodeWarning"></div>
                <div class="mb-2">
                    <label for="refundEditPenerima" class="form-label small fw-semibold">Penerima Uang Refund</label>
                    <input type="text" class="form-control form-control-sm" id="refundEditPenerima" maxlength="150" placeholder="Nama penerima">
                </div>
                <div class="text-muted small">
                    Jika uang fisik dikembalikan ke pelanggan hari ini, klik <strong>Simpan &amp; Catat Refund</strong> agar otomatis tercatat ke Kas Keluar (Refund Penjualan).
                </div>
            </div>
            <div class="modal-footer d-flex justify-content-between flex-wrap gap-2">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Kembali Edit</button>
                <div class="d-flex gap-2">
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="btnSimpanEditTanpaRefund">
                        Simpan Tanpa Catat Refund
                    </button>
                    <button type="button" class="btn btn-warning btn-sm fw-semibold" id="btnSimpanEditDenganRefund">
                        <i class="fas fa-check"></i> Simpan &amp; Catat Refund
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>

<?= $this->section('scripts') ?>

<!--
    PETA KODE EDIT TRANSAKSI
    ----------------------------------------------------------------
    Halaman ini memakai logic bersama dari public/assets/js/kasir-shared.js
    (state umum, no order, keranjang, diskon, katalog produk, pelanggan,
    banner) — sama seperti kasir/index.php.

    Yang khusus di halaman ini:
    - Prefill keranjang dari $detail_items (item transaksi yang sudah
      tersimpan), termasuk rekonstruksi item Banner dari nama produk.
    - Prefill pelanggan & no_order dari $transaksi.
    - simpanPerubahanTransaksi(): submit ke Transaksi::updateTransaksi(),
      BUKAN ke Api::simpanTransaksi(). Tidak ada modal pembayaran karena
      updateTransaksi() tidak menerima data pembayaran sama sekali.
-->
<script>
    // ================================================================
    // KONFIGURASI UNTUK kasir-shared.js
    // ================================================================
    const SEMUA_PRODUK_KASIR = <?= json_encode(array_values(array_filter($produk, function ($p) {
                                    return (int)$p['id'] !== 1 && (int)$p['id'] !== 2;
                                })), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    const KASIR_CONFIG = {
        // Item transaksi datang dari database (bukan sessionStorage),
        // jadi cart di halaman ini TIDAK dipersist ke sessionStorage.
        cartStorageKey: null,
        urls: {
            searchPelanggan: '<?= base_url('/api/search-pelanggan') ?>',
            editPelanggan: '<?= base_url('/pelanggan/edit/') ?>',
            generateOrder: '<?= base_url('/api/generate-order') ?>',
            availableNoOrders: '<?= base_url('/api/get-available-no-orders') ?>'
        }
    };
</script>
<script src="<?= base_url('assets/js/kasir-shared.js') ?>?v=<?= filemtime(FCPATH . 'assets/js/kasir-shared.js') ?>"></script>

<script>
    // ================================================================
    // PREFILL KERANJANG DARI DETAIL TRANSAKSI TERSIMPAN
    // ================================================================
    // detail_transaksi tidak menyimpan flag is_banner/is_custom/detail{p,l};
    // untuk item Banner, nama produknya punya format baku
    // "Banner PxLm (luas m²)" (lihat buatItemBannerDariModal di
    // kasir-shared.js), jadi kita bisa rekonstruksi detail-nya di sini
    // supaya tombol "Kelola Banner" tetap berfungsi normal.
    const RAW_DETAIL_ITEMS = <?= json_encode($detail_items, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

    function rekonstruksiDetailBanner(nama, qty, catatan) {
        const pattern = /Banner\s+([\d.]+)mx([\d.]+)m\s*\(([\d.]+)\s*m²\)/;
        const match = String(nama || '').match(pattern);

        if (!match) return null;

        const p = parseFloat(match[1]) * 100; // meter -> cm
        const l = parseFloat(match[2]) * 100;
        const luas = parseFloat(match[3]);

        let hargaPerM2 = HARGA_STANDAR;
        if (catatan) {
            try {
                const parsed = JSON.parse(catatan);
                if (parsed && Number.isFinite(Number(parsed.harga_per_m2))) {
                    hargaPerM2 = Number(parsed.harga_per_m2);
                }
            } catch (e) {
                // Malformed/legacy catatan: keep HARGA_STANDAR fallback.
            }
        }

        return {
            p,
            l,
            luas,
            qty,
            harga_per_m2: hargaPerM2
        };
    }

    (function primeCartFromTransaksi() {
        RAW_DETAIL_ITEMS.forEach(function(item) {
            const qty = Number(item.jumlah) || 1;
            const harga = Number(item.harga_satuan) || 0;
            const subtotal = Number(item.subtotal) || (harga * qty);
            const kategoriId = Number(item.kategori_id) || 0;
            const namaProduk = item.nama_produk || '';

            const detailBanner = rekonstruksiDetailBanner(namaProduk, qty, item.catatan);
            const isBanner = detailBanner !== null;

            cart.push({
                id: 'existing_' + item.id,
                produk_id: Number(item.produk_id) || 1,
                kategori_id: kategoriId,
                nama: namaProduk,
                harga: harga,
                satuan: 'pcs',
                jumlah: qty,
                subtotal: subtotal,
                is_custom: false,
                is_banner: isBanner,
                is_manual: false,
                is_edit: true,
                is_cetak: kategoriId === 16,
                detail: detailBanner
            });
        });
    })();

    // ================================================================
    // PREFILL PELANGGAN
    // ================================================================
    <?php if (!empty($pelanggan)): ?>
        pilihPelanggan(
            <?= (int) $pelanggan['id'] ?>,
            <?= json_encode($pelanggan['nama'] ?? '') ?>,
            <?= json_encode($pelanggan['no_hp'] ?? '') ?>,
            <?= (float) ($pelanggan['diskon'] ?? 0) ?>,
            false
        );
        isiAtasNama(<?= json_encode($transaksi['atas_nama'] ?? '') ?>);

        // pilihPelanggan() di atas otomatis meng-CENTANG checkbox kalau
        // pelanggan SAAT INI punya diskon > 0 -- tapi transaksi ini
        // mungkin dulu dibuat TANPA diskon pelanggan (manual/tidak
        // dicentang), atau pelanggan.diskon sudah berubah sejak saat
        // itu. Paksa state checkbox mengikuti nilai yang BENERAN
        // tersimpan di transaksi ini (diskon_pelanggan_persen),
        // supaya reopen halaman edit tidak diam-diam mengubah dasar
        // perhitungan diskonnya.
        (function () {
            const persenTersimpan = <?= $transaksi['diskon_pelanggan_persen'] !== null
                ? (float) $transaksi['diskon_pelanggan_persen']
                : 'null' ?>;
            const checkbox = document.getElementById('diskonPelangganCheckbox');
            const box = document.getElementById('diskonPelangganBox');
            const label = document.getElementById('diskonPelangganPersenLabel');

            if (!checkbox) return;

            if (persenTersimpan !== null) {
                // Diskon pelanggan memang aktif saat transaksi ini
                // dibuat -- percayai nilai yang TERSIMPAN (bukan
                // diskon pelanggan SAAT INI, yang bisa saja sudah
                // berubah di master sejak transaksi dibuat). Paksa
                // box tetap terlihat & interaktif meski pelanggan
                // saat ini kebetulan diskon-nya 0 (tetap transparan
                // ke kasir bahwa transaksi ini pakai diskon pelanggan).
                if (box) box.style.display = 'flex';
                if (label) label.textContent = persenTersimpan + '%';
                checkbox.dataset.persen = String(persenTersimpan);
                checkbox.checked = true;
                toggleDiskonPelanggan();
            } else {
                // Diskon pelanggan TIDAK aktif saat itu -- biarkan
                // diskonInput tetap seperti nilai nominal Rp yang
                // sudah di-prefill lewat atribut value="" di HTML,
                // JANGAN dipanggil toggleDiskonPelanggan() di sini
                // (itu akan mereset field ke 0, menghapus diskon
                // manual yang sudah tersimpan).
                checkbox.checked = false;
            }
        })();
    <?php endif; ?>

    // ================================================================
    // SIMPAN PERUBAHAN
    // ================================================================
    const EDIT_TRANSAKSI_ID = <?= (int) $transaksi_id ?>;
    const EDIT_GRAND_TOTAL_AWAL = <?= json_encode((float) ($transaksi['grand_total'] ?? 0)) ?>;
    const EDIT_SUDAH_DIBAYAR = <?= json_encode((float) ($transaksi['total_dibayar'] ?? 0)) ?>;
    const EDIT_METODE_BAYAR_AKTIF = <?= json_encode($metode_pembayaran_aktif ?? []) ?>;
    const UPDATE_TRANSAKSI_URL = '<?= base_url('/transaksi/update-transaksi/' . $transaksi_id) ?>';
    const DETAIL_TRANSAKSI_URL = '<?= base_url('/transaksi/detail/' . $transaksi_id) ?>';

    function buildUpdatePayload() {
        const noOrderAsli = document.getElementById('noOrderAsli')?.value || null;
        let pelangganId = null;
        let pelangganNama = null;
        let pelangganTelp = null;

        if (pelangganTerpilih && pelangganTerpilih.id) {
            pelangganId = pelangganTerpilih.id;
            const telpKetik = document.getElementById('telpPelanggan').value.trim();
            const digit = function (s) { return String(s || '').replace(/\D/g, ''); };
            if (telpKetik && !pelangganTerpilih.no_hp) {
                // pelanggan lama tanpa nomor: nomor diisikan server
                pelangganTelp = telpKetik;
            } else if (telpKetik && digit(telpKetik) !== digit(pelangganTerpilih.no_hp)) {
                // nomor diganti di kasir = orang lain (server cek pemilik nomor)
                pelangganId = 'new';
                pelangganNama = document.getElementById('namaPelanggan').value.trim();
                pelangganTelp = telpKetik;
            }
        } else {
            pelangganNama = document.getElementById('namaPelanggan').value.trim();
            pelangganTelp = document.getElementById('telpPelanggan').value.trim();
            if (pelangganNama) pelangganId = 'new';
        }

        return {
            keranjang: window.auliaCart || [],
            pelanggan: pelangganId,
            pelanggan_nama: pelangganNama,
            pelanggan_telp: pelangganTelp,
            atas_nama: (document.getElementById('atasNama')?.value || '').trim(),
            no_order: noOrderAsli,
            diskon: diskonValue || 0,
            diskon_pelanggan_aktif: !!(document.getElementById('diskonPelangganCheckbox')?.checked)
        };
    }

    function bacaTotalBaruEdit() {
        const elTotal = document.getElementById('totalBayar');
        const digits = String(elTotal ? elTotal.textContent : '0').replace(/[^\d]/g, '');
        return digits ? parseInt(digits, 10) : 0;
    }

    function formatRupiahEdit(n) {
        return 'Rp ' + Math.round(Math.abs(n)).toLocaleString('id-ID');
    }

    function setTombolSimpanEditDisabled(disabled) {
        $('#btnSimpanPerubahanEdit, #btnSimpanEditTanpaRefund, #btnSimpanEditDenganRefund').prop('disabled', disabled);
    }

    function kirimUpdateTransaksi(catatRefund) {
        const payload = buildUpdatePayload();
        payload.catat_refund = !!catatRefund;
        if (catatRefund) {
            payload.penerima_refund = ($('#refundEditPenerima').val() || '').trim();
        }

        setTombolSimpanEditDisabled(true);
        showToast('⏳ Menyimpan perubahan...', 'info');

        $.ajax({
            url: UPDATE_TRANSAKSI_URL,
            type: 'POST',
            data: JSON.stringify(payload),
            contentType: 'application/json',
            dataType: 'json',
            success: function(response) {
                if (response.status !== 'success') {
                    setTombolSimpanEditDisabled(false);
                    showToast('❌ ' + (response.message || 'Gagal menyimpan perubahan.'), 'danger');
                    return;
                }

                const modalEl = document.getElementById('modalKonfirmasiRefundEdit');
                if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
                    const instance = bootstrap.Modal.getInstance(modalEl);
                    if (instance) instance.hide();
                }

                const adaKelebihan = Number(response.kelebihan_bayar) > 0;
                const gayaToast = response.refund_dicatat ? 'success' : (adaKelebihan ? 'warning' : 'success');
                showToast('✅ ' + response.message, gayaToast);

                setTimeout(function() {
                    window.location.href = response.redirect || DETAIL_TRANSAKSI_URL;
                }, (adaKelebihan || response.refund_dicatat) ? 1800 : 900);
            },
            error: function(xhr) {
                setTombolSimpanEditDisabled(false);
                console.error('Update transaksi error:', xhr.responseText);
                let message = 'Gagal menyimpan perubahan transaksi.';
                if (xhr.responseJSON && xhr.responseJSON.message) {
                    message = xhr.responseJSON.message;
                }
                showToast('❌ ' + message, 'danger');
            }
        });
    }

    function simpanPerubahanTransaksi() {
        if (getCartItemCount() === 0) {
            showToast('Item transaksi kosong. Tidak bisa disimpan.', 'warning');
            return;
        }

        if (!cekKategoriDanNoOrder()) {
            return;
        }

        const totalBaru = bacaTotalBaruEdit();
        const kelebihanAwal = Math.max(0, EDIT_SUDAH_DIBAYAR - EDIT_GRAND_TOTAL_AWAL);
        const kelebihanBaru = Math.max(0, EDIT_SUDAH_DIBAYAR - totalBaru);
        const tambahanKelebihan = Math.max(0, kelebihanBaru - kelebihanAwal);

        if (tambahanKelebihan > 0) {
            document.getElementById('refundEditSudahDibayar').textContent = formatRupiahEdit(EDIT_SUDAH_DIBAYAR);
            document.getElementById('refundEditTagihanBaru').textContent = formatRupiahEdit(totalBaru);
            document.getElementById('refundEditSelisih').textContent = formatRupiahEdit(tambahanKelebihan);

            const namaPel = (document.getElementById('namaPelanggan')?.value || '').trim();
            const atasNama = (document.getElementById('atasNama')?.value || '').trim();
            const penerimaDefault = atasNama && namaPel ? `${atasNama} (${namaPel})` : (namaPel || 'Pelanggan');
            document.getElementById('refundEditPenerima').value = penerimaDefault;

            const nonTunai = (EDIT_METODE_BAYAR_AKTIF || []).filter((m) => m && m !== 'TUNAI');
            const warnEl = document.getElementById('refundEditMetodeWarning');
            if (nonTunai.length > 0) {
                warnEl.textContent = 'Pembayaran awal memakai metode ' + EDIT_METODE_BAYAR_AKTIF.join(', ') +
                    '. Catat refund ke Kas Keluar hanya jika uang pengembalian benar-benar diambil dari laci tunai.';
                warnEl.classList.remove('d-none');
            } else {
                warnEl.textContent = '';
                warnEl.classList.add('d-none');
            }

            const modalEl = document.getElementById('modalKonfirmasiRefundEdit');
            bootstrap.Modal.getOrCreateInstance(modalEl).show();
            return;
        }

        kirimUpdateTransaksi(false);
    }

    $('#btnSimpanEditTanpaRefund').on('click', function() {
        kirimUpdateTransaksi(false);
    });

    $('#btnSimpanEditDenganRefund').on('click', function() {
        kirimUpdateTransaksi(true);
    });

    // ================================================================
    // INDIKATOR LIVE: SISA vs LEBIH BAYAR
    // ================================================================
    // Total keranjang (#totalBayar) di-update oleh kasir-shared.js.
    // Di sini kita ikut menghitung selisih terhadap "sudah dibayar"
    // (total pembayaran aktif yang TIDAK berubah dari halaman edit):
    //   total >= dibayar  -> "Sisa: Rp X"
    //   total <  dibayar   -> "Lebih Bayar: Rp Y"  (gaya warning, TIDAK
    //                          disamarkan sebagai "Lunas")
    // Sama seperti angka yang dihitung backend
    // (Transaksi::updateTransaksi -> kelebihan_bayar). Tidak mengubah
    // route/logic apa pun; murni tampilan.
    (function () {
        const elDibayar = document.getElementById('editSudahDibayar');
        const elTotal = document.getElementById('totalBayar');
        const row = document.getElementById('editSelisihRow');
        const label = document.getElementById('editSelisihLabel');
        const nilai = document.getElementById('editSelisihNilai');

        // Blok hanya dirender kalau transaksi memang sudah ada pembayaran.
        if (!elDibayar || !elTotal || !row || !label || !nilai) return;

        const sudahDibayar = parseFloat(elDibayar.dataset.nilai || '0') || 0;

        const keRupiah = (n) => 'Rp ' + Math.round(Math.abs(n)).toLocaleString('id-ID');
        const dariRupiah = (teks) => {
            const digits = String(teks).replace(/[^\d]/g, '');
            return digits ? parseInt(digits, 10) : 0;
        };

        function render() {
            const total = dariRupiah(elTotal.textContent);
            const selisih = total - sudahDibayar;

            if (selisih < 0) {
                label.textContent = '⚠️ Lebih Bayar';
                nilai.textContent = keRupiah(selisih);
                row.classList.remove('text-danger');
                row.classList.add('text-warning');
            } else {
                label.textContent = 'Sisa';
                nilai.textContent = keRupiah(selisih);
                row.classList.remove('text-warning');
                row.classList.toggle('text-danger', selisih > 0);
            }
        }

        render();
        new MutationObserver(render).observe(elTotal, {
            childList: true,
            characterData: true,
            subtree: true
        });
    })();
</script>

<?= $this->endSection() ?>