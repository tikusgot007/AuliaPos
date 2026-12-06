<?php
// app/Helpers/order_helper.php

if (!function_exists('format_no_order')) {
    /**
     * Mengubah no_order integer (naik terus) menjadi format blok huruf.
     * Setiap huruf mewakili blok 10.000 nomor; suffix adalah nomor dalam
     * blok (0..9999, 4 digit). Titik jangkar tetap $ambang (default 100000).
     *
     * Contoh dengan ambang=100000, siklus=10000:
     *   100000 dan di bawahnya -> ditampilkan apa adanya (tanpa huruf)
     *   100001 -> A0001
     *   100106 -> A0106
     *   109999 -> A9999
     *   110000 -> B0000
     *   110106 -> B0106
     *   119999 -> B9999
     *   120000 -> C0000
     *
     * @param int $no_order Nomor order asli dari database (integer, terus naik)
     * @param int $siklus Ukuran blok nomor per huruf (default 10000)
     * @param int $ambang Batas bawah; di bawah/sama dengan ini tidak dikonversi (default 100000)
     * @return string Format tampilan, misal "A0106"
     */
    function format_no_order(int $no_order, int $siklus = 10000, int $ambang = 100000): string
    {
        if ($no_order < 1) {
            return (string) $no_order; // jaga-jaga kalau ada nilai tidak wajar
        }

        // Transaksi lama (<= ambang) ditampilkan apa adanya, tanpa konversi huruf
        if ($no_order <= $ambang) {
            return (string) $no_order;
        }

        $offset = $no_order - $ambang; // 1, 2, 3, ... dihitung dari titik ambang

        $indexSiklus = intdiv($offset, $siklus); // 0, 1, 2, ... (A, B, C, ...)
        $suffix = $offset % $siklus;             // 0 .. siklus-1

        $huruf = angka_ke_huruf($indexSiklus);

        // Lebar suffix DIPISAH dari ukuran blok: blok 10000 butuh 4 digit,
        // bukan strlen("10000") = 5. Untuk blok 10000 -> strlen("9999") = 4.
        $panjangDigit = strlen((string) ($siklus - 1));

        return $huruf . str_pad((string) $suffix, $panjangDigit, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('angka_ke_huruf')) {
    /**
     * Konversi angka index (0-based) menjadi huruf ala penomoran kolom Excel.
     * 0 -> A, 1 -> B, ..., 25 -> Z, 26 -> AA, 27 -> AB, dst.
     *
     * @param int $num Index siklus, dimulai dari 0
     * @return string
     */
    function angka_ke_huruf(int $num): string
    {
        $num++; // konversi ke basis 1
        $huruf = '';
        while ($num > 0) {
            $num--;
            $huruf = chr(65 + ($num % 26)) . $huruf;
            $num = intdiv($num, 26);
        }
        return $huruf;
    }
}

if (!function_exists('status_pembayaran_badge_class')) {
    /**
     * Kelas warna Bootstrap untuk badge status_pembayaran.
     * Presentation-only -- business rule (total, dibayar) -> status ada
     * di App\Services\KalkulasiStatusPembayaran, bukan di sini.
     *
     * Status tak dikenal -> 'secondary' (persis perilaku existing di
     * transaksi/index.php, transaksi/detail.php, tagihan/index.php yang
     * memakai map + `?? 'secondary'`).
     */
    function status_pembayaran_badge_class(string $status): string
    {
        return [
            'belum_bayar' => 'danger',
            'dp'          => 'warning',
            'lunas'       => 'success',
        ][$status] ?? 'secondary';
    }
}

if (!function_exists('status_pembayaran_label')) {
    /**
     * Label tampilan status_pembayaran: underscore jadi spasi, huruf
     * besar (`strtoupper(str_replace('_', ' ', $status))`), KECUALI
     * 'belum_bayar' yang disingkat 'BM' atas permintaan. Escaping tetap
     * tanggung jawab view.
     */
    function status_pembayaran_label(string $status): string
    {
        if ($status === 'belum_bayar') {
            return 'BM';
        }

        return strtoupper(str_replace('_', ' ', $status));
    }
}

if (!function_exists('status_transaksi_badge_class')) {
    /**
     * Kelas warna Bootstrap untuk badge status transaksi
     * (proses/selesai/batal/mangkrak). Presentation-only.
     *
     * Daftar status domain yang valid tetap milik
     * App\Models\TransaksiModel::STATUS -- map di sini SENGAJA eksplisit
     * (bukan turunan constant itu) karena warna adalah metadata tampilan,
     * bukan bagian dari daftar status.
     *
     * Status tak dikenal -> 'secondary' (mengikuti perilaku existing di
     * transaksi/index.php; transaksi/detail.php sebelumnya memakai
     * 'success' sebagai fallback untuk status non-domain -- disatukan ke
     * 'secondary' sebagai keputusan presentation yang disengaja).
     */
    function status_transaksi_badge_class(string $status): string
    {
        return [
            'proses'   => 'warning',
            'selesai'  => 'primary',
            'batal'    => 'secondary',
            'mangkrak' => 'dark',
        ][$status] ?? 'secondary';
    }
}

if (!function_exists('status_transaksi_label')) {
    /**
     * Label tampilan status transaksi. Empat status domain memakai map
     * Title Case eksplisit (seperti di transaksi/index.php); status tak
     * dikenal jatuh ke `strtoupper(str_replace('_', ' ', $status))`.
     *
     * Catatan: transaksi/detail.php sebelumnya selalu `strtoupper($status)`
     * (mis. "PROSES"); setelah refactor ikut memakai bentuk Title Case
     * ("Proses") -- perubahan presentation yang disengaja demi konsistensi
     * dengan daftar transaksi. Escaping tetap tanggung jawab view.
     */
    function status_transaksi_label(string $status): string
    {
        return [
            'proses'   => 'Proses',
            'selesai'  => 'Selesai',
            'batal'    => 'Batal',
            'mangkrak' => 'Mangkrak',
        ][$status] ?? strtoupper(str_replace('_', ' ', $status));
    }
}

if (!function_exists('tanggal_singkat')) {
    /**
     * Tanggal singkat Indonesia untuk tampilan: "29 Sep 2026" (format
     * `d M Y` dengan nama bulan 3 huruf). Presentation-only, pure --
     * tidak menyentuh DB/session/request, tidak mengubah timezone
     * (memakai default `date()` yang sama dengan pemakaian inline
     * sebelumnya di transaksi/index.php & tagihan/index.php).
     *
     * Menerima datetime/date string (di-`strtotime()` seperti kode lama)
     * atau Unix timestamp integer (dipakai apa adanya).
     *
     * Nama bulan SELALU 3 huruf:
     *   Jan Feb Mar Apr Mei Jun Jul Agt Sep Okt Nov Des
     */
    function tanggal_singkat(string|int $tanggal): string
    {
        static $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agt', 'Sep', 'Okt', 'Nov', 'Des'];

        $ts = is_int($tanggal) ? $tanggal : (int) strtotime($tanggal);

        return date('d', $ts) . ' ' . $bulan[(int) date('n', $ts)] . ' ' . date('Y', $ts);
    }
}

if (!function_exists('parse_no_order')) {
    /**
     * Kebalikan dari format_no_order(): mengubah "B0106" kembali ke integer asli.
     * Berguna kalau suatu saat perlu pencarian transaksi berdasarkan format tampilan.
     * Berlaku untuk aturan blok 10.000 (suffix 0000-9999).
     *
     * Hanya menerima nomor yang memang bisa dihasilkan format_no_order():
     * suffix dalam blok harus 0..$siklus-1 (4 digit untuk blok 10000);
     * "A0000" ditolak karena memetakan ke angka polos $ambang (100000),
     * sedangkan "B0000", "C0000", dst valid. Bentuk pendek tanpa nol di depan
     * ("A1", "B1") tetap diterima. Huruf dibatasi 3 karakter dan angka polos
     * 9 digit supaya hasil tidak melewati batas integer (sebelumnya bisa
     * memicu TypeError / terpotong diam-diam).
     *
     * @param string $formatted Contoh: "B0106" atau angka polos "71103"
     * @param int $siklus Harus sama dengan yang dipakai saat format_no_order() (default 10000)
     * @param int $ambang Harus sama dengan yang dipakai saat format_no_order() (default 100000)
     * @return int|null null jika format tidak valid
     */
    function parse_no_order(string $formatted, int $siklus = 10000, int $ambang = 100000): ?int
    {
        $formatted = trim($formatted);

        if ($formatted === '') {
            return null;
        }

        // Kalau berupa angka polos saja (transaksi lama, tidak diformat), kembalikan langsung
        if (ctype_digit($formatted)) {
            return strlen($formatted) <= 9 ? (int) $formatted : null;
        }

        // Lebar suffix dipisah dari ukuran blok: blok 10000 -> 4 digit (0..9999).
        $maksDigit = strlen((string) ($siklus - 1));

        if (!preg_match('/^([A-Z]{1,3})(\d{1,' . $maksDigit . '})$/', strtoupper($formatted), $m)) {
            return null;
        }

        [$full, $hurufStr, $angkaStr] = $m;
        $suffix = (int) $angkaStr;

        if ($suffix < 0 || $suffix > $siklus - 1) {
            return null;
        }

        // Konversi huruf (basis 26) kembali ke index blok (0-based)
        $indexSiklus = 0;
        foreach (str_split($hurufStr) as $char) {
            $indexSiklus = $indexSiklus * 26 + (ord($char) - 64); // A=1, B=2, ...
        }
        $indexSiklus -= 1; // balik ke 0-based

        // A0000 bertabrakan dengan angka polos $ambang (100000); tolak.
        if ($indexSiklus === 0 && $suffix === 0) {
            return null;
        }

        return $ambang + ($indexSiklus * $siklus) + $suffix;
    }
}
