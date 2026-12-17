<div class="card">
    <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fas fa-file-invoice"></i> Daftar Tagihan Belum Lunas</h5>
        <div class="d-flex align-items-center gap-2">
            <?php if (session()->get('role') === 'admin'): ?>
                <button type="button" id="btnBukaPenagihanMerah" class="btn btn-sm btn-warning text-dark fw-semibold">
                    <i class="fab fa-whatsapp"></i> Tagih WA Merah
                </button>
            <?php endif; ?>
            <span class="badge bg-dark"><span id="badgeJumlahTagihan">0</span> tagihan</span>
        </div>
    </div>
    <div class="card-body">
        <!-- ========================================== -->
        <!-- FILTER                                     -->
        <!-- Default (halaman baru dibuka): TANPA batas tanggal -->
        <!-- Rentang tanggal pakai date range picker (satu input),  -->
        <!-- lihat #filterTanggal & init-nya di section scripts.    -->
        <?php $sayaAktif = service('request')->getGet('saya') == '1'; ?>
        <form id="formFilterTagihan" method="get" class="row g-2 mb-3 align-items-end flex-nowrap overflow-auto">
            <?php if ($sayaAktif): ?>
                <input type="hidden" name="saya" value="1">
            <?php endif; ?>
            <input type="hidden" name="tanggal_awal" id="tanggalAwalHidden" value="<?= esc($tanggal_awal, 'attr') ?>">
            <input type="hidden" name="tanggal_akhir" id="tanggalAkhirHidden" value="<?= esc($tanggal_akhir, 'attr') ?>">
            <div class="col-auto" style="min-width: 220px">
                <label class="form-label mb-1">Rentang Tanggal</label>
                <input type="text" id="filterTanggal" class="form-control form-control-sm"
                    placeholder="Semua tanggal"
                    value="<?= ($tanggal_awal && $tanggal_akhir) ? date('d/m/Y', strtotime($tanggal_awal)) . ' - ' . date('d/m/Y', strtotime($tanggal_akhir)) : '' ?>">
            </div>
            <div class="col-auto" style="min-width: 160px">
                <label class="form-label mb-1">Kasir</label>
                <select name="kasir_id" class="form-select form-select-sm">
                    <option value="">Semua Kasir</option>
                    <?php foreach ($daftar_kasir as $k): ?>
                        <option value="<?= $k['id'] ?>" <?= $kasir_id_filter === (int) $k['id'] ? 'selected' : '' ?>>
                            <?= esc($k['inisial'] ?: ($k['nama'] ?? $k['username'])) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto form-check mb-2">
                <input type="checkbox" name="hanya_terlambat" value="1" id="hanyaTerlambat"
                    class="form-check-input" <?= $hanya_terlambat ? 'checked' : '' ?>>
                <label class="form-check-label" for="hanyaTerlambat">Seminggu Lebih</label>
            </div>
            <div class="col-auto">
                <button type="submit" class="btn btn-sm btn-primary">
                    <i class="fas fa-filter"></i> Filter
                </button>
                <?php
                $tujuhHariAwal  = date('Y-m-d', strtotime('-7 days'));
                $tujuhHariAkhir = date('Y-m-d');
                $tujuhHariAktif = $tanggal_awal === $tujuhHariAwal && $tanggal_akhir === $tujuhHariAkhir;
                $tujuhHariQuery = http_build_query(array_filter([
                    'saya'          => $sayaAktif ? '1' : null,
                    'tanggal_awal'  => $tujuhHariAwal,
                    'tanggal_akhir' => $tujuhHariAkhir,
                ]));
                ?>
                <a href="<?= base_url('/tagihan?' . $tujuhHariQuery) ?>"
                    class="btn btn-sm <?= $tujuhHariAktif ? 'btn-warning' : 'btn-outline-warning' ?>">
                    <i class="fas fa-bolt"></i> 7 Hari Terakhir
                </a>
                <a href="<?= base_url('/tagihan' . ($sayaAktif ? '?saya=1' : '')) ?>"
                    class="btn btn-sm btn-outline-secondary">Reset</a>
            </div>
        </form>

        <?php if ($sayaAktif): ?>
            <div class="alert alert-secondary d-flex justify-content-between align-items-center py-2">
                <span><i class="fas fa-filter"></i> Menampilkan tagihan atas nama Anda saja.</span>
                <a href="<?= base_url('/tagihan') ?>" class="btn btn-sm btn-outline-secondary">Lihat Semua Tagihan</a>
            </div>
        <?php endif; ?>
        <!-- ========================================== -->
        <!-- TABEL TAGIHAN                              -->
        <!-- ========================================== -->
        <div class="table-responsive">
            <table class="table table-striped table-bordered" id="tableTagihan">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Invoice</th>
                        <th>No Order</th> <!-- 🔥 SAMA DENGAN TRANSAKSI -->
                        <th>Tanggal</th>
                        <th>Pelanggan</th>
                        <th>Kasir</th>
                        <th>Total</th>
                        <th>Dibayar</th>
                        <th>Sisa</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                </tbody>
            </table>
        </div>

        <!-- Komponen payment reusable dimuat saat diperlukan. -->
        <div id="paymentModalContainer"></div>

        <?php if (session()->get('role') === 'admin'): ?>
        <!-- Modal Pratinjau Penagihan Tagihan Merah (Admin-only) -->
        <div class="modal fade" id="modalPenagihanMerah" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header bg-warning text-dark">
                        <h5 class="modal-title"><i class="fab fa-whatsapp"></i> Pratinjau Penagihan Tagihan Merah</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <div id="penagihanLoading" class="text-center py-4">
                            <div class="spinner-border text-primary" role="status"></div>
                            <p class="mt-2 mb-0 text-muted">Memuat daftar tagihan merah...</p>
                        </div>
                        <div id="penagihanKonten" class="d-none">
                            <div id="penagihanAlertRekening" class="alert alert-warning d-none">
                                Info rekening resmi toko belum diisi di konfigurasi. Pesan tetap bisa dikirim tanpa blok rekening, atau lengkapi rekening terlebih dahulu.
                            </div>
                            <div id="penagihanRingkasan" class="mb-3 small"></div>
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Pelanggan</th>
                                            <th>No HP</th>
                                            <th class="text-center">Nota</th>
                                            <th class="text-end">Total Sisa</th>
                                            <th class="text-center">Level</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody id="penagihanTabelBody"></tbody>
                                </table>
                            </div>
                            <div id="penagihanProgress" class="mt-3 d-none">
                                <div class="progress" style="height: 20px;">
                                    <div id="penagihanProgressBar" class="progress-bar progress-bar-striped progress-bar-animated" style="width: 0%">0%</div>
                                </div>
                                <div id="penagihanProgressText" class="small text-muted mt-1"></div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Tutup</button>
                        <button type="button" id="btnKirimPenagihanSekarang" class="btn btn-success" disabled>
                            <i class="fas fa-paper-plane"></i> Kirim Sekarang
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>



        <?= $this->section('scripts') ?>

        <!-- Konfigurasi payment modal untuk halaman tagihan -->
        <?php $isShiftLeaderUser = \App\Services\Authority::isCurrentShiftLeader((int) session()->get('id_user')); ?>
        <script>
            // Override konfigurasi untuk halaman tagihan
            window.paymentModalConfig = {
                modalUrl: '<?= base_url('/api/modal/pembayaran') ?>',
                kasirTransactionUrl: '<?= base_url('/api/simpan-transaksi') ?>',
                existingPaymentUrl: '<?= base_url('/tagihan/lunasi/:id') ?>', // 🔥 arahkan ke endpoint tagihan
                tagihanLunasiUrl: '<?= base_url('/tagihan/lunasi/:id') ?>', // opsional, tidak dipakai
                kasirListUrl: '<?= base_url('/api/kasir-list') ?>',
                isAdmin: <?= session()->get('role') === 'admin' ? 'true' : 'false' ?>,
                isShiftLeader: <?= $isShiftLeaderUser ? 'true' : 'false' ?>
            };
        </script>
        <script src="<?= base_url('assets/js/payment.js') ?>"></script>

        <script>
            /**
             * Fungsi untuk membuka modal pembayaran dan melunasi tagihan.
             */
            function lunasiTagihan(id, grandTotal, sisa, invoice) {
                if (sisa <= 0) {
                    showToast('Tagihan ini sudah lunas.', 'warning');
                    return;
                }

                bukaPaymentModal({
                    mode: 'existing',
                    existingFlow: 'tagihan-lunasi',
                    transaksiId: id,
                    total: sisa,
                    invoice: invoice,
                    onSuccess: function(response) {
                        location.reload();
                    },
                    onError: function(error) {
                        showToast(error.message || 'Gagal melunasi tagihan.', 'danger');
                    }
                });
            }

            /**
             * Helper showToast dengan fallback.
             */


            /**
             * Format Rupiah (jika diperlukan di tempat lain).
             */
            function formatRupiah(angka) {
                return 'Rp ' + new Intl.NumberFormat('id-ID').format(angka);
            }

            // ==========================================
            // INIT DATE RANGE PICKER
            // ==========================================
            $(document).ready(function() {
                // Tanggal awal hidden field non-kosong dipakai sebagai
                // posisi awal kalender; kalau tidak ada filter aktif,
                // kalender tetap dibuka di 7 hari terakhir tanpa
                // otomatis menerapkan filter apa pun (submit hanya
                // terjadi lewat event 'apply' di bawah).
                var awalHidden = $('#tanggalAwalHidden').val();
                var akhirHidden = $('#tanggalAkhirHidden').val();
                var startDate = awalHidden ? moment(awalHidden) : moment().subtract(6, 'days');
                var endDate = akhirHidden ? moment(akhirHidden) : moment();

                $('#filterTanggal').daterangepicker({
                    locale: AuliaDateRange.locale(),
                    ranges: AuliaDateRange.ranges(),
                    startDate: startDate,
                    endDate: endDate,
                    autoUpdateInput: !!(awalHidden && akhirHidden),
                    opens: 'left',
                    showDropdowns: true
                });

                // Terapkan langsung saat rentang dipilih -- isi hidden
                // field (dikonsumsi Tagihan::getRentangTanggal()) lalu
                // submit form yang sama supaya filter kasir/hanya
                // terlambat yang sedang aktif ikut terbawa.
                $('#filterTanggal').on('apply.daterangepicker', function(ev, picker) {
                    $('#tanggalAwalHidden').val(picker.startDate.format('YYYY-MM-DD'));
                    $('#tanggalAkhirHidden').val(picker.endDate.format('YYYY-MM-DD'));
                    $('#tableTagihan').DataTable().ajax.reload();
                });
            });

            // ==========================================
            // INIT DATATABLES
            // ==========================================
            $(document).ready(function() {
                const table = $('#tableTagihan').DataTable({
                    responsive: true,
                    processing: true,
                    serverSide: true,
                    pageLength: 25,
                    ajax: {
                        url: '<?= base_url('tagihan/data') ?>',
                        data: function(d) {
                            d.tanggal_awal = $('#tanggalAwalHidden').val();
                            d.tanggal_akhir = $('#tanggalAkhirHidden').val();
                            d.kasir_id = $('[name="kasir_id"]').val();
                            d.hanya_terlambat = $('#hanyaTerlambat').is(':checked') ? '1' : '';
                            d.saya = $('[name="saya"]').val() || '';
                        }
                    },
                    // Kolom 3 = Tanggal. ASC supaya tagihan paling lama
                    // menunggak (paling perlu ditagih) tampil paling atas.
                    order: [
                        [3, 'asc']
                    ],
                    columnDefs: [{
                        orderable: false,
                        targets: [0, 10]
                    }],
                    columns: [{
                            data: null,
                            orderable: false,
                            render: function(d, type, row, meta) {
                                return meta.row + meta.settings._iDisplayStart + 1;
                            }
                        },
                        {
                            data: 'kode_invoice',
                            render: function(d) {
                                return '<strong>' + d + '</strong>';
                            }
                        },
                        { data: 'no_order_display' },
                        {
                            data: 'tanggal_ts',
                            render: function(d, type, row) {
                                if (row.is_overdue) {
                                    return '<span class="badge bg-danger fs-6 fw-normal" title="Jatuh tempo ' +
                                        row.jatuh_tempo_display + '">' + row.tanggal_display + '</span>';
                                }
                                return row.tanggal_display;
                            }
                        },
                        { data: 'pelanggan_nama' },
                        { data: 'kasir' },
                        {
                            data: 'grand_total',
                            className: 'text-end',
                            render: function(d) {
                                return Number(d).toLocaleString('id-ID');
                            }
                        },
                        {
                            data: 'total_dibayar',
                            className: 'text-end',
                            render: function(d) {
                                return Number(d).toLocaleString('id-ID');
                            }
                        },
                        {
                            data: 'sisa',
                            className: 'text-end',
                            render: function(d) {
                                return '<span class="' + (Number(d) > 0 ? 'text-danger' : 'text-success') +
                                    '">' + Number(d).toLocaleString('id-ID') + '</span>';
                            }
                        },
                        {
                            data: 'status_label',
                            render: function(d, type, row) {
                                return '<span class="badge bg-' + row.status_class + '">' + d + '</span>';
                            }
                        },
                        {
                            data: 'id',
                            orderable: false,
                            render: function(d, type, row) {
                                let html = '<a href="<?= base_url('tagihan/detail/') ?>' + d +
                                    '" class="btn btn-sm btn-info"><i class="fas fa-eye"></i></a>';
                                if (row.status_pembayaran !== 'lunas') {
                                    const invoice = String(row.kode_invoice).replace(/'/g, "\\'");
                                    html += ' <button class="btn btn-sm btn-success" onclick="lunasiTagihan(' +
                                        d + ', ' + row.grand_total + ', ' + row.sisa + ', \'' + invoice + '\')">' +
                                        '<i class="fas fa-hand-holding-usd"></i></button>';
                                }
                                return html;
                            }
                        }
                    ],
                    drawCallback: function() {
                        const json = this.api().ajax.json() || {};
                        $('#badgeJumlahTagihan').text(Number(json.recordsFiltered || 0).toLocaleString('id-ID'));
                    },
                    language: {
                        search: "Cari:",
                        lengthMenu: "Tampilkan _MENU_ data per halaman",
                        zeroRecords: "Data tidak ditemukan",
                        info: "Menampilkan _START_ - _END_ dari _TOTAL_ data",
                        infoEmpty: "Tidak ada data",
                        infoFiltered: "(difilter dari _MAX_ total data)",
                        paginate: {
                            first: "Pertama",
                            last: "Terakhir",
                            next: "→",
                            previous: "←"
                        }
                    }
                });

                $('#formFilterTagihan').on('submit', function(e) {
                    e.preventDefault();
                    table.ajax.reload();
                });

                <?php if (session()->get('role') === 'admin'): ?>
                var daftarSiapKirim = [];
                var modalPenagihanEl = document.getElementById('modalPenagihanMerah');
                var modalPenagihan = modalPenagihanEl ? new bootstrap.Modal(modalPenagihanEl) : null;

                function escHtml(str) {
                    return String(str == null ? '' : str)
                        .replace(/&/g, '&amp;')
                        .replace(/</g, '&lt;')
                        .replace(/>/g, '&gt;')
                        .replace(/"/g, '&quot;')
                        .replace(/'/g, '&#39;');
                }

                $('#btnBukaPenagihanMerah').on('click', function() {
                    if (!modalPenagihan) return;
                    $('#penagihanLoading').removeClass('d-none');
                    $('#penagihanKonten').addClass('d-none');
                    $('#penagihanProgress').addClass('d-none');
                    $('#btnKirimPenagihanSekarang').prop('disabled', true);
                    modalPenagihan.show();

                    fetch('<?= base_url('/tagihan/penagihan-merah/preview') ?>', {
                        headers: { 'X-Requested-With': 'XMLHttpRequest' }
                    })
                    .then(function(r) { return r.json(); })
                    .then(function(res) {
                        $('#penagihanLoading').addClass('d-none');
                        $('#penagihanKonten').removeClass('d-none');
                        if (res.status !== 'success' || !res.data) {
                            $('#penagihanRingkasan').html('<div class="alert alert-danger mb-0">' + escHtml(res.message || 'Gagal memuat pratinjau.') + '</div>');
                            return;
                        }

                        var d = res.data;
                        $('#penagihanAlertRekening').toggleClass('d-none', !!d.rekening_lengkap);
                        $('#penagihanRingkasan').html(
                            '<span class="badge bg-success me-1">Siap kirim: ' + d.siap_kirim + '</span>' +
                            '<span class="badge bg-secondary me-1">Sudah hari ini: ' + d.sudah_terkirim_hari_ini + '</span>' +
                            '<span class="badge bg-danger me-1">No HP tidak valid: ' + d.tanpa_nomor_valid + '</span>' +
                            (d.ada_qris ? '<span class="badge bg-primary">QRIS + Rekening aktif</span>' : '')
                        );

                        daftarSiapKirim = (d.items || []).filter(function(item) { return item.bisa_kirim; });
                        var rowsHtml = '';
                        if (!d.items || d.items.length === 0) {
                            rowsHtml = '<tr><td colspan="6" class="text-center text-muted py-3">Tidak ada tagihan merah aktif saat ini.</td></tr>';
                        } else {
                            d.items.forEach(function(item) {
                                var badgeLevel = item.level >= 2
                                    ? '<span class="badge bg-danger">Lv 2 (ke-' + item.penagihan_ke + ')</span>'
                                    : '<span class="badge bg-info text-dark">Lv 1 (ke-' + item.penagihan_ke + ')</span>';
                                var statusHtml = '';
                                if (item.sudah_ditagih_hari_ini) {
                                    statusHtml = '<span class="badge bg-secondary">Sudah dikirim hari ini</span>';
                                } else if (!item.nomor_valid) {
                                    statusHtml = '<span class="badge bg-danger">Nomor HP tidak valid</span>';
                                } else {
                                    statusHtml = '<span class="badge bg-success">Siap kirim</span>';
                                }
                                rowsHtml += '<tr data-pid="' + item.pelanggan_id + '">' +
                                    '<td><strong>' + escHtml(item.pelanggan_nama) + '</strong>' +
                                    '<details class="mt-1"><summary class="small text-primary" style="cursor:pointer">Lihat draf WA</summary>' +
                                    '<pre class="small bg-light p-2 mt-1 mb-0 border rounded" style="white-space:pre-wrap">' + escHtml(item.pesan_teks) + '</pre></details></td>' +
                                    '<td>' + escHtml(item.no_hp || '-') + '</td>' +
                                    '<td class="text-center">' + item.jumlah_nota + '</td>' +
                                    '<td class="text-end">' + escHtml(item.total_sisa_formatted) + '</td>' +
                                    '<td class="text-center">' + badgeLevel + '</td>' +
                                    '<td class="status-kirim-cell">' + statusHtml + '</td>' +
                                    '</tr>';
                            });
                        }
                        $('#penagihanTabelBody').html(rowsHtml);
                        $('#btnKirimPenagihanSekarang').prop('disabled', daftarSiapKirim.length === 0);
                    })
                    .catch(function() {
                        $('#penagihanLoading').addClass('d-none');
                        $('#penagihanKonten').removeClass('d-none');
                        $('#penagihanRingkasan').html('<div class="alert alert-danger mb-0">Gagal menghubungi server.</div>');
                    });
                });

                $('#btnKirimPenagihanSekarang').on('click', async function() {
                    if (!daftarSiapKirim.length) return;
                    var btn = $(this);
                    btn.prop('disabled', true);
                    $('#penagihanProgress').removeClass('d-none');

                    var total = daftarSiapKirim.length;
                    var sukses = 0;
                    var gagal = 0;

                    for (var i = 0; i < total; i++) {
                        var item = daftarSiapKirim[i];
                        var persen = Math.round(((i + 1) / total) * 100);
                        $('#penagihanProgressText').text('Mengirim ke ' + item.pelanggan_nama + ' (' + (i + 1) + '/' + total + ')...');

                        var cell = $('#penagihanTabelBody tr[data-pid="' + item.pelanggan_id + '"] .status-kirim-cell');
                        try {
                            var resp = await fetch('<?= base_url('/tagihan/penagihan-merah/kirim') ?>', {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                                body: JSON.stringify({ pelanggan_id: item.pelanggan_id })
                            });
                            var json = await resp.json();
                            if (resp.ok && json.status === 'success') {
                                sukses++;
                                cell.html('<span class="badge bg-success">Terkirim</span>');
                            } else {
                                gagal++;
                                cell.html('<span class="badge bg-danger" title="' + escHtml(json.message || '') + '">Gagal</span>');
                            }
                        } catch (e) {
                            gagal++;
                            cell.html('<span class="badge bg-danger">Error jaringan</span>');
                        }

                        $('#penagihanProgressBar').css('width', persen + '%').text(persen + '%');
                        if (i < total - 1) {
                            await new Promise(function(resolve) { setTimeout(resolve, 1500); });
                        }
                    }

                    $('#penagihanProgressText').text('Selesai: ' + sukses + ' terkirim, ' + gagal + ' gagal.');
                    showToast('Penagihan selesai: ' + sukses + ' terkirim, ' + gagal + ' gagal.', gagal > 0 ? 'warning' : 'success');
                });
                <?php endif; ?>
            });
        </script>

        <?= $this->endSection() ?>