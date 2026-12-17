<?php

namespace App\Filters;

use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Filters\FilterInterface;

class AuthFilter implements FilterInterface
{
    public function before(RequestInterface $request, $arguments = null)
    {
        // 🔥 Endpoint machine-to-machine Gateway WhatsApp / M.A.R.A --
        // TIDAK PERNAH punya session (keduanya proses terpisah, bukan
        // browser kasir yang login), diproteksi sendiri lewat filter
        // 'gatewaytoken'/'maratoken' (Bearer token, lihat
        // app/Filters/GatewayTokenFilter.php, app/Filters/MaraTokenFilter.php
        // dan Routes.php).
        //
        // Dicek EKSPLISIT di sini (bukan hanya mengandalkan 'except'
        // di Config/Filters.php) supaya perilakunya pasti dan tidak
        // bergantung pada detail mekanisme pattern-matching framework
        // -- pernah ditemukan kasus di mana 'except' saja tidak cukup
        // untuk mengecualikan endpoint ini dari filter session.
        //
        // Dibuat longgar (cek "mengandung", bukan harus PERSIS diawali
        // dari karakter pertama) -- terkonfirmasi perlu di server
        // production: getPath() di sana mengembalikan path dengan
        // sesuatu di depannya (kemungkinan terkait struktur subfolder
        // deployment) yang bikin pengecekan strict-prefix (=== 0)
        // gagal match walau strpos 'contains' berhasil.
        $uriGateway = service('uri')->getPath();
        if (strpos($uriGateway, 'api/inbox/gateway/') !== false
            || strpos($uriGateway, 'api/inbox/mara/') !== false
            || strpos($uriGateway, 'api/inbox/sync-missing') !== false) {
            return null;
        }

        // 🔥 Cek apakah user sudah login
        if (!session()->get('isLoggedIn')) {
            return redirect()->to('/login')->with('error', 'Silakan login terlebih dahulu.');
        }

        // 🔥 Cek session timeout (30 menit)
        $lastActivity = session()->get('last_activity');
        $timeout = 30 * 60; // 30 menit

        if ($lastActivity && (time() - $lastActivity > $timeout)) {
            session()->destroy();
            return redirect()->to('/login')->with('error', 'Session habis. Silakan login ulang.');
        }

        // 🔥 Update last activity
        session()->set('last_activity', time());

        // 🔥 Cek role untuk route tertentu
        // getRoutePath() = path bersih relatif baseURL ('produk/tambah'), tidak
        // ikut terpengaruh subfolder / index.php seperti getPath(), jadi cocok
        // untuk match prefix di bawah ini.
        $uri = ltrim(service('uri')->getRoutePath(), '/');

        // Route yang hanya boleh diakses admin.
        // Master data Produk & Kategori: hanya admin. Prefix 'produk'/'kategori'
        // menutup seluruh CRUD + endpoint mutasi (simpan, update, hapus,
        // update-inline, get-produk-data, maintenance, import). Halaman kasir
        // tidak memakai URL ini (produk & kategori di-load lewat model di
        // Kasir::index), jadi flow kasir tidak terganggu. Endpoint transaksi di
        // /api/* sengaja tidak dibatasi karena itu jalur pemakaian, bukan
        // pengelolaan master.
        // 'cash/closing' = Closing Kas (rekonsiliasi kas seluruh sistem,
        // admin-only). Prefix sengaja terpisah dari 'cash' -- opname kasir
        // biasa di /cash tetap bisa diakses kasir seperti sebelumnya.
        $adminRoutes = ['laporan', 'user-management', 'auth/tambah-user', 'auth/simpan-user', 'auth/edit-user', 'auth/update-user', 'auth/hapus-user', 'jadwal', 'migrasi-manual', 'archive-transaksi', 'auto-selesai-transaksi', 'produk', 'kategori', 'cash/closing', 'balasan-template', 'log-kirim-gagal', 'log-audit-kas', 'log-closing-kas', 'tagihan/penagihan-merah'];

        if (session()->get('role') != 'admin') {
            foreach ($adminRoutes as $route) {
                if ($uri === $route || strpos($uri, $route . '/') === 0) {
                    return redirect()->to('/kasir')->with('error', 'Akses ditolak. Hanya untuk admin.');
                }
            }
        }
    }

    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // Do nothing
    }
}
