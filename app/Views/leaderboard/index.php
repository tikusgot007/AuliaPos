<?php
$bulanIni  = $initialData['bulan_ini'] ?? [];
$bulanLalu = $initialData['bulan_lalu'] ?? [];
?>

<style>
    .lb-live-badge {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        background: #dc3545;
        color: #fff;
        font-size: 0.75rem;
        font-weight: 700;
        letter-spacing: 0.05em;
        padding: 4px 10px;
        border-radius: 999px;
    }
    .lb-live-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: #fff;
        animation: lbPulse 1.5s infinite;
    }
    @keyframes lbPulse {
        0%, 100% { opacity: 1; transform: scale(1); }
        50% { opacity: 0.4; transform: scale(0.8); }
    }
    .lb-card {
        border: 1px solid #e5e7eb;
        border-radius: 12px;
        box-shadow: 0 2px 10px rgba(0,0,0,0.04);
        height: 100%;
    }
    .lb-winner-box {
        background: linear-gradient(135deg, #fffbeb 0%, #fef3c7 100%);
        border: 1px solid #fcd34d;
        border-radius: 10px;
        padding: 12px 14px;
        margin-bottom: 12px;
    }
    .lb-winner-value {
        font-size: 1.55rem;
        font-weight: 800;
        color: #92400e;
        line-height: 1.15;
    }
    .lb-row {
        padding: 8px 10px;
        border-radius: 8px;
        transition: background-color 0.6s ease;
    }
    .lb-row + .lb-row {
        margin-top: 6px;
    }
    .lb-row-rankup {
        background-color: #dcfce7;
        box-shadow: inset 0 0 0 1px #86efac;
    }
    .lb-progress {
        height: 8px;
        border-radius: 999px;
        background-color: #f3f4f6;
        overflow: hidden;
        margin-top: 5px;
    }
    .lb-progress-bar {
        height: 100%;
        border-radius: 999px;
        transition: width 0.4s ease;
    }
    .lb-prev-card {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 12px 14px;
        height: 100%;
    }
</style>

<div class="container-fluid py-3">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <h4 class="mb-0 fw-bold">
                    <i class="fas fa-trophy text-warning me-2"></i>Leaderboard Karyawan
                </h4>
                <span class="badge bg-primary fs-6" id="lbBulanLabel"><?= esc($bulanIni['bulan_label'] ?? '-') ?></span>
                <span class="lb-live-badge" id="lbLiveBadge">
                    <span class="lb-live-dot"></span>LIVE
                </span>
            </div>
            <div class="text-muted small mt-1">
                Pembaruan otomatis tiap 10 detik &middot; Terakhir diperbarui:
                <span id="lbUpdatedAt"><?= esc($initialData['generated_at'] ?? '-') ?></span>
            </div>
        </div>
        <div class="text-end small text-muted">
            <div>Total transaksi valid: <strong id="lbTotalTransaksi"><?= number_format((int) ($bulanIni['total_transaksi'] ?? 0), 0, ',', '.') ?></strong></div>
            <div>Total nominal terbayar: <strong id="lbTotalNominal">Rp <?= number_format((float) ($bulanIni['total_nominal'] ?? 0), 0, ',', '.') ?></strong></div>
        </div>
    </div>

    <div class="row g-3 mb-4" id="lbCardsContainer">
        <div class="col-12 col-lg-4">
            <div class="card lb-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0"><i class="fas fa-receipt text-primary me-2"></i>Jumlah Transaksi</h6>
                        <span class="badge bg-light text-dark border">Semua user</span>
                    </div>
                    <div id="lbListTransaksi"></div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-4">
            <div class="card lb-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0"><i class="fas fa-coins text-success me-2"></i>Nominal Terbanyak</h6>
                        <span class="badge bg-light text-dark border">Total dibayar</span>
                    </div>
                    <div id="lbListNominal"></div>
                </div>
            </div>
        </div>

        <div class="col-12 col-lg-4">
            <div class="card lb-card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="fw-bold mb-0"><i class="fas fa-chart-line text-info me-2"></i>Rasio per Transaksi</h6>
                        <span class="badge bg-light text-dark border" id="lbMinRasioBadge">Min. <?= (int) ($bulanIni['min_transaksi_rasio'] ?? 50) ?> transaksi</span>
                    </div>
                    <div id="lbListRasio"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                <h6 class="fw-bold mb-0">
                    <i class="fas fa-award text-secondary me-2"></i>Pemenang Bulan Lalu
                    <span class="text-muted fw-normal" id="lbPrevBulanLabel">(<?= esc($bulanLalu['bulan_label'] ?? '-') ?>)</span>
                </h6>
                <span class="small text-muted">Data gabungan live &amp; arsip</span>
            </div>
            <div class="row g-3" id="lbPrevContainer"></div>
        </div>
    </div>
</div>

<script>
(function() {
    const INITIAL_DATA = <?= json_encode($initialData, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const DATA_URL = <?= json_encode(base_url('/leaderboard/data')) ?>;
    const POLL_INTERVAL_MS = 10000;

    let prevRanks = { transaksi: {}, nominal: {}, rasio: {} };
    let pollTimer = null;

    function formatInt(n) {
        return new Intl.NumberFormat('id-ID').format(Math.round(Number(n) || 0));
    }

    function formatRupiah(n) {
        return 'Rp ' + formatInt(n);
    }

    function formatMetric(catKey, item) {
        if (catKey === 'transaksi') {
            return formatInt(item.jumlah_transaksi) + ' transaksi';
        }
        if (catKey === 'nominal') {
            return formatRupiah(item.nominal);
        }
        return formatRupiah(item.rasio) + ' / tx';
    }

    function formatSubInfo(catKey, item) {
        if (catKey === 'transaksi') {
            return formatRupiah(item.nominal) + ' terbayar';
        }
        if (catKey === 'nominal') {
            return formatInt(item.jumlah_transaksi) + ' transaksi';
        }
        return formatInt(item.jumlah_transaksi) + ' tx · ' + formatRupiah(item.nominal);
    }

    function barColorClass(catKey) {
        if (catKey === 'transaksi') return 'bg-primary';
        if (catKey === 'nominal') return 'bg-success';
        return 'bg-info';
    }

    function renderCategory(containerId, catKey, catData, isFirstRender) {
        const el = document.getElementById(containerId);
        if (!el) return;
        el.innerHTML = '';

        const items = (catData && Array.isArray(catData.items)) ? catData.items : [];
        if (items.length === 0) {
            const empty = document.createElement('div');
            empty.className = 'text-muted small py-3 text-center';
            empty.textContent = catKey === 'rasio'
                ? 'Belum ada karyawan yang mencapai batas minimum ' + (catData.min_transaksi || 50) + ' transaksi bulan ini.'
                : 'Belum ada transaksi bulan ini.';
            el.appendChild(empty);
            prevRanks[catKey] = {};
            return;
        }

        const winners = items.filter(x => x.is_winner);
        const others = items.filter(x => !x.is_winner);
        const newRankMap = {};
        const rankUpIds = new Set();

        items.forEach(item => {
            newRankMap[item.kasir_id] = item.rank;
            if (!isFirstRender && prevRanks[catKey] && prevRanks[catKey][item.kasir_id] && item.rank < prevRanks[catKey][item.kasir_id]) {
                rankUpIds.add(item.kasir_id);
            }
        });
        prevRanks[catKey] = newRankMap;

        const winnerBox = document.createElement('div');
        winnerBox.className = 'lb-winner-box' + (winners.some(w => rankUpIds.has(w.kasir_id)) ? ' lb-row-rankup' : '');

        const topHeader = document.createElement('div');
        topHeader.className = 'd-flex justify-content-between align-items-center mb-1';
        const badge = document.createElement('span');
        badge.className = 'badge bg-warning text-dark';
        badge.textContent = winners.length > 1 ? 'Peringkat 1 (Seri)' : 'Peringkat 1';
        topHeader.appendChild(badge);

        const trophy = document.createElement('i');
        trophy.className = 'fas fa-trophy text-warning';
        topHeader.appendChild(trophy);
        winnerBox.appendChild(topHeader);

        winners.forEach((w, idx) => {
            if (idx > 0) {
                const hr = document.createElement('hr');
                hr.className = 'my-2 opacity-25';
                winnerBox.appendChild(hr);
            }
            const nameEl = document.createElement('div');
            nameEl.className = 'fw-bold text-dark';
            nameEl.textContent = w.nama;
            winnerBox.appendChild(nameEl);

            const valEl = document.createElement('div');
            valEl.className = 'lb-winner-value mt-1';
            valEl.textContent = formatMetric(catKey, w);
            winnerBox.appendChild(valEl);

            const subEl = document.createElement('div');
            subEl.className = 'small text-muted mt-1';
            subEl.textContent = formatSubInfo(catKey, w);
            winnerBox.appendChild(subEl);
        });

        const wProg = document.createElement('div');
        wProg.className = 'lb-progress mt-2';
        const wBar = document.createElement('div');
        wBar.className = 'lb-progress-bar bg-warning';
        wBar.style.width = '100%';
        wProg.appendChild(wBar);
        winnerBox.appendChild(wProg);
        el.appendChild(winnerBox);

        others.forEach(item => {
            const row = document.createElement('div');
            const isUp = rankUpIds.has(item.kasir_id);
            row.className = 'lb-row' + (isUp ? ' lb-row-rankup' : '');

            const top = document.createElement('div');
            top.className = 'd-flex justify-content-between align-items-baseline gap-2';

            const left = document.createElement('div');
            left.className = 'text-truncate';
            const rankSpan = document.createElement('span');
            rankSpan.className = 'fw-bold text-secondary me-1';
            rankSpan.textContent = '#' + item.rank;
            const nameSpan = document.createElement('span');
            nameSpan.className = 'fw-semibold';
            nameSpan.textContent = item.nama;
            left.appendChild(rankSpan);
            left.appendChild(nameSpan);

            const right = document.createElement('div');
            right.className = 'fw-bold small text-nowrap';
            right.textContent = formatMetric(catKey, item);

            top.appendChild(left);
            top.appendChild(right);
            row.appendChild(top);

            const sub = document.createElement('div');
            sub.className = 'text-muted';
            sub.style.fontSize = '0.75rem';
            sub.textContent = formatSubInfo(catKey, item);
            row.appendChild(sub);

            const prog = document.createElement('div');
            prog.className = 'lb-progress';
            const bar = document.createElement('div');
            bar.className = 'lb-progress-bar ' + barColorClass(catKey);
            bar.style.width = Math.max(4, Number(item.progress_pct) || 0) + '%';
            prog.appendChild(bar);
            row.appendChild(prog);

            el.appendChild(row);

            if (isUp) {
                setTimeout(() => row.classList.remove('lb-row-rankup'), 2600);
            }
        });
    }

    function renderPreviousMonth(bulanLalu) {
        const container = document.getElementById('lbPrevContainer');
        const label = document.getElementById('lbPrevBulanLabel');
        if (!container) return;

        if (label && bulanLalu && bulanLalu.bulan_label) {
            label.textContent = '(' + bulanLalu.bulan_label + ')';
        }

        container.innerHTML = '';
        const defs = [
            { key: 'transaksi', title: 'Jumlah Transaksi', icon: 'fa-receipt text-primary' },
            { key: 'nominal', title: 'Nominal Terbanyak', icon: 'fa-coins text-success' },
            { key: 'rasio', title: 'Rasio per Transaksi', icon: 'fa-chart-line text-info' },
        ];

        defs.forEach(def => {
            const col = document.createElement('div');
            col.className = 'col-12 col-md-4';

            const box = document.createElement('div');
            box.className = 'lb-prev-card';

            const h = document.createElement('div');
            h.className = 'small fw-bold text-secondary mb-2';
            const ic = document.createElement('i');
            ic.className = 'fas ' + def.icon + ' me-1';
            h.appendChild(ic);
            h.appendChild(document.createTextNode(def.title));
            box.appendChild(h);

            const kat = bulanLalu && bulanLalu.kategori ? bulanLalu.kategori[def.key] : null;
            const winners = kat && Array.isArray(kat.winners) ? kat.winners : [];

            if (winners.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'small text-muted';
                empty.textContent = 'Belum ada pemenang pada periode ini.';
                box.appendChild(empty);
            } else {
                winners.forEach((w, idx) => {
                    const row = document.createElement('div');
                    if (idx > 0) row.className = 'mt-2 pt-2 border-top';
                    const nm = document.createElement('div');
                    nm.className = 'fw-bold text-dark';
                    nm.textContent = w.nama + (winners.length > 1 ? ' (Seri)' : '');
                    const val = document.createElement('div');
                    val.className = 'small fw-semibold text-primary';
                    val.textContent = formatMetric(def.key, w);
                    row.appendChild(nm);
                    row.appendChild(val);
                    box.appendChild(row);
                });
            }

            col.appendChild(box);
            container.appendChild(col);
        });
    }

    function renderAll(payload, isFirstRender) {
        if (!payload || !payload.bulan_ini) return;
        const b = payload.bulan_ini;

        const bulanEl = document.getElementById('lbBulanLabel');
        if (bulanEl) bulanEl.textContent = b.bulan_label || '-';

        const updEl = document.getElementById('lbUpdatedAt');
        if (updEl) updEl.textContent = payload.generated_at || '-';

        const txEl = document.getElementById('lbTotalTransaksi');
        if (txEl) txEl.textContent = formatInt(b.total_transaksi);

        const nomEl = document.getElementById('lbTotalNominal');
        if (nomEl) nomEl.textContent = formatRupiah(b.total_nominal);

        renderCategory('lbListTransaksi', 'transaksi', b.kategori ? b.kategori.transaksi : null, isFirstRender);
        renderCategory('lbListNominal', 'nominal', b.kategori ? b.kategori.nominal : null, isFirstRender);
        renderCategory('lbListRasio', 'rasio', b.kategori ? b.kategori.rasio : null, isFirstRender);
        renderPreviousMonth(payload.bulan_lalu || null);
    }

    async function refreshLeaderboard() {
        if (document.hidden) return;
        try {
            const resp = await fetch(DATA_URL, {
                headers: { 'Accept': 'application/json' },
                credentials: 'same-origin'
            });
            if (!resp.ok) return;
            const json = await resp.json();
            if (json && json.status === 'success' && json.data) {
                renderAll(json.data, false);
            }
        } catch (err) {
            console.warn('Leaderboard polling error:', err);
        }
    }

    function startPolling() {
        if (pollTimer) clearInterval(pollTimer);
        pollTimer = setInterval(refreshLeaderboard, POLL_INTERVAL_MS);
    }

    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            refreshLeaderboard();
        }
    });

    renderAll(INITIAL_DATA, true);
    startPolling();
})();
</script>
