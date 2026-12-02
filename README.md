# Mixed by Salma — Sistem Reservasi Layanan Desain & Brand Strategy

Aplikasi web sistem reservasi dan manajemen proyek kreatif untuk **Mixed by Salma Studio**. Dibangun menggunakan **PHP 8.2** dan **PostgreSQL** untuk mengelola katalog layanan kreatif, registrasi profil bisnis klien berdasarkan skala usaha, pengajuan reservasi multi-layanan beserta *brief* kebutuhan, pencatatan pembayaran dan unggah bukti transfer, hingga pemantauan proyek oleh admin.

---

## Fitur Utama

### Portal Klien
- **Katalog Layanan Kreatif (`index.php`)**: Menampilkan kategori dan layanan (*Brand Strategy / GSM*, *Campaign Big Idea*, dan *Production*) langsung dari PostgreSQL, lengkap dengan filter kategori dan modal detail layanan.
- **Registrasi Bisnis Superclass–Subclass (`register.php`)**: Pendaftaran klien baru menggunakan model pewarisan tabel `KLIEN` ke salah satu subkelas sesuai skala bisnis:
  - **Small Enterprise** (`jumlah_karyawan`)
  - **Medium Enterprise** (`nomor_npwp`)
  - **Large Enterprise** (`nama_holding` & `kontak_legal`)
- **Autentikasi Klien (`login.php`, `logout.php`)**: Masuk menggunakan kombinasi **email** dan **nomor telepon** yang terdaftar.
- **Pengajuan Reservasi Multi-Layanan (`reservasi.php`)**:
  - Pemilihan banyak layanan dalam satu reservasi menggunakan **Alpine.js** beserta pengisian *brief* kebutuhan per item.
  - Validasi kuota otomatis: setiap klien maksimal memiliki **kurang dari 3 reservasi aktif** (`Pending` atau `In Progress`).
  - Transaksi database otomatis mencatat `RESERVASI`, `DETAIL_RESERVASI`, dan log awal pada `LOG_STATUS_RESERVASI`.
- **Riwayat & Status Reservasi (`draft.php`)**: Menampilkan seluruh reservasi milik klien yang sedang login beserta ringkasan layanan, total tagihan, total dibayar, dan status terkini.
- **Pembayaran & Unggah Bukti Transfer (`pembayaran.php`)**:
  - Hanya dapat diakses oleh klien pemilik reservasi.
  - Mendukung unggah file `JPG`, `JPEG`, `PNG`, `WEBP`, atau `PDF` (maks. 5 MB) yang disimpan di `uploads/receipts/`.
  - Dilengkapi validasi tipe MIME (`finfo`), token unggah sekali pakai (pola *Post/Redirect/Get*), serta validasi agar nominal tidak melebihi sisa tagihan.

### Portal Admin
- **Login Admin (`admin_login.php`, `admin_logout.php`)**: Autentikasi terpisah menggunakan verifikasi hash password (`password_verify`).
- **Dashboard Proyek (`admin.php`)**: Menampilkan KPI ringkasan proyek dan daftar reservasi dari PostgreSQL *view* `vw_ringkasan_proyek`.
- **Detail & Audit Status Proyek (`detail_reservasi.php`)**: Melihat informasi lengkap klien (termasuk detail skala usaha), item layanan & *brief*, riwayat nota pembayaran beserta pratinjau bukti transfer, menghapus reservasi, serta memperbarui status proyek (`Draft`, `Pending`, `Approved`, `In Progress`, `Completed`, `Cancelled`) yang otomatis tercatat ke `LOG_STATUS_RESERVASI`.

---

## Tech Stack

- **Backend**: PHP 8.2 (PDO dengan ekstensi `pdo_pgsql` & `pgsql`)
- **Database**: PostgreSQL
- **Frontend**: HTML5, Tailwind CSS (CDN), Alpine.js 3 (CDN), Lucide Icons (CDN), Google Fonts (`Plus Jakarta Sans`)
- **Web Server / Container**: Apache HTTP Server (`php:8.2-apache` pada `Dockerfile` atau XAMPP)

---

## Struktur Direktori

```text
sistem_reservasi_design/
├── config/
│   ├── auth.php              # Manajemen session klien/admin & kredensial admin
│   └── db.php                # Konfigurasi koneksi PDO PostgreSQL
├── uploads/
│   └── receipts/             # Direktori penyimpanan file bukti transfer
├── admin.php                 # Dashboard ringkasan proyek admin
├── admin_login.php           # Halaman login admin
├── admin_logout.php          # Logout session admin
├── createdata.sql            # Skema tabel PostgreSQL & data awal (seed)
├── detail_reservasi.php      # Detail reservasi & update status log (Admin)
├── Dockerfile                # Image Docker PHP 8.2 + Apache + pdo_pgsql
├── draft.php                 # Daftar reservasi & tagihan klien
├── index.php                 # Landing page & katalog layanan kreatif
├── login.php                 # Halaman login klien
├── logout.php                # Logout session klien
├── pembayaran.php            # Detail tagihan & upload bukti transfer klien
├── README.md                 # Dokumentasi proyek
├── register.php              # Registrasi klien baru (Small/Medium/Large)
└── reservasi.php             # Form pengajuan reservasi multi-layanan
```

---

## Skema Database

File [`createdata.sql`](createdata.sql) menyediakan 10 tabel utama beserta data contoh (*seed data*):
- `KATEGORI_LAYANAN` & `LAYANAN`
- `KLIEN`, `SMALL_ENTERPRISE`, `MEDIUM_ENTERPRISE`, `LARGE_ENTERPRISE`
- `RESERVASI`, `DETAIL_RESERVASI`, `NOTA_PEMBAYARAN`, `LOG_STATUS_RESERVASI`

