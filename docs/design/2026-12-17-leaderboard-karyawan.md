# Design: Monthly Employee Leaderboard (Realtime Polling)

- **Date**: 2026-12-17
- **Status**: approved
- **Requirements**: `docs/requirements/2026-12-17-leaderboard-karyawan.md`
- **SDLC tier**: A

## 1. Summary

Build a read-only monthly leaderboard feature (`GET /leaderboard` and `GET /leaderboard/data`, both behind `auth` filter) backed by a pure calculation service `App\Services\LeaderboardService`, with a responsive 3-card UI and 10-second periodic polling (pausing when the tab is hidden) so no WA-Gateway or Inbox changes are needed.

## 2. Current flow (verified)

- `app/Config/Routes.php:262-266` defines `Laporan` routes behind `['filter' => 'auth']`.
- `app/Controllers/Laporan.php:135-136,147-148` excludes `status != 'batal'` and `status != 'mangkrak'`.
- `app/Views/layout/main.php:311-360` renders sidebar links for logged-in users (`kasir` and `admin`).
- `app/Controllers/Inbox.php:969-1003` issues WebSocket tickets for WA-Gateway (`aulia7`), which only broadcasts WhatsApp `message.created` events.

## 3. Options

- **A. Pure PHP aggregation service + 10-second JSON polling (`GET /leaderboard/data`)**: Zero schema changes, zero WA-Gateway changes, lightweight single-month `GROUP BY` query (~19k total rows in `transaksi`).
- **B. Extend WA-Gateway WebSocket to broadcast POS transaction events**: Requires cross-repo changes to `WA-Gateway` (`aulia7`), extra auth/broadcast endpoints, and violates the requirement not to touch WA-Gateway.

**Recommendation:** A, because it satisfies the realtime UX requirement within AuliaPos alone, preserves WA-Gateway stability, and handles tab visibility cleanly.

## 4. Planned changes

| File | Change | Reason |
|---|---|---|
| `app/Services/LeaderboardService.php` | New pure aggregation + ranking + tie/min-threshold (50 tx) + live/archive deduplication service | Testable without booting DB; single source of truth for leaderboard math and archive merge |
| `app/Controllers/Leaderboard.php` | New controller (`index()`, `data()`) | Serve `/leaderboard` page and `/leaderboard/data` JSON |
| `app/Config/Routes.php` | Add `GET /leaderboard` and `GET /leaderboard/data` with `['filter' => 'auth']` | Authenticated access for all logged-in users |
| `app/Views/layout/main.php` | Add Leaderboard sidebar menu link (visible to all logged-in users) | Navigation entry point |
| `app/Views/leaderboard/index.php` | New responsive 3-card UI + previous month winners + 10s polling JS | Display LIVE badge, progress bars, rank-up highlight, XSS-safe DOM rendering |
| `tests/unit/LeaderboardServiceTest.php` | Unit tests covering AC-1..AC-5 | Verify exclusion of `batal`/`mangkrak`, `total_dibayar`, min threshold 50, ties |
| `docs/CHANGELOG.md` | Add release/feature entry | SDLC Phase 7 |

## 5. Impact

- **Database / migrations**: None (read-only queries on `transaksi` + `users`, using existing `idx_tanggal` and `kasir_id`).
- **Routes / API / response formats**: Additive only (`GET /leaderboard`, `GET /leaderboard/data`).
- **Gateway contract**: None.
- **Existing data**: Read-only; no mutations.
- **Security / validation at trust boundaries**: Protected by `auth` filter; all user names escaped via `esc()` in PHP and `textContent` in JS.
- **Transactions / concurrency / rollback behavior**: Read-only `SELECT`; zero lock/rollback impact.

## 6. Test plan

| Acceptance criterion | Test (file::method) | Type |
|---|---|---|
| AC-1 (counts, `total_dibayar`, exclude `batal`/`mangkrak`) | `tests/unit/LeaderboardServiceTest.php::testAgregasiMengecualikanBatalDanMangkrakSertaPakaiTotalDibayar` | unit |
| AC-2 (min threshold 50 for ratio only) | `tests/unit/LeaderboardServiceTest.php::testBatasMinimumRasioHanyaMenyaringKategoriRasio` | unit |
| AC-3 (ties at rank 1) | `tests/unit/LeaderboardServiceTest.php::testSeriPeringkatSatuSemuaDitampilkanSebagaiPemenang` | unit |
| AC-5 (live + archive merge without double counting, and empty previous month) | `tests/unit/LeaderboardServiceTest.php::testGabungLiveDanArsipTanpaHitungGanda` & `testBulanLaluKosongMenghasilkanNullYangAman` | unit |
| AC-4, AC-6, AC-7 | Local HTTP `auth` redirect check + browser verification | integration/manual |

## 7. Risks and mitigations

- Early-month days have <50 transactions for all cashiers -> Ratio card displays a clear message ("Belum ada kasir mencapai minimum 50 transaksi bulan ini") instead of an empty broken card.
- Previous month transactions partially or fully archived to SQLite -> Merge live MySQL rows with `TransaksiArchiveService::getTransaksiMentah()` deduplicated by `transaksi.id` (live MySQL wins, same pattern as `Laporan.php`).
- Multiple open tabs polling every 10s -> Pause polling when `document.hidden` is true.

## 8. Not yet verified

- Visual responsiveness on mobile/cashier viewport and live rank-up highlight during an actual test transaction.

## 9. Approval (Gate 2)

- [x] Approved by: Muhammad, date: 2026-12-17
