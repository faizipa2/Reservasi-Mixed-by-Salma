
CREATE TABLE KATEGORI_LAYANAN (
    id_kategori INT PRIMARY KEY,
    nama_kategori VARCHAR(100) UNIQUE NOT NULL
);

CREATE TABLE LAYANAN (
    id_layanan INT PRIMARY KEY,
    id_kategori INT NOT NULL,
    nama_layanan VARCHAR(100) NOT NULL,
    deskripsi TEXT NOT NULL,
    harga_acuan DECIMAL(12, 2) NOT NULL CHECK (harga_acuan >= 0),
    CONSTRAINT fk_layanan_kategori FOREIGN KEY (id_kategori) 
        REFERENCES KATEGORI_LAYANAN(id_kategori) ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE TABLE KLIEN (
    id_klien INT PRIMARY KEY,
    nama_klien VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE NOT NULL,
    nomor_telepon VARCHAR(20) NOT NULL,
    alamat TEXT NOT NULL
);

CREATE TABLE SMALL_ENTERPRISE (
    id_klien INT PRIMARY KEY,
    skala_bisnis VARCHAR(30) NOT NULL DEFAULT 'Small Enterprise',
    jumlah_karyawan INT NOT NULL CHECK (jumlah_karyawan > 0),
    CONSTRAINT fk_small_klien FOREIGN KEY (id_klien) 
        REFERENCES KLIEN(id_klien) ON DELETE CASCADE,
    CONSTRAINT chk_skala_small CHECK (skala_bisnis = 'Small Enterprise')
);

CREATE TABLE MEDIUM_ENTERPRISE (
    id_klien INT PRIMARY KEY,
    skala_bisnis VARCHAR(30) NOT NULL DEFAULT 'Medium Enterprise',
    nomor_npwp VARCHAR(25) UNIQUE NOT NULL,
    CONSTRAINT fk_medium_klien FOREIGN KEY (id_klien) 
        REFERENCES KLIEN(id_klien) ON DELETE CASCADE,
    CONSTRAINT chk_skala_medium CHECK (skala_bisnis = 'Medium Enterprise')
);

CREATE TABLE LARGE_ENTERPRISE (
    id_klien INT PRIMARY KEY,
    skala_bisnis VARCHAR(30) NOT NULL DEFAULT 'Large Enterprise',
    nama_holding VARCHAR(100) NOT NULL,
    kontak_legal VARCHAR(100) NOT NULL,
    CONSTRAINT fk_large_klien FOREIGN KEY (id_klien) 
        REFERENCES KLIEN(id_klien) ON DELETE CASCADE,
    CONSTRAINT chk_skala_large CHECK (skala_bisnis = 'Large Enterprise')
);

CREATE TABLE RESERVASI (
    id_reservasi INT PRIMARY KEY,
    id_klien INT NOT NULL,
    tanggal_reservasi TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status_saat_ini VARCHAR(30) NOT NULL DEFAULT 'Pending',
    CONSTRAINT fk_reservasi_klien FOREIGN KEY (id_klien) 
        REFERENCES KLIEN(id_klien) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT chk_status_reservasi CHECK (
        status_saat_ini IN ('Draft', 'Pending', 'Approved', 'In Progress', 'Completed', 'Cancelled')
    )
);

CREATE TABLE DETAIL_RESERVASI (
    id_reservasi INT NOT NULL,
    no_item INT NOT NULL,
    id_layanan INT NOT NULL,
    harga_sepakat DECIMAL(12, 2) NOT NULL CHECK (harga_sepakat >= 0),
    brief_kebutuhan TEXT NOT NULL,
    PRIMARY KEY (id_reservasi, no_item),
    CONSTRAINT fk_detail_reservasi FOREIGN KEY (id_reservasi) 
        REFERENCES RESERVASI(id_reservasi) ON DELETE CASCADE,
    CONSTRAINT fk_detail_layanan FOREIGN KEY (id_layanan) 
        REFERENCES LAYANAN(id_layanan) ON UPDATE CASCADE ON DELETE RESTRICT
);

CREATE TABLE NOTA_PEMBAYARAN (
    id_reservasi INT NOT NULL,
    no_nota INT NOT NULL,
    tanggal_bayar TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    jumlah_dibayar DECIMAL(12, 2) NOT NULL CHECK (jumlah_dibayar > 0),
    bukti_transfer VARCHAR(255) NOT NULL,
    PRIMARY KEY (id_reservasi, no_nota),
    CONSTRAINT fk_nota_reservasi FOREIGN KEY (id_reservasi) 
        REFERENCES RESERVASI(id_reservasi) ON DELETE CASCADE
);

CREATE TABLE LOG_STATUS_RESERVASI (
    id_reservasi INT NOT NULL,
    id_log INT NOT NULL,
    status_perubahan VARCHAR(30) NOT NULL,
    diubah_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    diubah_oleh VARCHAR(100) NOT NULL,
    catatan_perubahan TEXT,
    PRIMARY KEY (id_reservasi, id_log),
    CONSTRAINT fk_log_reservasi FOREIGN KEY (id_reservasi) 
        REFERENCES RESERVASI(id_reservasi) ON DELETE CASCADE,
    CONSTRAINT chk_log_status CHECK (
        status_perubahan IN ('Draft', 'Pending', 'Approved', 'In Progress', 'Completed', 'Cancelled')
    )
);


INSERT INTO KATEGORI_LAYANAN VALUES
(1, 'Brand Strategy / Graphic Standard Manual (GSM)'),
(2, 'Campaign Big Idea'),
(3, 'Production');

INSERT INTO LAYANAN VALUES
(101, 1, 'Logo Design & Visual Identity', 'Pembuatan logo utama, variasi logo (logomark/logotype), palet warna, dan tipografi dasar.', 3500000.00),
(102, 1, 'Complete Graphic Standard Manual (GSM)', 'Buku panduan identitas merek komprehensif mencakup filosofi logo, aturan grid, dan aplikasi stationery.', 7500000.00),
(103, 1, 'Brand Re-positioning & Naming', 'Riset kompetitor, perumusan brand voice, tagline, serta strategi identitas visual untuk rebranding.', 5000000.00),
(201, 2, 'Social Media Monthly Pack (12 Feeds)', 'Desain 12 konten feed Instagram/LinkedIn beserta adaptasi story sesuai panduan visual merek klien.', 2400000.00),
(202, 2, 'Key Visual Development', 'Perancangan konsep visual utama (key visual) untuk kampanye brand atau peluncuran produk.', 2800000.00),
(203, 2, 'Photography Concept', 'Penyusunan creative direction, moodboard, referensi pencahayaan, dan shot list pemotretan kampanye.', 3200000.00),
(204, 2, 'Motion Graphic Concept', 'Perancangan storyboard, styleframe, dan arahan animasi visual untuk konten video kampanye digital.', 3800000.00),
(301, 3, 'Photography', 'Eksekusi sesi pemotretan produk, lookbook, atau profil komersial beserta proses retouching dasar.', 4500000.00),
(302, 3, 'Videography', 'Produksi pengambilan gambar video kampanye atau company profile lengkap dengan editing dan color grading.', 6500000.00),
(303, 3, 'Motion Graphic', 'Eksekusi animasi grafis 2D/3D, kinetic typography, dan efek visual bergerak berdasarkan storyboard.', 4800000.00),
(304, 3, 'Digital Imaging', 'Manipulasi foto tingkat lanjut (photo compositing), penggabungan elemen 3D/CGI, dan high-end retouching.', 4000000.00);

INSERT INTO KLIEN VALUES
(1, 'Kopi Senja Nusantara', 'halo@kopisenja.id', '081234567801', 'Jl. Pajajaran No. 12, Bogor'),
(2, 'Rasa Lokal Bakery', 'order@rasalokal.com', '081234567802', 'Jl. Margonda Raya No. 45, Depok'),
(3, 'Studio Keramik Bumi', 'info@keramikbumi.id', '081234567803', 'Jl. Dago Asri No. 8, Bandung'),
(4, 'Atelier Tenun Timur', 'contact@tenuntimur.id', '081234567804', 'Jl. Kemang Selatan No. 19, Jakarta Selatan'),
(5, 'Svara Audio Labs', 'hello@svaraaudio.id', '081234567805', 'Jl. Kaliurang Km 5, Yogyakarta'),
(6, 'CV Maju Logistik Trans', 'corp@majulogistik.co.id', '0215550106', 'Jl. Gatot Subroto Kav. 22, Jakarta'),
(7, 'PT Segar Agro Mandiri', 'admin@segaragro.co.id', '02518320107', 'Jl. Sholeh Iskandar No. 88, Bogor'),
(8, 'PT Lumina Skin Indonesia', 'brand@luminaskin.id', '0215550108', 'Jl. Sudirman No. 50, Jakarta'),
(9, 'CV Kreasi Pangan Sehat', 'marketing@kreasipangan.id', '0227500109', 'Jl. Soekarno Hatta No. 112, Bandung'),
(10, 'PT Artha Tekno Solusi', 'pr@arthatekno.co.id', '0315000110', 'Jl. Basuki Rahmat No. 34, Surabaya'),
(11, 'PT Nusantara Energi Tbk', 'corporate@nusantaraenergi.co.id', '0212900111', 'Menara Sudirman Lt. 25, Jakarta'),
(12, 'PT Mega Bank Nasional Tbk', 'brandcomm@megabank.co.id', '0212900112', 'Jl. MH Thamrin No. 1, Jakarta'),
(13, 'PT Samudera Raya Group', 'legal.pr@samuderagroup.co.id', '0212900113', 'Jl. Yos Sudarso No. 77, Jakarta Utara'),
(14, 'PT Astra Retailindo Tbk', 'marcomm@astraretail.co.id', '0212900114', 'CBD BSD City Lot 10, Tangerang'),
(15, 'PT Garuda Infrastruktur Tbk', 'humas@garudainfra.co.id', '0212900115', 'Jl. HR Rasuna Said Kav. 5, Jakarta');


INSERT INTO SMALL_ENTERPRISE VALUES
(1, 'Small Enterprise', 8),
(2, 'Small Enterprise', 12),
(3, 'Small Enterprise', 5),
(4, 'Small Enterprise', 15),
(5, 'Small Enterprise', 9);

INSERT INTO MEDIUM_ENTERPRISE VALUES
(6, 'Medium Enterprise', '01.234.567.8-401.000'),
(7, 'Medium Enterprise', '02.345.678.9-402.000'),
(8, 'Medium Enterprise', '03.456.789.0-403.000'),
(9, 'Medium Enterprise', '04.567.890.1-404.000'),
(10, 'Medium Enterprise', '05.678.901.2-405.000');

INSERT INTO LARGE_ENTERPRISE VALUES
(11, 'Large Enterprise', 'Nusantara Holding Corp', 'Rina Wijaya, S.H. (Head of Legal)'),
(12, 'Large Enterprise', 'Mega Finansial Group', 'Budi Santoso, S.H., M.H.'),
(13, 'Large Enterprise', 'Samudera Maritim Holding', 'Dian Permata, S.H.'),
(14, 'Large Enterprise', 'Astra Niaga Nusantara', 'Hendra Kusuma, S.H.'),
(15, 'Large Enterprise', 'Garuda Karya Holding', 'Siti Rahmawati, S.H.');

INSERT INTO RESERVASI VALUES
(1, 1, '2026-11-01 09:00:00', 'Completed'),
(2, 6, '2026-11-04 11:10:00', 'In Progress'),
(3, 8, '2026-11-10 15:00:00', 'In Progress'),
(4, 11, '2026-11-12 10:30:00', 'Approved');

INSERT INTO DETAIL_RESERVASI VALUES
(1, 1, 101, 3500000.00, 'Redesign logo kedai kopi lokal nuansa minimalis hangat dengan palet warna earth-tone.'),
(1, 2, 201, 2400000.00, 'Desain 12 feed Instagram untuk pengenalan identitas logo baru dan promo grand re-opening.'),
(2, 1, 102, 7500000.00, 'Penyusunan buku pedoman identitas merek lengkap untuk rebranding perusahaan logistik nasional.'),
(2, 2, 301, 4500000.00, 'Pemotretan armada operasional, gudang, dan profil direksi untuk aset resmi GSM.'),
(3, 1, 301, 4500000.00, 'Foto katalog studio 25 SKU produk skincare baru dengan konsep pencahayaan clean & glossy.'),
(4, 1, 202, 2800000.00, 'Perancangan Key Visual kampanye energi hijau tahunan untuk billboard dan media digital.'),
(4, 2, 304, 4000000.00, 'Digital imaging penggabungan foto turbin angin dan lanskap kota futuristik.');

INSERT INTO NOTA_PEMBAYARAN VALUES
(1, 1, '2026-11-02 10:15:00', 2950000.00, 'https://storage.salmadesign.id/receipts/RSV01_DP50.jpg'),
(1, 2, '2026-11-15 14:30:00', 2950000.00, 'https://storage.salmadesign.id/receipts/RSV01_LUNAS.jpg'),
(2, 1, '2026-11-05 09:45:00', 6000000.00, 'https://storage.salmadesign.id/receipts/RSV02_DP50.pdf'),
(3, 1, '2026-11-10 16:20:00', 4500000.00, 'https://storage.salmadesign.id/receipts/RSV03_FULL.jpg');

INSERT INTO LOG_STATUS_RESERVASI VALUES
(1, 1, 'Pending', '2026-11-01 09:00:00', 'Client (Klien #1)', 'Pengajuan reservasi baru beserta 2 item brief dikirimkan.'),
(1, 2, 'Approved', '2026-11-01 14:20:00', 'Project Manager', 'Brief diverifikasi lengkap, menanti pembayaran DP 50%.'),
(1, 3, 'In Progress', '2026-11-02 10:30:00', 'Project Manager', 'Bukti transfer DP 50% valid; proyek mulai dikerjakan tim desain.'),
(1, 4, 'Completed', '2026-11-15 16:00:00', 'Creative Director', 'Seluruh final artwork disetujui klien dan pelunasan 50% diterima.'),
(2, 1, 'Pending', '2026-11-04 11:10:00', 'Client (Klien #6)', 'Pengajuan proyek Complete GSM & sesi pemotretan korporat.'),
(2, 2, 'Approved', '2026-11-04 15:45:00', 'Project Manager', 'Estimasi jadwal disetujui, menunggu konfirmasi DP.'),
(2, 3, 'In Progress', '2026-11-05 10:00:00', 'Project Manager', 'DP Rp 6.000.000 terverifikasi; tahap riset GSM dan pra-produksi foto dimulai.'),
(3, 1, 'Pending', '2026-11-10 15:00:00', 'Client (Klien #8)', 'Pengajuan reservasi sesi foto katalog produk skincare.'),
(3, 2, 'In Progress', '2026-11-10 16:35:00', 'Project Manager', 'Pembayaran lunas di awal terverifikasi; langsung dijadwalkan masuk studio.'),
(4, 1, 'Pending', '2026-11-12 10:30:00', 'Client (Klien #11)', 'Pengajuan kampanye Key Visual & Digital Imaging.'),
(4, 2, 'Approved', '2026-11-12 16:00:00', 'Project Manager', 'Kontrak legal dan brief disetujui; masuk antrean produksi.');