### Catatan View Dashboard (`vw_ringkasan_proyek`)

Halaman `admin.php` membaca ringkasan proyek dari PostgreSQL *view* bernama `vw_ringkasan_proyek`. Karena *view* tersebut belum tercantum di `createdata.sql`, jalankan query berikut di PostgreSQL setelah mengimpor `createdata.sql`:

```sql
CREATE OR REPLACE VIEW vw_ringkasan_proyek AS
SELECT
    r.id_reservasi,
    k.nama_klien,
    COALESCE(se.skala_bisnis, me.skala_bisnis, le.skala_bisnis, 'Umum') AS skala_klien,
    r.tanggal_reservasi,
    r.status_saat_ini,
    COALESCE(dr.daftar_layanan_dipesan, '-') AS daftar_layanan_dipesan,
    COALESCE(dr.total_tagihan, 0)::DECIMAL(12, 2) AS total_tagihan,
    COALESCE(np.total_dibayar, 0)::DECIMAL(12, 2) AS total_dibayar,
    GREATEST(COALESCE(dr.total_tagihan, 0) - COALESCE(np.total_dibayar, 0), 0)::DECIMAL(12, 2) AS sisa_tagihan
FROM RESERVASI r
INNER JOIN KLIEN k ON r.id_klien = k.id_klien
LEFT JOIN SMALL_ENTERPRISE se ON k.id_klien = se.id_klien
LEFT JOIN MEDIUM_ENTERPRISE me ON k.id_klien = me.id_klien
LEFT JOIN LARGE_ENTERPRISE le ON k.id_klien = le.id_klien
LEFT JOIN (
    SELECT
        d.id_reservasi,
        STRING_AGG(l.nama_layanan, ', ' ORDER BY d.no_item) AS daftar_layanan_dipesan,
        SUM(d.harga_sepakat) AS total_tagihan
    FROM DETAIL_RESERVASI d
    INNER JOIN LAYANAN l ON d.id_layanan = l.id_layanan
    GROUP BY d.id_reservasi
) dr ON r.id_reservasi = dr.id_reservasi
LEFT JOIN (
    SELECT
        id_reservasi,
        SUM(jumlah_dibayar) AS total_dibayar
    FROM NOTA_PEMBAYARAN
    GROUP BY id_reservasi
) np ON r.id_reservasi = np.id_reservasi;
```

---

## Cara Menjalankan

### Prasyarat
- **PostgreSQL** aktif
- **PHP 8.2+** dengan ekstensi `pdo_pgsql` dan `pgsql` aktif (atau menggunakan **Docker**)
  
### 1. Clone Repositori & Setup Database
```bash
git clone https://github.com/faizipa2/Reservasi-Mixed-by-Salma.git
cd sistem_reservasi_design
```

Buat database PostgreSQL (default: `sistemreservasidesign`), lalu impor `createdata.sql` dan jalankan query `CREATE OR REPLACE VIEW vw_ringkasan_proyek` di atas:
```bash
psql -U postgres -c "CREATE DATABASE sistemreservasidesign;"
psql -U postgres -d sistemreservasidesign -f createdata.sql
```

### 2. Konfigurasi Koneksi Database
Secara default, [`config/db.php`](config/db.php) membaca *environment variables* berikut (atau memakai nilai bawaan jika tidak disetel):

| Variable | Default | Keterangan |
| :--- | :--- | :--- |
| `DB_HOST` | `localhost` | Host PostgreSQL (`sslmode=require` otomatis aktif jika bukan `localhost`) |
| `DB_PORT` | `5432` | Port PostgreSQL |
| `DB_NAME` | `sistemreservasidesign` | Nama database |
| `DB_USER` | `postgres` | Username database |
| `DB_PASSWORD` | `12345678` | Password database |

Pastikan juga direktori `uploads/receipts/` memiliki izin tulis (*writable*) oleh web server.

### 3A. Menjalankan Secara Lokal (XAMPP / PHP Built-in Server)
Pastikan ekstensi `pdo_pgsql` dan `pgsql` aktif pada `php.ini`, lalu jalankan:
```bash
php -S localhost:8000
```
Atau letakkan proyek di `htdocs` XAMPP dan akses melalui `http://localhost/sistem_reservasi_design`.

### 3B. Menjalankan dengan Docker
```bash
docker build -t sistem-reservasi-design .
docker run -d -p 8080:80 \
  -e DB_HOST=host.docker.internal \
  -e DB_PORT=5432 \
  -e DB_NAME=sistemreservasidesign \
  -e DB_USER=postgres \
  -e DB_PASSWORD=12345678 \
  --name reservasi-app \
  sistem-reservasi-design
```
Akses aplikasi di `http://localhost:8080`.

---

## Akun Pengujian (Default)

### Klien (dari *seed data* `createdata.sql`)
Masuk melalui `login.php` menggunakan salah satu data klien berikut:
- **Email**: `halo@kopisenja.id` | **No. Telepon**: `081234567801` (*Small Enterprise*)
- **Email**: `corp@majulogistik.co.id` | **No. Telepon**: `0215550106` (*Medium Enterprise*)
- **Email**: `corporate@nusantaraenergi.co.id` | **No. Telepon**: `0212900111` (*Large Enterprise*)

### Admin (`admin_login.php`)
- **Username**: `admin`
- **Password**: `salma2026`

> **Catatan Keamanan**: Sebelum digunakan di lingkungan produksi, ubah `ADMIN_USERNAME` dan `ADMIN_PASSWORD_HASH` pada [`config/auth.php`](config/auth.php) serta sesuaikan kredensial database melalui *environment variables*.
