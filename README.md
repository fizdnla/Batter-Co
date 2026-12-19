# Batter & Co.

Sistem informasi toko roti dan kue berbasis web untuk mengelola penjualan online, penjualan POS kasir, pembayaran Midtrans, stok produk, wishlist, ulasan, serta laporan penjualan.

## Teknologi

- PHP Native
- MySQL/MariaDB
- HTML, CSS, dan JavaScript
- PDO
- Midtrans Snap
- Apache/XAMPP

## Fitur

### Pelanggan
- Registrasi dan login
- Melihat katalog dan kategori produk
- Galeri slider untuk produk Pre-Order hingga 5 gambar
- Keranjang belanja
- Wishlist
- Pesanan diantar atau diambil
- Pembayaran Midtrans
- Melihat status pesanan
- Memberikan ulasan pesanan
- Mengelola profil

### Admin
- Dashboard
- Manajemen produk
- Manajemen kategori
- Manajemen akun pengguna
- Manajemen stok dan riwayat mutasi
- Rekonsiliasi pembayaran Midtrans
- Laporan dan ekspor penjualan
- Riwayat shift kasir
- Cetak ulang struk

### Karyawan/Kasir
- Login kasir
- Membuka dan menutup shift
- Transaksi POS offline
- Melihat pesanan online
- Memproses dan memperbarui pesanan
- Pembatalan pesanan dengan alasan
- Transaksi tunai atau QRIS

## Persyaratan

- XAMPP atau Apache
- PHP 8.0 atau lebih baru
- MySQL/MariaDB
- Ekstensi PHP PDO MySQL
- Akun Midtrans Sandbox untuk pembayaran online

## Instalasi

1. Letakkan project di direktori XAMPP:

   ```text
   C:\xampp\htdocs\Batter-Co
   ```

2. Aktifkan Apache dan MySQL melalui XAMPP.

3. Buat database:

   ```sql
   CREATE DATABASE batterenko CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

4. Import file SQL:

   ```text
   database/batterenko.sql
   ```

   Melalui phpMyAdmin, pilih database `batterenko`, buka tab Import, lalu pilih file tersebut.

5. Jalankan migrasi:

   ```bash
   cd C:\xampp\htdocs\Batter-Co
   php database/migrate.php
   ```

6. Jalankan data awal:

   ```bash
   php database/seed.php
   ```

7. Buka aplikasi:

   ```text
   http://localhost/Batter-Co/
   ```

## Akun Contoh

Password untuk seluruh akun contoh adalah `password123`.

| Peran | Email | Password |
|---|---|---|
| Admin | admin@batterenko.com | password123 |
| Kasir | kasir@batterenko.com | password123 |
| Pelanggan | budi@gmail.com | password123 |

Ganti dan hapus akun contoh sebelum aplikasi digunakan secara produksi.

## Konfigurasi Midtrans

Tambahkan variabel berikut ke konfigurasi Apache, misalnya `httpd-vhosts.conf` atau `httpd.conf`:

```apache
SetEnv MIDTRANS_SERVER_KEY "Server Key Sandbox"
SetEnv MIDTRANS_SIGNATURE_KEY "Signature Key"
SetEnv MIDTRANS_IS_PRODUCTION "false"
SetEnv APP_BASE_URL "http://localhost/Batter-Co"
```

Restart Apache setelah mengubah konfigurasi.

Untuk produksi atau pengujian webhook dari jaringan luar, daftarkan URL berikut di dashboard Midtrans:

```text
https://<domain>/api/pesanan/midtrans_notification.php
```

Midtrans tidak dapat mengirim webhook langsung ke `localhost`. Gunakan tunnel HTTPS yang terpercaya saat pengembangan lokal.

## Alur Pesanan

Alur pesanan online:

```text
Menunggu Pembayaran -> Diproses -> Dikirim -> Selesai
```

Pesanan yang belum dibayar atau sedang diproses dapat dibatalkan oleh pelanggan atau staf dengan alasan pembatalan.

## Alur Shift Kasir

1. Kasir login.
2. Kasir membuka shift dan memasukkan modal awal.
3. Kasir membuat transaksi POS.
4. Sistem mencatat jenis pembayaran, total, dan shift.
5. Kasir menutup shift.
6. Kasir memasukkan kas fisik.
7. Sistem menghitung selisih kas berdasarkan modal dan pembayaran tunai.

Transaksi POS hanya dapat dibuat saat shift kasir berstatus berjalan.

## Struktur Proyek

```text
api/                Endpoint PHP/API
config/             Konfigurasi database
database/           SQL, migrasi, dan seeder
helpers/            Middleware dan helper Midtrans
public/             Halaman HTML, CSS, dan JavaScript
public/admin/       Halaman dashboard dan administrasi
public/pos/         Halaman kasir dan pesanan POS
.htaccess           Konfigurasi Apache
index.php           Pengalihan ke halaman utama
```

## Keamanan

- Jangan commit Server Key atau Signature Key ke Git.
- Gunakan akun database dengan hak akses terbatas pada produksi.
- Ganti password akun bawaan.
- Aktifkan HTTPS pada lingkungan produksi.
- Pastikan validasi webhook Midtrans menggunakan signature key yang sesuai.

## Catatan Pengembangan

Konfigurasi database utama berada di:

```text
config/database.php
```

Secara default, aplikasi menggunakan:

- Host: `127.0.0.1`
- Database: `batterenko`
- User: `root`
- Password: kosong
