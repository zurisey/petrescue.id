# PetRescue.id: Sistem Informasi Donasi dan Adopsi Hewan Terlantar

## Abstrak
PetRescue.id merupakan aplikasi web berbasis PHP dan MySQL yang dirancang untuk memfasilitasi proses adopsi hewan terlantar serta penghimpunan dana donasi melalui mitra penampungan hewan (*shelter*) yang telah terverifikasi. Sistem ini dikembangkan sebagai implementasi Proyek Akhir Sistem Basis Data dengan menerapkan arsitektur *Front Controller*, pola desain *Post-Redirect-Get* (PRG), pengendalian akses berbasis peran (*Role-Based Access Control*), serta integrasi skema basis data relasional yang dinormalisasi ke dalam tujuh entitas utama.

---

## Arsitektur dan Teknologi Sistem
Sistem dibangun menggunakan tumpukan teknologi pengembangan web standar dengan spesifikasi sebagai berikut:
* **Bahasa Pemrograman Sisi Peladen (*Server-Side*):** PHP 8.x dengan antarmuka *PHP Data Objects* (PDO) untuk eksekusi kueri terparameterisasi (*prepared statements*).
* **Sistem Manajemen Basis Data (DBMS):** MySQL / MariaDB dengan pengkodean karakter `utf8mb4`.
* **Antarmuka Pengguna (*Frontend*):** HTML5, CSS kustom, Tailwind CSS (melalui CDN), ikon vektor Lucide Icons, serta pustaka Chart.js untuk visualisasi data transaksi donasi pada panel administrator.
* **Keamanan Aplikasi:** Perlindungan terhadap *Cross-Site Request Forgery* (CSRF) menggunakan token sesi kriptografis, sanitasi keluaran HTML untuk mencegah *Cross-Site Scripting* (XSS), *hashing* kata sandi menggunakan algoritma standar PHP (`password_hash`), serta validasi tipe MIME dan ukuran berkas unggahan.

---

## Struktur Direktori dan Berkas Proyek
Berdasarkan kode sumber yang dianalisis, hierarki direktori dan fungsi masing-masing berkas dalam proyek ini terorganisasi sebagai berikut:

```text
petrescue/
├── assets/
│   ├── css/
│   │   └── style.css               # Lembar gaya (stylesheet) komponen kustom aplikasi
│   └── js/
│       ├── app.js                  # Skrip interaksi sisi klien (inisialisasi ikon, konfirmasi aksi)
│       └── tailwind.config.js      # Konfigurasi tema dan palet warna kustom Tailwind CSS
├── uploads/                        # Direktori penyimpanan berkas unggahan (foto hewan, dokumen legalitas, berkas pengadopsi)
├── views/
│   ├── pages/
│   │   ├── admin.php               # Antarmuka panel administrator (metrik statistik, grafik donasi, verifikasi, moderasi)
│   │   ├── adopsi.php              # Antarmuka detail informasi hewan, galeri foto, dan formulir pengajuan adopsi
│   │   ├── auth.php                # Antarmuka autentikasi pengguna (halaman masuk dan pendaftaran akun)
│   │   ├── donasi.php              # Antarmuka alur donasi tiga tahap (pemilihan nominal, simulasi pembayaran, konfirmasi)
│   │   ├── home.php                # Antarmuka halaman beranda (halaman arahan tamu dan ringkasan mendesak pengguna)
│   │   ├── katalog.php             # Antarmuka pencarian dan daftar kampanye donasi serta hewan siap adopsi
│   │   ├── profil.php              # Antarmuka manajemen profil pengguna dan pengajuan mitra shelter
│   │   ├── riwayat.php             # Antarmuka rekam jejak transaksi donasi dan status pengajuan adopsi
│   │   └── shelter.php             # Antarmuka panel mitra shelter (manajemen hewan, kampanye, dan seleksi pengadopsi)
│   ├── footer.php                  # Komponen tata letak bawah, navigasi bilah bawah pengguna, dan pemuatan skrip
│   └── header.php                  # Komponen tata letak atas, metadata HTML, bilah navigasi, dan notifikasi kilat (flash)
├── index.php                       # Front Controller utama (instalasi basis data, helper, pemrosesan POST, dan routing)
├── LICENSE                         # Berkas lisensi perangkat lunak
└── README.md                       # Dokumentasi teknis proyek