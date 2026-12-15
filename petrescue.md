# Project Files

The following is a list of all project files and their complete contents that are currently visible and accessible to you.

File: README.md:
```

```

File: index.php:
```
<?php
/**
 * Front Controller Utama - PetRescue.id
 * Bertugas menangani:
 * 1. Koneksi database & auto-installer skema 7 tabel (petrescue_v3)
 * 2. Fungsi helper, keamanan CSRF, upload berkas, dan sesi pengguna
 * 3. Pemrosesan seluruh aksi formulir (POST -> Redirect -> Get)
 * 4. Routing halaman & pemanggilan template HTML di folder views/
 */
session_start();

/* ===== 1. DATABASE & AUTO-INSTALLER ===== */
try {
  // Membuka koneksi PDO ke server MySQL XAMPP
  $pdo = new PDO(
    'mysql:host=sql210.infinityfree.com;dbname=if0_43564578_petrescue;charset=utf8mb4',
      'if0_43564578',
      'petrescue10',
    [
      PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]
  );

  // // Membuat database otomatis jika belum tersedia
  // // NOTE: Sudah diatur di hosting, jadi baris ini dikomentari agar tidak menimbulkan error
  // $pdo->exec("CREATE DATABASE IF NOT EXISTS petrescue_v3 CHARACTER SET utf8mb4");
  // $pdo->exec("USE petrescue_v3");

  // Membuat 7 tabel relasional sesuai ERD & menghapus tabel lama pet_digital jika ada
  $skemaTabel = [
    "CREATE TABLE IF NOT EXISTS users(
      user_id INT AUTO_INCREMENT PRIMARY KEY,
      nama_lengkap VARCHAR(100),
      email VARCHAR(100) UNIQUE,
      password VARCHAR(255),
      no_hp VARCHAR(20),
      role ENUM('user','shelter','admin') DEFAULT 'user',
      created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    )",
    "CREATE TABLE IF NOT EXISTS shelters(
      shelter_id INT AUTO_INCREMENT PRIMARY KEY,
      user_id INT UNIQUE,
      nama_shelter VARCHAR(100),
      alamat TEXT,
      dokumen_bukti VARCHAR(255),
      status_verifikasi ENUM('pending','approved','rejected') DEFAULT 'pending',
      alasan_tolak VARCHAR(255),
      FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS hewan(
      hewan_id INT AUTO_INCREMENT PRIMARY KEY,
      shelter_id INT,
      user_id INT NULL,
      nama_hewan VARCHAR(100),
      spesies_ras VARCHAR(100),
      deskripsi_kondisi TEXT,
      status_tayang ENUM('pending_admin','active','rejected') DEFAULT 'pending_admin',
      status_adopsi ENUM('tersedia','proses','diadopsi') DEFAULT 'tersedia',
      FOREIGN KEY(shelter_id) REFERENCES shelters(shelter_id) ON DELETE CASCADE,
      FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE SET NULL
    )",
    "CREATE TABLE IF NOT EXISTS hewan_foto(
      foto_id INT AUTO_INCREMENT PRIMARY KEY,
      hewan_id INT,
      path VARCHAR(255),
      FOREIGN KEY(hewan_id) REFERENCES hewan(hewan_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS kampanye_donasi(
      kampanye_id INT AUTO_INCREMENT PRIMARY KEY,
      shelter_id INT,
      judul VARCHAR(150),
      deskripsi TEXT,
      target_dana BIGINT,
      status_tayang ENUM('pending_admin','active','closed','rejected') DEFAULT 'pending_admin',
      FOREIGN KEY(shelter_id) REFERENCES shelters(shelter_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS transaksi_donasi(
      donasi_id INT AUTO_INCREMENT PRIMARY KEY,
      user_id INT,
      kampanye_id INT,
      nominal BIGINT,
      metode VARCHAR(30),
      status_bayar ENUM('pending','success','failed') DEFAULT 'pending',
      tgl_donasi DATETIME DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE,
      FOREIGN KEY(kampanye_id) REFERENCES kampanye_donasi(kampanye_id) ON DELETE CASCADE
    )",
    "CREATE TABLE IF NOT EXISTS pengajuan_adopsi(
      adopsi_id INT AUTO_INCREMENT PRIMARY KEY,
      user_id INT,
      hewan_id INT,
      no_hp VARCHAR(20),
      berkas VARCHAR(255),
      alasan_adopsi TEXT,
      status_pengajuan ENUM('menunggu_shelter','disetujui','ditolak') DEFAULT 'menunggu_shelter',
      tgl_pengajuan DATETIME DEFAULT CURRENT_TIMESTAMP,
      FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE CASCADE,
      FOREIGN KEY(hewan_id) REFERENCES hewan(hewan_id) ON DELETE CASCADE
    )",
    "DROP TABLE IF EXISTS pet_digital",
  ];
  foreach ($skemaTabel as $sql) {
    $pdo->exec($sql);
  }

  // Migrasi aman untuk database lama: ubah adopter_id -> user_id (atau tambah user_id) & hapus poin_digital jika masih ada
  $hasUserId    = $pdo->query("SHOW COLUMNS FROM hewan LIKE 'user_id'")->fetch();
  $hasAdopterId = $pdo->query("SHOW COLUMNS FROM hewan LIKE 'adopter_id'")->fetch();
  if (!$hasUserId && $hasAdopterId) {
    $fkCols = $pdo->query(
      "SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE
       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'hewan'
         AND COLUMN_NAME = 'adopter_id' AND REFERENCED_TABLE_NAME IS NOT NULL"
    )->fetchAll(PDO::FETCH_COLUMN);
    foreach ($fkCols as $fkName) {
      $pdo->exec("ALTER TABLE hewan DROP FOREIGN KEY `$fkName`");
    }
    $pdo->exec("ALTER TABLE hewan CHANGE COLUMN adopter_id user_id INT NULL, ADD FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE SET NULL");
  } elseif (!$hasUserId) {
    $pdo->exec("ALTER TABLE hewan ADD COLUMN user_id INT NULL AFTER shelter_id, ADD FOREIGN KEY(user_id) REFERENCES users(user_id) ON DELETE SET NULL");
  }
  if ($pdo->query("SHOW COLUMNS FROM users LIKE 'poin_digital'")->fetch()) {
    $pdo->exec("ALTER TABLE users DROP COLUMN poin_digital");
  }

  // Seeding akun administrator default jika belum ada
  if (!$pdo->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn()) {
    $pdo->prepare("INSERT INTO users(nama_lengkap,email,password,role) VALUES('Administrator','admin@petrescue.id',?,'admin')")
        ->execute([password_hash('password123', PASSWORD_DEFAULT)]);
  }
} catch (PDOException $e) {
  die("Koneksi database gagal: " . htmlspecialchars($e->getMessage()) . ". Pastikan MySQL di XAMPP sudah menyala.");
}

/* ===== 2. HELPER & KONTEKS PENGGUNA ===== */

/** Menjalankan prepared statement PDO secara aman dari SQL Injection. */
function q($s, $p = []) {
  global $pdo;
  $st = $pdo->prepare($s);
  $st->execute($p);
  return $st;
}

/** Mengamankan output HTML dari serangan XSS. */
function e($v) {
  return htmlspecialchars((string)$v, ENT_QUOTES);
}

/** Memformat angka menjadi mata uang Rupiah. */
function rp($n) {
  return 'Rp ' . number_format((float)$n, 0, ',', '.');
}

/** Mengubah teks snake_case menjadi label yang mudah dibaca. */
function lbl($s) {
  return ucfirst(str_replace('_', ' ', $s));
}

/** Mengalihkan pengguna ke halaman tujuan dan menghentikan eksekusi skrip. */
function go($p) {
  header("Location: index.php?p=$p");
  exit;
}

/** Menyimpan pesan notifikasi sementara (flash message) di sesi. */
function flash($m, $t = 'ok') {
  $_SESSION['f'] = [$m, $t];
}

/** Membuat tag pembuka <form method="post"> lengkap dengan token CSRF dan nama aksi. */
function F($a, $x = '') {
  return '<form method="post" ' . $x . '>'
    . '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">'
    . '<input type="hidden" name="action" value="' . $a . '">';
}

/** Merender badge status berwarna sesuai kategori status. */
function badge($s) {
  $c = in_array($s, ['disetujui', 'success', 'approved', 'active', 'diadopsi'])
    ? 'bg-primary text-white'
    : (in_array($s, ['ditolak', 'failed', 'rejected']) ? 'bg-red-100 text-red-700' : 'bg-primary-light text-primary-hover');
  return '<span class="bdg ' . $c . '">' . e(lbl($s)) . '</span>';
}

/**
 * Mengunggah berkas secara aman:
 * - Memeriksa error upload dan ukuran (1 byte s.d. 3 MB)
 * - Memvalidasi ekstensi whitelist serta header isi berkas (%PDF / getimagesize)
 * - Menyimpan dengan nama acak ke folder uploads/
 */
function up($key, $exts, $i = null) {
  $f = $_FILES[$key] ?? null;
  if (!$f) return null;

  $g = fn($k) => $i === null ? $f[$k] : ($f[$k][$i] ?? null);
  if ($g('error') !== UPLOAD_ERR_OK || $g('size') > 3145728 || $g('size') < 1) return null;

  $x = strtolower(pathinfo($g('name'), PATHINFO_EXTENSION));
  if (!in_array($x, $exts)) return null;

  $t = $g('tmp_name');
  $ok = $x === 'pdf'
    ? file_get_contents($t, false, null, 0, 4) === '%PDF'
    : @getimagesize($t) !== false;
  if (!$ok) return null;

  if (!is_dir(__DIR__ . '/uploads')) {
    mkdir(__DIR__ . '/uploads', 0755, true);
  }
  $p = 'uploads/' . bin2hex(random_bytes(8)) . '.' . $x;
  return move_uploaded_file($t, __DIR__ . '/' . $p) ? $p : null;
}

// Inisialisasi token CSRF dan data pengguna yang sedang login
$_SESSION['csrf'] = $_SESSION['csrf'] ?? bin2hex(random_bytes(16));
$me = null;
if (isset($_SESSION['uid'])) {
  $me = q("SELECT * FROM users WHERE user_id=?", [$_SESSION['uid']])->fetch();
  if (!$me) unset($_SESSION['uid']);
}
$role    = $me['role'] ?? 'guest';
$shelter = $me ? q("SELECT * FROM shelters WHERE user_id=?", [$me['user_id']])->fetch() : null;

/** Membatasi akses halaman atau aksi berdasarkan status login dan peran (RBAC). */
function need($roles = null) {
  global $me, $role;
  if (!$me) {
    flash('Silakan masuk atau daftar terlebih dahulu.', 'err');
    go('login');
  }
  if ($roles && !in_array($role, (array)$roles)) {
    flash('Anda tidak punya akses ke halaman itu.', 'err');
    go('home');
  }
}

// Daftar metode pembayaran yang didukung pada simulasi donasi
$METODE = ['Transfer Bank', 'E-Wallet', 'QRIS'];

/* ===== 3. PENANGANAN AKSI POST (POLA PRG) ===== */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  // Validasi token CSRF sebelum memproses aksi apapun
  if (!hash_equals($_SESSION['csrf'], $_POST['csrf'] ?? '')) {
    flash('Sesi formulir tidak valid, coba lagi.', 'err');
    go('home');
  }

  $a  = $_POST['action'] ?? '';
  $P  = fn($k) => trim($_POST[$k] ?? '');
  $id = (int)($_POST['id'] ?? 0);

  // --- Autentikasi: Register, Login, Logout ---
  if ($a === 'register') {
    if (strlen($P('nama')) < 2 || !filter_var($P('email'), FILTER_VALIDATE_EMAIL) || strlen($_POST['password'] ?? '') < 6) {
      flash('Isi nama, email valid, dan password minimal 6 karakter.', 'err');
      go('register');
    }
    if (q("SELECT 1 FROM users WHERE email=?", [$P('email')])->fetch()) {
      flash('Email sudah terdaftar.', 'err');
      go('register');
    }
    q("INSERT INTO users(nama_lengkap,email,password) VALUES(?,?,?)", [$P('nama'), $P('email'), password_hash($_POST['password'], PASSWORD_DEFAULT)]);
    flash('Pendaftaran berhasil. Silakan masuk.');
    go('login');
  }

  if ($a === 'login') {
    $u = q("SELECT * FROM users WHERE email=?", [$P('email')])->fetch();
    if ($u && password_verify($_POST['password'] ?? '', $u['password'])) {
      session_regenerate_id(true);
      $_SESSION['uid']  = $u['user_id'];
      $_SESSION['csrf'] = bin2hex(random_bytes(16));
      go('home');
    }
    flash('Email atau password salah.', 'err');
    go('login');
  }

  if ($a === 'logout') {
    session_destroy();
    session_start();
    flash('Anda sudah keluar.');
    go('home');
  }

  // Semua aksi di bawah ini mewajibkan pengguna sudah login
  need();

  // --- Aksi Pengguna Umum: Profil, Pengajuan Shelter, Donasi, Adopsi ---
  if ($a === 'profil') {
    q("UPDATE users SET nama_lengkap=?,no_hp=? WHERE user_id=?", [$P('nama'), $P('no_hp'), $me['user_id']]);
    flash('Profil disimpan.');
    go('profil');
  }

  if ($a === 'apply_shelter') {
    if ($role !== 'user' || ($shelter && $shelter['status_verifikasi'] !== 'rejected')) {
      flash('Pengajuan tidak dapat dikirim.', 'err');
      go('profil');
    }
    $dok = up('dokumen', ['pdf', 'jpg', 'jpeg', 'png']);
    if (!$dok) {
      flash('Unggah dokumen legalitas (PDF, JPG, atau PNG, maksimal 3 MB).', 'err');
      go('profil_shelter');
    }
    q(
      "INSERT INTO shelters(user_id,nama_shelter,alamat,dokumen_bukti) VALUES(?,?,?,?)
       ON DUPLICATE KEY UPDATE nama_shelter=VALUES(nama_shelter),alamat=VALUES(alamat),dokumen_bukti=VALUES(dokumen_bukti),status_verifikasi='pending',alasan_tolak=NULL",
      [$me['user_id'], $P('nama_shelter'), $P('alamat'), $dok]
    );
    flash('Pengajuan terkirim. Admin akan memeriksa data Anda.');
    go('profil');
  }

  if ($a === 'start_donasi') {
    $k   = q("SELECT * FROM kampanye_donasi WHERE kampanye_id=? AND status_tayang='active'", [$id])->fetch();
    $nom = (int)$P('nominal');
    if (!$k || $nom < 10000 || !in_array($P('metode'), $METODE)) {
      flash('Nominal minimal Rp 10.000 dan metode harus dipilih.', 'err');
      go("donasi&id=$id");
    }
    q("INSERT INTO transaksi_donasi(user_id,kampanye_id,nominal,metode) VALUES(?,?,?,?)", [$me['user_id'], $id, $nom, $P('metode')]);
    go('bayar&id=' . $pdo->lastInsertId());
  }

  if ($a === 'pay') {
    $t = q("SELECT t.*,k.status_tayang FROM transaksi_donasi t JOIN kampanye_donasi k USING(kampanye_id) WHERE donasi_id=? AND user_id=? AND status_bayar='pending'", [$id, $me['user_id']])->fetch();
    if (!$t) {
      flash('Transaksi tidak ditemukan.', 'err');
      go('riwayat');
    }
    if ($P('hasil') === 'success' && $t['status_tayang'] === 'active') {
      q("UPDATE transaksi_donasi SET status_bayar='success' WHERE donasi_id=?", [$id]);
      go("sukses&id=$id");
    }
    q("UPDATE transaksi_donasi SET status_bayar='failed' WHERE donasi_id=?", [$id]);
    flash('Pembayaran dibatalkan.', 'err');
    go('riwayat');
  }

  if ($a === 'adopsi') {
    $h = q("SELECT * FROM hewan WHERE hewan_id=? AND status_tayang='active' AND status_adopsi<>'diadopsi'", [$id])->fetch();
    if (!$h) {
      flash('Hewan ini tidak tersedia.', 'err');
      go('katalog');
    }
    if (!preg_match('/^[0-9+]{8,16}$/', $P('no_hp'))) {
      flash('Nomor telepon tidak valid (8 sampai 16 angka).', 'err');
      go("adopsi&id=$id");
    }
    $br = up('berkas', ['pdf', 'jpg', 'jpeg', 'png']);
    if (!$br) {
      flash('Unggah berkas pendukung (PDF, JPG, atau PNG, maksimal 3 MB).', 'err');
      go("adopsi&id=$id");
    }
    if (q("SELECT 1 FROM pengajuan_adopsi WHERE user_id=? AND hewan_id=? AND status_pengajuan='menunggu_shelter'", [$me['user_id'], $id])->fetch()) {
      flash('Anda sudah mengajukan adopsi hewan ini.', 'err');
      go('riwayat&tab=adopsi');
    }
    q("INSERT INTO pengajuan_adopsi(user_id,hewan_id,no_hp,berkas,alasan_adopsi) VALUES(?,?,?,?,?)", [$me['user_id'], $id, $P('no_hp'), $br, $P('catatan')]);
    q("UPDATE hewan SET status_adopsi='proses' WHERE hewan_id=?", [$id]);
    flash('Pengajuan terkirim. Tunggu keputusan shelter di halaman Riwayat.');
    go('riwayat&tab=adopsi');
  }

  // --- Aksi Shelter Terverifikasi ---
  if (in_array($a, ['add_hewan', 'add_kampanye', 'putus_adopsi', 'tutup_kampanye'])) {
    need('shelter');
    if (!$shelter || $shelter['status_verifikasi'] !== 'approved') go('home');
    $sid = $shelter['shelter_id'];

    if ($a === 'add_hewan') {
      $ph = [];
      $n  = count($_FILES['foto']['name'] ?? []);
      for ($i = 0; $i < min($n, 8); $i++) {
        if ($x = up('foto', ['jpg', 'jpeg', 'png', 'webp'], $i)) $ph[] = $x;
      }
      if (!$ph) {
        flash('Unggah minimal satu foto hewan (JPG, PNG, atau WEBP, maksimal 3 MB per foto).', 'err');
        go('shelter');
      }
      q("INSERT INTO hewan(shelter_id,nama_hewan,spesies_ras,deskripsi_kondisi) VALUES(?,?,?,?)", [$sid, $P('nama'), $P('spesies'), $P('deskripsi')]);
      $hid = $pdo->lastInsertId();
      foreach ($ph as $x) {
        q("INSERT INTO hewan_foto(hewan_id,path) VALUES(?,?)", [$hid, $x]);
      }
      flash('Hewan terkirim ke antrean moderasi admin.');
    }

    if ($a === 'add_kampanye') {
      q("INSERT INTO kampanye_donasi(shelter_id,judul,deskripsi,target_dana) VALUES(?,?,?,?)", [$sid, $P('judul'), $P('deskripsi'), max(10000, (int)$P('target'))]);
      flash('Kampanye terkirim ke antrean moderasi admin.');
    }

    if ($a === 'tutup_kampanye') {
      q("UPDATE kampanye_donasi SET status_tayang='closed' WHERE kampanye_id=? AND shelter_id=? AND status_tayang='active'", [$id, $sid]);
      flash('Kampanye ditutup.');
    }

    if ($a === 'putus_adopsi') {
      $r = q("SELECT p.* FROM pengajuan_adopsi p JOIN hewan h USING(hewan_id) WHERE adopsi_id=? AND h.shelter_id=? AND status_pengajuan='menunggu_shelter' AND h.status_adopsi<>'diadopsi'", [$id, $sid])->fetch();
      if ($r && $P('hasil') === 'setuju') {
        // Setujui pengajuan terpilih, tolak kandidat lain, dan catat user_id pengadopsi pada hewan
        q("UPDATE pengajuan_adopsi SET status_pengajuan='disetujui' WHERE adopsi_id=?", [$id]);
        q("UPDATE pengajuan_adopsi SET status_pengajuan='ditolak' WHERE hewan_id=? AND adopsi_id<>? AND status_pengajuan='menunggu_shelter'", [$r['hewan_id'], $id]);
        q("UPDATE hewan SET status_adopsi='diadopsi',user_id=? WHERE hewan_id=?", [$r['user_id'], $r['hewan_id']]);
        flash('Adopsi disetujui.');
      } elseif ($r) {
        q("UPDATE pengajuan_adopsi SET status_pengajuan='ditolak' WHERE adopsi_id=?", [$id]);
        if (!q("SELECT 1 FROM pengajuan_adopsi WHERE hewan_id=? AND status_pengajuan='menunggu_shelter'", [$r['hewan_id']])->fetch()) {
          q("UPDATE hewan SET status_adopsi='tersedia' WHERE hewan_id=?", [$r['hewan_id']]);
        }
        flash('Pengajuan ditolak.');
      }
    }
    go('shelter');
  }

  // --- Aksi Admin: Verifikasi Shelter, Moderasi Konten, Takedown, Hapus User ---
  if (in_array($a, ['shelter_putusan', 'konten_putusan', 'takedown', 'hapus_user'])) {
    need('admin');
    $ok = $P('hasil') === 'setuju';

    if ($a === 'hapus_user') {
      if ($id === (int)$me['user_id']) {
        flash('Tidak dapat menghapus akun admin yang sedang digunakan.', 'err');
      } else {
        $targetUser = q("SELECT user_id,nama_lengkap FROM users WHERE user_id=?", [$id])->fetch();
        if ($targetUser) {
          q("DELETE FROM users WHERE user_id=?", [$id]);
          flash('Akun pengguna ' . $targetUser['nama_lengkap'] . ' berhasil dihapus.');
        }
      }
    } elseif ($a === 'shelter_putusan') {
      $s = q("SELECT * FROM shelters WHERE shelter_id=?", [$id])->fetch();
      if ($s) {
        q("UPDATE shelters SET status_verifikasi=?,alasan_tolak=? WHERE shelter_id=?", [$ok ? 'approved' : 'rejected', $ok ? null : ($P('alasan') ?: 'Data belum memenuhi syarat'), $id]);
        q("UPDATE users SET role=? WHERE user_id=?", [$ok ? 'shelter' : 'user', $s['user_id']]);
        flash($ok ? 'Shelter disetujui.' : 'Shelter ditolak.');
      }
    } else {
      $T = ['hewan' => ['hewan', 'hewan_id'], 'kampanye' => ['kampanye_donasi', 'kampanye_id']][$P('jenis')] ?? null;
      if ($T && $a === 'konten_putusan') {
        q("UPDATE {$T[0]} SET status_tayang=? WHERE {$T[1]}=? AND status_tayang='pending_admin'", [$ok ? 'active' : 'rejected', $id]);
        flash($ok ? 'Konten tayang di katalog.' : 'Konten ditolak.');
      }
      if ($T && $a === 'takedown') {
        q("DELETE FROM {$T[0]} WHERE {$T[1]}=?", [$id]);
        flash('Konten dihapus.');
      }
    }
    go('admin');
  }

  go('home');
}

/* ===== 4. ROUTING, GUARD & KOMPONEN TAMPILAN ===== */
$page = $_GET['p'] ?? 'home';
$id   = (int)($_GET['id'] ?? 0);

// Pengaturan akses halaman berdasarkan status login dan peran
if (in_array($page, ['login', 'register']) && $me) go('home');
if (!$me && !in_array($page, ['home', 'login', 'register'])) need();
if ($page === 'shelter') need('shelter');
if ($page === 'admin')   need('admin');

// Mengambil dan menghapus flash message agar hanya tampil sekali
$f = $_SESSION['f'] ?? null;
unset($_SESSION['f']);

// Query dasar yang dipakai ulang di beberapa halaman
const KAMP = "SELECT k.*,s.nama_shelter,s.alamat,COALESCE((SELECT SUM(nominal) FROM transaksi_donasi t WHERE t.kampanye_id=k.kampanye_id AND t.status_bayar='success'),0) terkumpul FROM kampanye_donasi k JOIN shelters s USING(shelter_id)";
const HWN  = "SELECT h.*,s.nama_shelter,s.alamat,(SELECT path FROM hewan_foto f WHERE f.hewan_id=h.hewan_id ORDER BY foto_id LIMIT 1) foto FROM hewan h JOIN shelters s USING(shelter_id)";

/** Merender kartu ringkasan kampanye donasi. */
function kartuKampanye($k) {
  $pc = $k['target_dana'] > 0 ? min(100, round($k['terkumpul'] / $k['target_dana'] * 100)) : 0;
  echo '<article class="card">'
    . '<div class="h-28 bg-primary-light flex items-center justify-center"><i data-lucide="heart-handshake" class="w-10 h-10 text-primary"></i></div>'
    . '<div class="p-4 flex flex-col gap-1 flex-1">'
    . '<span class="bdg self-start">Donasi</span>'
    . '<h3 class="font-bold text-lg">' . e($k['judul']) . '</h3>'
    . '<p class="text-sm text-slate-500">' . e($k['nama_shelter']) . '</p>'
    . '<p class="text-sm text-slate-600 line-clamp-2">' . e($k['deskripsi']) . '</p>'
    . '<div class="w-full bg-slate-200 rounded-full h-2 my-2"><div class="bg-accent h-2 rounded-full" style="width:' . $pc . '%"></div></div>'
    . '<div class="flex justify-between text-xs font-bold mb-3"><span class="text-primary">' . rp($k['terkumpul']) . '</span><span class="text-slate-500">Target ' . rp($k['target_dana']) . '</span></div>'
    . ($k['status_tayang'] === 'active'
        ? '<a class="btn btn-p mt-auto" href="?p=donasi&id=' . $k['kampanye_id'] . '">Donasi</a>'
        : '<span class="text-sm text-slate-500 mt-auto">Kampanye ditutup</span>')
    . '</div></article>';
}

/** Merender kartu ringkasan hewan adopsi. */
function kartuHewan($h) {
  echo '<article class="card">'
    . '<div class="h-44 bg-slate-100 flex items-center justify-center">'
    . ($h['foto']
        ? '<img src="' . e($h['foto']) . '" alt="' . e($h['nama_hewan']) . '" class="w-full h-full object-cover">'
        : '<i data-lucide="image" class="w-10 h-10 text-slate-400"></i>')
    . '</div>'
    . '<div class="p-4 flex flex-col gap-1 flex-1">'
    . '<span class="bdg self-start bg-accent text-white">Adopsi</span>'
    . '<h3 class="font-bold text-lg">' . e($h['nama_hewan']) . '</h3>'
    . '<p class="text-sm text-slate-500">' . e($h['spesies_ras']) . ' &middot; ' . e($h['nama_shelter']) . '</p>'
    . '<p class="text-sm text-slate-600 line-clamp-2 mb-2">' . e($h['deskripsi_kondisi']) . '</p>'
    . ($h['status_adopsi'] === 'diadopsi'
        ? '<span class="text-sm text-slate-500 mt-auto">Sudah diadopsi</span>'
        : '<a class="btn btn-a mt-auto" href="?p=adopsi&id=' . $h['hewan_id'] . '">Adopsi</a>')
    . '</div></article>';
}

// Pemetaan nama halaman (?p=...) ke berkas template di views/pages/
$viewMap = [
  'home'           => 'home',
  'login'          => 'auth',
  'register'       => 'auth',
  'katalog'        => 'katalog',
  'donasi'         => 'donasi',
  'bayar'          => 'donasi',
  'sukses'         => 'donasi',
  'adopsi'         => 'adopsi',
  'riwayat'        => 'riwayat',
  'profil'         => 'profil',
  'profil_edit'    => 'profil',
  'profil_shelter' => 'profil',
  'shelter'        => 'shelter',
  'admin'          => 'admin',
];

// Merender layout header, konten halaman sesuai rute, dan layout footer
require __DIR__ . '/views/header.php';
if (isset($viewMap[$page])) {
  require __DIR__ . '/views/pages/' . $viewMap[$page] . '.php';
} else {
  echo '<p>Halaman tidak ditemukan. <a class="text-primary font-semibold" href="?p=home">Kembali ke beranda</a></p>';
}
require __DIR__ . '/views/footer.php';

```

File: views\header.php:
```
<?php
/**
 * Layout Header - PetRescue.id
 * Memuat metadata HTML, stylesheet terpisah, Tailwind CSS CDN,
 * konfigurasi tema, header navigasi atas, dan notifikasi flash message.
 */
?>
<!DOCTYPE html>
<html lang="id">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>PetRescue.id - Sistem Donasi &amp; Adopsi</title>

  <!-- Stylesheet komponen kustom (dimuat sebelum Tailwind agar utility class tetap prioritas) -->
  <link rel="stylesheet" href="assets/css/style.css">
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap" rel="stylesheet">

  <!-- Tailwind CSS CDN & konfigurasi tema kustom -->
  <script src="https://cdn.tailwindcss.com"></script>
  <script src="assets/js/tailwind.config.js"></script>

  <!-- Lucide Icons CDN untuk ikon SVG ringan -->
  <script src="https://unpkg.com/lucide@0.454.0"></script>
</head>
<body class="bg-background text-slate-800 antialiased flex flex-col min-h-screen">

  <!-- Bilah navigasi atas (Sticky Header) -->
  <header class="bg-white/90 backdrop-blur border-b border-slate-200 sticky top-0 z-40">
    <div class="max-w-5xl mx-auto px-4 h-14 flex items-center justify-between">
      <a href="?p=home" class="text-xl font-bold text-primary flex items-center gap-2">
        <i data-lucide="paw-print"></i>PetRescue<span class="text-accent">.id</span>
      </a>
    </div>
  </header>

  <!-- Kotak notifikasi flash (sukses / error dari aksi POST sebelumnya) -->
  <?php if ($f): ?>
    <div class="max-w-5xl mx-auto px-4 mt-4 w-full">
      <div class="p-3 rounded-pet font-semibold <?= $f[1] === 'err' ? 'bg-red-50 text-red-700' : 'bg-primary-light text-primary-hover' ?>" role="status">
        <?= e($f[0]) ?>
      </div>
    </div>
  <?php endif; ?>

  <!-- Kontainer utama konten halaman -->
  <main class="flex-1 w-full max-w-5xl mx-auto px-4 pt-5 <?= $me ? 'pb-28' : 'pb-10' ?>">

```

File: views\footer.php:
```
<?php
/**
 * Layout Footer - PetRescue.id
 * Menutup elemen <main>, menampilkan navigasi bawah (untuk user login)
 * atau footer hak cipta (untuk tamu), serta memuat skrip JavaScript utama.
 */
?>
  </main>

  <?php if ($me): ?>
    <?php
      // Daftar 4 menu utama pada navigasi bawah
      $nav = [
        'home'    => ['home', 'Beranda'],
        'katalog' => ['layout-grid', 'Katalog'],
        'riwayat' => ['history', 'Riwayat'],
        'profil'  => ['user', 'Profil'],
      ];
      // Pemetaan sub-halaman ke menu induknya agar status aktif tetap akurat
      $grp = [
        'bayar'          => 'katalog',
        'donasi'         => 'katalog',
        'sukses'         => 'katalog',
        'adopsi'         => 'katalog',
        'shelter'        => 'profil',
        'admin'          => 'profil',
        'profil_edit'    => 'profil',
        'profil_shelter' => 'profil',
      ];
      $cur = $grp[$page] ?? $page;
    ?>
    <!-- Navigasi bawah khusus pengguna yang sudah login -->
    <nav class="fixed bottom-0 inset-x-0 z-50 bg-white border-t border-slate-200" style="padding-bottom:env(safe-area-inset-bottom)">
      <div class="max-w-xl mx-auto grid grid-cols-4">
        <?php foreach ($nav as $k => $n): ?>
          <a href="?p=<?= $k ?>"
             class="flex flex-col items-center gap-0.5 py-2 text-xs font-semibold <?= $cur === $k ? 'text-primary' : 'text-slate-500' ?>"
             <?= $cur === $k ? 'aria-current="page"' : '' ?>>
            <i data-lucide="<?= $n[0] ?>" class="w-6 h-6"></i><?= $n[1] ?>
          </a>
        <?php endforeach; ?>
      </div>
    </nav>
  <?php else: ?>
    <!-- Footer sederhana untuk halaman tamu (belum login) -->
    <footer class="text-center text-slate-500 text-sm py-6">
      &copy; <?= date('Y') ?> PetRescue.id. Dibuat untuk Proyek Akhir Sistem Basis Data.
    </footer>
  <?php endif; ?>

  <!-- Skrip interaksi sisi klien (ikon Lucide, pintasan nominal, konfirmasi hapus) -->
  <script src="assets/js/app.js"></script>
</body>
</html>

```

File: views\pages\shelter.php:
```
<?php
/**
 * Halaman Panel Shelter
 * Khusus akun dengan role 'shelter' yang telah diverifikasi admin:
 * - Meninjau & memutus pengajuan adopsi masuk (mengisi hewan.adopter_id jika disetujui)
 * - Menambah data hewan adopsi (multi-foto, maks 8) & kampanye donasi baru
 * - Memantau daftar hewan (termasuk nama pengadopsi akhir) & menutup kampanye aktif
 */
$sid = $shelter['shelter_id'];
?>
<h1 class="text-2xl font-bold">Panel shelter: <?= e($shelter['nama_shelter']) ?></h1>

<!-- Antrean Pengajuan Adopsi Masuk -->
<h2 class="t">Pengajuan adopsi masuk</h2>
<?php
  $antreanAdopsi = q("SELECT p.*,h.nama_hewan,u.nama_lengkap,u.email FROM pengajuan_adopsi p JOIN hewan h USING(hewan_id) JOIN users u ON u.user_id=p.user_id WHERE h.shelter_id=? AND p.status_pengajuan='menunggu_shelter' ORDER BY h.hewan_id,adopsi_id", [$sid])->fetchAll();
  if (!$antreanAdopsi):
?>
  <p class="text-slate-500">Tidak ada pengajuan yang menunggu.</p>
<?php else: ?>
  <?php foreach ($antreanAdopsi as $p): ?>
    <div class="item">
      <b><?= e($p['nama_hewan']) ?></b> diajukan oleh <?= e($p['nama_lengkap']) ?>
      <p class="text-sm text-slate-500">Telepon <?= e($p['no_hp']) ?> &middot; <?= e($p['email']) ?></p>
      <?php if ($p['alasan_adopsi']): ?>
        <p class="text-sm"><?= e($p['alasan_adopsi']) ?></p>
      <?php endif; ?>
      <p class="text-sm">
        <a class="text-primary font-semibold" target="_blank" href="<?= e($p['berkas']) ?>">Lihat berkas pengadopsi</a>
      </p>
      <div class="flex gap-2 mt-2">
        <?= F('putus_adopsi') ?>
          <input type="hidden" name="id" value="<?= $p['adopsi_id'] ?>">
          <button name="hasil" value="setuju" class="btn btn-p sm">Setujui</button>
        </form>
        <?= F('putus_adopsi') ?>
          <input type="hidden" name="id" value="<?= $p['adopsi_id'] ?>">
          <button name="hasil" value="tolak" class="btn btn-o sm">Tolak</button>
        </form>
      </div>
    </div>
  <?php endforeach; ?>
<?php endif; ?>

<!-- Formulir Tambah Hewan & Buat Kampanye Donasi -->
<div class="two mt-6">
  <div class="box">
    <h2 class="text-lg font-bold">Tambah hewan adopsi</h2>
    <?= F('add_hewan', 'enctype="multipart/form-data"') ?>
      <label class="lbl">Nama hewan</label>
      <input class="inp" name="nama" required>

      <label class="lbl">Spesies dan ras</label>
      <input class="inp" name="spesies" required>

      <label class="lbl">Kondisi dan karakter</label>
      <textarea class="inp" name="deskripsi" rows="3" required></textarea>

      <label class="lbl">Foto (bisa lebih dari satu, maks 8; JPG, PNG, WEBP)</label>
      <input class="inp" type="file" name="foto[]" accept=".jpg,.jpeg,.png,.webp" multiple required>

      <button class="btn btn-p w-full mt-4">Kirim untuk moderasi</button>
    </form>
  </div>

  <div class="box">
    <h2 class="text-lg font-bold">Buat kampanye donasi</h2>
    <?= F('add_kampanye') ?>
      <label class="lbl">Judul</label>
      <input class="inp" name="judul" required>

      <label class="lbl">Rincian penggunaan dana</label>
      <textarea class="inp" name="deskripsi" rows="3" required></textarea>

      <label class="lbl">Target dana (Rp)</label>
      <input class="inp" type="number" name="target" min="10000" required>

      <button class="btn btn-p w-full mt-4">Kirim untuk moderasi</button>
    </form>
  </div>
</div>

<!-- Daftar Hewan Milik Shelter -->
<h2 class="t">Hewan saya</h2>
<?php foreach (q("SELECT h.*,u.nama_lengkap adopter_nama FROM hewan h LEFT JOIN users u ON u.user_id=h.adopter_id WHERE h.shelter_id=? ORDER BY h.hewan_id DESC", [$sid]) as $h): ?>
  <div class="item flex justify-between gap-2">
    <span>
      <?= e($h['nama_hewan']) ?>
      <span class="text-sm text-slate-500">
        <?= e($h['spesies_ras']) ?><?= $h['adopter_nama'] ? ' &middot; Diadopsi oleh ' . e($h['adopter_nama']) : '' ?>
      </span>
    </span>
    <span class="flex gap-1"><?= badge($h['status_tayang']) ?><?= badge($h['status_adopsi']) ?></span>
  </div>
<?php endforeach; ?>

<!-- Daftar Kampanye Donasi Milik Shelter -->
<h2 class="t">Kampanye saya</h2>
<?php foreach (q(KAMP . " WHERE k.shelter_id=? ORDER BY k.kampanye_id DESC", [$sid]) as $k): ?>
  <div class="item flex justify-between items-center gap-2">
    <span>
      <?= e($k['judul']) ?><br>
      <span class="text-sm text-slate-500"><?= rp($k['terkumpul']) ?> / <?= rp($k['target_dana']) ?></span>
    </span>
    <span class="flex gap-2 items-center">
      <?= badge($k['status_tayang']) ?>
      <?php if ($k['status_tayang'] === 'active'): ?>
        <?= F('tutup_kampanye') ?>
          <input type="hidden" name="id" value="<?= $k['kampanye_id'] ?>">
          <button class="btn btn-o sm">Tutup kampanye</button>
        </form>
      <?php endif; ?>
    </span>
  </div>
<?php endforeach; ?>

```

File: views\pages\riwayat.php:
```
<?php
/**
 * Halaman Riwayat Pengguna
 * Menampilkan 2 tab:
 * - donasi: riwayat transaksi donasi beserta tautan lanjut bayar jika masih pending
 * - adopsi: riwayat pengajuan adopsi dan keputusan shelter
 */
$tab = $_GET['tab'] ?? 'donasi';
?>
<h1 class="text-2xl font-bold mb-3">Riwayat</h1>

<!-- Navigasi Tab Donasi / Adopsi -->
<div class="flex gap-2 mb-4">
  <a class="btn sm <?= $tab === 'donasi' ? 'btn-p' : 'btn-o' ?>" href="?p=riwayat&tab=donasi">Donasi</a>
  <a class="btn sm <?= $tab === 'adopsi' ? 'btn-p' : 'btn-o' ?>" href="?p=riwayat&tab=adopsi">Adopsi</a>
</div>

<?php if ($tab === 'donasi'): ?>
  <?php
    $riwayatDonasi = q("SELECT t.*,k.judul FROM transaksi_donasi t JOIN kampanye_donasi k USING(kampanye_id) WHERE user_id=? ORDER BY donasi_id DESC", [$me['user_id']])->fetchAll();
    if (!$riwayatDonasi):
  ?>
    <p class="text-slate-500">Belum ada donasi. <a class="text-primary font-semibold" href="?p=katalog">Pilih kampanye</a>.</p>
  <?php else: ?>
    <?php foreach ($riwayatDonasi as $t): ?>
      <div class="item">
        <div class="flex justify-between gap-2">
          <b><?= e($t['judul']) ?></b>
          <?= badge($t['status_bayar']) ?>
        </div>
        <p class="text-sm text-slate-500">
          <?= rp($t['nominal']) ?> &middot; <?= e($t['metode']) ?> &middot; <?= e($t['tgl_donasi']) ?>
        </p>
        <?php if ($t['status_bayar'] === 'pending'): ?>
          <a class="text-primary font-semibold text-sm" href="?p=bayar&id=<?= $t['donasi_id'] ?>">Selesaikan pembayaran</a>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>

<?php else: ?>
  <?php
    $riwayatAdopsi = q("SELECT p.*,h.nama_hewan,s.nama_shelter FROM pengajuan_adopsi p JOIN hewan h USING(hewan_id) JOIN shelters s USING(shelter_id) WHERE p.user_id=? ORDER BY adopsi_id DESC", [$me['user_id']])->fetchAll();
    if (!$riwayatAdopsi):
  ?>
    <p class="text-slate-500">Belum ada pengajuan adopsi. <a class="text-primary font-semibold" href="?p=katalog">Lihat hewan</a>.</p>
  <?php else: ?>
    <?php foreach ($riwayatAdopsi as $p): ?>
      <div class="item">
        <div class="flex justify-between gap-2">
          <b><?= e($p['nama_hewan']) ?></b>
          <?= badge($p['status_pengajuan']) ?>
        </div>
        <p class="text-sm text-slate-500">
          Shelter <?= e($p['nama_shelter']) ?> &middot; diajukan <?= e($p['tgl_pengajuan']) ?>
        </p>
        <?php if ($p['status_pengajuan'] === 'disetujui'): ?>
          <p class="font-semibold text-primary-hover mt-1">
            Hewan telah kamu adopsi. Jaga baik-baik ya, dia sekarang bagian dari keluargamu.
          </p>
        <?php elseif ($p['status_pengajuan'] === 'menunggu_shelter'): ?>
          <p class="text-sm text-slate-500 mt-1">Menunggu keputusan shelter.</p>
        <?php elseif ($p['status_pengajuan'] === 'ditolak'): ?>
          <p class="text-sm text-slate-500 mt-1">Pengajuan belum dapat diterima. Anda bisa mencari hewan lain di katalog.</p>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
<?php endif; ?>

```

File: views\pages\profil.php:
```
<?php
/**
 * Halaman Profil & Pengaturan Akun
 * - profil: menu utama profil, pintasan panel shelter/admin, dan tombol keluar
 * - profil_edit: ubah nama lengkap dan nomor HP
 * - profil_shelter: formulir pengajuan upgrade akun menjadi shelter
 */
?>
<?php if ($page === 'profil'): ?>
  <h1 class="text-2xl font-bold">Profil</h1>
  <p class="text-slate-500 mb-4"><?= e($me['nama_lengkap']) ?> &middot; <?= e(lbl($role)) ?></p>

  <div class="max-w-xl flex flex-col gap-3">
    <?php
      $menuItem = fn($h, $ic, $t, $x = '') => '<a href="?p=' . $h . '" class="box flex items-center gap-3 hover:border-primary">'
        . '<i data-lucide="' . $ic . '" class="w-5 h-5 text-primary"></i>'
        . '<span class="flex-1 font-semibold">' . $t . '</span>' . $x
        . '<i data-lucide="chevron-right" class="w-5 h-5 text-slate-400"></i></a>';

      echo $menuItem('profil_edit', 'pencil', 'Edit profil');
      if ($role === 'user') {
        echo $menuItem('profil_shelter', 'store', 'Ajukan jadi shelter', $shelter ? badge($shelter['status_verifikasi']) : '');
      }
      if ($role === 'shelter') {
        echo $menuItem('shelter', 'layout-dashboard', 'Panel shelter');
      }
      if ($role === 'admin') {
        echo $menuItem('admin', 'shield-check', 'Panel admin');
      }
    ?>
    <?= F('logout') ?>
      <button class="box w-full flex items-center gap-3 text-red-600 font-semibold text-left">
        <i data-lucide="log-out" class="w-5 h-5"></i>Keluar
      </button>
    </form>
  </div>

<?php elseif ($page === 'profil_edit'): ?>
  <a href="?p=profil" class="inline-flex items-center gap-1 text-primary font-semibold mb-3">
    <i data-lucide="arrow-left" class="w-4 h-4"></i>Kembali
  </a>
  <div class="max-w-md box">
    <h1 class="text-xl font-bold">Edit profil</h1>
    <?= F('profil') ?>
      <label class="lbl">Nama lengkap</label>
      <input class="inp" name="nama" value="<?= e($me['nama_lengkap']) ?>" required>

      <label class="lbl">Email</label>
      <input class="inp bg-slate-100" value="<?= e($me['email']) ?>" disabled>

      <label class="lbl">No HP</label>
      <input class="inp" name="no_hp" value="<?= e($me['no_hp']) ?>">

      <button class="btn btn-p w-full mt-4">Simpan</button>
    </form>
  </div>

<?php else: ?>
  <a href="?p=profil" class="inline-flex items-center gap-1 text-primary font-semibold mb-3">
    <i data-lucide="arrow-left" class="w-4 h-4"></i>Kembali
  </a>
  <div class="max-w-md box">
    <h1 class="text-xl font-bold">Ajukan jadi shelter</h1>
    <?php if ($role === 'user' && (!$shelter || $shelter['status_verifikasi'] === 'rejected')): ?>
      <?php if ($shelter): ?>
        <p class="p-2 rounded-pet bg-red-50 text-red-700 text-sm my-2">
          Pengajuan sebelumnya ditolak: <?= e($shelter['alasan_tolak']) ?>. Perbaiki data lalu ajukan lagi.
        </p>
      <?php endif; ?>

      <?= F('apply_shelter', 'enctype="multipart/form-data"') ?>
        <label class="lbl">Nama shelter</label>
        <input class="inp" name="nama_shelter" required value="<?= e($shelter['nama_shelter'] ?? '') ?>">

        <label class="lbl">Alamat lengkap</label>
        <textarea class="inp" name="alamat" rows="3" required><?= e($shelter['alamat'] ?? '') ?></textarea>

        <label class="lbl">Dokumen legalitas (PDF, JPG, PNG; maks 3 MB)</label>
        <input class="inp" type="file" name="dokumen" accept=".pdf,.jpg,.jpeg,.png" required>

        <button class="btn btn-a w-full mt-4">Kirim pengajuan</button>
      </form>
    <?php elseif ($shelter): ?>
      <p class="mt-2">Status pengajuan: <?= badge($shelter['status_verifikasi']) ?></p>
      <p class="text-sm text-slate-500 mt-1">
        <?= $shelter['status_verifikasi'] === 'pending'
          ? 'Admin sedang memeriksa data Anda.'
          : 'Akun Anda sudah menjadi shelter. Buka Panel shelter dari menu Profil.' ?>
      </p>
    <?php else: ?>
      <p class="text-sm text-slate-500 mt-2">Akun ini tidak perlu mengajukan diri sebagai shelter.</p>
    <?php endif; ?>
  </div>
<?php endif; ?>

```

File: views\pages\katalog.php:
```
<?php
/**
 * Halaman Katalog
 * Menyediakan pencarian kata kunci (LIKE) untuk menyaring daftar
 * kampanye donasi (active/closed) dan daftar hewan adopsi (active).
 */
$kw = trim($_GET['q'] ?? '');
$kk = "%$kw%";
?>
<h1 class="text-2xl font-bold mb-3">Katalog</h1>

<!-- Form Pencarian Katalog -->
<form method="get" class="flex gap-2 mb-2">
  <input type="hidden" name="p" value="katalog">
  <input class="inp" name="q" value="<?= e($kw) ?>" placeholder="Cari nama hewan, ras, judul kampanye, atau shelter">
  <button class="btn btn-p">Cari</button>
</form>

<!-- Daftar Kampanye Donasi -->
<?php $daftarKampanye = q(KAMP . " WHERE k.status_tayang IN('active','closed') AND (k.judul LIKE ? OR s.nama_shelter LIKE ?) ORDER BY k.status_tayang,k.kampanye_id DESC", [$kk, $kk])->fetchAll(); ?>
<h2 class="t">Kampanye donasi</h2>
<div class="gridc">
  <?php
    foreach ($daftarKampanye as $k) {
      kartuKampanye($k);
    }
    if (!$daftarKampanye) {
      echo '<p class="text-slate-500">Tidak ada kampanye yang cocok.</p>';
    }
  ?>
</div>

<!-- Daftar Hewan Adopsi -->
<?php $daftarHewan = q(HWN . " WHERE h.status_tayang='active' AND (h.nama_hewan LIKE ? OR h.spesies_ras LIKE ? OR s.nama_shelter LIKE ?) ORDER BY h.status_adopsi='diadopsi',h.hewan_id DESC", [$kk, $kk, $kk])->fetchAll(); ?>
<h2 class="t">Hewan untuk diadopsi</h2>
<div class="gridc">
  <?php
    foreach ($daftarHewan as $h) {
      kartuHewan($h);
    }
    if (!$daftarHewan) {
      echo '<p class="text-slate-500">Tidak ada hewan yang cocok.</p>';
    }
  ?>
</div>

```

File: views\pages\home.php:
```
<?php
/**
 * Halaman Beranda (Home)
 * - Jika tamu ($me === null): menampilkan landing page ajakan masuk/daftar.
 * - Jika sudah login: menampilkan sapaan, 3 kampanye donasi paling mendesak
 *   (rasio dana terkumpul terendah), dan 3 hewan siap adopsi.
 */
?>
<?php if (!$me): ?>
  <!-- Tampilan Landing Page untuk Tamu -->
  <section class="text-center py-16 max-w-2xl mx-auto">
    <h1 class="text-3xl md:text-5xl font-bold mb-4">Bantu mereka menemukan kehidupan yang lebih baik</h1>
    <p class="text-slate-600 text-lg mb-8">
      Donasi dan adopsi hewan terlantar lewat shelter yang sudah diverifikasi. Masuk atau daftar untuk mulai.
    </p>
    <div class="flex gap-3 justify-center">
      <a href="?p=login" class="btn btn-p">Masuk</a>
      <a href="?p=register" class="btn btn-o">Daftar</a>
    </div>
  </section>
<?php else: ?>
  <!-- Tampilan Beranda untuk Pengguna Login -->
  <h1 class="text-2xl font-bold">Halo, <?= e(explode(' ', $me['nama_lengkap'])[0]) ?></h1>
  <p class="text-slate-500">Mereka yang paling membutuhkan bantuan saat ini.</p>

  <!-- 3 Kampanye Donasi Paling Mendesak -->
  <h2 class="t">Donasi yang mendesak</h2>
  <div class="gridc">
    <?php
      $kampanyeMendesak = q("SELECT * FROM (" . KAMP . " WHERE k.status_tayang='active') x ORDER BY terkumpul/target_dana ASC LIMIT 3")->fetchAll();
      foreach ($kampanyeMendesak as $k) {
        kartuKampanye($k);
      }
      if (!$kampanyeMendesak) {
        echo '<p class="text-slate-500">Belum ada kampanye.</p>';
      }
    ?>
  </div>

  <!-- 3 Hewan Siap Adopsi -->
  <h2 class="t">Hewan yang butuh rumah</h2>
  <div class="gridc">
    <?php
      $hewanTersedia = q(HWN . " WHERE h.status_tayang='active' AND h.status_adopsi='tersedia' ORDER BY h.hewan_id ASC LIMIT 3")->fetchAll();
      foreach ($hewanTersedia as $h) {
        kartuHewan($h);
      }
      if (!$hewanTersedia) {
        echo '<p class="text-slate-500">Belum ada hewan.</p>';
      }
    ?>
  </div>
<?php endif; ?>

```

File: views\pages\donasi.php:
```
<?php
/**
 * Halaman Alur Donasi 3 Langkah (donasi -> bayar -> sukses)
 * - donasi: memilih nominal & metode pembayaran
 * - bayar: halaman simulasi payment gateway
 * - sukses: konfirmasi donasi berhasil dicatat
 */
?>
<?php if ($page === 'donasi'): ?>
  <?php
    $k = q(KAMP . " WHERE k.kampanye_id=? AND k.status_tayang='active'", [$id])->fetch();
    if (!$k):
  ?>
    <p>Kampanye tidak tersedia. <a class="text-primary font-semibold" href="?p=katalog">Kembali ke katalog</a></p>
  <?php else: ?>
    <h1 class="text-2xl font-bold mb-3">Donasi</h1>
    <div class="two">
      <div><?php kartuKampanye($k); ?></div>
      <div class="box">
        <h2 class="text-lg font-bold">Langkah 1 dari 3: nominal dan metode</h2>
        <?= F('start_donasi') ?>
          <input type="hidden" name="id" value="<?= $k['kampanye_id'] ?>">

          <label class="lbl">Nominal donasi</label>
          <select class="inp" data-sync-target="nm">
            <option value="">Pilih cepat</option>
            <?php foreach ([10000, 25000, 50000, 100000, 250000] as $n): ?>
              <option value="<?= $n ?>"><?= rp($n) ?></option>
            <?php endforeach; ?>
          </select>
          <input id="nm" class="inp mt-2" type="number" name="nominal" min="10000" step="1000" placeholder="Atau tulis nominal (minimal 10.000)" required>

          <label class="lbl">Metode pembayaran</label>
          <?php foreach ($METODE as $i => $m): ?>
            <label class="flex gap-2 items-center py-1">
              <input type="radio" name="metode" value="<?= $m ?>"<?= $i ? '' : ' checked' ?>> <?= $m ?>
            </label>
          <?php endforeach; ?>

          <button class="btn btn-p w-full mt-3">Lanjut ke pembayaran</button>
        </form>
      </div>
    </div>
  <?php endif; ?>

<?php elseif ($page === 'bayar'): ?>
  <?php
    $t = q("SELECT t.*,k.judul FROM transaksi_donasi t JOIN kampanye_donasi k USING(kampanye_id) WHERE donasi_id=? AND user_id=? AND status_bayar='pending'", [$id, $me['user_id']])->fetch();
    if (!$t):
  ?>
    <p>Tidak ada pembayaran yang menunggu. <a class="text-primary font-semibold" href="?p=riwayat">Lihat riwayat</a></p>
  <?php else: ?>
    <div class="max-w-lg mx-auto box">
      <h2 class="text-xl font-bold mb-2">Langkah 2 dari 3: selesaikan pembayaran</h2>
      <p>Donasi untuk <b><?= e($t['judul']) ?></b></p>

      <table class="w-full my-3 text-left">
        <tr><th class="py-1">Nominal</th><td><?= rp($t['nominal']) ?></td></tr>
        <tr><th class="py-1">Metode</th><td><?= e($t['metode']) ?></td></tr>
        <tr>
          <th class="py-1"><?= $t['metode'] === 'Transfer Bank' ? 'Virtual account' : ($t['metode'] === 'E-Wallet' ? 'Nomor e-wallet tujuan' : 'Kode QRIS') ?></th>
          <td><?= $t['metode'] === 'QRIS' ? 'QR-SIMULASI-' . $t['donasi_id'] : '88080' . str_pad($t['donasi_id'], 10, '0', STR_PAD_LEFT) ?></td>
        </tr>
      </table>

      <p class="text-sm text-slate-500 mb-3">
        Ini simulasi. Tidak ada uang sungguhan yang berpindah. Tekan tombol di bawah untuk menganggap pembayaran sudah dilakukan.
      </p>

      <?= F('pay') ?>
        <input type="hidden" name="id" value="<?= $t['donasi_id'] ?>">
        <div class="flex gap-2">
          <button name="hasil" value="success" class="btn btn-p flex-1">Simulasikan pembayaran</button>
          <button name="hasil" value="failed" class="btn btn-o">Batalkan</button>
        </div>
      </form>
    </div>
  <?php endif; ?>

<?php else: ?>
  <?php
    $t = q("SELECT t.*,k.judul FROM transaksi_donasi t JOIN kampanye_donasi k USING(kampanye_id) WHERE donasi_id=? AND user_id=? AND status_bayar='success'", [$id, $me['user_id']])->fetch();
    if ($t):
  ?>
    <div class="max-w-lg mx-auto box text-center">
      <h2 class="text-xl font-bold mb-2">Langkah 3 dari 3: donasi berhasil</h2>
      <p>Terima kasih. Donasi <b><?= rp($t['nominal']) ?></b> untuk <b><?= e($t['judul']) ?></b> sudah tercatat.</p>
      <div class="flex gap-2 justify-center mt-4">
        <a class="btn btn-p" href="?p=riwayat">Lihat riwayat</a>
        <a class="btn btn-o" href="?p=katalog">Kembali ke katalog</a>
      </div>
    </div>
  <?php else: ?>
    <p>Data tidak ditemukan.</p>
  <?php endif; ?>
<?php endif; ?>

```

File: views\pages\auth.php:
```
<?php
/**
 * Halaman Autentikasi (Login & Register)
 * Menampilkan formulir masuk atau pendaftaran akun baru sesuai nilai $page.
 */
?>
<?php if ($page === 'login'): ?>
  <div class="max-w-md mx-auto box mt-6">
    <h1 class="text-2xl font-bold mb-2">Masuk</h1>
    <?= F('login') ?>
      <label class="lbl">Email</label>
      <input class="inp" type="email" name="email" required>

      <label class="lbl">Password</label>
      <input class="inp" type="password" name="password" required>

      <button class="btn btn-p w-full mt-5">Masuk</button>
    </form>
    <p class="text-sm text-slate-500 mt-4 text-center">
      Belum punya akun? <a class="text-primary font-semibold" href="?p=register">Daftar</a>
    </p>
  </div>
<?php else: ?>
  <div class="max-w-md mx-auto box mt-6">
    <h1 class="text-2xl font-bold mb-2">Daftar</h1>
    <?= F('register') ?>
      <label class="lbl">Nama lengkap</label>
      <input class="inp" name="nama" required>

      <label class="lbl">Email</label>
      <input class="inp" type="email" name="email" required>

      <label class="lbl">Password (minimal 6 karakter)</label>
      <input class="inp" type="password" name="password" minlength="6" required>

      <button class="btn btn-a w-full mt-5">Daftar</button>
    </form>
    <p class="text-sm text-slate-500 mt-4 text-center">
      Sudah punya akun? <a class="text-primary font-semibold" href="?p=login">Masuk</a>
    </p>
  </div>
<?php endif; ?>

```

File: views\pages\adopsi.php:
```
<?php
/**
 * Halaman Detail Hewan & Pengajuan Adopsi
 * Menampilkan galeri multi-foto hewan, deskripsi kondisi/karakter,
 * serta formulir pengajuan adopsi (nomor telepon, unggah berkas, catatan).
 */
$h = q(HWN . " WHERE h.hewan_id=? AND h.status_tayang='active' AND h.status_adopsi<>'diadopsi'", [$id])->fetch();
if (!$h):
?>
  <p>Hewan ini tidak tersedia. <a class="text-primary font-semibold" href="?p=katalog">Kembali ke katalog</a></p>
<?php else: ?>
  <?php $fo = q("SELECT path FROM hewan_foto WHERE hewan_id=? ORDER BY foto_id", [$id])->fetchAll(PDO::FETCH_COLUMN); ?>
  <h1 class="text-2xl font-bold"><?= e($h['nama_hewan']) ?></h1>
  <p class="text-slate-500 mb-3"><?= e($h['spesies_ras']) ?> &middot; Shelter <?= e($h['nama_shelter']) ?></p>

  <div class="two">
    <!-- Kolom Kiri: Galeri Foto & Deskripsi Kondisi -->
    <div>
      <div class="grid grid-cols-2 gap-2">
        <?php foreach ($fo as $i => $x): ?>
          <a href="<?= e($x) ?>" target="_blank" class="<?= $i === 0 ? 'col-span-2' : '' ?> block rounded-pet overflow-hidden bg-slate-100">
            <img src="<?= e($x) ?>" alt="Foto <?= e($h['nama_hewan']) ?>" class="w-full <?= $i === 0 ? 'h-64' : 'h-32' ?> object-cover">
          </a>
        <?php endforeach; ?>
        <?php if (!$fo): ?>
          <p class="text-slate-500 col-span-2">Belum ada foto.</p>
        <?php endif; ?>
      </div>

      <div class="box mt-4">
        <h2 class="font-bold mb-1">Kondisi dan karakter</h2>
        <p class="text-slate-600"><?= nl2br(e($h['deskripsi_kondisi'])) ?></p>
      </div>
    </div>

    <!-- Kolom Kanan: Formulir Pengajuan Adopsi -->
    <div class="box">
      <h2 class="text-lg font-bold">Ajukan adopsi</h2>
      <p class="text-sm text-slate-500">
        Shelter akan meninjau pengajuan dan memilih calon pengadopsi. Hasilnya muncul di Riwayat.
      </p>

      <?= F('adopsi', 'enctype="multipart/form-data"') ?>
        <input type="hidden" name="id" value="<?= $h['hewan_id'] ?>">

        <label class="lbl">Nomor telepon</label>
        <input class="inp" name="no_hp" inputmode="tel" value="<?= e($me['no_hp']) ?>" required>

        <label class="lbl">Berkas pendukung (KTP atau surat pernyataan; PDF, JPG, PNG; maks 3 MB)</label>
        <input class="inp" type="file" name="berkas" accept=".pdf,.jpg,.jpeg,.png" required>

        <label class="lbl">Catatan untuk shelter (opsional)</label>
        <textarea class="inp" name="catatan" rows="3"></textarea>

        <button class="btn btn-a w-full mt-4">Kirim pengajuan adopsi</button>
      </form>
    </div>
  </div>
<?php endif; ?>

```

File: views\pages\admin.php:
```
<?php
/**
 * Halaman Panel Admin
 * Khusus akun dengan role 'admin':
 * - 4 kartu metrik interaktif yang membuka detail:
 *   1. Pengguna (daftar seluruh akun & hapus akun user)
 *   2. Shelter aktif (daftar mitra terverifikasi)
 *   3. Aktivitas dana terkumpul (chart per tanggal & shelter + hover detail donatur)
 *   4. Hewan teradopsi (hewan, pengadopsi, & shelter asal)
 * - Verifikasi pengajuan shelter baru, moderasi konten, dan takedown konten tayang
 */

// Mengambil data untuk 4 panel detail admin
$daftarPengguna = q("SELECT user_id,nama_lengkap,email,no_hp,role,created_at FROM users ORDER BY user_id DESC")->fetchAll();

$daftarShelterAktif = q(
  "SELECT s.*,u.nama_lengkap,u.email,u.no_hp,
          (SELECT COUNT(*) FROM hewan h WHERE h.shelter_id=s.shelter_id) total_hewan,
          (SELECT COUNT(*) FROM kampanye_donasi k WHERE k.shelter_id=s.shelter_id) total_kampanye
   FROM shelters s
   JOIN users u USING(user_id)
   WHERE s.status_verifikasi='approved'
   ORDER BY s.shelter_id DESC"
)->fetchAll();

$aktivitasDonasi = q(
  "SELECT t.donasi_id,t.nominal,t.metode,t.tgl_donasi,DATE(t.tgl_donasi) tanggal,
          u.nama_lengkap donatur,u.email donatur_email,
          k.judul kampanye,s.nama_shelter shelter_penerima
   FROM transaksi_donasi t
   JOIN users u USING(user_id)
   JOIN kampanye_donasi k USING(kampanye_id)
   JOIN shelters s USING(shelter_id)
   WHERE t.status_bayar='success'
   ORDER BY t.tgl_donasi ASC"
)->fetchAll();

$hewanTeradopsi = q(
  "SELECT h.hewan_id,h.nama_hewan,h.spesies_ras,
          s.nama_shelter,
          a.nama_lengkap pengadopsi,a.email email_pengadopsi,a.no_hp hp_pengadopsi,
          (SELECT tgl_pengajuan FROM pengajuan_adopsi p
           WHERE p.hewan_id=h.hewan_id AND p.status_pengajuan='disetujui'
           ORDER BY adopsi_id DESC LIMIT 1) tgl_disetujui
   FROM hewan h
   JOIN shelters s USING(shelter_id)
   LEFT JOIN users a ON a.user_id=h.adopter_id
   WHERE h.status_adopsi='diadopsi'
   ORDER BY h.hewan_id DESC"
)->fetchAll();

$totalDana = array_sum(array_column($aktivitasDonasi, 'nominal'));

$statistik = [
  ['pengguna', 'Pengguna',        count($daftarPengguna),        'users'],
  ['shelter',  'Shelter aktif',   count($daftarShelterAktif),    'store'],
  ['dana',     'Dana terkumpul',  rp($totalDana),                'bar-chart-3'],
  ['adopsi',   'Hewan teradopsi', count($hewanTeradopsi),        'heart-handshake'],
];
$tabAktif = $_GET['tab'] ?? 'pengguna';
if (!in_array($tabAktif, ['pengguna', 'shelter', 'dana', 'adopsi'])) {
  $tabAktif = 'pengguna';
}
?>
<h1 class="text-2xl font-bold mb-3">Panel admin</h1>

<!-- 4 Kartu Metrik Interaktif (Klik untuk membuka detail di bawahnya) -->
<div class="grid grid-cols-2 md:grid-cols-4 gap-3">
  <?php foreach ($statistik as $s): $aktif = $tabAktif === $s[0]; ?>
    <button type="button"
            data-admin-tab="<?= $s[0] ?>"
            class="box text-left transition hover:border-primary cursor-pointer <?= $aktif ? 'ring-2 ring-primary border-primary' : '' ?>">
      <div class="flex items-center justify-between gap-2 mb-1">
        <b class="text-lg sm:text-xl block truncate"><?= $s[2] ?></b>
        <i data-lucide="<?= $s[3] ?>" class="w-5 h-5 text-primary shrink-0"></i>
      </div>
      <span class="text-sm text-slate-500 block"><?= $s[1] ?></span>
      <span class="text-xs text-primary font-semibold mt-1 block">Lihat detail</span>
    </button>
  <?php endforeach; ?>
</div>

<!-- Wadah Detail dari 4 Kartu Statistik -->
<section class="mt-5 box">

  <!-- 1. PANEL PENGGUNA -->
  <div data-admin-panel="pengguna" class="<?= $tabAktif === 'pengguna' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Daftar seluruh pengguna</h2>
        <p class="text-sm text-slate-500">Kelola akun pengguna terdaftar atau hapus akun yang bermasalah.</p>
      </div>
      <span class="bdg"><?= count($daftarPengguna) ?> akun</span>
    </div>

    <?php if (!$daftarPengguna): ?>
      <p class="text-slate-500">Belum ada pengguna.</p>
    <?php else: ?>
      <!-- Tampilan Kartu untuk Handphone -->
      <div class="space-y-3 md:hidden">
        <?php foreach ($daftarPengguna as $u): ?>
          <div class="item mb-0">
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <b class="block truncate"><?= e($u['nama_lengkap']) ?></b>
                <p class="text-sm text-slate-500 truncate"><?= e($u['email']) ?></p>
                <p class="text-xs text-slate-400 mt-0.5">
                  <?= $u['no_hp'] ? e($u['no_hp']) . ' &middot; ' : '' ?>Daftar <?= e($u['created_at']) ?>
                </p>
              </div>
              <span class="bdg shrink-0"><?= e(lbl($u['role'])) ?></span>
            </div>
            <?php if ((int)$u['user_id'] !== (int)$me['user_id']): ?>
              <div class="mt-2 pt-2 border-t border-slate-100 flex justify-end">
                <?= F('hapus_user', 'data-confirm="Hapus akun ' . e($u['nama_lengkap']) . '? Semua data terkait juga akan terhapus."') ?>
                  <input type="hidden" name="id" value="<?= $u['user_id'] ?>">
                  <button class="btn btn-d sm">Hapus akun</button>
                </form>
              </div>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Tampilan Tabel untuk Desktop -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-sm">
          <tr class="text-slate-500 border-b">
            <th class="p-2">Nama</th>
            <th class="p-2">Email</th>
            <th class="p-2">No HP</th>
            <th class="p-2">Peran</th>
            <th class="p-2">Terdaftar</th>
            <th class="p-2 text-right">Aksi</th>
          </tr>
          <?php foreach ($daftarPengguna as $u): ?>
            <tr class="border-b last:border-b-0">
              <td class="p-2 font-semibold"><?= e($u['nama_lengkap']) ?></td>
              <td class="p-2 text-slate-600"><?= e($u['email']) ?></td>
              <td class="p-2 text-slate-600"><?= e($u['no_hp'] ?: '-') ?></td>
              <td class="p-2"><span class="bdg"><?= e(lbl($u['role'])) ?></span></td>
              <td class="p-2 text-slate-500"><?= e($u['created_at']) ?></td>
              <td class="p-2 text-right">
                <?php if ((int)$u['user_id'] === (int)$me['user_id']): ?>
                  <span class="text-xs text-slate-400">Akun aktif</span>
                <?php else: ?>
                  <?= F('hapus_user', 'data-confirm="Hapus akun ' . e($u['nama_lengkap']) . '? Semua data terkait juga akan terhapus."') ?>
                    <input type="hidden" name="id" value="<?= $u['user_id'] ?>">
                    <button class="btn btn-d sm">Hapus</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <!-- 2. PANEL SHELTER AKTIF -->
  <div data-admin-panel="shelter" class="<?= $tabAktif === 'shelter' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Daftar shelter aktif</h2>
        <p class="text-sm text-slate-500">Mitra penampungan yang telah diverifikasi dan aktif mengelola adopsi/donasi.</p>
      </div>
      <span class="bdg"><?= count($daftarShelterAktif) ?> shelter</span>
    </div>

    <?php if (!$daftarShelterAktif): ?>
      <p class="text-slate-500">Belum ada shelter aktif.</p>
    <?php else: ?>
      <div class="grid gap-3 md:grid-cols-2">
        <?php foreach ($daftarShelterAktif as $s): ?>
          <div class="item mb-0">
            <div class="flex items-start justify-between gap-2">
              <div>
                <b class="text-base"><?= e($s['nama_shelter']) ?></b>
                <p class="text-sm text-slate-500">Pengelola: <?= e($s['nama_lengkap']) ?> (<?= e($s['email']) ?>)</p>
              </div>
              <?= badge($s['status_verifikasi']) ?>
            </div>
            <p class="text-sm text-slate-600 mt-1"><?= e($s['alamat']) ?></p>
            <div class="flex flex-wrap items-center justify-between gap-2 mt-2 pt-2 border-t border-slate-100 text-xs">
              <span class="text-slate-500">
                <?= (int)$s['total_hewan'] ?> hewan &middot; <?= (int)$s['total_kampanye'] ?> kampanye
              </span>
              <a class="text-primary font-semibold" target="_blank" href="<?= e($s['dokumen_bukti']) ?>">
                Lihat dokumen legalitas
              </a>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- 3. PANEL AKTIVITAS DANA TERKUMPUL (CHART + RINCIAN PER TANGGAL) -->
  <div data-admin-panel="dana" class="<?= $tabAktif === 'dana' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Aktivitas dana terkumpul per tanggal</h2>
        <p class="text-sm text-slate-500">
          Arahkan kursor (hover) pada grafik untuk melihat shelter penerima dan akun donatur.
        </p>
      </div>
      <span class="bdg"><?= rp($totalDana) ?></span>
    </div>

    <?php if (!$aktivitasDonasi): ?>
      <p class="text-slate-500">Belum ada transaksi donasi yang berhasil.</p>
    <?php else: ?>
      <!-- Grafik Batang Interaktif per Tanggal & Shelter -->
      <div class="relative w-full h-64 sm:h-72 mb-5">
        <canvas id="donationChart"></canvas>
      </div>
      <script type="application/json" id="donationChartData"><?= json_encode($aktivitasDonasi, JSON_UNESCAPED_UNICODE) ?></script>

      <!-- Rincian Transaksi (Responsif untuk HP & Desktop) -->
      <h3 class="font-bold text-sm text-slate-600 mb-2">Rincian transaksi berhasil</h3>
      <div class="space-y-2 md:hidden">
        <?php foreach (array_reverse($aktivitasDonasi) as $d): ?>
          <div class="item mb-0">
            <div class="flex justify-between gap-2">
              <b><?= rp($d['nominal']) ?></b>
              <span class="bdg"><?= e($d['metode']) ?></span>
            </div>
            <p class="text-sm text-slate-600 mt-1">
              Donatur: <b><?= e($d['donatur']) ?></b> (<?= e($d['donatur_email']) ?>)
            </p>
            <p class="text-sm text-slate-500">
              Penerima: <b><?= e($d['shelter_penerima']) ?></b> &middot; <?= e($d['kampanye']) ?>
            </p>
            <p class="text-xs text-slate-400 mt-1"><?= e($d['tgl_donasi']) ?></p>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-sm">
          <tr class="text-slate-500 border-b">
            <th class="p-2">Tanggal</th>
            <th class="p-2">Akun Donatur</th>
            <th class="p-2">Shelter Penerima</th>
            <th class="p-2">Kampanye</th>
            <th class="p-2">Metode</th>
            <th class="p-2 text-right">Nominal</th>
          </tr>
          <?php foreach (array_reverse($aktivitasDonasi) as $d): ?>
            <tr class="border-b last:border-b-0">
              <td class="p-2 text-slate-500"><?= e($d['tgl_donasi']) ?></td>
              <td class="p-2">
                <b><?= e($d['donatur']) ?></b><br>
                <span class="text-xs text-slate-400"><?= e($d['donatur_email']) ?></span>
              </td>
              <td class="p-2 font-semibold"><?= e($d['shelter_penerima']) ?></td>
              <td class="p-2 text-slate-600"><?= e($d['kampanye']) ?></td>
              <td class="p-2"><span class="bdg"><?= e($d['metode']) ?></span></td>
              <td class="p-2 text-right font-bold text-primary"><?= rp($d['nominal']) ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
  </div>

  <!-- 4. PANEL HEWAN TERADOPSI -->
  <div data-admin-panel="adopsi" class="<?= $tabAktif === 'adopsi' ? '' : 'hidden' ?>">
    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
      <div>
        <h2 class="text-lg font-bold">Daftar hewan yang sudah teradopsi</h2>
        <p class="text-sm text-slate-500">Menampilkan hewan, pengguna pengadopsi, dan shelter pembuka adopsi.</p>
      </div>
      <span class="bdg"><?= count($hewanTeradopsi) ?> hewan</span>
    </div>

    <?php if (!$hewanTeradopsi): ?>
      <p class="text-slate-500">Belum ada hewan yang teradopsi.</p>
    <?php else: ?>
      <!-- Tampilan Kartu untuk Handphone -->
      <div class="space-y-3 md:hidden">
        <?php foreach ($hewanTeradopsi as $h): ?>
          <div class="item mb-0">
            <div class="flex items-start justify-between gap-2">
              <div>
                <b><?= e($h['nama_hewan']) ?></b>
                <p class="text-xs text-slate-500"><?= e($h['spesies_ras']) ?></p>
              </div>
              <span class="bdg bg-primary text-white">Diadopsi</span>
            </div>
            <p class="text-sm text-slate-600 mt-2">
              Pengadopsi: <b><?= e($h['pengadopsi'] ?: 'Tidak diketahui') ?></b>
              <?= $h['email_pengadopsi'] ? ' (' . e($h['email_pengadopsi']) . ')' : '' ?>
            </p>
            <p class="text-sm text-slate-500">
              Shelter asal: <b><?= e($h['nama_shelter']) ?></b>
            </p>
            <?php if ($h['tgl_disetujui']): ?>
              <p class="text-xs text-slate-400 mt-1">Disetujui: <?= e($h['tgl_disetujui']) ?></p>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <!-- Tampilan Tabel untuk Desktop -->
      <div class="hidden md:block overflow-x-auto">
        <table class="w-full text-left text-sm">
          <tr class="text-slate-500 border-b">
            <th class="p-2">Hewan</th>
            <th class="p-2">Pengguna Pengadopsi</th>
            <th class="p-2">Shelter Pembuka Adopsi</th>
            <th class="p-2">Tanggal Disetujui</th>
          </tr>
          <?php foreach ($hewanTeradopsi as $h): ?>
            <tr class="border-b last:border-b-0">
              <td class="p-2">
                <b><?= e($h['nama_hewan']) ?></b><br>
                <span class="text-xs text-slate-500"><?= e($h['spesies_ras']) ?></span>
              </td>
              <td class="p-2">
                <b><?= e($h['pengadopsi'] ?: 'Tidak diketahui') ?></b><br>
                <span class="text-xs text-slate-400">
                  <?= e($h['email_pengadopsi'] ?: '-') ?><?= $h['hp_pengadopsi'] ? ' &middot; ' . e($h['hp_pengadopsi']) : '' ?>
                </span>
              </td>
              <td class="p-2 font-semibold"><?= e($h['nama_shelter']) ?></td>
              <td class="p-2 text-slate-500"><?= e($h['tgl_disetujui'] ?: '-') ?></td>
            </tr>
          <?php endforeach; ?>
        </table>
      </div>
    <?php endif; ?>
  </div>

</section>

<div class="two mt-2">
  <!-- Kolom Kiri: Verifikasi Pengajuan Shelter -->
  <div>
    <h2 class="t">Pengajuan shelter</h2>
    <?php
      $pengajuanShelter = q("SELECT s.*,u.nama_lengkap FROM shelters s JOIN users u USING(user_id) WHERE status_verifikasi='pending'")->fetchAll();
      if (!$pengajuanShelter):
    ?>
      <p class="text-slate-500">Tidak ada pengajuan.</p>
    <?php else: ?>
      <?php foreach ($pengajuanShelter as $s): ?>
        <div class="item">
          <b><?= e($s['nama_shelter']) ?></b> oleh <?= e($s['nama_lengkap']) ?>
          <p class="text-sm text-slate-500"><?= e($s['alamat']) ?></p>
          <a class="text-sm text-primary font-semibold" target="_blank" href="<?= e($s['dokumen_bukti']) ?>">
            Lihat dokumen legalitas
          </a>
          <?= F('shelter_putusan') ?>
            <input type="hidden" name="id" value="<?= $s['shelter_id'] ?>">
            <input class="inp my-2" name="alasan" placeholder="Alasan jika ditolak">
            <div class="flex flex-wrap gap-2">
              <button name="hasil" value="setuju" class="btn btn-p sm">Setujui</button>
              <button name="hasil" value="tolak" class="btn btn-d sm">Tolak</button>
            </div>
          </form>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <!-- Kolom Kanan: Moderasi Konten Hewan & Kampanye -->
  <div>
    <h2 class="t">Moderasi konten</h2>
    <?php
      $jumlahAntrean = 0;
      $antreanModerasi = [
        'hewan'    => "SELECT hewan_id id,nama_hewan judul,deskripsi_kondisi d,nama_shelter FROM hewan JOIN shelters USING(shelter_id) WHERE status_tayang='pending_admin'",
        'kampanye' => "SELECT kampanye_id id,judul,deskripsi d,nama_shelter FROM kampanye_donasi JOIN shelters USING(shelter_id) WHERE status_tayang='pending_admin'",
      ];
      foreach ($antreanModerasi as $j => $sql):
        foreach (q($sql) as $c):
          $jumlahAntrean++;
    ?>
      <div class="item">
        <span class="bdg"><?= lbl($j) ?></span>
        <b><?= e($c['judul']) ?></b>
        <span class="text-sm text-slate-500"><?= e($c['nama_shelter']) ?></span>
        <p class="text-sm"><?= e($c['d']) ?></p>
        <?= F('konten_putusan') ?>
          <input type="hidden" name="id" value="<?= $c['id'] ?>">
          <input type="hidden" name="jenis" value="<?= $j ?>">
          <div class="flex flex-wrap gap-2 mt-2">
            <button name="hasil" value="setuju" class="btn btn-p sm">Tayangkan</button>
            <button name="hasil" value="tolak" class="btn btn-d sm">Tolak</button>
          </div>
        </form>
      </div>
    <?php
        endforeach;
      endforeach;
      if (!$jumlahAntrean) {
        echo '<p class="text-slate-500">Antrean kosong.</p>';
      }
    ?>
  </div>
</div>

<!-- Tabel Takedown Konten Tayang -->
<h2 class="t">Konten tayang (takedown)</h2>
<div class="overflow-x-auto box p-2">
  <table class="w-full text-left text-sm">
    <tr class="text-slate-500">
      <th class="p-2">Jenis</th>
      <th class="p-2">Judul</th>
      <th class="p-2">Shelter</th>
      <th class="p-2"></th>
    </tr>
    <?php
      $kontenTayang = [
        'hewan'    => "SELECT hewan_id id,nama_hewan judul,nama_shelter FROM hewan JOIN shelters USING(shelter_id) WHERE status_tayang='active'",
        'kampanye' => "SELECT kampanye_id id,judul,nama_shelter FROM kampanye_donasi JOIN shelters USING(shelter_id) WHERE status_tayang IN('active','closed')",
      ];
      foreach ($kontenTayang as $j => $sql):
        foreach (q($sql) as $c):
    ?>
      <tr class="border-t">
        <td class="p-2"><?= lbl($j) ?></td>
        <td class="p-2"><?= e($c['judul']) ?></td>
        <td class="p-2"><?= e($c['nama_shelter']) ?></td>
        <td class="p-2 text-right">
          <?= F('takedown', 'data-confirm="Hapus konten ini?"') ?>
            <input type="hidden" name="id" value="<?= $c['id'] ?>">
            <input type="hidden" name="jenis" value="<?= $j ?>">
            <button class="btn btn-d sm">Hapus</button>
          </form>
        </td>
      </tr>
    <?php
        endforeach;
      endforeach;
    ?>
  </table>
</div>

<!-- Chart.js CDN untuk grafik aktivitas donasi admin -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>

```

File: uploads\fe1a8d8813e05c75.webp:
```
RIFF�  WEBPVP8X
      � J VP8   �� �*�K>u8�I$�%�#�����inΩ�`�O����8Fo�#j���W�ͣ�?�C�\(�������0��笒�� �+-zII�OE�<��:;u��(0�Ϡ�
�P��b��H�J�{�{���!������aR��E��AU^�����s�
�?�������]k�s�D#�ڸZ����I�x>B���u����{�~ϵD���/	�z�T�����
P.k���J.����,��/5h��$����WQ]���iiR�_CI��/:�+f|�4�Ό�[?Д�ΒFQ����.D*;�6 E$<�E��������;��=���C�����I���~����j�79RX5��[w��u���([�Y���!�M�U��*��Iļ��P��kp�,�"��V�����[�$�vmLS!���֑i����pi�|�uԄ~���nⴵo=w&]�θU?�$�I������oy)��_�d�C�|�AZF�ڰ�C�6���l�\&_S��OQ���q�����S����h�,-��~��+��o�0b]����HS�+˴����5SF��.��WR �t_ߜ!��	���>���4�L���� ��7�NǵKI�6jc�R��G./��(=|�ᖊ��M�e�T_��(*�1o���Kcɠ�h��"F�p�m��@��� �� Q��I:��g�$�A�z uÒR�����.s7��C� ������JtX1���d��ч� �I���Q�8����,O�^�ސ�Ӭ��/��н��Ra��ܼ^�4������0�/�/�^0���{��kۮ'g���kU=�	�oF5�-���ӚS�xH��)��N&ur����"��0YZ��Z.���X�Q<�*h�7�Z�Ƒ���zU>�����l��<H��G��{p��������e�LL)y ΄YS`gה�����t�ySt���Q]r���~���)���bis�kS�<��)RK/����o�����Ԕu�aH3���^�� ���f3���;�i��&xQ����������4%��C���.�%w�ՐE�4���(v������v�_P��7y")������p�
�둄�$����'A������+���^b��c���&�qa )ؘ!��x�=�HJ�K�4K�^B������~�PDX�P2Zk5�>F5�k�|y�+�d��8*[�jE��$p;7�c52�dH�u�G��H����E��_�n����q�i�K�Ͷ���r�))�s����j�EݖB��=2~:�\c/�:�<��)�c��ѹQ��#"f�<euV�kjcZR��讁�.���3����V"��T�H�o����(�������Q�њ  ��o�'/�t��KΑ�*���M��t�a�j+�~.�h �Ѭ���ћCo����r�竏2�+���6�9KD���&-C��+�}�����ȗ�h�*��� f,��⾺��O��rO�m�i�����1�,�Ｚ��+0u@�G�z�~ύ9̪�Ts�����O������E����rh�	�"����;=+B�������z��/�0ME���� 6<�
�&z�u`X3H��u^�ڙ����i��tvT%ടD&/D�nѿ�a�����E��e�-��LI�{������1���Q�`� ������M(���p�S�����9�U��<����/�:Y���Z\����uA�0g�%�T�C����T���g?�<=nX"t�) 2To��U�Ƅ<�S� ��8j��z��&�EATlx��V��%�I�q���'�FY��N4yA�(p<z�1�^�ǿ���b2L���n	��΋��b��	����z@��y��=ۡm)d�n���!&���r�K#��(��,�`DbzY���TrM��D���=�&�Ū,*)�iz����H,�"c�%�,]>�[U��4�@�*Z��d��@@os���J�Q�I�/�wf�+=- �Xg��h��I|G�P;.�g(���z��7�N����>e(�����.�j�٭��B6)�̑�T�#���T�1����2)��8��7���ք���������=�)�"ƽ}9[�B�#;h�����,YB�8_A%5�t3��/T|��юR!5<y:��ۀsdñ�,E�q��aa �\�OI*FQb谿Ȩ~�?���"/=�0�����f��T��_�>\G�#ߘkV进�':�J��fm�g����/w4u7�[&���,n�.c�P��x�Sq���ԓ�!f�����
�Ȉހv���R��̾���O'�"������^y�]r��pd�2��Њ��:K��S��^�9� Gp�v�LАQ7Ȇ!>�bb�?�������&�"�f���'�YVx���@+���@�D�]>vi����I�y꒶��R�o���Uڶ�E3Rnk�[VU��:V�����C�wN�g�R�����5އd�9����¹���W��5o���3a�L� 6������)�/��S�|R4�N�Ϭ��uL����hs7�(vMR-X�O���p�N)���ヤ�+" y3"��h}�m5���� ���k�8Y�kv�2�5E�qv��V���x�^��p�I2�1P�ᲊ�e����I�s6͈�	�(��K��#-Y���)���o��Ѹ��1��k�LB�0� �б�.?g�� _U���Ƈ
�����Y�Ř����K ��,z5�-�CQXE�R�p
�|#�,E_�9F�!9;��_us�5\�R��Q��Z �k���-b�%?�c�6z��Zlb<=��c��>NLK�:����/��m�="���ِ"gt�[�,A���T�����[�o��s��%9G2Ʊ���.Ս�������v�<=��j�9�B�2{Xe�Y%{��Q#��z_��M�v�A��IOzF68m��wzZ5eHQ#NT�v�f��T�i��Q�7F������|�Jp]�<z�di��F����b�Xh�lm���0�[z,����x�J'�gŋ�An�|	��%�!���HQ2���.h����5K�wɟp��w�r෕^�:��>����cı�y��vd��j��+G���
o(�(x�:g�.e�bE���p�����}��EZ�A.���
aG�?A�73�h��o[�~S\�ƚ ���t ��V��3tm�y��f���t8�&�M����P޽N��d� r��3G�	%p�֋չ�O��$+�%2��'Z+�80Vϙ� β$�G'�2?Wq�{�2�O)�
��)�zQ�\�\�.�,rΆ.s��T�E;��ڽ2I���5��MW���t��zPc�R�ʒ�&�ru���Rő���~i\+͉�v�l�k���5[,D@j ���h۹!������E�Ba�$X�2巆;�O�z�D˰6c�r�''��dE2m��q��m�~!�g�/jꭠ>��)@��-}������QZ~��s��s�|���J�Oq�x��!5ݯ$�����u#[��ѐˊ�#[Ԝш�>���O�R�d;qtF��si
��k24:҆S�em'Eh��yr��I/@I��: �{X�!,�_�eN��.�Ah���z
Z���dʈq����S�N25̒�%�h3��#�W>�ȓ��h�
�XG?����I-ONV�,d2}ɂ�1��=!�5��<,QJ~�_�\��5d���|2&\�]��c�xݣm�O��&��;�C���9�bf�Xn�ah1����0�1O�� �xD�ݯ�9���Ql�f<�N�Ti�����X�r�>7�^���!9Q�5��r�+�Ž�#����&ޯ�N%ץe���Zupݘ��Z�r��A�S$pO�rlh��T胸j��H�P-'bE�|��j���e���P���d�����N�*:u�f�����q�bf0�ڭ���yV��t��e�qOE,v�3����I����d^���U��"cY��n;ܡ��_3NUh&����t�5[<�q�\T�"p�Wh}
�P�X-#[�!0H��u��+<��:�-䀲�]��њ���!��[Q�)��N�dl����(�)Es�N��^C�h�#S�$�AH�Eڤ���̾B����Z�E�{ ��(S��g���u��2!��;:��N`�8����~�5� P���,n͵�o�c���Q���t%!�`�p�V%�����d��U� ���u�Ϧ����ѵ/�0ʠ'{|�Vx�~O��!i����4�5��}��+���%�	�����T+���w�Ѯ�'�|o����*���9�f �fы�8���6~o)��8�Vz1�d{�ح����qYġ�05��F+����Z,��oȝK����]7T@>�i+r�L�n��0Da�`u�fB  ��i׀����,_�s��>���fCY�'���\�y�c[���)  �TpEO`_`�7[e��QzDOp���QW��,��
oF�_��I���g?\Eg������i�g��[�9w��/.���Ç���"B���#m Ikj�KCT�Z:w���t��*�t��Kv�!.�.hl+�.�kxXTAу����J��r�a�x��7C�c����9w����%�U��i�rZك�&��]Hn#l�M'd�ڕ�wۮ����Kq�������C�G�Ni!"�j�M��]��:[H7��
���I.����p�0]:�eMGB
?��k�����������@��]���8H%�$#�l8IqhZ �NF����ro�CCd �Z���pºwօa@�*�t� ����R-���YT�D�!���Xn�C��vu�B�sscO����1���l͓��K{#�P�M��.'c��I۲�\T��~@��:5k+��Q��\��ъ�a��c��
���#��RU�%*#�%.z���ZF��
�}7�W����2D����7��kP11���]�g�g_���\�82�y��g�0�i�M��;�@�  ������])^y,lF/.	���z��*6~���X���^�@��~����LN���&�E�\�(��0a��Vn�`;%�N��c9���y�G&u �Z9�9��A a.�Y��2��W4���<�ÐDM�눉��ǂ�����>���ڑ�9"NYB�)��-����@�5��<��,\��?iLȠ��}��8���,�l�K�� �`y"�����s ���`� };y��^�=_/�r�N��=I�����i����u:�;;b�����Wv{ySU,��k����������ْa��/M9�}�����x��^�r)�NE�����9�s�'l����K&+�L��������dmSrV*"	YP�>��)��+���K@&�ڐ^���i�vLu�6��_L[��]e��"Z&�]�滯�񮭣��Dd���=8��2�i`��ğhX�M-���߀��+��=9�T�Yٵ;a=w�Zo@w9��I#ږ�(�7�.��B�B���5M}zY	Uؠ�}�<�^�F,�{�J��L�F��'�TR��Fn��d,AN���q��I��ST�=�la�ς�s�Sq5!��ە$��*1r=�+���$����l�����u�-L돀6��M�(�i�bB��"�"V�+������ȫM6��)���N-�鶧�c��ZC�Ix1����{�S�f�υ�G�Gv��`�-l����]y�D�,�FYw̋ ���HQ�hAtIJV�G ��`���W���>�yS�ȻV��L�@�%ݛ��ϽO���r�kI
�����I�tx�)��(<��� �6�B��������O��t���G��ć6HK�V�e.SOO�t��יC��П�z�_0|��!���I��F���߱����ͭO �ĀY��ahBU�a ��]��Mj�$�b(r��څ���+��|��rw�ar���=��1`;/[$�h&�s�U�\�(����y��	�8�iU^�ZbQ�p((J�1:�h���w���Ć�l��{0~|���k����*�����;�VU   EXIF~   Exif  II*                J       R   (       i�    Z       H      H       �    �  �    K      
```

File: uploads\f44aeb6b4c80a7e4.png:
```
���� � 						
	






	


""jj**<..<t		
		
				

		
	




w�� ��" �� �                                  @P0 ` �p�        @P!0Qaq 1A`"�p��        !1AQ@Paq��0����� `��p��     ��                           x��|xz�w#+2�*        �f�W�Ġ _�l��[�       tz=E�  Wi��e�      M<sI�   6���      x�F0@   �r|�     ��S    �r��     4��    �\��    ��     >m�     �¬�     ��[� 
T  <Cc`     e<�    1�Z�      _���   5�P      ��   5P       �R   ��       �J�  g>�       �P  �ά        ��@  �s�        �ж� H�        dt�� �        m�}  5���        �` �o�        �F؀ �Ā        >�P a�_         �F &�         dtˠ[�         -� �    ��f_�g]��    �Ӯ�0y�    fI7�@<ic�`   	��
��  �-�z d;T   _M�\��   7S�� )��   � t;   �aP Q�   ��{�   	D�  �}l   {�7Ac�P   n�  A   	��(   ��W�   ��  ��   y  �3�   _�5a�   f���  (�   �;��   �N   1���  k$8   �   ϴ�  �j"�  c�   ��  N�R   $s`   jy�  {�UNy�   &2�   cr�  ��)̱   	��   9H   �Y�r�`  �B   <��  C�<�   I(   ,��  =�-r��  �x   5��   Nd\��  �~      N��\��  ��   !Q�  :߼r�   ��  Na�   '{�9O�  ���  $   :�Na�   +ҳ�  �z�   ��#��  u>�  �
   ��@�`   �H@  cs|p   ��jC��   ���@  ��u`   ��b=   #�l@ �&�   ��k��   ӝ� 	�   /�
r�`   +'�� C�    �[p��p   D�CxM<ST    ���Z    =�w;<˯��>�    mz 5��    �|�    �T3�          :^p�         e��`�@         �N�u          =���    ���W�֖��0�@   )���   ��ep ��i���   �Y�v   dH�Y� 
j��   �� y��   2�R`  c��V�  �H� �  ��?�  !�  H�� �?Ӏ ��0   D#  ���  ���  +.��   �F  ��  "�� g{�   H�L ߠ� ��P �d    n@ ��r� no� /t-�    
Ga >݀ ��y {�;P    - %R�  #���@     ���wP  (�	$�     9μ�A�  Ht`�"�     �s�6]�  H|\:�     #>�x   )���     �3�n'�@   G�.��      Ga9��   �A2      �I@   �\�@     ��@    �ܐ     [�ʸ     �c/�    �~��    ��/�    )�o3�     
bS+�   ��&�      �/��    ����      f���  ��s$       V�� 
x�=�       -٢���}��+E��               ��            P   T D   � $  h  $  @  H  �   H @   �      �   @�   @-     �    $� P 	� � @ �� H- 	 � �� $  E�  - 	�� � $Z  � eh H �%�   ��� � Z  � Ih 2  �� d Z 	� � $Z @� �� � 2-     ȴ    �� !� � h �  h -  � Z	  �� �2  C ��  � �   4� �                                ��            �
�    �    �    �  �  � 	   � H   @@   �    - d    Z@    �    �d    �@ B@ �� �  42 �@ �  - ��@ � 2 � � � d �@ [� Z @i h  	� � �   � $ 	�� - �j� �@ i�  2 �@ �@ �� @ �     �    4  �$ hd �$ A h " 4@� $ �@h  H��@  �4 $� �h Hh  �@ g@  	@                             ��   � _R�AFuG� �`����0�i�� ��N�p�����f�6]��m�u��<e�kaL�`�3=�^�KH4�ݎR9���-rNH��i�X��R��~V��q���eM�4�3iV��3K�N�GS8���1�&��*�<��Ҵr$�!�a�t3&ɕ�J���>{�n��@��oE��>s����2[���U�zd�B�Ϋ�����ߍ"���6v3H��+��΢�Η�	T	tL��1�i�V�3�Ŀ��nr����r��j`���@d~�XE-&i�)�s��8b�-����'���G�)�:`����x[�^�-�(g���M�xȼ4N1Nx�Z����2��.7qe���ʮ
��W*>�G���r33d�+��8���->��[��;��n|b�ط��)ۀ�ܒʓl��\��Ff�vm�s���j�歋^;��&�n��\�*�`zJn2���1V����WL�uV�_W�����sl
�<��U��X�w�.�>�z���^8��}^�����]:��}\����d�p&:g��p,��$]���+1�Rmg�9WF��$�2щ�����^>ę���O��n@�Yk#:�vn�Qk$F�F���e��H�8��}�è�c0�6�<���Љk��Z&$E8��Y̒��蒖��}�"d�GPI.���5�Oz^�S=����~s� �|�|N=�X�!�pNcāG�-���1E�"�
@��
 �K�MH�Y��י����7#:�OE��7��ٍ�g��h�/"�6-��"�J+�P7��@��^%fچ��ia���VHB�D�4d���f;�"��8� �ƅ�g��0h4��L����b�pN3B��&/8�e���ɏ!�FY�RPg(�5H�Rx���ue��\��!#������X*7�<r�:'x�E��;��m�|��Ol-5oؘ��p�&��@��7}�
����G�<kmh�R�Q�f�z%)�N<~����q�9�l\}�t��Yi�s�zm�S���^�2\�� >�\��	�{f?Ε��'�C{UF��~�|� ��n\g�������8B#o�g���L�~ou9�_Ĉ�춳�}� >d&Ne~^_ğ����� 1���?��  �o����  �~�{�c�Ǆ��L�8�� �f�h������#4A�x�9� ���9�<�g�M�	�'O��G��www�.F�#3v�E9͔٣��m�9 @H�fD\D� ��� ?� `���e��l�At��~0kdQ>������p���Q;'�B� o�n��y{�=�LQ걲�=�LQ��ge�{����[-m����zP�S�{�����.���������J���6
S�=����̥?�z2�O�O���?	Tz��ZUQ}|=<D�|O�u��A��t��� �i����J|�G���sŐ�H�����꺅����,G�j��dF�/Yx���&�x�G��I�d���4-,8�Ù��Z�M9�9.x��ǩ4��i�q%����s6��Sc7{��kc��M1�{�2�7������k�÷	�'1�f=�&9�L��n31�������g��&f���������y�������O�n�O�nNs7f��w�ى�P�Q������c̶���v~��	4����ʩq?ۅ��Q����k�aeW0�UŇ�sX�O �V&��n���O���Z�+"7At�����vW��p~W��b~Q�G��s�����1��]6S�,�EԎ�u��n�Eu"=X�}3)3���+�f���=O�f8}&�@D��xΤ�=I��$�i4��Gu��M�)<ū�M�u#��@�&����<Clu���y�{j;D���T��=�"%I�]Sj|G��y�Vc�m��g�����ݹ�ʫ�^�K�ouIȫ���}E5¡�Ri��u"�ﶤ����<\�R[�W	�/���t|t�?�%I�>������ ߝo�=��Mkt��t�y�?���&�e���w�"7O=���n�O,��/�<�2���;#��lW?󳕱GDvGU��_�� ?���� ?���� ?!� ��6&���¦��oe���,U��``A���j̞�Z��1q���5ͫ��Ʉ��0Av4&�6ti˛
4~�Vɖ/�O\��р�I�R��%�a�%o4`:�h�����Ex���D�)]d�,�w[�
���9����iu�&���/lYnd�@�oS�Q�(� )c�H^��a���� Ĕ� ��A�:� 52MK���$knR�bJ^M�����1%/'�RF��
�&��Q���L��<D2q����� �����׊>l���H���=�JY}%F}9�e�������LB����u}4��2�g,��>c��]W$"��WcTj�*Ѥ��1	q�&@"|5��P90�rh 1
д6�C�B��p@V2q��6 ����8H&��ko/u0,J�Mm��pQ��vG�(�SB�ns��U�.��g��bHb-�V��k�A4��)�{JTA��S�"j��6 ��H��v�M>j�:�P��Z��f� �؁����؀�+l9Okj�:|TP[P�jH�d�)
�<Hԅ�^kc£��ͳu���B���E��A�޸� �[`��ޠ��T��m�߅��)9�c�ߞ�����V�3?���eoL�n���+jf	oD��w��9[T-�@Pu��?�r<��M�y�<�\z6�3r��>��6�d��2��2>	�nta�kJ�[� |0��#qi ���gnR~/,ż����ŝYx!o\��&���1eG�4�p.Q��\$�8�rx��RQ�.�|�EĎ�!혒����/��00&" +��`���WU�O��)xh�(�7b��1�F�����D���ʆ��ç�]��&��THp!�~��<�+W�n58p���QRU�8O&��s1Psj�0�F0�F���%�ш\k�^"�L��s��i� �H�?vh�-�s�b:-�B�\�Al��&��b]k}.�2�L�060u�(V��b�m(	�>3�8� �����(B�y��u*g`�(�
�@.V#��` 	Xf�C+?O������4*0ebWe�$�<�x��eswG�H#dS�������/��l ����@�q�����!L[Y���#�p�N&&�Z�I���Po�J���8JS������n�!�:���@�V��1�)j�A+�����<&Xjn�a��/??t%��p����>0�Іl���wS @�p��S#��Y�w�*��D�Y.1�նLoP�����kO�y�<�3dyy���М��.�-φ]a�'+>a�bՌ�e�W|���7�_�L��{��z��nJ=��19,��{Q�H���v���e��,K�%�"D9� X������ ���S��|0Լ� D�����g��#��V(a%INA�3>���X	s��81 ��dHcW4-Yr#�jZ�1�o-���t>c����[�����Z��*�%������ ?!���� ?!���� ?� ���F��+�Zg!wF��Sf@�¦�>�c�᫥��G���yi��
�D�wV�@?J ��
�n�G2tV��
wV�42��4�@�c,�]���I`�� ��І�J494j_�J:�}��l��P�9��{x���bxh^��i�}��`�"8?Q���*���H�o���� T��� \��\�G״m(v�7�Ǉ��9MNa�����`� �s.^���$2�ȡ!���ن�%���2�<�����r�<Sb]�����2�A��H�d5����J�8�Ǖn���eȺ`/*C">��A����@ �L���%�mS�B˕��8�� ܚ �{��8��*u�@�X�.%���\�$_$Ԉ!��	��x\����X_���������Q&���
���^��(�@tނzڋ} &LYԝ�В�#�u�d��4k�2`�E0�	�`l���8������-��bʏ^c��� ���l��v5 �\�$�$�5�B��xO���@�@�()���I�(IA�0��f=����&��&Xq��@T�$"�S��j�8��6��l�?0�� ���vw��=Đј��s��{\��K��p��.��iE�����#0G��E�b�
�'[��D�va  #�M�3 ���"�j`y�85�F��~��� !Z`�hR��Z-Ģ{C^���p?�3&}��Ϯ`.4� yכ=L4�_�,�A�	<�����T���&@=}�X/��N�L��"E� j;mӂ�Ķ<��@������U�b�������2�q�;ۜ�[ml�?��#�-�Ar` �<~:1"LIS����꧖KC���t�>ē�x��J`A絶a#A2�*�ut߫jғW���� c��졄����2ŌTIl���<`� ᰶQc�NV��v������d#4v��@�A�^��~�9E�\AC���@<��7����\"[9�n] [�������:�b)�����z�fpu�Zr-��u~[�@r6�io�� �fh��ߌt���Q�S��GAoPr6�xvw�UI��jz{�V��Q�P@�luN��oT`��A@n�� �Ζ������5w{o��![���%�A����8u�-��� �vg� ������6�s�P�ڑnVe-�����@P�k�䅵`��{u�j�>���IC�	�0m�������$�5-@=�ψ@�!�kɬ�=�����GQ���v�H��I�72���!�݌ Բr�f�����P�C��|Y�� &�]�����to�z gB7,�83�	" RL���S��{\�.��G�n�p�t=C�&]�61ȃS�dx!V&�ur4?��Ae	�B�
1C��<��` 1`W�����%A�������d#Twt�8[��#v�*
�ќ��X.����HHX���@�%��qr�QTgH\u�c�A~HЉ��" fQ�4�١���Q�"V�[N 4�p�.P�>u�o���ƧV[�0Q��s�����}R��/;�!�<w��y#������M��G~�'*q߯�H$����;xS���&rh|�Q��b�2�j��7�yo��<������ZG ~7@�ƱA���� ���̅�W����j�Iv����q h`�.�[CK��kDF���a5�dx� ��:aP����?H���_d��͡�> RT		�����x����lJ���Հl�<~�(  p��##�)S���P$]h$�L�����!����Q$"��36 ����n2-��y��)��8`f,��a�wa"U39���-<����F���ɠ�jfl �bT1 �(ɀgJ;����,��ٰ���q���%����T�!Ƀ��V�1_,/�q65g��Tx�5'@*Y yfˠ(	0����."<h�^��Q536Hv2!��7#� ԟT��C�0�S�r#�z��ZB��f]��X� �8�. " W�  `.ǀ�;�����5�!:��#��p�L��&�ʼ��e]-1=�~
�x�U�u�� ���"y�y�DEp �Z�B�#�� `  ��T?�H�BEʈ�b� k�tC,F|�Z�(9^R������!� 4-����zM#y�@!�!3�D���<��@\!iL'&@HD1 �(%���F�r����MtM���  %q��`���I�e��9$J�1T��jn`!T�"�;^�Uo'�_��R���$=7B�5�esl8�D�G��u�H�V��o� ��Y@��m�u30 A��!NO9�
�ɆD��w�T�;�,\��y�j��<���&f�{	���#�y)IS�!i�f9�lAT����ZP2���F  ���򣋘��h U�NǓ:�;A}�
@1(�s�U�NatC�2X �J� ���Y2z�4{7Z;cB	��/�� %j��6V�!G��/�'����%:(�CH�$�(ݓ���(]#a�f 1�!��'i]Z!���n�TWP��>�i}A���0�; ���`��y�y$�#��K#?�5l�H�����)9а��{st��w聳A�?X� ���� ?���� ?����
```

File: uploads\c0b4de638b455467.jpg:
```
����!Exif  MM *         �        1    *   J�i       t            Android PD2214F_EX_A_14.2.32.0.W20.V000L1  �       ���    404 �       ��            2026:11:29 19:55:26 +07:00       �  1    *   �          Android PD2214F_EX_A_14.2.32.0.W20.V000L1 �� JFIF      ��ICC_PROFILE       0  mntrRGB XYZ �        acsp                             ��     �-                                                   	desc   �   drXYZ  T   gXYZ  h   bXYZ  |   wtpt  �   rTRC  �   (gTRC  �   (bTRC  �   (cprt  �   <mluc          enUS   F    D i s p l a y   P 3   G a m u t   w i t h   s R G B   T r a n s f e r  XYZ       ��  =�����XYZ       J�  �7  
�XYZ       (;    ��XYZ       ��     �-para        ff  �  Y  �  
[        mluc          enUS        G o o g l e   I n c .   2 0 1 6�� C 


�� C		�� �" ��             	�� C  !1AQ"aq2��#B�����R�3b�$r�C�DS�����              �� &     !1A"Qaq2���   ? ��?���Q�C��5"H\�k�)S6��Œ3E���J�~@��5�x1��e80�S<�u�L��A\��X���c`��h"�*&�	ʏ�R);̚��3&�ŶίH.�A@x��1B��H |щ�'&Oj�`u���'I���P�W�3R��&�++Y�V���2tH��9��Q$�+y9�|�؄3 n?5�?Qڵ���Wxǚ.I��D5��$�@�q�����t��bv�wf����Ⲗ �+ڀJ����m]�D�<P�����D�R�� 1ޥQ)�<� D4@(��V�H�Z<���Q*'�g�s�Tj�&EF���dBfku� �Q׷瘠�� ���jQ$��(7�U%?�Ղ`�o9#�e�z	S���K�%��+'�x�
P�	�D��y;�I�rOj�h%F1�����"8�Z:��3QQM�\8��rGh-Å��	?�T�J�����J���?J��-���IAH0 �ɠZh��"O&��C�!XI�C8��@��(�l�%�> (g�KV�	�9ɢ�l�T��4�_tDmg���q�N���OEվ�����|�L��Oj�R�&&)6�~,m�w9�Tq�C~����J��95���5��f�ħ����9v���W� ���؟J-��n7L��&��2,�P6�Ĝ��o
ܺ���J�Kd�f#Ț����Z�@8#�[�%F)���7H�B@Qv(\�w�zR���Ϛ=����ڤ���e��%)B�� %��)+�q��ծ����ϊ])�R��R�
vÔ�*5�~3M����O�.d�D��3�T M1#;tJ����<�4Ap� I��+P�#�ڋi��w4\?
�6ĩĨ�4յ�l#o1�҂m>�g �Sq� ��
U�96NBH*�<EL���pz�{�~:��o �+�L(��0(�d�A$�qC���� J9��X0N�v�N7�.���� bx�N�6���tV�Pc��=Ӊm[
8%T�^�U�J�����h�.�6A�t�qFzjJ3$������]�@�Jj��2rT8il��'"$
gh�q$�|Gj��)E୥$g�U�IM��8▛�Ce�����Ng��X��$fc4Si"F�� O��u&bM��elj'q��ʡ8��x4��E8������Lޮ+��)Y	><T��	�h!$�}��i��$0�0y�0�ձ9���ʹ�,>(p��	12<���	R�
��4.���[n' ����T��@�(p�Nd���\��
���4^��ŸX5!�P
�	�NO�ÊQJ��ǁ4)�.�>�N�n�?�mĄ��i;eJ�N��*��NV3PJ� �����w���0��A�+���JI�yh�@Gd�I$$*Fl[[����Q��HQ?�J����l6����M6Ӊ^F	9��vVc��b��ePLԡF�G����(>W�z$¹��h�'��s�H28�R��&/	�L*�q�mD�'��zw�A#��֤��ځ>Za�[@��'%2~�꜑=��^�|k�g9��$� �B^JI;ԏ ��`��^c4���T�ٹ%\�]�"���9���N-Ȏ	�K-��$�
�O4#�^N(����>;M.[�4n��B;�N H2qZ6р�R��Q��>�9V�!Cwo5*�C%%	Ț��P��V�d㣟8r2����@ �Z��Q ���Aq[q��ъp�`	�lH�
�XqӴ](�Z�-��ĞD��^[����o�^Y�R�Zm ��4��)���!�$m��PO�R� ?�Er�P"�4Ҥe�Vޫ��s�V0P̞M�?������7D�E]�~�=�V�.) s�f^V�s��6�l;�ե�S'	�����g���B��9=��5���	�V	�5థ}?Jʌ���A^�<� 
n��uKp��0OZ	��+X �y5:!��s1Kݲܽ��d
d������TNN�Z�Nę��U�6��j{
)˛�I��p��3"?�#@�6���\=�%x��.�QJ	;�����HH��[A�<d�f�e��
���5�ƽD��R��hm��J"�N�V�ufH��M�I�̎�^��Ɍ���^�����E��(zEg*"H&qU�y���M��� ��߼)ojG�#�*����u6�W#� rk��diR:>,9;a )�yS�#f�7�n����q���g�`�r��F��8�VA�?��u��z��j�Ũ�KY�{��G9���0Q�:�K��S�����IB�$�3E�<�<+������)����+8�V�[�ӟ��6�t�A�957�	@�g�E����pg�Wb�Ih�J��T��YsvXyI1ڏ���������u�}�,,n�Ț[��{��i�"�4�d��p*��!hJPe#�� LF0H���/D��H�h8{���w~TL�6����3�j]�#��[���$�	#��<VT��T9=��iKD���]T `Oz��hű��g��R
x|P��P��FsD$�=㊴���	h������_����GR�S�>3F�J m
�<�)Š�{� ��ލhTOpy=�:]h���Oi��J
H�����X'��󭬛RT'�T��H��A�,[D& ��j���
���E7�@AIy�p���G���A�ګ��ܽ0�8bG�jp�DN8�@z�Ix8�C� �x����6Cx9W�D�����R��q����T� �p(�B{��z�����Ǌ��0�|A��O=����4�ʺ
5{ �5"�J�Z�:��Y瘯j:J��?����&݀��5��l�0�B`¹0+7+�8���[0�"c�T��S��1�ڵ�.Q�1�IH���&c��D��("A���LGa�O֌ �i��B%$�J[���j롕`��J��<�&��o�H�Df|Ԛ������預7(p<T�7%��<sA۰
6���L�BP�o�J���94��`���n����ht(�	����XW�O�% �ML' �A�����n���p�y=��$��L��F{v��`�����R����K��C�ou	��]���l�"s�+T�88���ؙ<T
{hڒc�3ꕔ��}� ��� �׫d�#�x�P_�*c�� �ʗ��3��7�d��|���3�W�I#������ÞL�����?�.mq0��f��PJ��W�OGaA�5 s�[��$�����?1F4�wd�$�[���08�0�J�dT�\� 5���i� �A	�$R˗`�?J3T�N�?�"[��D�(��.J�ZIMJ;v�P0	H�Q ������v��IQ�����kP�H�$������ީ3?4s���j�q��$�=��|RB�f��B�������i� :mآe�Wo� �e��E�����BO�B�F���i ���w����\&b<��V����vx�8�ִP�� �'��h��OZ��@�?�Cr��3�T�����zG�TS	���=�IZ�O�
��
��#~h�0P
�<Ƶ^I��V���V �ksDv�+ 5+q y�X}�M��+U�����j+��;�Fy�U觢0%;��2~k-��T��+wT=�@�F%�����k�;���"���3�������)m�T�ݍE��}��q�f����Jn��svZD��R8��l4��Oa4E�����$�����0;|M[)l[y��(�$�{�6��s�IQ'?Oʙ���!?�LE@�lx�̏h��Y'�Klӎn(�}�j	��W���M����B�-�?S޺O�E��6�H��j �\�J�wK�%\(��Y�Qt�/��=�jB� ���[�T[W~O��Lf� k��o?� R��3j���w��=	�Z��i�����t�-�YT	�)�(�X�T|	�n�H=�X�d6l�S*��֛^iA�=�eI`��� �J��Z~H)#'b/�@ '��RZa��7o�p �1�"�`�8���[��O�+���A���Х�=��T01�qlJ.m*�H��?k	�	� ��N�EhP;NDUr�K�.BH?
�D��=����2��i{w�� ����-c��(
I�*M�T�r3��� �d�� 
&��3�s�h���6Q ��R6�*IPIO�E.���� EZ((��r��R��K�$"9���j���$Җn L)�df�i[���9�5%*�wcw��D�(�t�A'�s� ��b�ڧ�HTL��b�h���w	��t{i<���.idq�4�Ol)<�sک��`nۯ��@4[v�P���A�
0f�R�	�SCi썵�V	QTf>�`r	Q1�9���8 y�����G� �)��"�AY �"&�!��H�h�<��	&;P8[��F
��D��Cn�ّ�9��n�`����^����"~j��i��eE'+f���OqJ�Z/��$ |�(�j��� ����Zkc��XN���F!aiq��9�JՓɞ>���@	J��:3�M�0	�iCA�R���)3�(��~�i�l$�� V�tn9��f2~|VJ�d�@5o�D����	�$��U����s�D�O9�j�K��I���ŗd�2Mn��`d���B���D��ڥD�*Yt�%I'f����L`	�To\� �r�~(�Q�� ���I���%~�B�5b�:9W����p����IAG� sV=7��lף0���\����Z�"@��T
����/��}L���|��	�����I�?4��JU��˒j���6љ�jd�8 �O��Lg�����q�gj�r
�~(�\�[�D�O�)���7���WJ8�b%!��(T�ղ���/�U��O>1R��:�(��3JTf�e�d��*,�Vx���Y$�B6$$���̙rh�-�"8�/��B�8��{�]�GGOf� b�a$�+D�r��cE���|ָ!Rf�n`T�@��+�L��x�'4�dN�A�\���*�v4�j��ZFT�Y	�G�y�XdH�
���� y�A�T솩@m8�֡'q'5��(@�XY�����v�{@�D6�� 
�a�8��4BT�g��Z���
�"�A;d�8�_�G�Z�"�VU;P���Q�jw]�@��ܸ]�ȷheF���J�	�9�Av��U ��*x�j��Z��J-�V`�L�m��#�1Cɏi��j'���Gj��6�N�9�Z��J$(�I��1�Պ�ZtG�۽��I;��(uj��Hn6 䃊���KJe��r�
����A�d���Q�tZT���n��4��I35��%j��tVn���)��	�L�[U�q�����n�?� �o0��������*"��N��3�ޣ.�l�0	���jI�1B۟m�2w�({��8N
������
�j��]��l~'�
\�n�q����,+a;� >�J�^�r����T'1ھ���]����HH3�T�:���4BJ�c�����qj�E��=e}l�$��rsVk���o�2��%)�z�I�M�P��>����c�G��QͻE�G4sIr��-h!�b#���]%�����+�uF�֧�"��1�� q�Q�>V�-F1���Z3�G'�n.�$���E2�t7]l���<�W_4�m�В�^WN��ۺ}0!C�W��+��Ǟ�g$D0is�$:���q]kR�XO� Do��ژp��=㊸��G��6���ӿܒg�՝v[mJ�̉�Ut�<��z��wL.���ݴ�T��E�&Tz�Ku�BG�H�,6��(�`WW-[�i���>��=`�� q�����+��1�<-�͆�U��#��K!�%[��ޛ�b�$B�F�>j� Jۯ�p*���aavn.T	Oa�+����Gh��F�fml�ycޱq��\��2M�l y"�6m$��
#V6�m6�NA�j�p����)��O�7�����Lv4�ħ`� H��7�v�1��4U���f�c��d�
�h�b �i��z�و��b�*P=�Q츧T9�?ʉ�b��8/2}���Pw/i�Gnի$$	��h����c��ZZ��g) 	��G: H d�e�#��R<��ȣ[)�)fv���l���g�B�"|���ňǟ�F�RF������I*H��*d4�*TI�E��v���6���6C�����Ԟ�00G�����j�٠D��W�=�L�PR�/�(��+}0�Ó��	�C�O�js���AE"���J4l��l�8��j��`m�����$�|S��x��vdqD��O�H$g�������Ym$�
�TNI�ߣ/<
eRG��Z�_�# ��S3�3ژ�e�un1��+,�>�P��0w-Kj#"}�@%Q�j���n�IN ��
I9�/TST�$z��S�8��%��Ï4�˲�BH=�*F_.$���R�즛=v�Ҏ�$���H#�QW�&g��P�l� ��촕�(�K�� u�:��_�_�P��(7�����H��֙��^C2���o��8�`�����ī���`����Q ~��Eqf�V"a!�L~���n�	�cP"�j���Ѷ�Gly�ѝD[��J02f�Z�NhVQ���;Q�(���c|��2�I�@���9��phW`q�t����d��U?£R!�R� ���j�F'�o��27f[?��1���>���D֔��a+wh�?Z�����lT7.@3�Y��@�F���)� rMaM �5�P*��kΫjI�P5�H�Z��I�dd����
0*#+X�T�, m�@ƨ��XJf)o��Oo�6�{��M !<A���F��Br|
���`�^x!X��j5@nNU�T@�;������������.���+w��<����XJ��=�U]a�/o�������qy(;�ګ��4�g9��s<�����8��gnB�@�(���D�?�C�z�v�ܘ��R6�)JY���>n��c̪`�	%J���k/��P��1Z�!w!��ڵy)(JO��*��;*Mq q[�d'� ��ֳ�w��.$��;@�K�\$sZ�̿��l�B�T��ݳ��4���Q{A�<S���֥N&���Х�t��C�ug��Rb ��:p�}��� gt���('�Kv��+ӣ�HM�ΘY���O"|`�X!s,�B�ꂆ�ۊ�7~������&�u��T�d`�Ϻ� ^%��I��]��TX-n�}bؑ�'�(i���d��Pz�w���Pb�zF�������z�av'�����-+���|U����՛g�L:&G����ڍ�
����8��-�l�Ɨt� W��jV����m����a�x��樛�1ť^�(�8��Wa�f�v HT`��j�.�('�{�i�`��:���4����rk�!*q�\zaP�ҭ����a�ąO�R�3Hy�P܈QZ
O��.[�7�tD_X^>��PO��Y�6�I!@{@�U�Bӕ��9nI$��Y�������C�jiN���*����"�y{�G]e�*�߽cJ`^ܥ(� ��,�����L$�|���G�5��$�p2?�1ޚ�г���e���Z�:���?ֹZ�����h.OlN+�� �7��I�B��b�$��W0��,�@(���io�m	N��-�R�w���BR����mԺ���;�Z
�Qj���[�L�k��ݠ{�	Iw�MX5C���h��	��w9t���y��j,�6�ґ*-�2x�}�&ծ6��#nI�ݕ�(��惻Xy��2I�h��`$��jm-�,�4����;�0��,���\	���kA7%A@��1=P]ZPT$qL�ٙ��Ơ��nP d��(���;\��X��D`�5bӵ=ˀA)�ޟQ�P���8"{�D�B�I�������@���)���0M�?a�T��m���DLO���YZ�I��q��O4{}c �����l�����}b�3&�S�JR�AWsڳ>Ǥ��"h�e�:9�Ֆl��g�8�4b���(��лh�٥��4JRrr)���	 ϽB�t��=��4K�6Y0 ���	1ɦ6V�ܩ�&��0� G�@�0�Ђ���'��ӗ�8��%C���}��m���ͽ��	PQ�g�eE��NIRJ���ل���4��$�1{q$�L�H�d�)�ki�>��2$r;T�X� �����n�R���f�eւ@���ը%I�[���rc�M#��C�:V�<��''8�j� �g>(#p���q�*]�q��*���%m��U��9����?���J�½F.���A�Q>j �#�P�A$�\����Ǒ��)@���VS��5:�(H�4;��'���3���V?4K��4�˂'�["�$	3@�:#R�8�D�;���zC�µ >4�Q�1��h�-�̴6B��֫ ��YO��.'��w13��St f�!J8��D�Db�Y��T�K��27�<|֍W��êS�5=�e)���91� ����55�=�>kG (��Yi�  WJ&2e,7�ڢ}���ҴzL�5kp�Y� lҊ�bsD%I@�h?�!���ݒ\O9��Crw����I�+�J���`�S!��'�a��NG�^er�b(K���	N樆�	R��"kg���a���x�[�G�� 2HG=�n�����	�I��W���P�s��T�D��f��0��[��� �W*�q4�CD���Vl��'l~<Ҏ�9a��0<�^��\!�i�y�/E�PJW�* p(��6%) ���(M= g
VɐA� ��\/O��.-�&=�<�ԏO<�`քgp��G�8����J���z=�����dI%g��@��A\~��\��eD�`=�S��ܨ����8A0`x4![�;��1�v�G��rU�x��Iʕ G ������B@5���?{%��:6�}����KH�F�fO�H��ޯԔ'�)t�:u�۸��@�\y$���zh��iDmH1�k�Yڧt�Hs@�t�]�N7%[�El��݄-c�<���@��jf��<1�U]�?�>�N�	&1?ޭ�i� �:�;�(����}&[�m�R��2ac�8�8��W��o\���h�����)wp���sڤn���Oӿٮ\q2R��~}��/ڗL�ìY�a#��v�=�:��9�����pˊ� �$�@�{V��R � j��4�?Z.�=3�}k�t����`�'������ϫ��V�\Kg�S^��
:ǧթ�K�S���q��	3���i-���)m��9�'���oLN��[p����?�&��{$����g�� �<�h��2i�ʭ�Pb^����=q�	�t+6ڽG.V�`Eq��IѵV- �4��1kTX��h���5w�G��� ��ƐuiWO�F�Y������ϸ��\C���`�`���m*�\�Ʊ|�c�m,$1�ER[%��A��_,� ����]7���K��H���N��q�����i�����gR�I8��N�2�ea�n'��C�+V���J��`?��}:ۚΣkn'c�$��"sO����V�^��-KjGlb��tZ����>�u�h�J��ڃ]q)*p�R�f��`#JlHU��TNL� �Z:3��oWr��;��e���H�ė�<�j�X�Yio�Mgcp�[����pv�:)}R�������QOlD
��Z�������@B������ϼFv�"\t�E,zh
�����F��錩E>������_��B_%F�5d<V_4�P���c=�4B���@�w�U��՛��(�����A��) D����TZ}�2ch�}�!@��ujO��G8=�P�=W�G�2�Qt����)��Fj��Z+bH�{ԭnU�J��Ȭ2���s�1b�%eG+���rɪi존fΡ�p?�(a'i!^�	�(�����EN� ��
\;�	�I�������� �O���
�� d���z}<���D�<�@Ꚑ"?�.J��7�k�\O�l���9�Ww��⤞�Үt�G5�Svl�+C�]������p����4��8���I���J�����C|��e��/gEN���J����а꒎c�j���B�;#3V��9 �(��&_1�zim	T�}*"���\˯�0�H�Ң��@�j�����6R��Fj�{A�L�5�q��?�hT3
T��X����� ���z�Q2;`ש����'���&�p��f��<��Y�N�Y�c�һ� ¤�i�Ǵ�Wz��|��fH�be}���Ngl⌸H�&)Z��?Z�ɦΜ�	LA3Nm�	X��W�q�">(�5��O>)���yV��2�8 p*7$�棶;�
����&���N�^���=Ohɢ�l��Z4���U6���$��&EJ�}4�*@���h�$��⨈�rdO<WܑR١I ��j6��;
5���]�1IWdވR|��F��(�_Ki�d��۟Lp�wޠR(���8�,o>�@w��T7����E���������	>*��p���+V��(���Z���h��jeC�TjVwH �V�jZ҄��������DE0Y��ק�d��B���+�j6�N൪s9�B�jM"�l�+��U���5m�G&�_\���' 4�� ���{��ޱ&p*�- <�0RBFf��u[�m���DS��%d$|M/Rw�v�	�|�r�A¹l[}�8�
� ��S)��;�=�sHu���������-	�<W;�|���DTb�^_����JN��}¢�|T��6�" �k��	K��Tr���(c�PO,�q&;f�q~��r�@|Ӓ�y�4�B>{җ����LfA��ןm��h<�A\��3���9>)-�c��R��{��L�[��k/nJ$O�gj/��&TD '5Һ_�P[C�7��"���r���4�ށ���v�������զ%HP�d�*5��!��T���^��RFԌW:nٹ=
�W��m*�ČR�ޤqć��ppNA�U�>y{�md+h1��[�Uη`�$Z6�z���n���Ӈ(#*�s�~��'Q�Rw4���r��w:e�B�oPO��t^��zB�q�J	^��L�laq�!�F��P�p������e���*L�5��m�,)@�WJ�����m�����A
#�\� Z��5�D� �&�FcW/���#���	SN4���z��o8wq9���������w�������-�Ut}�v�.ĥѰ���U��V�l%8Y	�J�b��t�M��'�u\-[Y;r��%J�=4r_��b�.� �lTG�	5��YګY�K� {_|m��O_X�ۤ/�?򼝩'� l������7v��k��[rBy?�9J��<�G���O�qȄ�e�$�%��(ꗂ���A.¸�?��W_���ن�� �j6�ϑ
�m���I�wp[B��������S��6��0!�-C�b��S��
i�%k�|����s��b�J���*��t��c�@m$���G���#-� � ��4����L����6���
eD[�QP{��M��*^
���O�T���g�pQ*U��{�sWNR*�@Ig�ܩk6��f���!˕*�߂Esm.��>╀�Ϛe�"�\a	krZS�A��J?��u�_��� ��4�8�������H����؈I̟&���ʵ�M���\$��AP�ZK��n�*B &7�KUA;���ԧT���©[Y}pbN1M���qlq@I����@t%�q��"��cgu���d���Nt�]n ��osU�-K���3�*ɦ�&�HLA����F˶�ӗE �y������Lx0*�����%�dզ���
H�O5��x�ʌT@#�F[\�v�y�)u�S�Ky�{і͔�)G���O�2�w��L�3B^�inD�&�7iBH��)F��V'8��nK�n/������T�4ja̤H�f����;����X���&VF;��Ln^�2���'qK�(�q��k/��d�<�͟L�'$piF���p=�?���r&ЬrI쥪�w  I�{��%�[�F6�I����ڢ8�i���wF��5�8�ٹ�R'�q��23A+LC�q��:I�`b3
R�
�<�$����Go�����������ܬGsE�J��<�U���z�ܡ&>�4N:E,�� 雳�	y��LO-�ށ~��来���J����oE�ݓ��b�B)Z���X����"��81���YpGҴ4�3)Q��&v�?��z�R�'�g� �P�� �������W���Yp�5��?�s�:;PVyB�>iU҂���(���~s�J���0;渙�LX�7��
H�<R�[(Q$I������۔�'�>k$Y�&����� Ο�m)&�]gk$g�5c��)O��
m��J�Ő6 aR�ܟҴLFؘ�Sz}� J��$�C��eH	Fy����y��TT`�#"1�(;�J��L���S)I21��6i�����Gl�J�3�Bj7a�#����	-'�w���i�2+f
J�� Rmyø$d��$���Mshq��ִ��_��5��Ș��,oڢ�@J6�`w��V��h�E]�����|�IJ��ʚ($�1T��2$�⇢[fP�Y�|֊L+uhT�����\�;�"u���� U[LmۭUKT����]տ�ڱ	��Ve&?��@�ýޫ�hm8�M@⒀bI"*wД(�1��T���L��"� t��(��?Ƣ�!��ĩ@w��	"0އy	u�2U�MZ���e	�;u���$ʄ@�ӝ7�}
yԔ�h>(�탷�Q<�5:�L@�Ypa�횳��B�Ed��i��▲�����2�����kE���$�R����A�ܚ�b�  5U�Jq=���(�x�kk��i��"eG�Cq(YZ�6�U�:��ʖ��0#�Uu�WjT�d�	L�V�Ҕ6�֬*#���\�Wt���!n��!4����T��>��U�R�7�{�w$O������ۆ�
�⹟I�B4;TF �f��/�>�>�� W
w��B�u{���Kb@������(� rj����_��)23R�H��n�r���J����x�V�2�)�T�i�M����]A�$����s�.�)qԶ��D�f)3�mn�f��M������B����ՏO�Z�y��%��k�~��ԁ+ex*L�5�~��ڴ��zk�JIP��bO�-#��O**c��>k������i�((R�H�]���;�R���ܒ�̃X�:b�Y]@Q1@�N�j���	�k>�����ݯ�?�� M�ލ�4[u7	�C��к����I��V@V�� c�'�� E7�i�!�Ce�珄�{�5ER[rԳ�`m��ҬN���C���[�Pn���m4�1�G�4��}��@`z�"?�ZЗ�7])m[[ഐ�+�"��WiCU[�%>֛IR��O����rn�[��R���"��tD?x��LBT��� Z��J�9.��A��X��-�v�q�`Q�M���C��-ѱ��1�V��D��F��=�ծOx0�w�-!�t�2�~���r�O�t���y(D���|	�t�}��66�G� ��B���.,�o����J7O�kK��J@7n��#�$Щl�#�ϴ�9i�ol���;g��T~��۴@��:���~�]�^Ѓ�Q�\L��-�0@ :�9�n�3�;�%)l!21$���L&-����c��u����I���9�]��:XM��eh�Dn)���*�� f�d-�%jf��H�<����cI�iO��J5R��)Q��d��+q�Vrc㊨uu��P�@�Dm��jٵ�N�
R�#���Տ�s�<��$��I4{.�U��q�E��$���*��+qЖ�?�x���y�� �����4���ڸ	��$��qt��gJaN���&��8�7��m�in>CL�V������Ιh�)R��;~t�N��eN�/;�T�y�V�>�Z6�⊕�)�۶�#�a	Q��V�[t<\p�`�b2�������j(U��;M!��*!)8��My!)���u!U��4Ӡ��;�?5��K���h\��s"�hn�`�MX�kdJN�RA�Q!N3���ښ%���`E`�(��viop���։/n m�i�ۀ���d]�����[��׽h�I���Y6ې�p<��1�T�D�	��\ H�MA�d�q����ڠH�UREݒ�tF�')m�䓻�9�H*��A���l������j=�m�Rp?#ڌi���p{Ml�@?�n�5�TwȐ�1c��%6��3�<M�PU$�c��Z�����u�O))0}��UK�9��w'�ꮗܓ��� �z�Ň��u����O���:�$��Y�h�c�<@3�hGZ"NIx��l(�{��39��e����K��᝸��M-|s".i��2~��h��$��W0ԕ��5
�A�ڨl�9<�&����{�VJ@��f/!��^H�&c<R�|��@{rfz�c���ѡ�<�`�9�ז���C�'�2QL\]8��rGz�KpsP($���n���l�\4��� ❶��C�氆R T�~?��E>T.U@�QR�4����z)n%��9>*;k`�Q���C�#N]����5�J�
�^9�P}�EGm*HR�|S�%.���a�D$��P�tI���LN{V�+r��48�$�B�7&ga���pk`�J@H��5EY�R�0Bʁq@"�uX$~#�����+�sVB4�VF��֋�����+�Qq!=�.E��D�I���!y))؂~H9��B�JI#����s�v�J����Pp��#�N$:��@�nc��Pߤ��r�0KL���s4�J�`�&�S)�.P�������K��srWO �b�T�����$��?��V�aR�
&#?ZX�����I��N��Lޞ�Z�	mm@"T��TA.��$�N��O&�Ƶ��oX�)�7�}X!���j|����������
�ۏ�˙�qGgJW�O���LH��� �H� X^�p�ZR7���Mшԟ� �ܵF����N��+m���~���q�7GZ1iY�:G���q^�Ԣ8"��_l��YZ�l�������oq6�v�F>��۾�m���<�	��h!6�HM�N]ho|�0g<���[KS�-}�ph���{��*��*J��cj̺�?~�Gb�3�N��.5pJ���Vp8���}�7,\8É3�Q�j٭��i�!
��*���/���I�@��>]!9�:��U�z�N�H��E}c�i�Ӧ�b�
u)p(6RU�+�vz[iu�r~�i�>�{C�E��RJVS?�+\?��y��?S�W[��Zw �d��-!,:�Ja ������}���1պ]��_�IZO9�����*��&Ru+u)N({����U?�6}�O�P[F���7����9J18޹~�6�}� ��4R<�*ݻq0�J�>���9��KM<B�o/h���U7D}ǭ[.��:�uS�L��M��Z�(p�xr����Ač�ì����)_��`�Z\q`��H�b?���A[ξ�7(����UJ��m]B� ��}Vs�)\�P����ߪ7$��g�� j��:�t���š-��")s�9MՃ�چѽq� "�Ջ_�ŗJ���R�2��hL��X���Jʕ����}�ش���s���t��$���BR��U� B�����	IZ��ʛ����^��0���}��ո%I��X�%��#Ɏ��#�����=�A2q���T
Vq����^�t�8�I��=T���Vʧtx� ����p��V���S\����.d�0��O�� L�ʴ[�RҖ�N� ��t����nz�ġ��� ��J����Լ�G�$�U�o��uVSml��[� H���r�W�6/Xi�a ��G?����ou���8ڑ�?���.ܗS��ļ
�{+&����@�^�v��JĤ�$��m�L��RGo��� ra.��s�@��G���T�$�5*�]t�Z{p�y��"��g��X��������mq$��=�mǗ�cˉ1u�@���mh_u(B���>+"ն�a@���4�	�eN���[>e�����z6Ks���X|B��S=�+�]z��R��&k�`ʱ �;
�M��C�\n$Aʅܕ9?�A���9��X���J��<�H�\�"3�Q�n<~c�z�L��P�1�u�PHJ��z��}���cz��~8�W�Qnĕ,%_Q@���Q#�H ���e�6�ҁ��hw�Z��V�X��F~sF/Tm���IФ��a:W�]��x!Hܔ�1�5_%�
�ӵ��O�է�*�A���;�D�Ԡ
q�1^k�@$	"�J
TFO�V�
O�Ξ#�W��a�O�g�x�Rv:���#�*&O�Wp&�Z�?�"�փ٪�!1PB��~*;���(D���p+��\�u�ڈK��l���f�;�����`Ԁ� � 
~4�JLYw9��,���趐f`V�l)S��[a�d�&�Cengq�V�c�5#jB��C\��[TъPd.��Lցͳ^�J��'<�Ls@qh�+yf+*P�3��Ns���������z��fP���Ex�[L��h+gH�c�Pu�W� �T�iYr��6M�u�����9���<�v�w%jʾh��*2?�Jr�%��6��q�2j7����C�`�p(;�Ԥ�O�[1WH�5od,8V�+�p<W��-���j[[e67~�-ͺ�|ýjBKQ�y��t�f�Z@f�(u���d�j����P��W����n׹Y���\R�%GqQ\�N�(*�*<
����,+o'�<�/��8�榺t%(m'�^Kp��q���
Z0yȍ����D����0�������ie��(@�8�T�$�Ԩ�I�� ?�PWkKR� }+ַ	Z�7o�T{���.6�`L��� 
�V����j�8�V���H�(�=4��q<���|��اހ�q���;U?��ͻ�Jڥ{���O�'TP�	5ʺ�Z������rMt��[g?�ޤ+Ae�mG�T]1e�J���g��M��Bv���h�pq�Q���%gG�}!�=vڭ��73޾��GZ-4������ ��K��[� w>g�����m�B��@'渲\ft��x��Qg�?t�RڔO�_�kw����+{RF�8\ZA�<W螲��Wl��E`�ҿ8:ͥ������Ԃ>A��v̙E�t�-%!
�c�\��+��Ҭ�U6�������� � �tծU{�ܺ�����ֺxq򕳕)*$i/�W�Q>L�ֿ��&���Lj�G��Y�Kbcz���Wɶ�hY�b���$� S��t�--�Rl�SIZ# D����$�gw'H�Z�G+�z�P��(%
>��?|�0�ޖ��	�9�+���C����]��z��~��xG?�po��!�cL. ~Ѷ�@�˜~�k�7��飯]�z���k�mI	 ~u�G�z*U+ZA��(~ĘS�iZ3m*BV�����W��tm2��h��s2�FGb2��z���:�IA���_� �Km��p&@�'��]g����"	Q�+�j+oX��A%�L��@�5�����i�e�w%�H�o�M�&���(��+��� J;N�t�ڈ$����� *�Aa��F'��&��ټ��6�
Rc�H�*D�hr�LO%����<� ?ʼ����� B�	��"�SKV�_����'�����KtSr����?_�K��N�}ghr�-C������n��������.�:���Ki�$��ٟH�vB�@����ݶ�՚�`'�5\��q|�R�鴙$q$���N+Ko8=�L��4UEv(�eA$��	� �t� P���i
!��T;����;E$�A5�?������p��F�)un�K��c��M��q�����JZAQW&?J�+�oo/V���R��0+���}�:�M<�EJ*�#��,��еf�g�����`�`I��w'�[�Bv2`�x�Jt;:}�\f3�٠���Vd�l����s���ny[��q\߭�V��m�=6��j�Ԛ�ۍ�F�����BԷ_ڥ����/��er��x����U�Jm��*Tw�P�t�ۓ�1��������'4.^�ʡV�r���;��;%�ڵ���M��Y�g�L�i�$��F`�_6�qL��p�%KQ�x�;�R۶���N34�bn.�"{�
���m��đ��9]��4�O��y	Tn?A4��B�*;�){��]Mލ��=�#�I�N�p6JZ��lY��Xף�?���3'�Rm_��A��P�*׬�E�m�A�Dr�k�k}	�^��8�8sMY���j]wq�IeD��{�:��r^\(Ճ��Ƶ[� �e%95ӴO����nA"d���ʊ鍏�~����u=I�ء��r)�O}����
Yt$���J�}/NJ}[t-_�&����y�i�HC�4��M��ǌ{>5鏰�}k��XL��Y�?���!�s��&��cF��FO�s��kt2�ԁ��,��،ЌV��]J픤��Ȭ2���g#4�Y@E�� ��R�JV�֊}��oC;q�I=���
=Q�ɥ̸ۈ�S~�:�9�*ݗ6�\��A�)�i�}lLn�[�>�:Z���
��Ҋ	NA��W��j-jW�rI�^��͗#����� :���x�Q7)��P67�+<�:�]x�S�$iZմ�q�S��7& ��#�h�d�\\�i��-5�p���&�{���ڄi�ʎ@�4}�%G?�$�/+�A��&&����H�()DA���.��V��H���#�j( ��$y�-m�rL}+8;ӣFy�-��Vԫ���	�Ms
9�P���q"�Q�#(�6�yJ�Lԯ��d|VZB[H1�A	�+FM�Br�WQE��g�"�6�m{��GzlH(A��Q��"��h�ͦ�riM��J���VQ#}(f���&8���!/C��'�v�[dx0t�hH�
JS�
�ѵ	�>i��`�i�����P_�@���h�׹��a"��Z�vgUFS������Q>Ԏi�Ą�rO��"Fp1"��H��NC��d��ʧ�|���Ğ�4�&�Ÿ�ܙ�T�,�1+$Ĝ	�X�XHNGr+D]z���#�fIW`�����Dv]�n=�-�\"?�V�Kh�T�'��gl/,ȝ�慦!M�}�T�j��I�;Wq�V���/!��֗6�ܥ��Ҋ( 8꒥d��1�@_<	BF'�S��-J�A	��A�>䬃���� �b�+����{W P������]mD�S������z�?lT���F�����`�	��
95�,�ۊ�����)���y5n�4Eن�i0f&���K����D1�il!7��ZAA�
��%��F�	sL�f��!c������!�5�~��P|���n��'�^��v�x��n���mR�����\�;����;W���y�
ނz��훢�moݹ,��>��9��_Mt޴v�+p�ۚ߫�Vߪt�[u	̃95��f�oL�Mw����:aBA����`�}Q���ă��#��标���J(>����W�E��^'ԳXp '&��|��9�<y'h�O�����q�J�⶧��}�\�=֕x����p�0B�wO�k�[=on�%���*�LG��פ�oV:��P[�BP���<�����/�WM�f�4�SX[v;\�% �3I5ۅ��^�+'rR9�3��Ͳл��k���I�F��Zjz�����E���G)d��	��9.�|y�U����4G-5�MA��yN������?�����d����ğdV�U�h�B����J�����Ѻv�� ��6i��g~1��}�u�4�%���pm��/���H�x�}�NL�;\�ϼ\��+���[tf����ǵR> �X%;�E���6�6�HBI��Q_�!:�K	�!1�5�^m-���1���+��2n� �Hrlz�
X�_�lʆ�!JY�r��=�����ඒ�&X�mP�XV�(W����x� �w�)�M���*�zu��F��	�ɟ�O�{MU�T��������4�Te7wm[�H�� �]C�����D%(��b��3�V�ҩM�N�
�'�;U���mm)#)���lء>Р$�B���H���dEOXҽ5�r"��Zt���=#~3"k��_R�ihR�q)	��<�,p�y$�;Ҟ��Us�Md��K	Hq�=��Z�	H@J�8�C����[�RF�D�j���KM�@��5\Q|�i�oah f8���xͲ��P�Y���'Ma����P������"O ��*B��Fꮺ�i.%���1"��� �^�.\	�g���F�ЊZ RAY��j��JJ�D���V�i�2nB�s�4��57�D�
���59nB�D����8]>V�`�Kl:�qiH�d�A����d	*�O4�)i�% ��Pb����s��uE���+		�0LWL�k`�RU�'�渦��􄤄�]��7�*'��
����:V��6�"@O��_�T�ui��B��i�y+N{x�&V%�m���0yB��]=.n�ǁVV�FLG�-7�"h��M!^����4��ث{�HǊ:����v�$�_��K���"�b�-��"��j�y��:�S�D��L�1�E�Y�l�_��q~����)c�3X�^�ܕ��'�\���׹;�"q�V�p��2�l���p��
Z��gfA9������sz�`���m�FF�����{�w���� �W[u�E��t�N���l�no.F�j��}�I��+@� �#�I��i��1�� ���W�t���ڽC����~�ނ$��w�~ܨ���-h�L})2�]@Zqɥ�v�8�� x�o ϓX�A3^9��B-��?3ޏ�f>�����QM�iQT�I�*����6�A���ޔ��*�=�;~��Wb��R"��� `q���ʽ關Ԋj$q�Z��f9��n$չ����M�r>��9�h��e7Z2����S� 3
�j��[�Fi7f�Y�b8�D���e�;s����@�+f�RR����A[��9sr�A��1U�_@O0�Q�EH��n���a���&���g$~B���'J��#�Ej�ݐ�NӐ(K�*��� ���Lm�F����u.R��u�*B�$�MJ�%&?:�ip�'h�֣89Joz� Uc\����6�T�ɧz��
T���V�4�uD:p��څ� �{�k�jx
>Ű�V@�����XN��RL���Q��.�׈�k�1���dϸHO y�^�@*Qʔ��(ǔA���ic���s� �Z)�.
���#$�7�H� =��H۞d�4��䃵 �?΍ j�Ie�����]^[:�� �IɌվ�ԭ{�!G�1�U.��Ks�8La ��hf��Kv�@$�I����Jt���E��$�����=����
J���[:o�[bV��iԅ��W>Jgg=�.o4�%��c���{ꨂ�D���M���i;�`*���N<�ʵ$6��YT�54�{��ۺ�K���H�v���v��t[�;�Y\.���LJy��7qz���#��RڦK-��]zZ$�$O�pj��hk�m���hP�k�Z*��`I SR�֮z�H+F
�q#�=� M�tV�ZӼ�H�.����N�<�[Y)Ɂ5�V���Ad��Î!��m&�ٗڦ��,]� '�rj�H�Ә��n\S�hn;Fif��9�X%��٤�JEXm>��c�[�����A����՞�pի��(��Oi}�=��� �zV��A�6���\#�:��k�������Ҝ��j7�M�-juEEX1�y��@mN�T`ǘ��Sอ��+�.�e=}r֢�m�?�~��Ɵ�]\�m��N31� ʾV����u�J�A'��z��55�d���!eD	�h��*vj�Zg`��O��H�ےi���[��`�St�EŤ��PBpb*�m���JZaA �S���K��Ў������P}��AN���gܘ����z��;�KP�	���Cl����W�3oaKH��^�$��$�T=���I�z���(�ޅ +%Fh�����@K���#��+��W���4(�ƞ��WH%Q8����z�i֖�� �3\�썤=�_^aH	Bv A�5�ou�[7� <��#]j�٧X��������t��G����_�o�lOH����X)Bg$�+�WZ�ꛇ�u�>��)��M�726����7�Dj�X���ne;��y�������ro$��)"����I��;t��ͺl�ArV9��=a���������e�(u�}5�YUt��� Rv�y�_uV�5�.Z��ܑ��P��n�,)�������EG�OG�{_h�F�R���OeS[�>��ZrNs_��/Wjz#��ot�݈��:/���P�i��Lm�35�Pp�Ҿ�G\մ�{�� ���s\�zU���@ ���EY�ZK�%Q$i}����ILq&��DM���D%zs��O�{��oqt��*I�u�>�@Ԡ�������HJx�'4�=���(h�,�+�Sߵy=@����	 ��"��֩gxI�?JM�2�
�d"�m�_�4Խ�ş�]o�Z� �k��M��R��v �	JS�E5-��,-�-(	G�O
[@���!-�E0�V�1�N�,�[�Ń�;�x�z@����G�W�ŹPj�Bq���K�FzZ�Jd�W��h$c�QHS�1��JL�+��Pn
J0d�5���ʂ���f�����ueJ;|�|"�2�Fږ�ꊳ9ǊL��r2|�OީjP��V��$ʷ$��ܿI�t�A�G�U[�z�7��smˠ�yH�V+����e�<�i�IQ�������U�VO�'lچO��l#͕���.�T�%gq�EF\	H �3�h�Nc�*D6�����"�6�F�r�b`�+�.��mA��z���f�H��/ٞ)��=� *���')��4-��*$G�D����Zj�y��8�< ���^	���95��H�>)RM-�����mZ���8ⶶh$O��dՠ�w��O�e��3�=���Gi�|
l����ҕ]�� J��G1�ݐ�nL��Џ��4f��|�(_�(܉�W��GԊ�,�5�j�L�eGi>"�Aڳ<�3GVS=��k!$Ϻ������6Bs>{Q�����F�p��?4-��5�.�$MZdj�.-���4�Sym�@�Or;��!4��3p���FV�C1(���[L���J6��qC$qK��R��)1��i�����R��c2��$��� X[�H��][M<���BmI	>I� ���fj�`�]��a�v�L�KǷ��~���P6��`ʧ;��-_��&\Q0�UF�y-.����'I��R��������N�M��P,�$�5jw(�iŬ�@�8���ߵo�����	Y%��
Ûmѵ)x46��+��ca�h�!z�~f�}�Q�\�<R���=��q�D��&�q�-�g$���v�}��(/8O���%$���U5_��]��y@ 3�y��I ���kV� r�l��xBY@�UO�zܱb�)p��C�5FwP(�RA��VV��� ��:�����!�}5$�5����´1�+�jB
�$	��=Ar�T�JA2�N�r��!���27������1�y��Ix���}ڧ8��S}Ipʂ�	h~(�{��}%�m��f��:K
iv�KS���aO�ЧY�zͽb᫄:^�(��;�j-HPp/�
5O�쑧���<�k�6�R�-��@1&)M�|K���[m�V�L�@
!�t��2�#t�%&9�����*�q��$���/O��\zomZ'��)Ⱦ%gQ�yKZ��n	�#5���MV�|�%E�ĩ��Χ��ܿr��$��1����TZ���q'9D���Ǻ�HN�d����g���joꎴ�;BS�y�?�_��K�y����G��XѴE+PZ���9�+T$��[tG�:��mR�{'��t��݊�C$�m�3똝I�k6	l ��
�W�N�t� @J�$>���3��bQE��X����$*�D� *qm��oj���VVw$x�����r�P0 G��E���W���'�Ҹ�3�H�i� <Ӫ0��L��W]+X7N���j�<ɒrˋ��n0@������h���Z)�	VI�s� U6���6u��i"VF�MF�� ����!9��*���I*Z�R�U�4����ZC)T%���9�����;��y루}�kV�z=�a�����sK�ۯ���T	��5�uO�E�f��ZÏ��q�1���H:ݫ�6����hO�w�G3��_��Q]��W��۩KJ	�FG?��Zh�<���v�s<S�2�JoN�P
��k�uӒI'�T�Һ�����0h�)kr]F'.I9�Z)=q��~l���v�I�]��.�K϶'Q���z�A�B�6Ȕ��q�=�8��l�Si|�\;�V㟚�+�4� Q)Ӿ���}%iF��7)����f����s&�g�_m}?� �/].�iM��(�;f�:�Q�!�@Z�7��[��g�V�^��үY������ `Z뚆�廒�� ��K���؛T��:j�z�*�8�i�p�]���
�>�u�ޕoT�.�Nԓ���s�m�����q��g����g[���쾄�j�@i�3#�t���dN���rރ�}�,0��`�^����-��m�Ϗʹ�Z78��->��qg'�^�R! �&8�sW;��a
+y�PeH�b��[�sMoF�Ϩ�� U;]<Z݃�Ɍ�U�twҔT@9��1�%f���E>��l��r��	@�#�]����$�*�\�,Chop��y5��G�m	H��Gb$0:j��!aL$ �b��YL�|�Ϲo�?�h��LTۉ)!X�43��^Hsŕ*7R��֘b����G���v�Z�A-�L�kMc�۵��T�[�}m�J���c<�$�! P��j+o�)$�=�O��n\.	<�H��s��>1�vgrr$ZQ��[5�$�1P��@�������NRJ��]�E1�)Yq�ۢ���ԟ{��놑�y5ʯ4�d�s��V���Z��&j̵  I�+�)�Jδ1��m�93�<���F䔒)��r�v�s"(e��8Jaq�L�`� �^�?wk�3��^��qG��d|�՘T�ڙܙ��i[�O�hi�}�S�PN��Ț9�II�H��˂<�d��P��*��qɢT�����7���)�� �>�dUl:�;�	�L�ji5����h���щ��6T��\,w�7fU1�j�����(8���V^N��b⭐:Oq��w�h�O�A4��{S�ڻ���	a�#w#�����L�Y�lLVϬ�0O�"��)3�+v�u�
Ӆ��T�l43Z:ש��& V ���k37B}E�(�	"5%�aMKx� 9���n �B��ߴַ.ld�ʎP
R��ٜ�ь	G���Z'��E���/�g;Sw��[$�����7ȷF��#�j�����/m�t�뚍�%�a?@+u�?:���T�� E$cI7�yj$��6;mBv��j��_�8H1ڄRîS$p*Uv{�>ݸ���qF��Z�<�Ҕ��b�W*�Y���EXm�M���� " 5VʥbR�6KWu�P �HR�#���N���g�g�RI<�2��ĝ�f{��V�a(0s�OsE��Z���s�+��c$��R��{`���֩�ӷN8��ܑ$	r��KI(�9Q����z�e�,m��k6I1�B��~���d��dn�� z�AIt.��j3������/���K�(��wӶPsּ}��O�\���:�i*D�hlݩ2�H2O��ig����LNi��ch����T�x��`��O����X$�(��n���%I��=�M1��-���$�E_��ajq��=�bEs�����r�O|�
R����`��k�iA���Ҡ����=ꅫu}��Å*!F�8&��E�2�
�	q��[icm���x��*A@Dy��e�(��9���YүP-��)Y�s_B���Ş��7)��w����78�d���qN�%G�Ƌ��]�N3z��V��V|��%��q�K'M���Q]-��*%�Ry����N��-�]AXQ' MY:+칞��hO�G���t�� ����c��O,\�'J0�l���?f��&�h��� 8�ޫ�"Ʌ�ĸ�+��n�.uE��[0Z���ھY�-QpW8Zٴ�@������ӵg�*`�J{s��;�o�eJؼq��+���%q�U�HRP�)$�d�Ҵ�d�(Lt�L��V �B{@� �sJ:�ӈJwo>����\ף:��VЇ��N$��1]H��p��*KXH�$��Y<D6U�C�h�[�� � �b��2�Q���'�����f���D��^��U�j�Є�x$���V	��&�eR1c�<owy��`��}����f�@p���YO��M���o�J���xI?ιg�>��ڂ���(��0?�;��rُɕDE���jڛ*�p�B#�ޑ��Y��ak��	��kwT���m�M�gaWi������I(p+��waG#������$2�Qo=����� o]wӚc��6�(fOz���%��Cwk�d{����>��Zβ��I�8�<�f��y1S�Il��=;�;l���+� �_J��������]�7������+��R=v�}8�����[������ AS?~��qm����a(M#�MM>�����KT�4��P�l/��gS������'[�v��	qX$Q�j�0ֻ{���-!۰�<���D�k�tv��K��4�%)��R��"�c+�8�N��S�\��@�!��뎣���!(VLWH�֐Ξ��W�$���^�5K�N[�\#9�fG�Y���ʹ�z��t�Zf�LՖ��Sx��T�p8���`��	(ڽ�Ls\K�4״�A����*�#�\I��蓮l���nv�H�j�oq�v��<f����l�%S��w}��m�]�� ~␠�c���ꚫJ�TD���ӷ�3��s���z���ʿ\���R��Ӹ4&Ϋ��)bq�=��hW��N㘜�#��BHH�WM�m6���@#�hϑ��>�U�~�w����h�)D(�έ���6l������E�\�a��X��r�ɢ�e��Ꝯ,~f�s�غ�rf���PQ0 <T�_�L�$���g�ӵ=E�¨p~�Y�JL�cA�-�Y�	'��k����2f<b�*�S�ҷo3���+~��T�����K�@p��⛹�"�<�A6���VĢ�2�O���M2I�U����W��*^�� �Z��:�.��۸
�D��1$�9&2k.GZF�q���8>g�=�ު������I��&;�sS,{�=��Q��䫉)�Mn�74J�8�y%)JI���B�p�@�w�� "�ȍ��	'9� �W�^�GȔ~�ܤq�X�a��N R���D
�ffk� �j�IYQ��H1��jTv�����!F������dH��P�Oy�Je�����3������I �D}�JO��C�[(��j��x�c�
ȣ _LO�Q>h����\�X�T���Ї��ϑ��t}E.��V�S�@13��CI g��M��s��m!�_�[r��8�Zh4��טa,$@�" �ڵ���>i�JѢǞ*$�Tc�5���_�� �|��+`7��@�C]�ڦRR�7�'����T�&aƃMmH����zLOʍa�H�/�5��	��X$ͯj7��8 .�=������)�����R�bj�Z��;�����y�h�G!��Ԗ������0  <Ԣ7f�k#��.�)L���T���Vug�[%�0�0W⤲�E���|��5
0���[��
��'.-���Gj@�E�j!	+_0<����:�o{�$H��B�	&�iv�
�p䃕+�B)o�,�
�}O��iL;t��nAd%\�O���.�
Y@	'0G�5K�W�{�!!I�"2�#�n8'�=���{�b�$� �_N�H=�2m��A2T�y��:����o��n�2���?�t{h.�L���+�j����HJ=K�G�V9�\����йPgw��]+���p�iM�i	��ri&�ҬY<ۍ�W�j8$L�� A]C�z�M�d��������c�ikBo�Jhm���WN�ؒV=�$��:^���$$�yD�U�F�[JR�����c[ٮ�uP�� luN��	$����]a��h���h�󄌟ƾ��]�[ R��Nk�u:{W$] �+X�p��N6sN��=A˧P��
Q$���Ru��~��V��`+�B9�]c�m4;W�mm�O+<�5n��Y��0Җ�{R�w��i�"���q����^���v�?r҈(
�<Wf����]!,-B �3�5zWA������P�P��ǁ[;�?nŃ��	mj�6bL�H���8��;ME���5��� �Y�vtQ�ۗ�����CtwC��%�J�3���Zze� ��k�(S5�_G�R�ﴴ��˛d�_��t;��W6������|q_��I�L>���K`N������C��MCs*�'�k�'��>El�f�Sq�⅙����i7Vh_�
�i`�>��e�A�G���}dј"��ǽ���e��ñ�_ݭ�@
T";�ҙ�Wo7o��('���f��z��u�Y5�A_���N_	�T�	=��$�#N#��ˆ�_�⪺�S���q[ܕL`��ԓv���r�	�꽭ڼ��I!����*��-llע��cu����QA��jW?��ME��rӺ��C���I>�K������Q�y�8���G�U�N��d�¢����sG#:c�w��K{��T ���K�N��$Ǫ�R�D$�]{L�հ�TP��1��I��B��[!H. 7��\�[я�-�I��t�Vv-���g�5�e�m�ؾڀRV�
������CBw%6�R�E}	ӟj�8�,<�I	ܩ4[��?m?���YEÉa!ՒB��|�Կ`�}5v����6, �~����%�*ABI&�:� Mi]@�n���,D�ӏ4��,T��g�r\C7/>��
��>(��l8�H�G�__uG���CV��L��\���=Z�q	\�H8�<��)��WH��f�֎5b�6���r+꯰� �_��K���@���� g� cvzR��Os]j�lXXv N#�2s4Cq�B{�:٦���"+���t(ԃ�(jе�&
���u6��[u%"rk3��:��Ξ�u/.3#o U���V@����ػ.�"3 DE|�s`����F���IIlDܢΉ��D�.%fd� �k�h��_iU� U�:}��Rd�����_,���Q�ɪ�\;�J�)C�7�
�Z~��-?|��n�Vl�Lw5��ŧM	���i[&^�u�[*�{M�����V�����j�N:�%X'K��) I#&s]H�G"W&�!0F��eDL�#���1�C�wq�'�1I.�<l�:3���
P�>��	!I�bi��m(D�{拻����j�p�Y}HQ	;G�C՝L�.С+�Vg QZ��݃<� `O?J�I�/U�Z�P �}*dȢ�,|����v�r�9��F�)@f� '0gJغ?Q1�{W?�t��� �O5��v�g�מ��
1�
ۨ@$�Ř56�!˴���{�D��vJLL|v��n���T�ג���xQ$l������B��J��T�����L�4���S�m��ғ\�+��N��5��8��L8��O�e�ltBK�* `V��(�4c�)j"15-��H�+�,M�Ό2��V�SE �D��(W��]�y���"#)s�c�S��I�\��+K�F%�+���L4Sa-&|V�*�Tv�+����p�N����^%F#��A8�QH3��Cq9st��6�N��֥p�(���_��=��@]��T�f3ڡ�! $��T�؞��$(�|����g�YCeS8���VV�Y<�VK�xPm9C\��<�0&UXT~�T�r�R�F�Ƃ�s�qG�-��+#>i{���B�'���RC�V�*2H��5��d����Eit_�Pʐ�+k�EʥR��1dg����g)�Jr��}�$&��^�Zړ�#;P���R�`�i0��_J��_�U�Εa�9�8��W��ڛ�=-ag`��i%A3� UE�AZv��%�ڃ�N�����a�����IJٷ�ƣHE�:�p�h%)	\6�i�*�ⱹ]��ʝ\�ݻ%\з	ĩD���Z1=�&AG15�zS�vP�G�'�B����1ދ�u�Ǝ�v�� w&�����i� Yn7Jw���YN����;&v'�>�b�/҇r�.${{Җ�^�t���8Jd��͛1��� |U�if�	J��8G��Z���\����}�3V��_�6� J�U�]�B��4�[Zք���2m���J�Kt~��
^���º>��d�(�{� ���X�O��a@~���)������l�+;�C�١��5���H�;�*�=uҽ(��۸ew/9p�
�����>���	2j��].����)i ��I����N�e3��Ie[��m�@"
�c� �Ӗz)��^��q�3#o�t=a��9v�E�	N� ĳ�+�h�J��^��Q;I?���ԮKatBݦ�.[C�QF�*�ү��� ��zJ��R$�Mkz�TP₠J�V�Qjo��r�P��l���GV����ì��Pʥ@䧵?�Ԙ����	�o�����Qd)'��{�!w�U+K�K@c�8Y�+��7�b픅�� 5�:��Z:�D�	;q��Gt��BԢ��Hg�Փ��HP$(FqW;N*��.��?U�V\)������)li�J�>�6��������h^��Lm1�WS�O}�JdʝP+�"�x��>iHU����j/���O`<T=q��YXo�ry�U�V���B}�@ v��� �:��uV@+%0�=KV&�"��(�6�b�}�me�dN&|U��O��4�]�.%!��D̑���v�d�t����f��& g����I�0����� F�b�W��˟֢q.��8��Ӗ���.���]�z	zwM����9��~鯳�i�j���#eլ�e�M(��#��/3�7ɜ�*RA��;���/�H�y�=P��o�KN��'�y��4k-1�Z)M�XO��"�21��:���7P�
^���ް�h]k��$��պ������ $g�ޘ%.�RL�ݭ�fY#��_hZ�M�\4�%����4ç��_����>���L�_�]A}�~��E81T�}$}�N-0 ��c?4v.��Kj�� .- �AUX��!h��!N/ɯ���箚RP�ҠJ���O�l�ֆT��=?t�?J��H�=ihݶ��'�Us�-	pL�\!}\,��}]��A<���7]_ܸ��AC�&��g�ަ�r�H �a�v�S�9Q�
�7�u&��]-��'��k}Isp�Zu�/t�T���lQ	�]]:�r`�U]=�]PL��z��Xe;�i� >i���O4����6�8�0i*-���?k�HA�*ע[)��c�j;��k��%sS�'N �R�'�cj�$�tz��J$��Y�n�g�݌��������A�E|�����@�H���������/�l$�O|�h�Q@����$�;���F��J�
�p!2�q�R׵��F�|Ԛ��p� rI��vyI1���OGO���֯�rU����Ȼ܌��ݿ��i'�Z;Oh�]Y�(������Ռ����b�$���m�M�.�LD�|�TAy�EJTߜ�+�AW�
Z���j�7��E;��8�C���4B؅A%\LqJ����?�H���¤�g������T��h5�d(�x�a`��Ǌը(m��x4H�7S�;�����}D�J�E��)1�x�Q w���|S���,���רoP�ֽWa����LRk�>i��=�H.����%�~)���3�FI �R���A88�^p�3Y+�@��pE�d`�l��D���+ͺ�o�j.{f�NmI�i��9<ӗ�H�▾�Z�8����:ZF�������q)p�O�a�cpMVu+�ڭD�I��Cq�Qh~����b����&�֗.\\��d���J[���;Tc�=��J�qA�L��\&MF� ���g 
�Pw��I�?>�S�爡\IJs� ��A����m* ��sӴR�Y�&�.x�'�]��F��d� j��#v�)O(��3��Tn��a����A��Z���'��kӖI�B�ʇ'��R����o��y���~�y'�ן� �Jf>��U����AZ�U�Z�o��I� `|��4�l^���jL��T�hi��U���3WՔ���Os�p���'����WF���+x&�&�q+�x��(�0�������5����{y<�����i��7���ځ+" 
۷*pʏ1S^8���Ϩ��0���Rd㌎)4ӱ֞�"���'o�(;�ې�{�{|֡�-�I��NV���hMWVW	m�z��m0�T������֥jإ��w���Z��u6���]�������:n�n͢����l�-�P\=�>>k?�
*%���@�����k�#d��:֝�ۤ[�jc/+Y�L���Z��e�qG������Է\��:����<��D�}�� ��喎��T}�*�_��q��ʗcҾ��nm�H7/%K� �m�����L����	� �@�'���5������M�Y��%��'>?��F�vڭ�J?�]<dg��?�ǊE֋}��� ���$� �#��T�4�E����?�]�v[�ojV{� sF��,6�m�	(�j�+��������߿��x9	�O�?�z��h-����[o!?�>Or~�ǩ�v��ʔL%3ɪ}�?�M��T��H������y��k�
l�����?O4�̩�D��Qc����a�;R�J� ������lt���֐�0�9*���1�n�]�n9Q�MOad��%��Ms�>��[ �K�qۘ�QG���7Mm�T�;v�Q�VkƧ&�E��&MÉO�)IE��� v�|��� ��t5�m�;��S���Y��Z���{���u��g�����u����gp�������������w��$ {� :K�j��S���	BI�S��WT� M��:�Ͷ��I̚i��,8�H�='�7�����T�o��W�zKK�XHCHL~! R�[d->jGP}�U)2V#5r�GiȻ���ޠ8�iټ ~)ݶ���ڐT�I
�����������u���(-|�����C[7�@���%խ���$��S�nѵ��Hg�VQ�^6�%
3K��)�G�Y}V�y	�@ޠ9�s���@V�x�+x��Nq���y�K��5�>�))S�IC
�7P�0�R����P�e+���&er;b���U��\@�$w�����%���dH��-o5^�Ԟ7���R|���V����a� ̅)� KB�3��F��V�^@ڨ���!{Jhۅ��	�ӐA�n.εl��Q'	���ݻ�J�)	�r?*e�Ch��m��ٝ���o��,�H��	Q��UR�g,��S�I������
Խ���ډ&���Q}
�
A1*��\j���Q?����Ke�](QH�'�RX�۾ڗ��v�5M�R��߾_�� 	Rvt޺*۽s�ڮWm��O��Q'8�ZV�r�+SG'�'�4��g��sm�)�z�j���\�7�s"���j��P �H��TiM�$�������>�~������Oz�l$��i%��r��oo�O�+f�p�|�
E�B�!�Dq�S���2L?��-J@w�sn�J�N*��ޅ�� �q�rJH3��[��Œ$O���(sZ��˚٠Ce�q
�ɬ:�e�$f���bI;�A
QVԎJ�QJHͭ	�d��Z-��&��Sj��n�$v�\��z�7O)��=4�����z�W$������!Vž�*�9��Z@I�?RR	23�Յ1�%#�y3�깏H�R" 83D0L@y��I����j��0U�
��@� ���t3�$�f�S����G�J�1�B��
|����Te	%<���B����e-�LH4i�]��HN
��q� u�f��������9�G�Mځ����d��XoZ�q�R�P�Z4-����	O�ԍ����qP]�(mT��Xq�r>z�\����T���tl�J�Xi[Hh%] ���V�#�s�[�H����Z@�A=	��h� ��򤚣�N�l����	�n��I�J�탇qM�����T6��m)�G��ev������R�EX���ϟ�J
HR����%Y`y�x�(�&7>��ɬ8�1�ԑ� y��\I��W]�U�7HJ�H*��@��i%g&kQx@̓ڬ�;�mD f�)��Tpb��O���"�>�I��ʻ�T�E��m;����9���}��I�40��J̘�������W��v��1ĚI�j���7"GsG޾���l�Ғ� ��� �*Ҙ�)�RQ
�@�ŵ���.O��?5���T�r���jK$�ݜ� 0r~�I��.(� I�^pH�c��w�/s�o���C>�X
t��`	�;�$B�l�z�+��#���IqenN���E)KQS��w!>(��O1���&�5��eHo��ڴ-��luK�z�d���cbݣ
�/�P&P����RmcWwP�S�q	� v�{4EЋ]֝.�>�4�0OҬ]�\ݠ_j6��@Q>�<$3ږZi6�+^��M�6��1�|�	�u��Y9�߅-E(����;��:��D>��X�Pm m�4�����+���v������ ��b��ѝ+b݊[���\�=;e~�~�yE��spC�D�J����X�of�Ii��6Q}���0=$��pv��X��QQ��ZڴI�����)徊���� �NT�MI}���i;R�D!�x���隹�v%��l�	*��I)��H�U-�U��(l fdv������v|�S%1��H	//� 1�� ������`�'ܢI#�Wm��Gj]����ʗ'�Hv>c�E{S�7(@��tBʕ����+���K׵g�yA�GT�� m0�_@�D7���[�pAB�q���]鿳���P�2�~��k�v�9?�4�ɫM�:�>�-tŲ�W��
D�i�~�4�e��[n%���"p�}�����!�����rw�|���f�ӿS�N)m�/J
fg�j	6����Χ뮓�;;fm�:���mԝ!c}�wp�6�1g��SќJ.��ܘ2�s]����WQ��h/�VO�YX���o��/��R����//���jj���m8"�}�����y�I�SnTh���λV��:�Hj+�ԙR�ڌ���F�t�����7?w�Zv�Ç���FR������(r��۾�>�,��Jim���&��t�n�q�>��W_e}D�f�-0�$�Ny��4�\鍩rRgi��OJK���<��2�N�6��[a*g�Mzk��HM�)RU����e�Or{�k�I�/�R��G5�$l�9�Vo�t�PQP�Gj��?N���o}ܩ^��Rr>k:K�ƞ�T��M �����:��[/�ҕq��*��˴�S\��Sz�T��h+)���׍[uӊR���<���L�mH@N��G"��_��[٩�BVB�����A�\�o�F��K]�(>�I@��+�mf�V	J-%Y�ǘ5���֖���� %# �3[�Wk��L!�
���0)񓈗EC��T�%,�Nyȥ��v�s�h���$��J��>����P�Q�M:��0�&F(n�z8?QYSs���I�����Ƨwf뛕�������m���Ȫ���B�Dz�
�)�U��+��m?ݜ;ak�I�z'M�vz��5P��:K��L�A�k�t�T�ް��#wz�l��i=�ҕ�lYig@��IS�k���qq�<T��'��Q���?v���x��4U�.��@�Z�U2sڸ�T0��H
���\�[{�t��ҫ=Gf�l�6>`E::��W���(&$��I�J���JH��h{���T=0>c���GL[�{
ǻ�� Z�ބ�2�`�}4�1���D���h�{��� $p3A�܅�♉lFV��o,�
F�b'�D�+����ZIpI��w�88$~�<WJ
�9m���7���j��L�.аڶ��H�Z��֏f� *0?:��O��R�qeD�G52>(<Q�-��]��Z�9�w��6�I5x@�5�Qݕ#�s�Κ�+���#Ϛ�O�'l@�j�ۃ۟�j5-$�'檊D�!>f9�V�@I
�$Dn%
�v>+�*�~U|K�b��+T<Y"j �D��;�{�W��������A$�s������g�"�F�w�1��쐨Tm�qE@�XvD�W�^�E����9�z��#���*�z����ޢA�֠�\�)��b�vH����O��e��+�U'H6�.]��&�y[�Bh�Х�Vm���ϊ���gCؠ��[�b��tn���[TB9�P���"�XE�Y�r��Ԭm��.u��������On�]V�	�]�g&L�--'"�:�WrA��
z�n���6�&&|R2>Oc�}U�[Kt�';y��d&1Q�.�G�n"s�kn��ə��{o�|�۵�sq�=���`R��oT��Գ �R}E�����)��f����D�edV� �U�eh�V�	&g�I�--���;��n��J�G�\!���
�*=���0!'�����H�ENP4��^>��Cd̞H��]%��� �vMd�\�]�0�>��v��J�	�>�K�w���'�@��	R��v5�k�;�D��qr��q�P� �<T�kH8�j2�≂0*ٟj<M��+q;HH�����8^t7$1Q=zn^-[�ou�Է��ڈR����v2�l�f	R�?�(s}��"ݼ��Z6�q�0�V��I�J�Y�J��V�E�F1���M`5�Ewo$m���3d�uL�� ������:*��݆��߈�g𠜺���U.�֮ug�{�P�m#��0+I��ӎ��֚��P��B��Iڄ'��Xt�D�K[�K��m�����όv��Omao�#Q�wYx�*�?��#�<�
���� L�WW
kojU� ��������V��Z/�oZ3�����w�:rd[���Oo�>������h�pp���o�|�ap��Ы���T���t?�;^��F���� ����"H|Z]�MYk�D�� )Ū�B7(���"讽sUBЄ��e�ˏP���%��旫It;�{�=��Z%e)*��DzKP
X�_*ѯTW���V%ڇ��K����i����܀��9����;)}E���7{f��ޖ�HRR|�q���X4��B3 mH�>?J��z���#ʏ�J��yI�|�>�#�������׏iv��.��ٔ�#n���a�)hh0�^��2��C����E�WP�XB�Nս��#q*ğ�{�x������Z��@��XQ?���|��l�	�*W]m|�C�I{q�P��4������j�6-�?�D��G�+�i,���8�E�����@�Rj,4�V���H�=��5���*h����R��-�49|��r؀��F�|��n:wT�R��_|Nb}��]Z���' ����Qcժ�����S� �#r��T��vt<%B<E���#M�m��E��G��y5|_Q��z�K�궶DW���O�}'�	E�v�4d��n¯�G\4m�y�]y�)�1�Z�>Q�+>87�/G֬���$�$�'�S]�r�m(IR �'��fh޹��V�R@N{��o�.�襒����M�-�b�/��t�\���*-K�X���.�ꍸ15S�z��~�U�R� ��ӻ��-4�w$��"O��F6-���� �t�ڮx�[��j�����i�)P�fE1�Ԭ��@��!`�[k�;U3S��m�탄6VJ$�A�(�vs�K�����ê0<�ƍ�ޙ�ZR�U�	#��x�/]��RڒS	)Zx�W�~�SỆӴ��aU97�t"Һqzm�A����5%� ()#��j�,�Ų��^EUu�+b��?QނE�u�v�p�`�*���.ƣnHJL��� ����I�;ӂx�9�(�JB�P�W��i�9R���U�
�� )3�.؇mVv���� S�v��*RR��ڹ>��/G�R\l-�cr�i��%�)��At�J���ī�zɷ>�^ARRxL`ֽC��㛒�?� �TV��Æ@<��}M2�T΃�hZ� ��ȫ5Ղ�PZD��K�U)y�)���U�����$+��9F���7
(H�O�==.[%!Xƭ:ղ��rd���uƖڎ�x3Za�3�iپK�
����L���攰�����r���F	}�<�����	��WHK*qd%)s��PQ���Tκ�aah�u;�}�ҥ�fgt���U���4��� �+��T�J��|��׊}�q�g���Q�I#��Y�''f�G��u,�휟��o���¶pn$���J�#��ZC��A<��F]D���Fd�15��C�8��)�EJ�bb{W��|�+V���Fkt��0I�>A�D�ڬʵɘȬ*�k*I���Ղy�B�v�M��I	�P��I�G���٪�Y'����׫}��^��;?qn� �W�X����l�cVlI�b�\|�q����Ms�ϊ!D��i��8�Sy郏�!�w &Eh��$Ea�voǙ%�"��2$�k�m1���y���V�,��ގ�<�H� ��[v賈�M�I�|�k䅿�i���ݲ%/ky<R+������<�M����z�]���5�ύ��/$e��Ҵ2GZپ��k?�,�������R��m6�6�{�d�48s�oae��-�r�x���&��E˷��pX�� �����Y�ɏ�\8���9��m��ǰ��HT���[]F��z~�Ɍ
�I]��.N�_�!+\���i}�hq�'�{ڑ��?r��.�^ğΞ5��b
��M`ş������8����R�&BGzՖ�BI���� �en�P& � ��j�ܖ��n�<��+�ӓ"KPM�D�7�v5P�	��W'��Sj麹KK�%I�@ۥ�F�H�~t�9��|xB�f��{chh�G��Y�O�d�}�D����|�C�0�����s[�F;�^�A7Dg p�4�r7w<YCh�A	#=�(IR�r6 I��D��m�����U���S� t���~�	��@Mkwr��ԥZ��gY{��JM�K����@�?�T��J؏�u���n��l�؄��h2��KX�W�H[����� �����%�w�n<�)��Iq�Lo������wP(����3��;�}+�97.��4�F-�+6nu�}GԢ,�X$wY����s�Uۋ�\�}�J�'�V�b�� �� �M$�)���w� ����ȟ4(4.r�6������T=e'����s����W�Sm({�MB���p�6�����=u�3>��$˺:gI}��i.��Д�yU}����MHE���b�0m�6���̘�U˥��bʑ��{�3C%���z?Q�ޥ;	9����6��s_1����4�����v�ܹBT�<K�t6�8�E1�"Ѝ��g��U�=]P��|ӫ;�"#w�کĻ-6��K@�W$�?���)m�\QZ ��a�T����H3>jy��h �Q�<M%�b��EЬu�c]K�M7g����5>�U'�L���a��Z���'q��G���ջOӐ�����F2?����ɸ�B�N���\	�G�?�*�����١����,�'�*	׋��n����q�k�%�٨K�� ��E`Y�o{�?�N���10�Q�i�"&J�3�Ni�lہ�H��+j���?��6��b�V^;��7*'�1S.��W.�"N�Tr �Z�*'3�}�}����ì4��	;� ����թt��Ξ�e�i$d¿L���!���&!]� �~����� ӳ=W�7�2�ݼ�p���#�1~������>ǟ�,�r�աiq��f}��_DYn_A�v!1�����~�j��uZ��6 G��z��t�L6���2I����D��Z.�ۉ�޴gM:��d��7��9�WF��� N�G�YGM���[iZ#��������G<��Jh���TT{��}=��ee�ӹ��P9��·oqb�� �*q����*d�'ب�*U;*��#o��[N`S�r�m� ��x�v�C���P1�<U~��j��L�U{.����0dH<(r+��-)�*�Њ�++iKA���uV���'v	�S�UIYh�]I�Zjm�{��� �Sڕd�-H�Lq�Uz;��J�x_�\β/��!�7v?ZCC֐Ju��4dz�>D�׷�:���M�\~k}Ui)mYP��=��(J�A�3QH[؛�,T�����I?��a��%/��|���S��җ0c�G}ś��(�)���c.���Ӛ���V�Z��@s�bUҔ�bG�<
�:{����9����9�i��[H��{�w�FLm'�4+7.26��?����Ʒy�Z�i�����~�ґ�3�)�ZNx�}�i�tH>)Mźl�/8}��$�R❌s\h_�k)�m�����C�9z�9���Rە�y q���{��G�=�Ґ��U�	�5�;q��X w$�x���HL�({�"��G1��h���V� l��=��a$��	�c&����-;�L��c�*F�VdMl�mT���v&��PH���؁�k}��&b�CA�0'��F�@�� �Ee�	�O֊C;Ȅ�=�Q�Z��#�4�.�R�%|Bkd���99������ rl��؁<�U�*�{GW��� ���z��-~����l#�����ե��x�欞i������P%!'𙣮rN"(D�<�{Uj�)��Z������ :o"	��2i&��2'�A��B��F�z�1@=j���k,��k�}ȝ��+rg�$e��\(̊j�Jq��PL�2�I�5X�ܶG:7u��0j�^�WvBA rGj��ca�jC��) J�q^D�P<kb-E��d�n��6�/�9p�;|�@���S�䜘^��mp�M$�G��W;�vuc�$Z4d&��=�b��ͣ�4�Imm%�f)��
H w<��b��#���M����6W�{��+V���n8�]Q&���H������I簩��X����i��8���$�#�o�,>ێ�0�l���h�^,Ϧ�09?Z����C-�2��Ma��8�Ά!J�Z�ŭ��\! �IlT���\JT�%=�:����!ʁM�>���H�����Tq[�7��Т��_$r~+K]9�Q����Ѥ�v�~hK���@9Z�G�N�ػoH���_a�L�b��HR��0j��P?\�P��������I=��S�KiK �eG�r��<LC}��i}ʊ��G��T�Q����U���<I5MAw�>���T�>:�w�ZZ[�2|�����/6��:���)ޯ������I-�n�/U���Czcg�ΟU�D�jO�g󪛎9cf-�_y����O����ܶ�[P~��6���3��\j^���Z�8�A�B��V��I"QԴ���ǊR�e�`XZ��U�
qK��� �JA�_�Z�A��y�Z�f�E�vv\�8���-\VӾx3�}~�Z�)C�I��}�p�9�tb-��ٛۆ�&y�ZR��<��	L��L��p!��
�۟�����`c�h����G��(Ahz����][qp�lL$�E|��ާ�N�y+�t�Q�[%
[��zC��g��>�������5f��4�AKsq<	��}Uup������Fk��z�yH*Y$�x�TJ:���(�ї��V��l�!FU�>Ms-"�j����8'����$ g=�Xh��K���S6ԇmTs�F��Ja	O�VU_�R���1�3U���A�i-�Ũ~"!?#� 6�)ܲ��8�,���L&irw� Tw����.ET���[Hܤ)��� �B��Z��>�J��N�,����+r;�"(��$�I�'`r*�Dp\�蔐R�e�����%U`ZБ� d
8�iP�$dTN����	 Gh�T�R�ci�_�Q۷jX��I|U9!��mQ?Ʊ�*Gh���HRB�<�Z���{��R�:e��F������҄\%����D���A��!مd����H��QU��Z��=��"N�Wڑ�u/$�����u�������]��Z�T�ZIر�R-�x��[��Z'��~t�%t6�c��!��T�A¨}Eक����������q9�ڡ�|жX��Z��	L�S@�Z.���&�Ue�w�v���:����O�~ul��qcz��W9�E{�j�)����Fd�V���^��T��rP��ܴ�'q��Z�~Щ;�H��T�ĭN��9
��l�V.�ԭ	��'Ex��Pg3�Ln��$��v�E��;Hw���}��κ,Hx���ޥB�%'2	�Jm����b0i��ރ1�kl"�s��<��0�3�+Q�����Z%�4�����ˉ��+EY���7	H ���h�^�t�٥�s��W�4���P�\^�U��)Rcw3@�*�P����گ$�W���"���i���gt87���m�F���*>��7�JN�y����$�v�?5;m�n�	��j$���6� �U�C;�L@&;��g���H�� u\���P6���ƴ���1)�e�P'��]�H834J_�i����I	�?�N��`�m�)Y�T�n�1皶�H� �H�D}+t�p L����O��4����(���j�w��h�����J�dbq��x��㱩���� �q^����D6�#��Sv.��n��y��pI���E$�(5l+)��i�4
\��'�:�$��Z3Ɨ��NU�Niu�%Nx���~j��Ϟ�m���3D��{�Υ2D~U��I�
��e�6����r��|�G[6��z�Hnx�*�BZ3����s�Kq ��IS����ی�9C�5[��rG �M0��kE��X��]	e�tf��n�YT/j�<��'���V��� �1Q�w�w*���S��E�ۭj����w������G0x����`�m�5UĻ���[)N�EϭpR��OCGݏ�Gj���9rT���{P9l.:#�t��(`A��\P	*�?֖��j;G�UR�з6'	�#�Ƭ[�`�}�N����I����F>�;��t�ɧrB�ԭ*Q HNw[wj��;��榻�J!$�x��rVd%#�sU�tJ RD�'���D��	�9 qY�� b1₽���O��T��r���;P�*��	�4*�KΔ�$��}6���U�sV��������DH��3"�����M�{T�����6��;���Ƥ�R�n*'�SV����BE�r�.���p��I��.�O�[�&��TnZ$n� MWm��D(�yڳI��j�_l��_](�6����'�E���pg���+kޤt���<y���r���}��"�8M�]'�`dv�IUrB���u��0���.�IW�"i��'��[�n�?Jkol�Kd�0`Ҷ-�@*!#��Zn��H�<�l��hZU�XZ�h�x&�zO��)��A�R�5� E����'�U�L�rp����f��Q���kv�.�>s]C�u�(BRJ����\G�[K�Z�H�ڻ�N�on��(@��� /vרSIm�	�4� N�A�*�f���)O�}e�0�	n>*�ґz��@Z��N��+p	��*��o탎�j�f���Utfo֔MNo��w"��E-���l]&�"���/���O�I��Uxw`�ӣ�Y�1B�� ⥲����U'�4+��B��+��n_���VU����HߺZ��h��7���J޸�g$b����D2f�>�
I��h4_���^U��wd�k6�J�aS�ξ�vݿ;"~��Sp�D�5-󞵣jL	�� Z��]��5�h�c-����U����(qR���u�%��K�3�"�k�J
�@�r)R��ԨO�6�{ME���a�;,r�R�-�]C�C�=��yҐZ�I�8$
�Z�Cir�OW��y�N6K�*���M�k.ٽ�K% ��V;���]hF�+p�\ۨ��^�BI�pEE-��-Cx��*J����P�r�
2�x=�F��Ֆi��+E��$+�V�QK�I�*�*jQ�L�V�n�O��sLl.}�GrF6�EOx�_�<���I$�0��Ҵ��O{*q���L��Q[��H����;pd��I�@۽ ��+�LOnԫR�F�h�P v�)��iVR�Q5���:���nӘkT$�ٙ��V�ϩ��8��I8	5Ey^�L��nS� ���lS��	�K��ƑD��s5��y;����I���XR�;�VD��?����N̥I����G)��[nX�9�B�I���b9���� ��旳 ��|x���KDN��J[A�L~�љ�֢dS�H<�n%p�� �8�<V�Lc%F���@�j�/�g�׷{���02ȗ��� jU��b���{����N嚝�� p�Jh��"�V�*G�X:3���]e�f�@�q��J��5�V�J�*T@�}?�U�|�NY�Ǆ\�V8��M��э�g�~ɴ�Z��Y!J ������`$a�kԞ&������RmTnlɚ~�RmE���FRo���;��U�4�-]┑�BE-�BRa��'��xQk���B:��8�RJ�ʋi� �5�aԭ\��XxL�)[����N�֎K�0}A-��&�m[�$�Y��p9ɠ��l��[���d�pN�<P.[���'؞L���1�Q���ɜ޵-�+���%81�^�~�^W�q����n�M$e�p+�M��gNI@��5�Y�J�3�{T� %JW=�(~��%��L��$�6[=�153�����ĩg�o�]] � ���>��d0��Z$��L�ViM#B�ٵ֤n��d�T;�)B�m 2�rff�7Lܔ6@Cm�68���VaDq�(�4.x�!�P���F���; ���h����A��!,4JH�)�b�E�]?3�# y���I���bHܳ拼�>�XD���).�r��A�U����Dd`ٽ��H0�z�Ȩn��FgqYM�����NH�P���I�?Z�kb����&2g5��$�$(�b������Kk�\��枅�F�:Z�t��+�Ub�I/$yWqޟ_���ē�U=B�϶����?�z� P�D�I�rx�hK�;f@���u��n����`s�
�9��ЏEo�mD/ v�йX6y�Z�v��h�-�og���T ����V=������J�NԞ*�cjڐ\[�@L
��:V��@8�I��>�xt�0����h�M5�B�#������I0y5�-)H'h5nE�D2���Ǌ�h�>���risv�%B�)�������*0f�&1%E�@��*Nԩ)�����B�=4� �T{FZ�P�·�?���K�N(�1ڐ���h���R��m�x�&�l-�
qD��&j���ze�V�W�sV+m˵�$�	�.ˣ�i���NO U�J!)���T�QyAdGɫ���	�:,���I"UQ:�6U0h.7d�˷�4%����ZQ<�sI�k�ے������J5K��B�S��`� :�R	�R.�/I�fOi��F�x�� J�Y~��P�	ܒ����c��NU?4P��p*�,���s9K��J]vo�����~�ZWjJ
�b(i����H~,E4��C�%d�j�_��/��O�ˀ��� ���`�kI�mAX�3��.Ѹ�Fv�5�_�i���j����n� ��rED��{u�w�|$��W�kK�J�܍�z�Z!��*��V�gDq-�U���rv�#��(e`uj�5"�W�$�3���u�1�ȤOi7�	�U���O�dÑ��U=��(�/�K��� H��L�x�1¹��g����V�V��+��hƛ2eil!�JH�{�f��*#j�b�����[7�$�"�i�[wd�lp��Ў�@M0��A rin�x֝d��HTT�TzۨӦX��/ޠG5�u]Eww�+;��5g�ޠ^�t��L�L�*�0�9�'�������R�1�{��:U I�c�O�� ��T�����ҠU �RҰdD������w�lI�z����;����tx��R�v01�h�'�*�;7i;H��D�" Nf�lĨ���;}*F��0	3�Sa�v�C\�s@��fJ��tڈ��=�V�&x8���7feX���R)���h	v���V6� rL��rG��i�Bw${d���]���w	BRT�� �jm��҄�J�{����7��Lk\�O�����+�Rg>=�>Dc�e_�m"�����`!C s]�Lє�ʓ��{A���HJI���f�[5��RN[c'*��1 lר��ӎ+�t���qXn)F��B�☸	4�2���Z�2����g Rr�Ռ�i�"��`�E�p4+��	�Y
*����i����е� �P/�P�7�i.`GɯT����r�~<�=�Me-�&��lt��U�XӽF� #�����%	ڑ��d���&aAi��*�`��XK�v� 	Q��4��)KY�9�%!�����L�#�ݲ�LrU�m�Qؘ��र IQ�{U���2��m����]�Ϧ켎��5$�R���5VV��^����֞��d̐�x\�����$zhPB��j��u"��ٵ)���ʢ���33UġW7~�*�I�D�O�p�grz=��E+����XZP��'�Ϛ#G[�N*ړ*R�T�I��Ә���U�[G����)΍l�:�.^����{M;�r��L_���P��A$g�P�0�Ē�;T���0@���A"b	����<��Ov�6Ä�8�2i[q`�T�%}�p�u�8��$�4#�����\�n�F\cD+��wD�R�n$��Q��`��AAc�J�0V�N����ք!��Q���i�CޏM ��>����J�O�@�r�B`&��B��5K9���.�;�\x6�������F���aH3�\�T��wzbR�I����#�T� (9p앍ߜf�E�
7�P�?	�R�go�ВA �UvoF	�� ��Y$ͨ@-vJB��9�?��juҳ�G�zyK�	��E�i�C��R9�]�րt�*���@Pn1�O��BX�rsF�j�Y�`;���eZ���)B�I��E�DEj�@b�����?Z�:@|��犰�n�	�]t�q'��}5 ��f��6�I�ʋ�<d�un�i��S(��>���+�ń�v�d�/YP�J��x�$%��yĴNUV�!��!(R�+�P��4�ԥc v��sj#jv��P9C�6��O��J�H*����<r[hp�vi��������h�m(m9�3I��GB��j�(W�N�5/M��+h��M[�����3G�t��%2��rb��qp���L�hˍOӷ2�UWO��TZ��*(�*�E��60O�.���>��iM��Ca `|��kR*l�<pS)j�!h!'>MUWէOp�R6�T�V��rQ0�y^�u��� (����Z�F.���a������j�O���k+��� c�o�� w�T���Z;U�W'���V�!21��a�]P���6�bI$O��T�޶x-[�L����N=2�"U��&�E�m���)^����t��EN���l_� �@�� _&�N���U������u�\i�g��n������(����Q��9�]w��W�	Q)*2>j�z�뮖�}�HSdσ�+竮�v���F�]�z�w}����"'�R?�_�S���u���[+IOs��6�Z��e�K/�A
�FG��N��1o��"Vf�t���o �ڱ |�8��7e��JD�~$�#�`�]6�j��q9��X��Qs���H�Ox�_�U-�mI)�ܒ?ϥU�����a+����)}U)��h�A�6�g���x4���$��sj�>���h�$���l�����ݻU�m۴��űwZ0oŪV��rk�}�uW��C�ߔӏ�^�u��б$f+�L�\C�$(�T���%C1&��/�T�VD�A]{�V�s4M�������ܕ`��Bѵ�yTɀ���@#�1�+ε���Ed6|c�6�V��<�;j �N3�C��U����b� ��N' �*��%)	9P��f�	�'=��Z�Apd��Ah* GcADl�%D����x�ҵ4�� ��Y(�+��^q	XH2 d�i�Y�x��� �U�FsY� F�8���0r �����RO���n�B������*_H���w��̺��UmO���s�s�.RQE��e��<��[!-�gP36�(���\����x������qI�&�0�Il-V�Zaa��#�U�Ko�J�Bx�F~��'7l{|U!����m�$)�EMl��GqL(n��RTgN���v�$n�O�9���	��C�(��Mz��V}p�L�A��ّ�S�INhm"��*Z�g�?֑ܢFՓWG��$R��3B�ؽ8Vy�*e�H��PV��EJ�O"*"4cՄ�9�����<sC����Ыa���ŴMt��n*��7�=����E%�V�Q�$���qb��A g�EjږTTI�Z@����j�K�I�چ�oѪ֔4@�i殀V�$��R���6��=�����>��{R1��^F	ʗ��($��A�kL�#�ړ�<��k�Z�inQ�,�0)f�puCqR�O�\�!R����HG�^��:���(��V�/��a�4���=�]�ұ�ߩ���և�~���Ȼl!����r�rRsg�J8�l�t����St�d#�=�S��t�(8RJ����|��B�mh�D	�s��kt��m&��0�(�Fg�v����E��� )��I�0�k� n��(w0��Iq���+T]h��"'�qgl��Z�
�* �z!҄$�ҔrI	�A��,�Ж�)�g��i=����J'"��t�a	)�$�)'��eJW����R��W�C8�Ԭ��N���"���9�G`.���[u����)� ;��Lr��r�@����^X��� p3�Z}�i[�)iC�D�0T����;l��D�$��C�Z�H�û�q[}��J �"jpʐ6�ҏ|}k3vh�A��v��H�y�>�s��	��?®�=?��N�)(������gO6�9p�@�jZ]�O�E��q����x��?�1�=�k�g���@�)ru#~T��-���Xo�h��g�o]���O�����[-~��.2s�+{ma��;R
��,"ϣ�-�w�� �m��S���=�sT�7:���0��Bx��ӚkV-�������o�� -H�p;|�Z�n��F��S�F)-�Oi�zH	H���i�Xb����4��7L���h��I ��K2�;A�I��h��BJR�`M�	jv� 	�$�!>�4���[��;�+EY�6=�Q�"�_7���������▩��11D�Kj��g�ҝr䅩 �gtM��@I'�����j�	/g<�WT�����Un5�V������-����T�V�w��x�"�e_[Ԝ}��&A�sU���)a\wi���X�dw����3�#�@1����\#Ğik�C�,���U�f'�u՟�;��H�7�kͥJ�=���!�O�f�ˀ�ρ�޳ϐ���qi��	��D�;���r�"K�ip!��EX�g�����T���_>��=�N�ʉT)��(j�O<I1*�"�� f�ڶLR�n'���kVM#N�lQj
 �d�ZM���J��@P��z�o�d�#򠭀Z��>{�}iv��0�A!�U����F1>�s�KѺ��Z����A�	����&�+ݝ� ����ՠ���00b~hfTs���zq|-����,���'�s�+��9����t�K��Qu3:.��� qڄ��,�n(Jx��5�]\��� (��&�PP@㓓+�eԮj�n-FI?����+.4���d��^�������L(�V~΄t5l��S�(- H�Di�;�EO�r#���%��whm��� ��5�l�-�[q0��&"�%F�{9��T�j�� �KKe�"���E`�:ȥ��@2y�p��0801U��9�����-e*&H�֍;�7 �!	
T�H#8�z	6�`��d�h�ҙ@3��`TI�BU����N���?��%#�@�O5���x""�������$��H�V�F�������sR��N��3[ ���Rt
q�]>�����m)Cwb?:�M����:��)J7'��a_Nt�L1��ȷ�HH�@d����:E���А�nV%J��va���qH�Oc� �Z�4� �=�͎}� x��I�!D����+G���r��h_c�����&9=�3�iP�� v��h>�4���+�j��f�&
�A^��� #o�^���w{���d�w-ԒOjsj�Z�C~��[�eOT@3������V�S��\��*Li�p9�.Ԯ��d�S�wz[x�����dH�����^<W��+���=d$ F*�R�p4O"E�m��M��&��ϩt�&8��xw��V���&���Ж�X�����JS$��-
��������V\�fibo�W�\BH����q��D��R�� h-Z�j�)iA$����ΰ^x2ʂ�Ns TvWx�C!JuC*Wj��)�^lb�a�d����i>�r�[e��7�PS�F�f֚�oj��v�B˪ F'�~���M��v�+g?ԝ`����8�&��րݓ�}��r0Bh�*��'5��YA���'�\�-��l�'�V_sg���nAu�Qr����\.��4�*	ʈ�:�<�Г�?�E�5l�����]e����n�R�P�R�"�_��r\Z���ק(z�$sK��þ��R8��E {gq� �w>k�!D�)�6���<MV�_�J��-ɢ��[�	�
 �
$��Z��)~����H���$"������� l�sI�k��%p���А��"���E��&���{ƞT�� �����4	 ���}��*���wWuS�B�6� �������_-�;m̂M5�oR��o=�w�,۽t����ǻ���]Մ��) �&��2���}݁鸔�	"��Ap��JC��i��������T�v���e�B�1�
V�_ҙ�6�j!JIT����̆ӏ&����v��'$R랛�]�#�&��"���*Q�{��ZM�V =t�Q�F+CRI0w`�b�N��+y�3�8�$��[�n�!��LEt]U��Sn��U�d%G��v�E�a);D��-f�U뾳�sJ�
�٥uYy �; �8����ڛI.�s�\���������ތ���SHm/];.+�	ɥS.콱}�Ǌ�v#�9/�)�đ�T�'WK��-�6������@I!_�e�Im*V���W.���62#�.f�6v��	�k�E�u�,�$դKe�ۧ�L�Ͱ�=�Yp|�����pst_Bb�+p�w�������{��3I5;/IR��H�z��IQH�Ru�>7b1 ��յ+-���}*��X���"3&9�M��L�Z�!�3�@�$�� �EuMsENHDǊ��遧���NSĥ�6�)�H#�iz-���̏���u��t`Rk�v���$昤�=,\jV��BT�g8��g��h̤I���Ga� ��F�\]�ϩ0I�;��?I�(�I��ki���9?Ή6�g2��-�[�3�j��r�=}E93m1�4K�B]>7O"�t����@��Kb�� J;�Q�ۏ�4;����BZZ). �e��� �V����RD��l�:H �tŒ���S���R%y��#���CvdBy�M-\_�AP�����{5���{_4�Cs9��}�!9�'���Vuz}��V=E<WO%g/$y2���NZJ�i�<��w�F�Փ&3�e�z���Z�fI&����Rg.L׊V��߸��+�7��??ʳ�$ H=鞅�J�����>����y� �uH�Bd�E�H ¶�qKtM566�B`�����D��+=�)�wt T?�sGX���j��/�>R2���:��N
Nsژ�FJiԍ��ɌEN�� �@���~�$�e=��\2 �8��km'n$��qD6������B83�&�o1�RފG�I>������ ��Ȣ4�%�<�`�v�(n�]Y���;�ܶ�cqQ}�}���݈uą\�A1�*�6�4h�"��|��?����7�"�8�S����El�ٰ����I���9����#��N�F<�I�=�6�$���ɢ��$�-6;&>*`��	0;��]�7n��9�n5 ��v�(C�"dVP�.yh(ho�$}+�0�?�z��|Q��� �����h��}h�������H��m&9�U;��?Z�k�J&2*�z�Q�I��w
c�!���Θ����*�qv������%tjǎ٭�����G�	��pn&>�=�Q�	Q��i��C)*Pϊ��r�t�(��[B��+����� �������l�j��� *�C�*"Mt�T��K�)}�A�.ԓ����V��.�ܡ* ��➴��)KT��0c�B��.���n�=�N"/�7���-߿���!�d�ޭ���`j׿lH�E5`�\&�V��66�m*��SJ�?�;c��t�������A�������ƠϨ�G�8���J��lmH��}�Iq�%�C�!���@�w5��c`%�⵷����j@���׎� '1Z�;���p��ϧ�r��n��A H�(f�� �ʔhg�q��aq�ѢQ8hz��w5�+I"!#�����#q����N���fDwȢ�_Q��Q ��Pܫz#�7���?m�D�21�C����¾O4�$�ր/-AJ!9�%V�	W�{��>��ߊU��$��h�k���]u/��75\�-_������zp���j[�	�W���,ǵc4�����������O`2P��y�S`��%��'�D
�h�;R�'�_$�(C��z�Khp�G�P��-���)j������_8�����}�'��	G��&�� CH�\iI}d��s[������*�Ό�<p��犲ii��=4� s������G�n��ҽOJ���PC{�H���fnPp���5Gִ$��S1'�W*d�rN�ˇ ���DRW��m�T9)��ƺ���7b�Y@R�d�\ר\uKXݸ G�M����.����U[����qa����)5��p�A�#�sc�T�Š���7�A������%n�-�՞�K@����\� S�p>��9��Dؕ�[
0�dк��ۣ�h�F��A0�� w����l�O�"~�ƺe��Nԃ�]6�RAJA�`E%�ҡ����PG��Lp)΂�q3�f���m0��)\���Άĺ��*[�t�@����gh���f�݈��J������'�sv`�΢��2)U��7�H
�"�v�-G��Z'B��@�p$��_��ʛ*@$�����) �������#���Ԏ?�i�K�.�LA�)��@Q>+��F���]F?*F�f�dH����L��U�H ��Ό/�8�W�WAi��� ���m�����P�D��Ws�U�۶� ��nY#�� >hK�^n[� ��s�MvK&u��R�x�K�>���6H�2h���\�H�Y�L,��ΐT� 8�g�=A�miAM�3����-�k���|�+��)Z���ۊI�5�4B��D�c�0�w�*�3�Э���6��T$�j�-��7[Cq![H�?�3�-��&ڪ�)Jm@̓�魽�d�������g�*uݽ���Y	 LWϽk�����;�ʭ�{֥���*=��^]z�(>)�ҡQ��ue�d���$$���EJ0G���h���)*��<Г��H�� g:n�}X��f�m$-b{�Mu��HE�� y���M����6�`�)f�z--�P?�~��*YK[���J��]��R`G֔�l��]�߿8\ݙ���- �d�;V�-N,��g�+����Ǌ,����~~(�D�'�:R0AjtO)N2&�eP}�
Z�d`��ǴOz_h���B�<�Q���6���"V]�*�ZP�W���e�4�fҖ��	H<�K�m�j�q77;R�r���V��i(JAڜ$�³IۣDU+�i% $m G�Bv� �&(q�����:W�OqD��kfc��miG)�sJ�rD�&3E5��������  Gӊ�VI����J�2I��|U&@�R�$�(��g�B (�[r`Gz/A~�
��۫����?�z��8�땝�b��u.7�k��J��<���u�T:��\�U���<WD�ԒSs��Yշރ�lj˚t�<p�QUկT�J0c�(;?%K$� ѩ�e���%]�K%}�£�Gj�r�΋�h���� ��%{XYY$w���m9(*��Ѵ����7R�Ԯ;6y�޲	9�+kd��錨䚕���D'�h�!���tqbI�g?.V��&��Yڕ� p&��r�6���+]{]f�% ������K9m�	���i:Fx�m[0��=o��.\+�1R���0D�� w�����*e���*4M��6AKZ�J~j:��v���Qp�	�Nb�j�-�J�����r��%�y&��v�� �1�L�RZRr�Î���6�H��pn�H�
ZԮ�O3��W��&7�1D���Sl�k����d��T6'=Ʀ�}a��	���o	�&�h��/W��N��qJ�XW�B�(��pR�B[�4��[	L$v�l%�o�J��=�F�ZF�
�ln\ny?޵q	��i1���$���Dn'h[���<��T��%P@�sA_���T�H�O��}��M�	��$�Z;�[�A;��(S.��<�v����,�B�Q'�P���l|N�ej�ZB��㚖�	IV?�(mP����T� 7��5�7��Y��x�M�Z\AR�I���F��3�m�ų�?�V���x�$)`cr�&��C��ڑ� �Ma��L1��՗O��C`(�j�Ot�87%� �I��M1��}�H�I4%ކ�h�dv���p�F��Szm^w�{R�#�j�6�����8BD�}ޅm+R��U?��������.(7:Q�PT��/�H��h��/��8��}b�6�P�;޻~������Q�<�纾��Ê!��sޭK�����qI�N$v�4����' v������J���i��6S��1��M��WtKgm�J)T��^:6�N^�Rs�	c����7��D���i�Cvv�J�V]�l��� %(��M���Fc�+:V����?�<n�H�S�qV�zj%kr�1�j;�����5r���)�\��堒"[)"����rO	��:�IHV#�@uBn��$w'��Z�ͅ$�8U$F���P�
�~+�P!��T������凒���u���2g�j���������X��[���BF��SJ1��j[���Ǣ��d�4�]�P���fO&(�E���w(X���[_���[����I?ʹ֟��NSN�������d��!���^�`FY4�f䀧A�f�s�KI� v����ŵ�@*s��Z�v�eש*N㏜��u.�˭���@���~����<����E�ʐ��>L���EMz)!(�3[�Hڱ�&'�[��T�R����8B��m�:2�TVUf�kp"����utYZ�	 /'�o��t��Oy;O��O�y}DS�+zt�5ɕ�j��W*1�<��� ��8#��jG����l�b�4��BU���y���%#&dQ�H2sZ����ي�h����]���i<O�:cL6�m�FEP�I��Ǫ�$��u��4�01���Eз�o���D��q�f��>W�H1 կ���:�
�Ls�QT��J��QD��G��N�3Y( �&�e)uP�4YBJPv���kl/􍄤$�;
(8�����$�n���pI<�	;R����x�	���{�nj�	z�[�ү���^�w�-%�d��>�ߴ�5�T[�����"Mg�+|P�E%l7M�m���R� X,4�ݭ-��΀m�����)��v�u�}��@���A6�c�t�i�'z��,��l���L )�:��Iܮ3K.��t	<��(R��4��
$����I8G5r\�q*T%D�������D��l�������Zgr�GqF��⪋$l%8�2Mn& Q8�+F��ψ���F�n�@J`�I�UĵH��I؃�V+���N��W�E�>�*G1�hG��S�p�jg�)H��Q�E���j��v��j I5�u����kM�Mf�S�DO(W��Q�)�+��9�h����6ii� ��/,ZzF�5�+�v�%� �K����L%#�2�e���?4*[p���8�iK��r��������E	t�=#��L�FbphW�/d��㶶q&�z*�VM�{�@<�����Ӂ�q�ۃh�}#�[�!(Gy�:y�탉��dj2٪
NXu'Sif��=$��T�"�v��E'h$@��>�-?�R�
��uj�5�Z m%>i�6��'ƚ]�����tH�he��G��[-��������IJ$�kbTdn��=W]qKT��Xi�I_��2�h�[�W��+�ArH��j=�D�[Ip�Wr|P�(%F��ڈ�?$���X�!^��?��*��7���T�4�z��+�ID�o�%'�s��� l#��v�Z5u�A�(7�I����nĒ	��sK^p��M] ��k���$OjG�$-$)x�9�׏zaCn��Ru����C��*�*)��]L%�(L�St�M\��Hyӵ����=N����~����;��G�VݺJ�	� �-���;GOJlmUV&��O8�g�����W,��T�8���h,*l-|n=���Н���D�Lƚ��S�jG	W�=��R�L8��4�V}���K��hIxl`WC�.i��Hn-�F��F��n2�O��/���6A>(��T6��k�-� 1�i�ʹ�,��4� Ev�jϹY���԰ ��V�]/${��2�B�A��/�mN��Sw�H%BU�Mބ�Rq'�#��CiW�VC��ѭۨ��d�5Ύ` 	�EtN�KQ	H��++�p��|�h���h%&Bs��-��*�&y���� {i���* 'j%6)��R�`  �5�QR
t暖Q�b�i��GZ0,R��
	OҖk:�1���:��B��z��Zܦ'�(�c�KkǙ�䚎�义L�v5��Si�Z�?Z�:�N���G|�$��.��ݵt,�?�W��=a�0$G��5|�ޟ���@Ď9�W�4�[)"<
t] Jb��w�2� ӫ{�] ���\�:���T[0y�-,����A�*_�x��0P��'1Z�z�k�I���VFt�{�����W� I3��$�jZԘP���R�Y���I&	�0i���A1�ij���'�65�
`AP<��u!�"q��M5��1=��D�{�E]&G��D՚t�n0�M�,Ա>*��V҂� g4=�Q$�����8�h�H�)^��~�uW��L���?��/���{�Ǯ�R��Oy�s	�wL�#��7}������N�3�����G�6�	#�*5�	&@��I��s�I8�lFs3�n�I�>�N����[II0�H�Q�_:O��Х&	�"�u&��K5%&J�D˨�lD���A�*����<��K[`�A�>���I�iiJTS�w�]**$���5� )ꂢD��dT̴}M���K $�q��D�� ���c�d�=�A�����/E����������Q��L\��a�+��y���S���$2�K�����u���_Ot���d�v�Lv�՞��-#rȜ@�QZ[��qyQ�9B�<�Ф[wѲ�}���
� HTbdH�ԩ*Nl�n��#*��'��!N�(�EB�2���Z�Ċ���ō���?4��ĂW��a`�Rd������§���@ '&��;@L�|Qv�i[�Q0<�nޛ�lB	ȫL���c�Pn'��,Y+i O��ٍ,z�ρLXӃgjO��+� �/+;S�ת��U|~��_������q淸G���mH�s�E���[�ĉ�R2*����j�|�fb�Z�	XQ�$DS֙Q�����H�Vݫ?X�םF�!��)S�Y���4V	`@Hɫ��p(���N3JX�v�ꄮ5�JQ�v�N�.�D�q]�jv
I*���� 8�g�kZobK�=�-IQ�����M��%0!D�ku\}��ڍί	��.�[�=d�8s̚��f�m�Z/��Dv�C��Up_Y�G�I�5�ul�J�
?�h4��'q �=�����^>AR�@�'�\�������L����T�D��h$� j�Š�	a	���[m�RTn��v�������9�D�!2�bc�+�mN�jN���2����ﷱ��7�ڥj�6#��ބ��
W�$� /։"��h)P��h�@N1��}`���9���NA��DU��Z�0|��y�$w�����=��yA(�9�@عV;Ͽ���Bm��D�&�u��h��W~���~D�҆�@���/� n�*ۡkK�JS�h��Us�|�#����۠�	�	N��PIhlY�t�1���Z譴B��HȊ���ٺm
)��5z�i.�1����ܴFҖ�m
!��1v�H�9��B�=n"6�
�:}e?�'5i�C�m���4=��xǚ��-�f��5]�ѯ�TLfinA$X[יeC#�4�ǩT��� v��O��n�P=��p�e!�� �
���ִ�mhI����t T]���34��#�� ��p�RHU	x�u� n������E7i��d���Z*�i[	T
6{��*�yn]Qb���Բō�{p1���6ޚd�5;��y>kgU� D���aj�*��yV�9��m�z���,��@��]�Bk�m����h��ʙ����ipϦ�*Z#)����"ER5=<�;9�uJܸ8���6^�$�*X-�[�й�����nצ���nt��	��%��҅�����Pt�j�*J$m�*����Ԥ�����.�-���M�:u)�8�<=��3���'���6�
�`$��ޮZ(Lc��0gMKk"|��'G>�Њ���zTl�	R!	����*c1���z`JJ��3�U�vWT����o�JF{��/��B�"�H���ų�)A L
l�st�u�a�;U%*q5���/�E	W�x�Нg��]��1� �WH�Sڏ��ܔ�c��T�˻,Eeꥷ;H�ET�CNG	�ի\Ԓ��R���j��ʗ��"����
���3R,��`��B������?	"A�~�@)	YH @8��Y�r�!W+L+��H�-�����'��S6���� �*�X����$��ˊ%C���?Z]��R���RfԞ`��UBw-���� I��HT�x�i��� �ކ-C�@���Q��X�ޤ��g�Yzw�.5����mJ*�1�S��K��^6���tw5���W�c�WM��C v��ɺ]��Ireo���Z�M'qh;t��G�*�I)RѴ���:����hHB[� �\���*}e'~s���1�'.@E;I�
��p	ϊ�)+&R���!�'h�y�l�-��9�ٲ.ɞh�-ʔ��f�!=��{.���R�$ #�cod�x����[����`ͧ�(��EVB{D��0?3E(�!D��
Մ6��n�})��a2���j�D�`D)�	�4s��-2���B����{�ب�md~�UE$�>��<���`m_"��Ci#r���(�[j��"8��:%o���+��4�?�W>+�|����o�j Ӗ��(Y�� �c���% I��S��%�P$�R+i*K��&�+�܈�7X[�JS'�94����Ou�"c8��<ȊMt��Y� Ng~��9����鎖6���)8�9��[�28�$������Ҁ>�g$%ň5E�V�MWo�mR ������B��Ou�_u![�	0yW���������7��NL�v�U〤@T���
������[/&�P$��^��tE����R�����g��ڒ�Lq=�Wv>�u~և	�����W�'h���j@6j㍅��		�� �=�G�L0�@	�~�4KIR��z%���9���)^�y���_��]4�� )�$M'}m��=��{*$K�K|s�	N�y^�NMIp�R �Gl~T
�R�*T'���Y>�|�O�O���S)�@JP�*�z�o�L�B��D�Z	�;S;��5%ۻbv"h49����R��CMJ�>���Է�)��0�)��ϣn�R@*��U�"��&`ă�W�(��+�
*P*5�ޕ���\��T���Il� �ؚ����-H��ғ9�#Gb��r� %8�V�ԍ�O R7�r�y3��+6}?r�'�<RyXTtkP>
��Պ�įi�v�_l�xʤ�$�����۶d��W`��B���$V?�P��6:�j��@MX-o���*Pi�n�}/�I���:m]�'�U��� gⅹӃʐ>��C�3Jm���>�� �Ri�v��⛛ �F��Jo�!J#�V&n�$E#v�2I�;
�/T؁�=�e�=��kGF� TZWs�p�`H�@fm�5'�lƐ^\�c�)�����c�f���z[h�e���& �5�-}�Fi��AJ�P��JMDB�sjP�����ץ*T
	��A�U�B��)Vi.���� 
ut�K��<��^g'1VC����
J�"���G��Dִ��P�T�M�����%d�>>(+�d�$�St S���5��3�(Հ�B�v�'�~u������I�ԕf�8�	���XIl���Z`�.�~�����j��uSl�$�G~�V�|���L� pk�k�je� O��5i[#� �5Uz�+2&?*��OW�M����4V��%(%`�y��-�.ܺ}ø�3�kR\L�ثY�U�һ��"��w`x�!E٘$�Ml�m��G|�k�wKR@�A��Ջ`J� #�z�ڒ�fc�D4�Bd�{&��iC$L�'�k�`+�3��� �Ĉ��4E�[�IT@���k�5���-���t~�����(�=�=����q@co֒�B&A�h��x�����X��`�Lf�-$���I�?5;m�1#������;��⦳�\��Cm�VL�Mh��XL��3ں� ��I�%�-�א$�T�AB6Ι�?�j�*ջ���yY	=�����Ih��
{\�ߩ�l!��hH���~����'���f{�ݰ��GS�k���� ����!aIA��LPm$�Y�F�	L�����G�GH%�f@>8�Z
P!43c��4[|d�5v{I�D�~i��Iʕ*�K�wr�����2y�A챂 AI������	���(d���a���'#��]�0��K[T�`1M�pB=��@ڶRRVw(�
1# ���U�ڣvS���v��"V��f�  �;y5�e�[�ڟ�VȈ��\ut���[���v��w�SJ�N�E�*BG5������	t���Cc꾭e+P���z�ҵG��Q��ʫ�U/����􉤕�c�D 9�YR<�¢Z&~���c����*�Ԍ$�&��ڢG�XW�ҿ�)�E���v	x,m�T����(9�L�]u�P��I
gl�~+�!����k	�v6�T��J��^�mD&1��O5+6����EVo��G�S	Mr�7Vt�(�]mN<����o}�ݸ
?<S3��e)FTF"������kn��1f��u�-�Hp�P�	��i���;�\@�!W$�8����F)3κnw�<�WI$b	]���;�S ��4@@��T�k�N�OUP:�Z�c�f��od/-+p$�rG�
H.��B��O��?��^�����@0��7�uJnG��,y	qjR�� �1�7���x���_N�'���(��N��H� �?:�w%DH�V���	�&'��$�ځD)?@�Ң@� <��p���8���l%_�� ��$��Q=!H
�\$oi��T�d��4[����jWx�ATy�L>�o.B�By�A���۷p� ��/�oT���F9�����@~�E�˺:֛�̶�����W�ԍ��*!(����tM]n�9�?Z�����|�����ɟE�V�[)��4�ٴ�ɀ5C�ΫK��#�]-�ܢA�Ҕ�+�Θ���C@�@1X��wt�	2G�j���2�v��i��n4��8�����z�ś�A��i��%��k��$�R�R��n�s�Y�1x�у'�[��w���O�c�l:����r^��4�f����P3Bӫ-m�����I�(KP;�L�� Hr�2@�J���;թmH��V� �?:��t��2��h･��QE��I��%E)$�ղ�)I O��!f���_vNT�z�� ���U��܍��*x-�'4���QB�S	lʾ*�(���\$�
_w�`+6�� 6�9��i��/q�Ί����q;�k�]�j��
?�j޸����P���P�q�SuK4�� M5wTA �v�]�I�F�dB��j����;�|S��=�c�*���R[9� W ��������N���*��Ҥɞ� 5B��,�@" U2��������T~��@B��pN~*���,�G�r���S/���'�3ع�{RX�tL�*�	Rwr���Z����d�Ȩ�ߤ�>&�7fT�-Ciu��\� ��6#8� ����"�;��O��������m� �F+���>pjd�ȑ�"�Ty���$�3E����`���,�Ǫ�z�P�BD�n"��+�$�DH�~(7R� �"��[�����h'���	���E�'p��Ekl����$�5�m
�) +��z�M˨��L	�Oz��i6º�B�����{��La�FԐ �e���ChJB�T�A E!olkz�n���&�j�9�F�)F�5+(�8�{k��DH�&�D�s�&�BA�d��	�0~j�a��2c�H�ۓ��A �� =��ma$�I�b��_�� ����(��)TNx9�[*�	�s�.�n ��jt��
��Ø�M��
�;�������5�hH1���dh=K=�Ϛ!�J��&�mIB�$�jWo�zB���6�j2��ƫ�ު�K���C�k�X4�#}smw��U��"q����^��iV��V1�U�Qq����aX����ɝ��4�n�ܸG�S,j%��O��z�dp?�j�K��_c���e$f��t���$�v�d��[����R�4��-��ڦmeI�Pܝ̪��G8�&��S�)~%#'����B��<w�mҖ�($��Y]1+�7��V*yA0S��;�}-��/QX�`��|y5XcH��T�A��1\��[ggRZ-o�ٶ�Ȁx����|����0���jʻ��i�ٽ�bOi/��Z��G1ڙ���+,k�u����)�� �ַ :�q��g�4�c�-�0&�v�-ZR�w9��6��O����O�����n�-�R����넸ͨzFF�sI��Uåk ��=��!|}�FI ��Ĭ�5l-{�&8OaR��@
��F.R�0U�h��r1�iy`:
JH�sM�Z>�#�PN,pMNȘҐ�v�0A�m'��*�Ve1&bMl����B�H���+j}�<��p��9�ɣo���@��8�.]
 fg�n�Tx�@�'<�[��trD����'���j��\V��O�jn��	���B.N��9��yn��$e\�����:�"�Мn6��
��vo�4�J�	��y���ŕ�n� ߚT�X�ޝ�\C�N�Ȯ��u	ޔ�Q�5�Sm�W"J���8�oԗҐ;�%��
��t=L-��DG3V�Gx�k�t���B ȉ����23V��{�صY$}k�^��\��HW5u�F��ջ�������Sq7J^N�	�ղ��Dܡ����hN���ãu�6�D�v����& ���]��m�"�������)ųۛ��J#��50j;�}��kfմۚ�|��S�]Zr�>�G�Gj����8�h�f� 9! jM)bkKg>�'����D�M~��Q"�o��n�.�E
33X'�C����"��P�YQ�(T��NM{��3<�����V��$�]wb��*�q��ۿ�g��ז)y�1��\t�q����ԋq�$�3⏰��t6(�hKޞE�Jڡ?ϥ"�j�RH9�@5�Z�6�H�Rq��J�H>+g.w�A櫎\�)+�?|TeD��]6��N��n(�KeJ21�j"�O$IN"�ײ��)�wm�M6H#�7Sj�זNd��|��w�\�]� rP���)Ԯ
��Ff�Ah�7l䇜Q0U^q��� �B%��@��aD6�q;ȁ�~_�N�EѪ�PH���n��856��	�j����QWE�HI�戴��N��f�ڑ�����Ycq ����f�,0�R0x��rʏ�sZ�q�8V$Iۚ��s�2>h[	l��$*��s@�n��i���O�� >i�LhCU�
*	@�@�A�n��v�qh��(n����%����@���VV�۴�hL�M�c�	���T���@�CP$���%
3�Ԅ�FT��4K9 ���P�rs>+D��0{�G�Dc��]0� {I5#cz��֬˹HB[�п�p(��%4������[�
	� ���p�8��"�J�t� 85WE�n'BG�ہq@mP���Ip� ����l�c�7����i�w[�c�"d�k�}��H��oڌg��B�N#�/qs�k}H�4��0MA�_�j�?Ǟ�Aֵ5���n����*�5}}�/{�I�EVn.�����<�L����0�y�Cj��>(�Ֆ�
�d'�	�YR�̬s���b��qCt�h�/�D����I�?� -z�ر��~U�_�>C��
```

File: uploads\b89be275991828f7.webp:
```
RIFF�  WEBPVP8X
      � J VP8   �� �*�K>u8�I$�%�#�����inΩ�`�O����8Fo�#j���W�ͣ�?�C�\(�������0��笒�� �+-zII�OE�<��:;u��(0�Ϡ�
�P��b��H�J�{�{���!������aR��E��AU^�����s�
�?�������]k�s�D#�ڸZ����I�x>B���u����{�~ϵD���/	�z�T�����
P.k���J.����,��/5h��$����WQ]���iiR�_CI��/:�+f|�4�Ό�[?Д�ΒFQ����.D*;�6 E$<�E��������;��=���C�����I���~����j�79RX5��[w��u���([�Y���!�M�U��*��Iļ��P��kp�,�"��V�����[�$�vmLS!���֑i����pi�|�uԄ~���nⴵo=w&]�θU?�$�I������oy)��_�d�C�|�AZF�ڰ�C�6���l�\&_S��OQ���q�����S����h�,-��~��+��o�0b]����HS�+˴����5SF��.��WR �t_ߜ!��	���>���4�L���� ��7�NǵKI�6jc�R��G./��(=|�ᖊ��M�e�T_��(*�1o���Kcɠ�h��"F�p�m��@��� �� Q��I:��g�$�A�z uÒR�����.s7��C� ������JtX1���d��ч� �I���Q�8����,O�^�ސ�Ӭ��/��н��Ra��ܼ^�4������0�/�/�^0���{��kۮ'g���kU=�	�oF5�-���ӚS�xH��)��N&ur����"��0YZ��Z.���X�Q<�*h�7�Z�Ƒ���zU>�����l��<H��G��{p��������e�LL)y ΄YS`gה�����t�ySt���Q]r���~���)���bis�kS�<��)RK/����o�����Ԕu�aH3���^�� ���f3���;�i��&xQ����������4%��C���.�%w�ՐE�4���(v������v�_P��7y")������p�
�둄�$����'A������+���^b��c���&�qa )ؘ!��x�=�HJ�K�4K�^B������~�PDX�P2Zk5�>F5�k�|y�+�d��8*[�jE��$p;7�c52�dH�u�G��H����E��_�n����q�i�K�Ͷ���r�))�s����j�EݖB��=2~:�\c/�:�<��)�c��ѹQ��#"f�<euV�kjcZR��讁�.���3����V"��T�H�o����(�������Q�њ  ��o�'/�t��KΑ�*���M��t�a�j+�~.�h �Ѭ���ћCo����r�竏2�+���6�9KD���&-C��+�}�����ȗ�h�*��� f,��⾺��O��rO�m�i�����1�,�Ｚ��+0u@�G�z�~ύ9̪�Ts�����O������E����rh�	�"����;=+B�������z��/�0ME���� 6<�
�&z�u`X3H��u^�ڙ����i��tvT%ടD&/D�nѿ�a�����E��e�-��LI�{������1���Q�`� ������M(���p�S�����9�U��<����/�:Y���Z\����uA�0g�%�T�C����T���g?�<=nX"t�) 2To��U�Ƅ<�S� ��8j��z��&�EATlx��V��%�I�q���'�FY��N4yA�(p<z�1�^�ǿ���b2L���n	��΋��b��	����z@��y��=ۡm)d�n���!&���r�K#��(��,�`DbzY���TrM��D���=�&�Ū,*)�iz����H,�"c�%�,]>�[U��4�@�*Z��d��@@os���J�Q�I�/�wf�+=- �Xg��h��I|G�P;.�g(���z��7�N����>e(�����.�j�٭��B6)�̑�T�#���T�1����2)��8��7���ք���������=�)�"ƽ}9[�B�#;h�����,YB�8_A%5�t3��/T|��юR!5<y:��ۀsdñ�,E�q��aa �\�OI*FQb谿Ȩ~�?���"/=�0�����f��T��_�>\G�#ߘkV进�':�J��fm�g����/w4u7�[&���,n�.c�P��x�Sq���ԓ�!f�����
�Ȉހv���R��̾���O'�"������^y�]r��pd�2��Њ��:K��S��^�9� Gp�v�LАQ7Ȇ!>�bb�?�������&�"�f���'�YVx���@+���@�D�]>vi����I�y꒶��R�o���Uڶ�E3Rnk�[VU��:V�����C�wN�g�R�����5އd�9����¹���W��5o���3a�L� 6������)�/��S�|R4�N�Ϭ��uL����hs7�(vMR-X�O���p�N)���ヤ�+" y3"��h}�m5���� ���k�8Y�kv�2�5E�qv��V���x�^��p�I2�1P�ᲊ�e����I�s6͈�	�(��K��#-Y���)���o��Ѹ��1��k�LB�0� �б�.?g�� _U���Ƈ
�����Y�Ř����K ��,z5�-�CQXE�R�p
�|#�,E_�9F�!9;��_us�5\�R��Q��Z �k���-b�%?�c�6z��Zlb<=��c��>NLK�:����/��m�="���ِ"gt�[�,A���T�����[�o��s��%9G2Ʊ���.Ս�������v�<=��j�9�B�2{Xe�Y%{��Q#��z_��M�v�A��IOzF68m��wzZ5eHQ#NT�v�f��T�i��Q�7F������|�Jp]�<z�di��F����b�Xh�lm���0�[z,����x�J'�gŋ�An�|	��%�!���HQ2���.h����5K�wɟp��w�r෕^�:��>����cı�y��vd��j��+G���
o(�(x�:g�.e�bE���p�����}��EZ�A.���
aG�?A�73�h��o[�~S\�ƚ ���t ��V��3tm�y��f���t8�&�M����P޽N��d� r��3G�	%p�֋չ�O��$+�%2��'Z+�80Vϙ� β$�G'�2?Wq�{�2�O)�
��)�zQ�\�\�.�,rΆ.s��T�E;��ڽ2I���5��MW���t��zPc�R�ʒ�&�ru���Rő���~i\+͉�v�l�k���5[,D@j ���h۹!������E�Ba�$X�2巆;�O�z�D˰6c�r�''��dE2m��q��m�~!�g�/jꭠ>��)@��-}������QZ~��s��s�|���J�Oq�x��!5ݯ$�����u#[��ѐˊ�#[Ԝш�>���O�R�d;qtF��si
��k24:҆S�em'Eh��yr��I/@I��: �{X�!,�_�eN��.�Ah���z
Z���dʈq����S�N25̒�%�h3��#�W>�ȓ��h�
�XG?����I-ONV�,d2}ɂ�1��=!�5��<,QJ~�_�\��5d���|2&\�]��c�xݣm�O��&��;�C���9�bf�Xn�ah1����0�1O�� �xD�ݯ�9���Ql�f<�N�Ti�����X�r�>7�^���!9Q�5��r�+�Ž�#����&ޯ�N%ץe���Zupݘ��Z�r��A�S$pO�rlh��T胸j��H�P-'bE�|��j���e���P���d�����N�*:u�f�����q�bf0�ڭ���yV��t��e�qOE,v�3����I����d^���U��"cY��n;ܡ��_3NUh&����t�5[<�q�\T�"p�Wh}
�P�X-#[�!0H��u��+<��:�-䀲�]��њ���!��[Q�)��N�dl����(�)Es�N��^C�h�#S�$�AH�Eڤ���̾B����Z�E�{ ��(S��g���u��2!��;:��N`�8����~�5� P���,n͵�o�c���Q���t%!�`�p�V%�����d��U� ���u�Ϧ����ѵ/�0ʠ'{|�Vx�~O��!i����4�5��}��+���%�	�����T+���w�Ѯ�'�|o����*���9�f �fы�8���6~o)��8�Vz1�d{�ح����qYġ�05��F+����Z,��oȝK����]7T@>�i+r�L�n��0Da�`u�fB  ��i׀����,_�s��>���fCY�'���\�y�c[���)  �TpEO`_`�7[e��QzDOp���QW��,��
oF�_��I���g?\Eg������i�g��[�9w��/.���Ç���"B���#m Ikj�KCT�Z:w���t��*�t��Kv�!.�.hl+�.�kxXTAу����J��r�a�x��7C�c����9w����%�U��i�rZك�&��]Hn#l�M'd�ڕ�wۮ����Kq�������C�G�Ni!"�j�M��]��:[H7��
���I.����p�0]:�eMGB
?��k�����������@��]���8H%�$#�l8IqhZ �NF����ro�CCd �Z���pºwօa@�*�t� ����R-���YT�D�!���Xn�C��vu�B�sscO����1���l͓��K{#�P�M��.'c��I۲�\T��~@��:5k+��Q��\��ъ�a��c��
���#��RU�%*#�%.z���ZF��
�}7�W����2D����7��kP11���]�g�g_���\�82�y��g�0�i�M��;�@�  ������])^y,lF/.	���z��*6~���X���^�@��~����LN���&�E�\�(��0a��Vn�`;%�N��c9���y�G&u �Z9�9��A a.�Y��2��W4���<�ÐDM�눉��ǂ�����>���ڑ�9"NYB�)��-����@�5��<��,\��?iLȠ��}��8���,�l�K�� �`y"�����s ���`� };y��^�=_/�r�N��=I�����i����u:�;;b�����Wv{ySU,��k����������ْa��/M9�}�����x��^�r)�NE�����9�s�'l����K&+�L��������dmSrV*"	YP�>��)��+���K@&�ڐ^���i�vLu�6��_L[��]e��"Z&�]�滯�񮭣��Dd���=8��2�i`��ğhX�M-���߀��+��=9�T�Yٵ;a=w�Zo@w9��I#ږ�(�7�.��B�B���5M}zY	Uؠ�}�<�^�F,�{�J��L�F��'�TR��Fn��d,AN���q��I��ST�=�la�ς�s�Sq5!��ە$��*1r=�+���$����l�����u�-L돀6��M�(�i�bB��"�"V�+������ȫM6��)���N-�鶧�c��ZC�Ix1����{�S�f�υ�G�Gv��`�-l����]y�D�,�FYw̋ ���HQ�hAtIJV�G ��`���W���>�yS�ȻV��L�@�%ݛ��ϽO���r�kI
�����I�tx�)��(<��� �6�B��������O��t���G��ć6HK�V�e.SOO�t��יC��П�z�_0|��!���I��F���߱����ͭO �ĀY��ahBU�a ��]��Mj�$�b(r��څ���+��|��rw�ar���=��1`;/[$�h&�s�U�\�(����y��	�8�iU^�ZbQ�p((J�1:�h���w���Ć�l��{0~|���k����*�����;�VU   EXIF~   Exif  II*                J       R   (       i�    Z       H      H       �    �  �    K      
```

File: uploads\aa08e56633ef16ab.png:
```
���� � 						
	






	


""jj**<..<t		
		
				

		
	




w�� ��" �� �                                  @P0 ` �p�        @P!0Qaq 1A`"�p��        !1AQ@Paq��0����� `��p��     ��                           x��|xz�w#+2�*        �f�W�Ġ _�l��[�       tz=E�  Wi��e�      M<sI�   6���      x�F0@   �r|�     ��S    �r��     4��    �\��    ��     >m�     �¬�     ��[� 
T  <Cc`     e<�    1�Z�      _���   5�P      ��   5P       �R   ��       �J�  g>�       �P  �ά        ��@  �s�        �ж� H�        dt�� �        m�}  5���        �` �o�        �F؀ �Ā        >�P a�_         �F &�         dtˠ[�         -� �    ��f_�g]��    �Ӯ�0y�    fI7�@<ic�`   	��
��  �-�z d;T   _M�\��   7S�� )��   � t;   �aP Q�   ��{�   	D�  �}l   {�7Ac�P   n�  A   	��(   ��W�   ��  ��   y  �3�   _�5a�   f���  (�   �;��   �N   1���  k$8   �   ϴ�  �j"�  c�   ��  N�R   $s`   jy�  {�UNy�   &2�   cr�  ��)̱   	��   9H   �Y�r�`  �B   <��  C�<�   I(   ,��  =�-r��  �x   5��   Nd\��  �~      N��\��  ��   !Q�  :߼r�   ��  Na�   '{�9O�  ���  $   :�Na�   +ҳ�  �z�   ��#��  u>�  �
   ��@�`   �H@  cs|p   ��jC��   ���@  ��u`   ��b=   #�l@ �&�   ��k��   ӝ� 	�   /�
r�`   +'�� C�    �[p��p   D�CxM<ST    ���Z    =�w;<˯��>�    mz 5��    �|�    �T3�          :^p�         e��`�@         �N�u          =���    ���W�֖��0�@   )���   ��ep ��i���   �Y�v   dH�Y� 
j��   �� y��   2�R`  c��V�  �H� �  ��?�  !�  H�� �?Ӏ ��0   D#  ���  ���  +.��   �F  ��  "�� g{�   H�L ߠ� ��P �d    n@ ��r� no� /t-�    
Ga >݀ ��y {�;P    - %R�  #���@     ���wP  (�	$�     9μ�A�  Ht`�"�     �s�6]�  H|\:�     #>�x   )���     �3�n'�@   G�.��      Ga9��   �A2      �I@   �\�@     ��@    �ܐ     [�ʸ     �c/�    �~��    ��/�    )�o3�     
bS+�   ��&�      �/��    ����      f���  ��s$       V�� 
x�=�       -٢���}��+E��               ��            P   T D   � $  h  $  @  H  �   H @   �      �   @�   @-     �    $� P 	� � @ �� H- 	 � �� $  E�  - 	�� � $Z  � eh H �%�   ��� � Z  � Ih 2  �� d Z 	� � $Z @� �� � 2-     ȴ    �� !� � h �  h -  � Z	  �� �2  C ��  � �   4� �                                ��            �
�    �    �    �  �  � 	   � H   @@   �    - d    Z@    �    �d    �@ B@ �� �  42 �@ �  - ��@ � 2 � � � d �@ [� Z @i h  	� � �   � $ 	�� - �j� �@ i�  2 �@ �@ �� @ �     �    4  �$ hd �$ A h " 4@� $ �@h  H��@  �4 $� �h Hh  �@ g@  	@                             ��   � _R�AFuG� �`����0�i�� ��N�p�����f�6]��m�u��<e�kaL�`�3=�^�KH4�ݎR9���-rNH��i�X��R��~V��q���eM�4�3iV��3K�N�GS8���1�&��*�<��Ҵr$�!�a�t3&ɕ�J���>{�n��@��oE��>s����2[���U�zd�B�Ϋ�����ߍ"���6v3H��+��΢�Η�	T	tL��1�i�V�3�Ŀ��nr����r��j`���@d~�XE-&i�)�s��8b�-����'���G�)�:`����x[�^�-�(g���M�xȼ4N1Nx�Z����2��.7qe���ʮ
��W*>�G���r33d�+��8���->��[��;��n|b�ط��)ۀ�ܒʓl��\��Ff�vm�s���j�歋^;��&�n��\�*�`zJn2���1V����WL�uV�_W�����sl
�<��U��X�w�.�>�z���^8��}^�����]:��}\����d�p&:g��p,��$]���+1�Rmg�9WF��$�2щ�����^>ę���O��n@�Yk#:�vn�Qk$F�F���e��H�8��}�è�c0�6�<���Љk��Z&$E8��Y̒��蒖��}�"d�GPI.���5�Oz^�S=����~s� �|�|N=�X�!�pNcāG�-���1E�"�
@��
 �K�MH�Y��י����7#:�OE��7��ٍ�g��h�/"�6-��"�J+�P7��@��^%fچ��ia���VHB�D�4d���f;�"��8� �ƅ�g��0h4��L����b�pN3B��&/8�e���ɏ!�FY�RPg(�5H�Rx���ue��\��!#������X*7�<r�:'x�E��;��m�|��Ol-5oؘ��p�&��@��7}�
����G�<kmh�R�Q�f�z%)�N<~����q�9�l\}�t��Yi�s�zm�S���^�2\�� >�\��	�{f?Ε��'�C{UF��~�|� ��n\g�������8B#o�g���L�~ou9�_Ĉ�춳�}� >d&Ne~^_ğ����� 1���?��  �o����  �~�{�c�Ǆ��L�8�� �f�h������#4A�x�9� ���9�<�g�M�	�'O��G��www�.F�#3v�E9͔٣��m�9 @H�fD\D� ��� ?� `���e��l�At��~0kdQ>������p���Q;'�B� o�n��y{�=�LQ걲�=�LQ��ge�{����[-m����zP�S�{�����.���������J���6
S�=����̥?�z2�O�O���?	Tz��ZUQ}|=<D�|O�u��A��t��� �i����J|�G���sŐ�H�����꺅����,G�j��dF�/Yx���&�x�G��I�d���4-,8�Ù��Z�M9�9.x��ǩ4��i�q%����s6��Sc7{��kc��M1�{�2�7������k�÷	�'1�f=�&9�L��n31�������g��&f���������y�������O�n�O�nNs7f��w�ى�P�Q������c̶���v~��	4����ʩq?ۅ��Q����k�aeW0�UŇ�sX�O �V&��n���O���Z�+"7At�����vW��p~W��b~Q�G��s�����1��]6S�,�EԎ�u��n�Eu"=X�}3)3���+�f���=O�f8}&�@D��xΤ�=I��$�i4��Gu��M�)<ū�M�u#��@�&����<Clu���y�{j;D���T��=�"%I�]Sj|G��y�Vc�m��g�����ݹ�ʫ�^�K�ouIȫ���}E5¡�Ri��u"�ﶤ����<\�R[�W	�/���t|t�?�%I�>������ ߝo�=��Mkt��t�y�?���&�e���w�"7O=���n�O,��/�<�2���;#��lW?󳕱GDvGU��_�� ?���� ?���� ?!� ��6&���¦��oe���,U��``A���j̞�Z��1q���5ͫ��Ʉ��0Av4&�6ti˛
4~�Vɖ/�O\��р�I�R��%�a�%o4`:�h�����Ex���D�)]d�,�w[�
���9����iu�&���/lYnd�@�oS�Q�(� )c�H^��a���� Ĕ� ��A�:� 52MK���$knR�bJ^M�����1%/'�RF��
�&��Q���L��<D2q����� �����׊>l���H���=�JY}%F}9�e�������LB����u}4��2�g,��>c��]W$"��WcTj�*Ѥ��1	q�&@"|5��P90�rh 1
д6�C�B��p@V2q��6 ����8H&��ko/u0,J�Mm��pQ��vG�(�SB�ns��U�.��g��bHb-�V��k�A4��)�{JTA��S�"j��6 ��H��v�M>j�:�P��Z��f� �؁����؀�+l9Okj�:|TP[P�jH�d�)
�<Hԅ�^kc£��ͳu���B���E��A�޸� �[`��ޠ��T��m�߅��)9�c�ߞ�����V�3?���eoL�n���+jf	oD��w��9[T-�@Pu��?�r<��M�y�<�\z6�3r��>��6�d��2��2>	�nta�kJ�[� |0��#qi ���gnR~/,ż����ŝYx!o\��&���1eG�4�p.Q��\$�8�rx��RQ�.�|�EĎ�!혒����/��00&" +��`���WU�O��)xh�(�7b��1�F�����D���ʆ��ç�]��&��THp!�~��<�+W�n58p���QRU�8O&��s1Psj�0�F0�F���%�ш\k�^"�L��s��i� �H�?vh�-�s�b:-�B�\�Al��&��b]k}.�2�L�060u�(V��b�m(	�>3�8� �����(B�y��u*g`�(�
�@.V#��` 	Xf�C+?O������4*0ebWe�$�<�x��eswG�H#dS�������/��l ����@�q�����!L[Y���#�p�N&&�Z�I���Po�J���8JS������n�!�:���@�V��1�)j�A+�����<&Xjn�a��/??t%��p����>0�Іl���wS @�p��S#��Y�w�*��D�Y.1�նLoP�����kO�y�<�3dyy���М��.�-φ]a�'+>a�bՌ�e�W|���7�_�L��{��z��nJ=��19,��{Q�H���v���e��,K�%�"D9� X������ ���S��|0Լ� D�����g��#��V(a%INA�3>���X	s��81 ��dHcW4-Yr#�jZ�1�o-���t>c����[�����Z��*�%������ ?!���� ?!���� ?� ���F��+�Zg!wF��Sf@�¦�>�c�᫥��G���yi��
�D�wV�@?J ��
�n�G2tV��
wV�42��4�@�c,�]���I`�� ��І�J494j_�J:�}��l��P�9��{x���bxh^��i�}��`�"8?Q���*���H�o���� T��� \��\�G״m(v�7�Ǉ��9MNa�����`� �s.^���$2�ȡ!���ن�%���2�<�����r�<Sb]�����2�A��H�d5����J�8�Ǖn���eȺ`/*C">��A����@ �L���%�mS�B˕��8�� ܚ �{��8��*u�@�X�.%���\�$_$Ԉ!��	��x\����X_���������Q&���
���^��(�@tނzڋ} &LYԝ�В�#�u�d��4k�2`�E0�	�`l���8������-��bʏ^c��� ���l��v5 �\�$�$�5�B��xO���@�@�()���I�(IA�0��f=����&��&Xq��@T�$"�S��j�8��6��l�?0�� ���vw��=Đј��s��{\��K��p��.��iE�����#0G��E�b�
�'[��D�va  #�M�3 ���"�j`y�85�F��~��� !Z`�hR��Z-Ģ{C^���p?�3&}��Ϯ`.4� yכ=L4�_�,�A�	<�����T���&@=}�X/��N�L��"E� j;mӂ�Ķ<��@������U�b�������2�q�;ۜ�[ml�?��#�-�Ar` �<~:1"LIS����꧖KC���t�>ē�x��J`A絶a#A2�*�ut߫jғW���� c��졄����2ŌTIl���<`� ᰶQc�NV��v������d#4v��@�A�^��~�9E�\AC���@<��7����\"[9�n] [�������:�b)�����z�fpu�Zr-��u~[�@r6�io�� �fh��ߌt���Q�S��GAoPr6�xvw�UI��jz{�V��Q�P@�luN��oT`��A@n�� �Ζ������5w{o��![���%�A����8u�-��� �vg� ������6�s�P�ڑnVe-�����@P�k�䅵`��{u�j�>���IC�	�0m�������$�5-@=�ψ@�!�kɬ�=�����GQ���v�H��I�72���!�݌ Բr�f�����P�C��|Y�� &�]�����to�z gB7,�83�	" RL���S��{\�.��G�n�p�t=C�&]�61ȃS�dx!V&�ur4?��Ae	�B�
1C��<��` 1`W�����%A�������d#Twt�8[��#v�*
�ќ��X.����HHX���@�%��qr�QTgH\u�c�A~HЉ��" fQ�4�١���Q�"V�[N 4�p�.P�>u�o���ƧV[�0Q��s�����}R��/;�!�<w��y#������M��G~�'*q߯�H$����;xS���&rh|�Q��b�2�j��7�yo��<������ZG ~7@�ƱA���� ���̅�W����j�Iv����q h`�.�[CK��kDF���a5�dx� ��:aP����?H���_d��͡�> RT		�����x����lJ���Հl�<~�(  p��##�)S���P$]h$�L�����!����Q$"��36 ����n2-��y��)��8`f,��a�wa"U39���-<����F���ɠ�jfl �bT1 �(ɀgJ;����,��ٰ���q���%����T�!Ƀ��V�1_,/�q65g��Tx�5'@*Y yfˠ(	0����."<h�^��Q536Hv2!��7#� ԟT��C�0�S�r#�z��ZB��f]��X� �8�. " W�  `.ǀ�;�����5�!:��#��p�L��&�ʼ��e]-1=�~
�x�U�u�� ���"y�y�DEp �Z�B�#�� `  ��T?�H�BEʈ�b� k�tC,F|�Z�(9^R������!� 4-����zM#y�@!�!3�D���<��@\!iL'&@HD1 �(%���F�r����MtM���  %q��`���I�e��9$J�1T��jn`!T�"�;^�Uo'�_��R���$=7B�5�esl8�D�G��u�H�V��o� ��Y@��m�u30 A��!NO9�
�ɆD��w�T�;�,\��y�j��<���&f�{	���#�y)IS�!i�f9�lAT����ZP2���F  ���򣋘��h U�NǓ:�;A}�
@1(�s�U�NatC�2X �J� ���Y2z�4{7Z;cB	��/�� %j��6V�!G��/�'����%:(�CH�$�(ݓ���(]#a�f 1�!��'i]Z!���n�TWP��>�i}A���0�; ���`��y�y$�#��K#?�5l�H�����)9а��{st��w聳A�?X� ���� ?���� ?����
```

File: uploads\9f15874dc07da66f.webp:
```
RIFF�$  WEBPVP8X
      � g VP8 $  �W�*�h>u6�H$�*#�0�9@�inΪc�>\��G��L�oʦ�����{֛L����Z�Zy�H, �gӟ�Y<�#'$	�8;����I-�~ݿ���~��8�,�)�Q�k�Nn秭��j�����e�H����>r��G	����w�=�:Sؼ��}#�-����k�<�N^;�z��pT�d4-y�2�^s���C�-�"�Q���n�Q�˱��:���P�s���ɟK��?d���.�m�w:N��7`S�D?:�n"�:"�`q�-�XB/2���U8�p�Y�_es��_���m�j7��(\W-)*�aj����2�s���7��'�h�S�������6cF�6(�=���y� ��s�����|;�p�r�^O[Ψm�N�jO���F�G5���B��7�����r��AU%�門ehcf$ԟ���T���2˥�Y8t�µ�<��Y��y���e\7-r2$;`����c�`3���QF6�gE�6� �/J���7V�d��$�jG�{�Pӟd:j�¯a�O�,����r�}&��%����.X��0��J@Q�!n�&���R(0QZ�U���K��34����sS��@��!x-w�oR���c�C<�Ѩt�u�Ϙ�W.Z�����L����h�Z����H-g��,��X��̭�|��E�kÄ��*��b�fG�T|�uE���\��.1r�0׸��(98h��b��DT�� �� ��a�O�N����tp�Z�1dȼ���,�����%W��(����v����"�����&9o�d���n:�0�ۘ���}HJ#��5��:?V?lC���t��$AK��Q�(ĩ_������5��i�8%=����)�G�mL3��m�:������!�C�b�3�N���#1f��.CZ�!0�?1g7�hh�/6~Rǖ�<J��_ D��J0���KJҖ�ŕ�� QR`���ط>�+.|� )�s��'h@@t�5��bV˚�u�Wփo�?��A���e`F�����?=��Ι)="��w�"F>�Rh�O�G��e�;/}���q�z�w�R�����3�<]Z "�娖�Y/㪠{$� D�>�\��1,�eL|���h�˻�n�&��Sjw��; �\����y/3�F�sz��z���X�Ӭ$���B�}?��t�P�g��Nu`B�i냬[
A�n_GokC��x�aɍP��l��3��?T�RJ��}�����Wǻ��N?WV!!�돲�;X�I�wh�<\��m@�����˫PW��+KƏɆO�'*��ʛ/F�򆗢�h{~�c���i|��/��S
���I9�pv��b�|B���\ν
�/��,_U3uN`(��~����l}w3�8E�ڗ�ab��ƕ��08�O÷��f�0݉���i,��4{"����QyB:ɟwS垞���H	�h���:�wj�-�V��=��{/ΑV p�j �Ι:P�|�Ubj��Zs��6�V�Ǻ��v1ϛRU��z@%4�du�	�8����V��.�}q# �Δ��OWP8��(�Š����$�@ÂHL=����s��r̓�N%��`+0�������hDҾgNS�+n�v{�u��QvLZ=�V~m0q���Q�Z}όK���.d�Z�j���-�;j���d��}��D�_2�<$~�f�8k����O2$�q9�޹�����N��Ȍ�p�o�P�  ��*��`�L���p��*a� #D����Pams�I�rH�9-�t���)&�l	Ncy	��Kp�F��=��pOz^���Cy�D/���W�@�L��kN�<�c�E��Vle3?#OHV�_@�/�� ��^�SǙ���G�K��Ꭓf�soE�7�Lt�'�|=K1rq�؁i,A����B���.vl��4���D]��*�n��*)O2N���Ҡ�6�ƒ�ӥ2��w�YW�&T��lRЀ�.*��wD�RM��յ���&��H�{�I|�Oq9���љ�ӈ��o��O����N��W��Y�wYq�VQy��-<3N�Y��g6"?�Q'p\��j㾁���)�~1�ꪾ���/Q�2���*0jV�.��ȶbͻ�=,�-w9^ǈ��$�������S�	J�����ԝ��͕������`�/�P��#s+³,7���m71������z��=����O��d:���sWq�p���H�i�n�f�!:���8��d2ծ��(0�9iˉ���<���3�i4ɿ�I(R&$��r�$�����U0n��p�S�D�j�3���ڠ�=pu��<���q3i&ck�dû��qZ��D��Pq,�L���Ŗ$��g�=��v��#�WP�+�x�
�u���w6�?ޗ��.�4�����eKԛ��è@�����<`���{��l>��t��4����wOQ�T{�9�=���Q��<�R4 �(��И\�O?��,G������Sl�_���,��9m�j�{c�4H��,a�Juu��[3L������V1=��0�I_��L�g�ǅd���u��Q8��k������}�=~r7�O�� /��FϷ�r�z84#S���$�P�����ו
��ӡ��I`�K����pT�ﶤ#߽;�y�x��j���+ �4k�V�y��9%ak`	'�L�n��0���ˬ�@q[��/4�m��h��fP9d~�T�<`t�.DW;���^�� ��6$��JC�#�0�;��  ���p��;g�3c�(�_0m��I:tǱ�x�ۨ�Fg�m������ߑr@&���R�p3�y�%��Mri�H���/88�̐*�<�����>M�w��MI�	xL�>������М�:��M�	�5�� ~2.Y�6^p1@T�, $���U�dxq1�չ�5(����;S�|�Ð����tL�^m4��T �V}���0�z@��o��ɿ�'�z�q��!��#���-/�!i���r,�H� 	��Q*X�V��'!�ʥ��EH�~���'	T�ſFL��3��$}ց���T�pz��N�D�抽��:��(V��ѻ���1/AW���H�� 5�b�l�Ը�#[���]��*P�+)�y|�	�����L�#��|7(@ �A��\L0@@��1�ar=8���)���t�(]`֑�qy��*��������t!���1�8�A�O���� ����	�&Zp�.�/�Rz<L"?��6�%A�\�u�6���1Bu���6����\��sRƅR�[s�S��On%F�B3mr�����)3.v��4"��!��g��J���ө����-$�&�/Z�ߖK�ܲ�� ��n�u�үB0���XY�p n���T[iZ3!��a�Ğ�X�qg&�o�T�P�s:5��0Y�)���sZ�HdR���� W�a ]��y�|�/�w4�e&m9���-ݨ�k�g���D��������p��O��!RݸG]��Ur|F�O[UMX��D�c��ٝ�eRt*���Ħi�"-�`�˵
�W`4�-��}�h�w/��jR�`|�@S�o���@I�/zF8��'�h�ۛ$�)
`�F��:e0�j.KK����si~IK��tl``Gi|ehZ��T��8R�P�{�)�j�T��v�E.�R�2!'�!�ڦ��2��p�>}Q�ؠ#@��[��M{�G�q
Y/�}ES�*n<(��
�?�1TcW�0��F�Ja.n=�K�c,�=����+��������>�I/��m�"�o<vT<T�f�cҾ���S�:��͸�v B�Mϣ~^���W��Y�Wڏar�$��TG?0��u���b̓��e�:,2�����-T��}!�B7�ȕcD��N��� �ƥM����/��� �Q�8 �5�+#�(�]�Q��W1��0<�j.��LNam��&'/
繱/�?�����v]�R���)�C����UuȻ��&���lM,'� �����yDV��@Dրt�����@]�;lAz�]X��}�g�s���MǢ��ű`-!�&{��	�c��CeA������n���5G�/q1�����V ���oY���-��Pߤ-��.Ԥ�.�|�֝����S��s�s%�|���+p���B�!C��[�V�4��h�'��b{\KD+�	y#6�m��b��|*��'y��g�&y��kUP���ЛY����k�>�
�����گ�N۶\FG7Mעo��2�A����}�2v��ny�<�.4������S�j�g0ޫ�(��c{�����?kS[��̽c0Ȳ����NfDn��K}1�w���g|����0X�NR� R�Rna!�� @���~6 "LS����ǀe-���p�����R���6@Ȭ8M{��Rn;y���F��N�qOy�p�R�H78�S�	䧍���q_��6���q���0�~��o�[��~��l��F�hv��Md�ܴ8X�vg���6������)a�R;��dҍ���������N��sGX��#uK7˖I.��<>��,�O�L|U�FU����+��q�@�&��Rɔ�L2S���V��9�08ba�B�8ٳ������������^�z|/�JEl�J����Ζu<q�/1�q;R�Q��j"���}��gqW�s+�	�	?��i�Tgs�&20 "6 ] p ���XH8�E��E�{���������u�gG~����!�`ϛj�3��Z4n���#ܱ3�O����t�JI	�ꮥ�����rD�Fߌ��Q�d�� ��K��&J�����m��A�|Ig��S铉���\��ʑ�j��F	3�Kfh2���r����;+U#�/ɨ$���v��˞��G��dR�,2ß�x�κ�B������c�,$����l@A�ܷ���;Qa]��8�O����jjh;p�a���`���?X?3�d�Qɦ�~<2��<b6Ӯ&�2W�21���}���Ӣ%�tQ�f�.s_�'�e|��������#��	.Z*{��S���w�cw'An"O�w0�Q�g�v�?�ő%N	8yLiH�팜ppǦp���+��t8�ç->��1s��$����mcy���`�jԛ֬��/�ޭ݅/����Y�
*�=���,p�����yG��� jŬ'.�@W������?�'���AG?+5��[x�˴I�w���Юp�\7B�IL�Od^R�J0�֚�[1o�m&����o^>�C��xr*j�|�u�Z���7A��wr!��(�$ZMC-��1�Jjg�t��͗ҽ���(~�[�T��j6BÌOuEyu���{�j�w���0(�_ӪƧ^5�u��ޜe��`�V�	ӎ"S��}FQqz�|ÛgQ��bp֌f���շ����O�]2m{ ��Ȯ_�>�E<����[U�j�o���������iS�PN8CG����
!�����ؽ7/0H�%�)�&��+�I x�>�L����Z��Rd\h2��7��2��:9~B����Q7��{}�f���1��'DE� ۍ���=��������Km'�ޤ����]�s+- Gl��o�BU��I�'���J�W�U�K&%��W�> ��BOj	�J��zX ]�<j�֫D��w&X����t R�Wl�qٖ��M�2e�wxso���J���n��K(E�!�?��P�HO��?�Sl�������T(��e��������6��개�������m2��o#�F�b���Jߤ�_�fN� ���t�{�1E*UN5���G_�v(ZX����=� 5�g���JVZ��t}�t��A�6ֽ��J�����=�I�����a��z�v���!:�����L=q���v[YWrW�k�(�?\x�]�>� ��6��(R�ᖑ�=ԭ
�}���O�G/�#~��vG�E��]��x��S��ϑԉ�Q�=�A�VGz�_��h�	��f��=y��m=��l(�Z���Ԩ� w�}�wjݶB��H�XfH3w��ʃ7��[◑�nҖ���i�N���8�kl ��,!�o�z����A�����0���n��b��_j��yQ*W���9�th^�ҠL(xSf��V�"e��"_ -��B����#R_6GRĳ�s��\5��.NWX��ö��N-X2���Ҝ鲴?�/")x+����F�??$9����,/_�e���yO��;t�>�l��I���I�R�N�~��)�j -�L��p�<�q�A�4r.����9�OTĹ*��(�cife���TQ9#
:���F�Pu:���v����لC줆$p��-�2�n�՟��%;ڐێ%�9�i�k�̱"8$��oD_��K�$�Ш$�eJ�jΗ_��{�),\��?��9��LlA�|Eq��\G�bF�:�?����~]p>�8�`�pZ^��m�B(UU��M�u��}�p��m�^�m�V_�p���FѠ���
x��5A`~v������'"HA� E Ǌ�hR�a<Nt5!��H�a�j��\}�]�n���x��xH'wLE�݃����v�q2�-�6��0Tx�T6���Y7�o���A��Y��nQ?V�܋;�Wգ�;���}��e���;c�ۋ�'U l��V��¬/K^�[̻��bT�]f0W�k�yQ�Sֻ7��X%�ܐF@F0%�7�L�RU=\�?�u��*KEH�	H��a4�za� |�Uid��}s�T����������U���K�9zw1�Π�p�j�I�Nm7�l)zd��`i��Ʋ�/!7ߣDť�]��n�������B�C1�<��C�IJ +�V㖥C�ɒĈV������_�NVB�_)7��̴���wA!� :�r��Jw����$0Dʧ���rm����DJ�G,/�v+C�E�lw�c�����n�&�7tE�>�s&߶h���f9��U��5	UZ����oɭǀ�R�P�v��&�D�bu)%\Y�}�w�AD����D;aLs�Y����Z�(��:z�Jxdc:̀D�M~=�������A�n�
 "�#������
E��F��Q�Ȉ�hӄ�J�օ�3�3e��2�0X���D7��$K���d����P��U�-�SfP�Y�RH��!Kٯ`1���-c��j������¤����AD6�2G"@�O�(!�s�̀�H�'����� ux�g�S�W���F�V�N��^�z&OIʎYH���l�x�	��u��0�>�L ;H��|��mC��8a�8p�⫼Q��,��3����	��ۼ���R���\{� VH�ϔ�9�"g5��%�-�&t���I�M��)��B�+�����h�{)c�{/�&<>%KY�څ!��̤J�C�)����n�)��b�t���X�����\��(G{=���dR�R��~ӓF��J�J��X�N!��b�0�22�>��+)����ϸJ�6s~�T:	B�,0���,�L��j�.zΛ`k�wG��?\B��rQ7#�4����.��Ɓ���l�4d�"ϿSCv(�t���!&J���s�gcd�[����H�~��I�� E�~_�e;�S>^�(�オ$�[�D�����喔�^=ti��+\9X2��~�o;Yf�1Qܝj��/��_�زQ����W��(�/숬��(k6Z��X���I'�`�c��KZZ<')w�#�u���!zct��1�,d�<-�݋����� �����z��?~���F��-��}�ῷf-a���׮T��/�#�MRc̨�L�~��Ԓ I26�;*�*�*V��	�N�=�س��Y!�ȳ/�Ӝ�j˿A�Õ;Ve�$���Ij�#5nE޵��!5���̽�GyX���KY3��n�����a�[�"s��z�0��D%� ��_�G��Vv�E��*L�Q��J�>��� ]p��v�5�����v�h�)F퍀β���Y71��y�u���	�I
��C���d7�L��lCM�a���gS�-�(�"�����U+���4����>�9�:��|����b}zS�8C)��������X��PU���Z)���}��M�c̼��SZ���r4B�r�%!e7�>�n��̭_�Cå��s9�n�
�G�Z��#�%l��Pg�B��m�v�t	���P�G4��J6r8{a%�84[��L�Бγ̓�D~IDA�ps�7� 3�Z|��
d���<�YX�UR�p����l����̫�a=�-�͝����~� ֎7���rIltOk��x�|@��$f�d��L�G/�iR7I��!e�<l�X��oo�ެ�����8Qg�5������<������"w�'�懠u�: -Z��Fݒ�;|?��5b�%L5�5��
�*�%�$���~�p@�"{u8~\�p}8���Bt�g|J�� �4��o[�\c���hCDA]�����DlS�߷lZ�h������+��.�7�w4Ȫ�$0�%�f�^��6��3��Z�^�d�]������-���O��E���pߍ>��`mW�7'y���-����u��I8%3�ݢ�a�R~k�S��=�N�z�;̓�^�C�]U���e2�W�8�8�$rP�P̙��/d�̀Ѭ���A�]h$e<zv�s�3dDi-	�
�!�4p�Q1-2��q��G�u�]���BX�6�r���Fs(�����s1���E;ۋ�	7��P�M�6CV�nf��\���f@b���2]^;���4��N��D���JѤ����>�##�u�2]�m�X����s��L��d����k��i �,䫣-ۖƚ�xl�	r��jHe_�����-F@��-�^X��L�s��oİ�p��7�&שb�H�I�|���GY�rX����rM=$���=��^���
�|	�4y��������غ��y�b&�ul�`�K�D�֣��h�����������P�z9��J*�h�'N�7c��>��3X(ۓ{ �A�|���g�����'23��~�>d*�A|�Y=b��b��I�����Ә�%��{b�̴Z�-OK[H��9�g.����"m��s&ǕV�*iE��K}rc�
�C�YNV��pT&
�wU!�a��E{F�t�A�/*��\�   EXIF~   Exif  MM *                  J       R(       �i       Z       H      H    �      ��      h    
```

File: uploads\9e40183f571f4564.jpg:
```
���� JFIF  H H  �� bExif  MM *                  J       R(                     H      H   �� � 							
	

		


				
						




	




~�� ��" �� �                           0@P       ! 1@P`0AQ"aq�p����2BR�����       !10AQ @Paq��`�p��������     �HL� I-5�C(D̒�X��W�G��V���P��='+�G����f  eH�  �%��V*�Gw~�8�% Z�i����,��X*�Z���"I"Eh "d  � �Juu��ӛI$�K7�꺄�|�ٖ��[	$ "f� �Vh �&�V�=�[4���A�U����s���� ��­m{�I  +L��3 DH���oN���:i*¯/���x/�z]�	���-v�	��$��� �dF�� �"���5hɿ��(Ei��z�7"=N� ��s��HH��L,H@03 ���c��f�N���������ج �X�l���d�"%��$�		�f $��Z�)���N�{�uA���z�����, �B]٤��� ` 	$&X d"E�b�����ɷ�\B�"�|���l�� |��ɖ�d    �\ f@P�Ĩ����ɫ��Ds4l�CW��|��Q�fpih  `h���	f!�ZUz}�Z�����Dqu�7���{ 7��f`k%��   ��$ I�& *U��vi˯�TB G�������O ��Ff&i�X  	 ��P���%\ �R��w~��:�@��ݿ���B�DD��eؔf�i�B"H�	Rd`	h!J���6�˧�R@/;�^��z�䈃�36���X3A"�
(0L�C2�,�EH�F��SF[�u��X�|��zwy#��.<�d̊�I 3$̃s�g�z�|�z��gdҺ:��9m�d�"r�^w̽��{�Y����;�KL��D�!CK����5��9��Y¯��ɢ/�u�e��\V���ٷ�x���K\ >l���92���[3��2O'�fO�.��"�߲�Rh��4淢�Z��>��� �{ 5h�&Hv��ZAbX 
�^ٗ$'���?��M��o��%I���ם�(�!n��'�{��� �H�0d�` ���3�,��Y�wL�o����^��_UMҮ��o#ʳ����� >`�-,L�䬓1L���\��$�#�^B�	���,V�u{z鞥u$�Dx�N��]�y�P�t��.H4��$DCLB��k̳V�x?>��s'��M����{{):�DA �W�r���Ι���͍2<�L�΢�",KH��U�7;�˩"�سh���J֩t��h^�DA �k�z[�r`�se�H�-*L�"�K�1�	)��p������̓u��a��Qz��tW�HP<�'gWe[ܘ >T㳴�2-p*���3��r�99�9�V[N��� ����O�o��z�MT��#�a���ּ1�Xf���EU��X�G��d����fZ�b��uz�o�+��>��:	y�ݭ�ͯ(����xf&��B �S7���1����D��쉲�4w=��5v}�c�o�|�뀅P�ٽ���$�S�@�,#��@��/���xx�*X����R�o�ww������*��؈P�<�n��,"I���,KH �ԑ	M|� ���y�UBW{J�JҬ�m�W�w/'�}o�]]X&f�?����0���i� ���W.NO���|t&z���L�г/t͍��z��W�>�B�R�
�I��Ɛ ������
���g�p1-u�T�6i����ֲ=��3ww��5����z�X��_.�G��"��|�L��B�($-y|7�xt�T�WUd٦`���	g{ZI~��������ɯb͌�ȯ��[0��_���B*�` L�+�jUj��Vz�&�uW~��M����i���������[�yk��bHZ鮿2�) DO��?5TC��Z|Ktr��8[nI��x>[5Ae�}���E��l�����u��X�"�M5����aj���q�o��3�To��A�y���HA)�������{O��*�,����;�꾑��?��ΏE�z��|����Y�HZ�
�|���Z� _�y�7����SZ�UX��>��~/���>��_%�����BΟO�}���9Ǥ���ZR��R�t��������|=T�k��>��|�}���hUJ�"�}7ש����H���*�f�m��BN������ ���Ϣñ)�>l�/��&AD�Z��ϔs+���}O�|ᾯ��W�� 'C�/�?����h�g��W�tt���߬�͟E�aUtQ�%Pqd	�AUb��5��K�/�>�ޞO��>uH �t-�}F8?24����<ɻo��ѽ��}7�Et�ˆ�y�KH"��V��}�|���P~�Fx�b��B"e�[.Z�$pk����3���I�}�|�&khϛ>,J1�y	�H"!a"�3��4VZ��+�[
��:�(17z~W�����{�Q:�K��׏6<9�c�L��"� �/�~#"��R�B�) ,4���H���<1�~��M�[�W����.L��df�131��͗�9���Z��Z�U�̍*�K0��Y6?��i^����е�ç��ӟ&|Y�������u�vk��\��W�܊�,����^�R	�fI��"&A�;��ל���g���*��´g�� w~d,;����-���N^G��7���135�3�Z����0 ��w'���z��sE�ysUu�K�����ul�u��r�7������$9X�e�L�L�H25���z�Ru{/Y�;�;�mi�<���X���t:��)����<� =���yz�l�RExȒ� �@��'�,og��O�s�DY,�c������z2�pq��e��z9���V�)� -�J�Q�"`	}޿��eXg��=����Ej��K:iӧ���y��g'�F��Mwk�e�� 9�g!k�	a�i���aم >����<�Gk�~��z�*V�%�竳����<�G'+��jٽ�[tc��� �{54)���£�1 v�>R���/��V�s�uY�Y����/;���a���ٿ^��w�����e�b̫3,�e*��C<�UoS�g���BP��=� ���s�B�������yx1S�wK~���nM��r�������̈���֥D)�Z�Mv�{9����*�ok��2�CM��;t0s�տ��N��<�~:�Y�r9���ϋ:�L�6������5t����ǐ-��<5����� {lk_�oG��n�:-iZ����U��N��\����j�n�M,+L̶���O30�M��k�Zط��#����,�[gCv�z�����L��:�v�g�~mɩ!�Z(�!I��i�Y��:{��pj���@���g_����l��c������δњ����CG���ι�,
6��Z!2�+3-��DY_3*���e�D�԰��>���Y6;Yl��\�D�>|���k����0���!`B.�g̵��+$ߣB�
�m���LEt�͝u�z���Z� G�Y*�];4������6��a�V{sE4�k ��[m����������W=Cw=go�{Yc�e���
s墽��*����yO'����X�	E�z��3禵VVr�/�������{��gV����a��,{lo����ݽ��s��^;��x�N
��%Uj�5��W�����W�YF$!��d�1Vu'O�����{�����&._3���py��G����fV�	��s�b�.5 �&�Pp��\T�4�Pmޛ��.���}!g��^w7�����jL�w�Uu�� k�T(   �6C;��H��Z�n�{_G�F�-}˹ֱ���yܞG?�=�y� 9�8��E�  &"d  �ڶa���!���,���˫u�[u�k���y��G�.Ƹ�?���e�]jZ      �<��5���	n����l��/�6�y�^W5�t;]����G?���UR�  D�  K���
�3E5Vws��o��u}���r16��c�����������y�Y���  @0 ,�[6\P��	EaS��=��[���4�����Ǐ>*s���������)�   ` �Re�ǛX�Y��ZP,�z���m��jX����?�1E	�&Y#����W(  0 �0�X� Tu��we��m�z=~�j�Xq��PS��꧟��p��.�HTX  @Z*�yk-qe�E�I'o���m����:Vњ��)T�HEx����yNVz�J�P   ͽ>MIZ��5�A�	T@Y������m�{�\ꕬ�S�]yqW��y��<�8�   -�ݷ���eΡ77XC�9�g���+�����2V�U44�UX��7��|������x�)� կ"�)oS�e_E��=~gR�[$�=Ӟ� ���u4����n|�B��*��M������_�{k������{W>�1sgW_����*>O���XĽ�D5��� �V� S���n�Ql-��CB��"�)�������/�w����1幸�OKc�z���ײ�� ;����` &�	��%ʪU�-�c���G�G�y$T��ZV�ZL���?;������t�_!��KF�]�Ο=����ǿ����<�;��HK�t��2��U���}�v��ȭ0�R�я���y�6�{��z�K__��u�������7�y� 3X4���5�P�/m����?KY "�I3]P������yj��Ц�A麜��_/����Z` kdiy��+,fkn�Z+O�DJ�� AJJ���w�q��Uj�o��?_��{�����ֹH	  gi���L����f�vM5U�i؄x���%V�����`�Mj���}�G�</_��<�x    gi�fx�=o,M�gCCIW�Klf@kP���w���c�j��s=g��ޓ�s�P   v��gf����&�&Ά�&>멖��B$
bDT�?��iJ�5`{�C_�   ^d�%�Z�Cgr�>�}����AQ*�U4��y/?��AV&�S�*�8   L����m�㭥,���4v�7��}�c˄W2��S����qxX+XZٕ4[A��  fX�f�flwLtK+�X�6m����GU������B-9�g����V�k���	P  -/,�c13̎��e�-�~���Zf�X�J�Z3�|_��Z֊����h�UP  	gaX��"2�&l�r/�oo��lh+�Q
���|���Z�"�.�QT  �&$,���sg&l�b��տ�t��ȤW2��M�?��j�&������!V   怀�k�+�@5������뚴^����Ee�y�+��YZ�c�ZR  ��i&T��S5 ��6>����ۉ�@XABJj̓��8y�Uc���-��  	r��Bf&E΄�Y3
�n��{���_�-�UH�J����s5(�Fο�hX@ \��U�fD��^]�{tu��mׯD��ʐ,@,,Ex�[�`Ȳ�����&` mPf���%�"]�	�GS��˵n�Y� �R""���7#��V=5�B�HZ�H���RklZ@�ZDYw�bK��t?��    �2ŁF�����n�I
��,�)cV�'@����� lP@Ln�-�5l���&
Mh�݌��[�C-��d.��9�z.���<6�p�k�ץ�l��S������r�n��-2�u�_2����-��`���y�����N��Hf� /�����n�A����gV�"�ϳ�O7�8��]�I��,�tnu���$��Il��� Mg���߯M�:�)P����������Ͽ�}N��a�;���,g��xw��Ϩ<`�/����ƪe��y>���Ϩ_-�����U�)��k>^�L̈́��h�޺��/��ױ���� ����ޮ��4�J�����߷������k�|_���s��s(�x�^ޝ\�8z>����әg��g����x��~���ԉHx~��M��ޞ��jR�ԉ��NS��5�-�/��5"j������(_-[��;u��6�a�z��8M<���c]�P�h'�{Zc͝k�cKaw���D��_n���r�\�T.�����Ks�8�mCw>~z.9�Ν:T����>}�����,N(�m��k��m��f��g������ϛ=zk��N�g#��8NK	]{�Z�M g#Z�,Fy�E�;t��Ԁ&b�Y��*R�mV�Ԁ3�E����޽hrEɛaY僂�^�ՠX��I*����s������餖�p��צRX����řR�����ϖv�{:T�KLs�u�WR�o�n��i�ձ gZ�I���vκz5��Ӿz��Mܳ�<��]�������N��33��g��6�]{�yt�	�lɏ���"�v��M	t�%�fO'��D��.�-���H$:$ˇ��V�]˯GE�2�Wl����Iu2�Y����A���]�g?d#u���N]�����u��|� ��    �pT+1hE<� ��2��+A&��<H-k,��Ad�P��,�-����;�3h�8�B���Ƞf h�E�8�(լ��V�0�	�<\u0>�I-͖E��K�CS#�3�H@dKÍ�����,��� $���3�J�.@53���'�y��=�r�S0�P��+�~�ܧ.@Tq��[��w�7�����s�m�=��o�}� ����~��t�~C���Kr�=�H>��|���\ҝ>�������9�5�b_m�{����|��]>��}���.�md_O���fn����_��0� �$��x���B���:�_o�2�܃ڹ~>8��i7��|1����/���`_^�k��;8���χ��������P2���ɻ3�^���]���W���t�Ȳ?!�XZ����힗!���s�\+"N�[�6�r�9�q��,+�y�����.�$L�\�S%� /O�~x;k����E�^9�Q 5�������W�L�1����i�ȭ>����.�y�W������J�ċ��^��+�Z.�2��ۯ�3RG���oU�@s����$�z1�1n�g��313����|s�n��L��s�ƴ
�s��^�G������kV�����Vp�r� ����&q$  ����N��113  V�a����5�2 �Kme{6�jMK�r�Q5�Y�Z�s���14K����ٞ��y��P��Z�������1D���&.�Z�&\�̚�cd�1-��X��@������[�ĺק�0�L���3 �m�u����1:��ᐐ�}��+%���JHNk�{�x1 ����HU(�֎��9&s��1 ��9�N��`d眵�HZZ6ӯ���   �~5��<}�S�)���fX��;��	��ˬ0v|�� �C�QED�!5*�G��2�u��=����`�Wz?��? �}u`c���b��tT��y���V����+�Iwf��~/�y�z����Q&&�������Vc��:)���vWwv����ʿ�~�Ux(��A*�����|��4��e� ���#��4]�  Www���^��n݇��w��LM*����+�cԙ���]��P����;�C񑲘�XB
e�����ש��$|,�	��j���~.ϑ���E4@��ch�y��vW��C����z���ݫ��䟑�E�Z�
E����r�ap�����ƛ����Ww�� �>4��PAJ��_�AЉ%�r.�q}�c� x�;�����ɺ9.U�(���}��F���w b�ch�y�bNt�4D>��CV�n��߲�gXύ�"�����iD�7���D��ߑ���j��:%B�pA=ch���6�3'����]�/����_���QT��1 �z��~d<6E;88�����}Z����Y�O�E��k�ʓ�?����`sv4u�4�"�wd쬦����*\G!����B��D䦮!rܜ�!v|��q(I��Q�"����yNh��9�����7۵�һ��|]�
����ݔZ��s2C���q��QGQ�OP+&��W��� �� >xNC���c~�ߑ��7vM�O��rk%17>����U�u�1"����Va�1ٳ��Iſ�z�G�����t|���Jb��^#
ɴu�M2}O�Z|nP��X��>7���z��'V����(�[wn����tQ�e���)�)�i�c�������A}�W`�O�����!݆�j�)��s�����+
���BtU�U�Ę��X���+�k�1�G
�?�y�]�]���#]�;�]�K�?�vGw�Ü\��>c�D�:h�15L�%W��D8����h#�[բK�Շ��a�w����M�˜�d;%�#0�� �2� �q]�܌^Zr�M�(���Y��+Lla�h|��C��%U#�wz�>l�992�'���v{��8��� �� Cs[����WWC��|nb<�S��J���j������P���5ww����ɻ�d�e͜�;�;���|���G�r3>��ݒ�����L8ʛ4���9�S�hl��Xu�n��wv���Y23�3��*~BL�/b{��e����9a·+�6S {�>6Lf�r,w#�G���Y( ��I?K�މ�۷b����t��M�&C��/�j�V��^���C�c%h�$�+�Ǖ�z�w�t�d�>���~�K̓�͗&D�rd9����݁�V_�;�u�,|YX�m�"��[1��Л�W{&t!�CV����Q�g��deefK�&S�$�����I�w`���ύ���k��c�P���۵���,E�����[��|
�V�+��_&F~G-��I�I=�EP�D��
��&;.�J�
��C����l�R5b,�~n�'��%v�'d�'!�df>RU�weI$��v>D�+$���s$�f�@�=���8�!�j���I.*���~�{�̬�I$���|$H!�O�G��c��J�͇3.����S���r8�P����:�՗v.�V����ܲ��r$}�v(0x��;�291]P��X�����C��q��Wvhe��f~g-L����#���ɊH��B�R#��K�8��w����I�NK+"R�;��N��f���x2�(���a�\WA!⥛2)݂Ӊ,G5� ����~$�ω���(��jɻs�$�z��&�=�nUʺWY%DxFr-�� ?ȧ=�a��A&�;%XAq����x����(�DM����i�N:Nn"{ÓLi���ZcNa:$�s��������Z:ʓ��y�ES	6Z�9i%�L8㋗/wbI���ſ^g/(q�N᠞nO �N���x�yh^5�0M���d'��d�$����oc�wv�rY2"������������0p䗘�.�����97��n&'�9W��@�L��7LLv�X�4����E��9����J9B�9�V��f[b�<���bI���ݰ���!O����C��g�vs4��c�!�D�:qq{���?�*U�G+QN�fs9w�Sfv$��!�ɛ����8�z��-\l���Q,��j*$����K���+�
������l���w�D��G�<�d�W�����l("�~b&2d�\K�O7wv?� �\�O$��·H����ca`���Q�b���@I.s�yy�CC�}�����q� �bˋ�d��ʢ7�ʪ���7!���l�E'#{dcɉ�~+���9�{��z��..� kad��`̇��ȅ��Gm����Ν�>W�&�+�Q]"X���"9X�茎�C)��ds��A_nݻw.�:�q�,�n3bN{�nB>N	F��GcA�DQN�a5b3!�n�߉���1��I���ݻ]ڰ��UA���������.|�eI�7%?#6NTYX�iE]��p�ݞ�����Ɯ�N����v;���$\J��*�CCz�ll�dQ�(gT��&\��g˚��n��x�����Mݓ���(������F���u�](�����h 66���ŋdvS�%˛:\��Y�3cd'�?���{*�?���xs�v&#��"�yb$���n��01��<v����2��~d����1Y�=[b9#Ƀ���a�Dڻ����|�w�cq� ����beb��H�"���wv��kẍ"�2%�~\���C���f;1F3qc�Ȳ�ǜ�FC��]�c��UU�ǅ��W�Aa�v�c�!HXl��

��4��/ϓ*L�2�3c����l1A� (�����M�����8��c�G��Q�nª��!�6�l����+id�V^4�JXI��lt�_���-�-cqY�0��6 �����H���K�����(�R�Q�EP�u��:����L�V��V�a��e��'`���	ӿ%�Ə<qckA�2'L��3�2I,�؏�ϖY�s^�+�Z�A�Zjcn`����%Ϻ�����;�t����@�vE큘셰�&0F���]�#"W�>c%����gs3d9��vr �lӑG�����,���k��vf/%�;��1Yblm`kB�L���K��Z7%��-��^\M���"�6���\I>�
(z� R>G�
贀tQ��A����3HWhj���k:�M%��#�..|�pcan+1K��NS��g;G}��isH>���4M��@�����@�
l�����i0�������57�$ۓ���1�ħ�M�gr����8��'��*���Ay~�����ς�:�Ț�`�cA44M�I�Ӵpt�yr%����ʑ�>

j����������h`R=G�RG��( �#�v llh+v�^et�J�,gGN�L�g�|���2�?d���A�BZ��Z��P�l�'�V���:
9192Z��n�/t��I&���ŋ���K4�L�$�"y�gJ�w�Q�^�ِK�c�[�1���O����^�U�@�衪(�?+%��Aa>n�S#Y$X���L��$�J��͗)�=��#��>ϐD�hޞ�� �Hd�[�Z(�w`���
7a�C0u�����d�E�ֹϞI�<�˓.L�=rD�f����O��N�{]���(A<y1ec��AMMQ�C�ؗw�.C�yrd��̊<A�q�3�&rr(���Z�!�{hm��c�f��A4�@���GJ餞L�r��/��$x���e�O,����7c��h����+�0M�;@�pO�ӺY2$ɓ.L��[x�a7�y�%{$l�>�#\=W��
��|zEQ�V4�ӵ��AI;��~T��ō$x����<��9�1��l�DZZG����v��QB�X `jj+vC�t�wX��Ë��GN�\�ppp��ea�t/����Mlyk�b]� � �����>X��I����9S�ӣ8�Ǒ�	X���5G�C�W{�d�c�ǠAA�b����+�%�:s�?��Ȟ�b�9��UQ��6}՝��R&�k����8[�t�!�mGZD<9���vJ�ETG��#�B>�uDU �|��Q�!����29�I;$'j��"��S)�**s�I��#�	�ᩱ�$c�|�>��z
#�� �A�;+GCDՔ6��EJ�YN����'��xL�#��-�.o��v?�0�-�鋍8��a�㘺dH� �|�NGG�kX���f�;��M�5Zr)�)�c�r���Q�d�>'��f�� �ю���W�&+�lB(x�x�H99�Γ(�|7`�ކ�$�ic����c���	��uh*VQES��Q;r�� ����D���������n,�)1��g� �o�?� ��1�L�d��[�)���'�:�4I$�{"����?&��=���GOOR)���2�|�7!4��ӝ!�d,xK8�:#�1�� �l�"ą��M�>ng1,��h��>h�5�ܾ?/H��ϣ��'�����,|�o��s���ryL�����-Í��� �2c�vK��3��WK�����M�~+��!�R�
��#GgÉ�E9�c���NP"V��w$٣��w�� ����(�[#�8�c���.NL�J~��6}@u,sztn����Q:�
r�N܀�D'm����r���+�9M!7�M������14u�ZZ�4�ԓ�'	Bȍ�p!���.e�<��ؒ:<�O�ǂ����XUu���:���QE"�9b�Z|ĥ!����;!a�&y�cd�����cpz�#��tQNk���:(hJ�gAa76g���j!��a,U׫H6Q��QӴS�D�%࣪�U�A4����
�CO�ՠ��:Ak�PVuHz*�QR��,R�J�(�Zmډ�dv���UH�CCT5nNV�Pՠ�ѽ�5�#D�|
::rps��v�����ll��h �e;CcCv,Q������
���U��3�y:::�ۑ���Ǳ���nGCa!5FBiai���N���9$J����3;�}�~A��;����sCPA�'�$�)�(J�NA�?�)��*��C�u�]�|	�4���P�|-���%nLs0�����~bT�%�C�V���S���e��PՏ�QnKr�����2@�Q�<�ݻcC�K ZBlx?��r�N���N�s1�����cTG�;�b�c�--Cc��~#ffLr����\s9Q����ӽ�tt4>1F�j	�����"��$�Xe��i�0r���tG���@�{$�: ��A��  �ד��|+��W��n��ڽUUUU��ݷ�>��t<����ɿ
�#�<7c�M����� �����|�������>ʃzm�nL�U}F�Ε);n����ƛ��=t���?)pp���$Gm��~�?!��̅�?�� F�uM��~!Z��W���ِ�N�Lo��@�鿒���`k+�k�t`M������-mn�tZ�Q>�����m�7g�U��aJo��kF�������d�Nk�o�&�&�k1�M+)����HZ�1N�����hz>+�Cw��i?�C���V[q�d�͊=��b�����ȓ�H����!�
�vP�_6��>����Q�C�4��w��^Ǝʌ#�����O�l#�G7�C�^i5��i94���U+�@�����Lq�!�J�^Bn��d� ����Oo᠂�{l�s�[b�N���� ��c4|�Exzk�z)��W��w��g���pwb�ɍ�}�x? ���c��a�kD�&���� o�ג�ί��#���n��4�K�������V��OkӞM���Q��&�������Ŀ������C�W7�<���"]�bk>cG�?cGA5]KJ�o��]~gӉxx��!�'(ZSG�{I��<��R��?W����V���1�����7C�~g�����=�?U�l&}��h�r��~�w��r���  �?��#g� �����}+�|�:?�o�v}�5��Q��<;�����PE��_�gc��t�}��}����?�nnݣ�'|�𕙒\W��'}*�������ߎ����0��m����`G�G�� �I����_���,n%��\�O$f��չg�����yN�W���_l\8㛗��]'�����l�ng��4?,� �O�wwwwm~/%���,�~6Fe�)�폓���fE�#�@|��T�#uK��r��e�v4�-R>�JCa�����E�6lw��-��H:5���&'F�\n���SP���=��߀�� �ػa��S�������S���m��!UU|���+A5;��J?�9���j>���d�����r�>ɿW��uP�;�~���y��QY���,)��h���N�#�[�<����0͜Ml��]�|
��myag�Ll)�f� |��/�)�ţ��C)�{�U8*���,Y21��/��gAɜ�M�t����	bʓ+����-��������E&���W�T�G����A����|����y�U�(�:�7[ 5u����J�Uu��T[T�o#��Wa��#��	{�� uA�>�ϋ��ݯ�tM@��~���	ߌ �i�����՟�v�]�Ӈ�>����
Gÿ ��L#g�Z)ۯ�n�7�v~g��MCD|���U}�ǆ&��� ?ᶟ.q{a���8-Ő1�@?�?�ї�)n,�L��c��u�[�|�_i�t�񟓪|�5}`1�uO�R����I�`.��������ί���~ˤN���%���.�Eŭ��<b�����z�r6�2G���?̿�]�Ke�9�e�_w@η����`��6��e�����=X|�@ft��F��_w�L�Dx\CM����y�0>��|�^�,L��Q�>S/�τi���|~N�n��:Ӄ�T1��:����>8��=�s�>.8�Q�Y���bt�ؾ���8�H`&�.���#�m��G�h�z�kw�V��`��*Z_Q}��W�P��E�����N��}ŀ�w�_kp>򠂯�i~���'Ba�ߔߎ;��b��+���U��2O�q�-�� ����u[�k�?ѕ���qp'#��Pt�9��OT���tB|F�Chz����Q�8a���|;0:��aQ�����T}��U{B��p���K��� \�� b� ���n6��GS�ݞ�m�~�� �� ?��k����_� ��� ?��� ��ⶣ�	�L�A�>��bs�	�`5qk�1B{*����:=ZШ莥h�ގڶ� �n�x��P�j=�mχ�1����� ?!�}��G�V?n9]/tqqk^����?�VB>���(Ͻ,���&�Z^���.<Yq�_byȈb���)�}��[���rӛ$f.m�0�F� �}�O���=j � s�s3?�`e�Ů�Kh�J5x����L����%�_�]����<���.8�
e+�C�����'9xd}��U��z��ݡ ��d��f�X=O��Bii������ؘ��7��q,�@g	s� /��И
�y2�ທ��N�X��&�B�}��0B)�e߭ຆ=1^��8 �Q�(�gO�)h�&3��]B0�D��*QwP<�hDp���&Q�dZ CT� �nJ����� L�������y��y�� ���yt���^[X'�qECS"�H�Ophש��&����񒉢�m��:(�:@u�m�O���������^��~vp#��,�޽-�����Q��i�Ƣ�0�z���E/�qR��bT'�{�◈Aٽ-2lK�p�E�#���#3� ��ZY��a�$���/f�f���Ŕ%�1��&��ڎ4�\.�4&%]ˆ`=�D/{M��d�#�Y-ܼP�
϶��£�l4&}�F"?0���J {���0�B�\{Wp�x��}� G�� L��ш㞓�,@���|�7��>ʠ��#��C�2be�ivԡ(�: PN���3�Z-��/�/�sۙ�yx�C�`�p\���f;KjN!-3��lň�+a����
��.�qQlHL�J
���	�:-��ƌx��F'�L0'ҋqQ�	�Ub&��-��#:�b�D�{b#�Z_���E��L}��m�!ۼ��P��Ƣ�Q�$�j��у��T}ր��@�=�'�	�1�3�ƴ&��p�O}�U�,
=
��׺��u��H��.���A1�L�� �'xv�xX�F1�Ul�X��B0��}�c�.������:�-+�	��tq�yT��Q��@���Um��@;+t]�j���b�$�@*Oe�UG�[����9��z���9�OH,�����p�� �;2�N��@H���%A����ƲP��%�	�{���+������@Pa�W���Bs�� ��L��*,�=k����KK�A�`�A�@� S� �=l�j �q����<Gs����xq�p	��:�`�&�#�(����'��^x� 0E�qB��2rƾx��G�;R��g�b��|iC����Y�q���	n9�<m�/�3/-����� ?!�ܽ�mfv�jq��{���۝m���U�k��G��*^[�(�bW���lF,n�~����C��P�p��� ?!�����tgkf��}!�g����vW<ك��
{	�3�B�@�����M�0� <���2ךA���5k�q�"-g�Op�� ���8>�N��FjR=��^��P-3L�ʻ,�g�mfX���gn|�2�h|�I���y���	�����@ha�@��?��� ?�L���\��C���#K1������~�i��~���"�뿷��zm���̿���Ɯx��n`�E��#6��_�?숖d��vW7<�5s6Ӑ�N��M��lCZ��P��GcւI�1�m?�%����l�4\�Z|�I�,\���?'�2)d8��	Q�݌o;B�*�9$H�ŷ�O�ӷ	��%LZ��"� �1�#d|8��FBm�/����b���]�������,Ks�?�E0C�M�iD9O�B�T������?]6�q��Bݥ8>��?�Ź5��F��Q�ėo�����%�'�&ECW��\o����^o섒�n�Z��j��#�4ӳ��ʭ	�����d�3254D�����$���-[iY�AS�Icm��XO�?�?B~(�62+bm��%�Kܫk�� �i���K)?웓o/!u��Ii ��F-�;h	7�I,g��� L�G���O}��J�l���V�B�̛�`�[,D���;?/��~��݋��"�/���	|l$�g��r]��=G��]!�F1�r�����f7�&�4%���Wa�.��@t����Di}�,�D�IP��:[�	і��D�X^B��%�d��gjF�ie�FK�����zZ�.J#F�I�LT�Ȣ��c(|��G#�F�L��ffXA��+�}9���,Zý�{�I\M��7ɋ&-�{���#��r'#z��LL{Q���Վ[��V�۲�^&�7�qn'sv�y-D�j��a�!r[Eї�"�.�k-�ɛ�(7�\�j��dݑl@�Ș���2\�b閑i�E��-�����3$�i�z��D�'�A����/E�i]Hf$_|*B�1ǿ�b����7b�H��};�ar�����po~�p�H�$hE݄��`�t�Vo>d/s�A�޼H���f���О�ĩx��?��Skw�oN�	�&�������,�QEf�Wx2�H����g��>ɽ����n��X�LD���Yt�︥.�寑x%foě��}>a�E��@�����%ܴ��	dF�D$��Lv� ����=�7y��,�ȭ�>����s��������I�$��C�\�D%��[8VkHEȥ#S�AP�"}"�p�-iq�2Ie�P�軥�A��v��,]��������2�����̻�<L�q��b�ؔp\C�/��t]R��Ő�V��	W^m	��V�qq���찍-�����>ˢD������.B!��J�8e�B_�groBj�Jl|$�p$r1"��(��1�B8SA,鏤CV�2�رb�hռw��ރy[	��˘w�=;Q����tt��;�2^�3�I:.�P�Ի%��֤7��1�pz#�W7��'N�ܢ`�bԻ,%!�\��ؑ1ۧ("LZ�e�Y�ȉ�f�O
x�%(.��$�z&��q,�����3�O�a�*ܺ#�^�}��x2h�.D�-�E�8�גWw`�MYOؑI�(��}���t[��!'_�T\�u@̹9$�������Ap ����L��#pi5c�m��=�a��H��u���ꍍ��aBY�R7=��1��hf�v5��ȄOU�w2Io�:�n�Q�q,*-�G��Kq�jYM�h�������]��u |-Bp>Odn>ig��!	������$� K�A+��k�V���B=�Qy�����R"'%cp��M ��c�����Gq!*dnA�63Ȗ�ؕ��*�pl�Mρ��3�i���)R	Z����r$a2��"�E��MRԁ�%DOzc�Q!�r"�K֧�1�3x33M�$!��F�^�R�F޴�����/Z��R,�nz뎨�I��$B�r;dm-�Y=�{X���P���G�@��T{����[�I��fI��]��$&�d��h������d*� �1/d��C�A?i1��:Oh�ؖ	��%\�d��Fd��� �2$�(}�tc$uK�d[�[��A"P��#q�cz��(�3��D-H�Cڇ����!aIbCvL��]i�Z{�	��+J)"[��7f� |��F�uZ�!1VE`BB���`m�'E��6�8�H�Q5m�-�!*!Q�ࠆN�r��
�g�sOc{�1��!����C��d"ȊAʌ3蝌��������HDUĲ�7ROB	2��~>{)	�[���dnF�cc�;QHD��OC���]in$Mlcj@����B�B|�Z�����ٰz#a8�{`��yٍ	d=�B�Ƙ�"	��lc�%��C�z2A1��-ָ�7�H�-��p��Y�u�A=���$��]ټH�HW~�(Ѷ�y�Od��H"��;�o���?�Q�#�:װ�۪r�Q+V&���R>�� ����\��PE�<�c��b��$�(JA��p5��hhD�a�51��X�Do�ow�2�V�z���¸j�q$�1$��FlM؆� $7�|.��,�(��#���x[9D�n´+&��J�tXwsF���^��ƽ�����1k݊�6S�4������	�JȜ��C)���iL�p��0���''b�P��_�T��S��H��R�!b2e"[�� ���-���H���O�~g��GK��ߦ&�!v[�ˑ"y!���D��<�p�yce��=�2�w"D�e�Fo�m�^�'Ck���Oy/BYmǣ�HIx�_�L�$7�z!����	B��l��D����F�D��pO���`�mh�D���A$��z�i�<����M���[��ccs�`Q�����F$C�CD��Җ5�ﳣ�;h��X���G��_�X�[����}�Q�)~�GT���I�/�� ?�V����4>��m7�ࢃmm�{��{�ܵ�a=B����u{
��@* P���ר`��.Ȉ��m譫&��*#��r��|�!iv��	�Sle,�t��\Z���g�݈�{@g�013��{��,.F^М�6�����m�TZ;m���,�6�Z���z7�ŬXV�"(L3��0�Ӱ6C���M�+�TA����������	}�B���_�Y�/���Y�� ?� ��[�	i��������Kr�.=��6O4n������� ����(�8?��/�Rq[�ca�b`��/D�s��Vwz/A|��S���C�_�����鉿уr��8t\}������Yr#o����X���~�rp[�#1;,5)�Y�CP�ɺ�I
,O{O$2�(tEG�w-�nc_b²�N�?�$7rOd��Ia�tE)�5,ǹĘ��	Ѕ$��z���"���k�uJ���}��~�Y�>���%�'��rGx�SX$ߌ�"�=�hʕط�,3�V3:��C c[��	�t�6��7k=q�BHѹ���r���oa�D|�)i�ıCDȖ3�q@��:�z��G���4��Gk���/n�|t���
```

File: uploads\83a8f663e6736db5.png:
```
���� � 						
	






	


""jj**<..<t		
		
				

		
	




w�� ��" �� �                                  @P0 ` �p�        @P!0Qaq 1A`"�p��        !1AQ@Paq��0����� `��p��     ��                           x��|xz�w#+2�*        �f�W�Ġ _�l��[�       tz=E�  Wi��e�      M<sI�   6���      x�F0@   �r|�     ��S    �r��     4��    �\��    ��     >m�     �¬�     ��[� 
T  <Cc`     e<�    1�Z�      _���   5�P      ��   5P       �R   ��       �J�  g>�       �P  �ά        ��@  �s�        �ж� H�        dt�� �        m�}  5���        �` �o�        �F؀ �Ā        >�P a�_         �F &�         dtˠ[�         -� �    ��f_�g]��    �Ӯ�0y�    fI7�@<ic�`   	��
��  �-�z d;T   _M�\��   7S�� )��   � t;   �aP Q�   ��{�   	D�  �}l   {�7Ac�P   n�  A   	��(   ��W�   ��  ��   y  �3�   _�5a�   f���  (�   �;��   �N   1���  k$8   �   ϴ�  �j"�  c�   ��  N�R   $s`   jy�  {�UNy�   &2�   cr�  ��)̱   	��   9H   �Y�r�`  �B   <��  C�<�   I(   ,��  =�-r��  �x   5��   Nd\��  �~      N��\��  ��   !Q�  :߼r�   ��  Na�   '{�9O�  ���  $   :�Na�   +ҳ�  �z�   ��#��  u>�  �
   ��@�`   �H@  cs|p   ��jC��   ���@  ��u`   ��b=   #�l@ �&�   ��k��   ӝ� 	�   /�
r�`   +'�� C�    �[p��p   D�CxM<ST    ���Z    =�w;<˯��>�    mz 5��    �|�    �T3�          :^p�         e��`�@         �N�u          =���    ���W�֖��0�@   )���   ��ep ��i���   �Y�v   dH�Y� 
j��   �� y��   2�R`  c��V�  �H� �  ��?�  !�  H�� �?Ӏ ��0   D#  ���  ���  +.��   �F  ��  "�� g{�   H�L ߠ� ��P �d    n@ ��r� no� /t-�    
Ga >݀ ��y {�;P    - %R�  #���@     ���wP  (�	$�     9μ�A�  Ht`�"�     �s�6]�  H|\:�     #>�x   )���     �3�n'�@   G�.��      Ga9��   �A2      �I@   �\�@     ��@    �ܐ     [�ʸ     �c/�    �~��    ��/�    )�o3�     
bS+�   ��&�      �/��    ����      f���  ��s$       V�� 
x�=�       -٢���}��+E��               ��            P   T D   � $  h  $  @  H  �   H @   �      �   @�   @-     �    $� P 	� � @ �� H- 	 � �� $  E�  - 	�� � $Z  � eh H �%�   ��� � Z  � Ih 2  �� d Z 	� � $Z @� �� � 2-     ȴ    �� !� � h �  h -  � Z	  �� �2  C ��  � �   4� �                                ��            �
�    �    �    �  �  � 	   � H   @@   �    - d    Z@    �    �d    �@ B@ �� �  42 �@ �  - ��@ � 2 � � � d �@ [� Z @i h  	� � �   � $ 	�� - �j� �@ i�  2 �@ �@ �� @ �     �    4  �$ hd �$ A h " 4@� $ �@h  H��@  �4 $� �h Hh  �@ g@  	@                             ��   � _R�AFuG� �`����0�i�� ��N�p�����f�6]��m�u��<e�kaL�`�3=�^�KH4�ݎR9���-rNH��i�X��R��~V��q���eM�4�3iV��3K�N�GS8���1�&��*�<��Ҵr$�!�a�t3&ɕ�J���>{�n��@��oE��>s����2[���U�zd�B�Ϋ�����ߍ"���6v3H��+��΢�Η�	T	tL��1�i�V�3�Ŀ��nr����r��j`���@d~�XE-&i�)�s��8b�-����'���G�)�:`����x[�^�-�(g���M�xȼ4N1Nx�Z����2��.7qe���ʮ
��W*>�G���r33d�+��8���->��[��;��n|b�ط��)ۀ�ܒʓl��\��Ff�vm�s���j�歋^;��&�n��\�*�`zJn2���1V����WL�uV�_W�����sl
�<��U��X�w�.�>�z���^8��}^�����]:��}\����d�p&:g��p,��$]���+1�Rmg�9WF��$�2щ�����^>ę���O��n@�Yk#:�vn�Qk$F�F���e��H�8��}�è�c0�6�<���Љk��Z&$E8��Y̒��蒖��}�"d�GPI.���5�Oz^�S=����~s� �|�|N=�X�!�pNcāG�-���1E�"�
@��
 �K�MH�Y��י����7#:�OE��7��ٍ�g��h�/"�6-��"�J+�P7��@��^%fچ��ia���VHB�D�4d���f;�"��8� �ƅ�g��0h4��L����b�pN3B��&/8�e���ɏ!�FY�RPg(�5H�Rx���ue��\��!#������X*7�<r�:'x�E��;��m�|��Ol-5oؘ��p�&��@��7}�
����G�<kmh�R�Q�f�z%)�N<~����q�9�l\}�t��Yi�s�zm�S���^�2\�� >�\��	�{f?Ε��'�C{UF��~�|� ��n\g�������8B#o�g���L�~ou9�_Ĉ�춳�}� >d&Ne~^_ğ����� 1���?��  �o����  �~�{�c�Ǆ��L�8�� �f�h������#4A�x�9� ���9�<�g�M�	�'O��G��www�.F�#3v�E9͔٣��m�9 @H�fD\D� ��� ?� `���e��l�At��~0kdQ>������p���Q;'�B� o�n��y{�=�LQ걲�=�LQ��ge�{����[-m����zP�S�{�����.���������J���6
S�=����̥?�z2�O�O���?	Tz��ZUQ}|=<D�|O�u��A��t��� �i����J|�G���sŐ�H�����꺅����,G�j��dF�/Yx���&�x�G��I�d���4-,8�Ù��Z�M9�9.x��ǩ4��i�q%����s6��Sc7{��kc��M1�{�2�7������k�÷	�'1�f=�&9�L��n31�������g��&f���������y�������O�n�O�nNs7f��w�ى�P�Q������c̶���v~��	4����ʩq?ۅ��Q����k�aeW0�UŇ�sX�O �V&��n���O���Z�+"7At�����vW��p~W��b~Q�G��s�����1��]6S�,�EԎ�u��n�Eu"=X�}3)3���+�f���=O�f8}&�@D��xΤ�=I��$�i4��Gu��M�)<ū�M�u#��@�&����<Clu���y�{j;D���T��=�"%I�]Sj|G��y�Vc�m��g�����ݹ�ʫ�^�K�ouIȫ���}E5¡�Ri��u"�ﶤ����<\�R[�W	�/���t|t�?�%I�>������ ߝo�=��Mkt��t�y�?���&�e���w�"7O=���n�O,��/�<�2���;#��lW?󳕱GDvGU��_�� ?���� ?���� ?!� ��6&���¦��oe���,U��``A���j̞�Z��1q���5ͫ��Ʉ��0Av4&�6ti˛
4~�Vɖ/�O\��р�I�R��%�a�%o4`:�h�����Ex���D�)]d�,�w[�
���9����iu�&���/lYnd�@�oS�Q�(� )c�H^��a���� Ĕ� ��A�:� 52MK���$knR�bJ^M�����1%/'�RF��
�&��Q���L��<D2q����� �����׊>l���H���=�JY}%F}9�e�������LB����u}4��2�g,��>c��]W$"��WcTj�*Ѥ��1	q�&@"|5��P90�rh 1
д6�C�B��p@V2q��6 ����8H&��ko/u0,J�Mm��pQ��vG�(�SB�ns��U�.��g��bHb-�V��k�A4��)�{JTA��S�"j��6 ��H��v�M>j�:�P��Z��f� �؁����؀�+l9Okj�:|TP[P�jH�d�)
�<Hԅ�^kc£��ͳu���B���E��A�޸� �[`��ޠ��T��m�߅��)9�c�ߞ�����V�3?���eoL�n���+jf	oD��w��9[T-�@Pu��?�r<��M�y�<�\z6�3r��>��6�d��2��2>	�nta�kJ�[� |0��#qi ���gnR~/,ż����ŝYx!o\��&���1eG�4�p.Q��\$�8�rx��RQ�.�|�EĎ�!혒����/��00&" +��`���WU�O��)xh�(�7b��1�F�����D���ʆ��ç�]��&��THp!�~��<�+W�n58p���QRU�8O&��s1Psj�0�F0�F���%�ш\k�^"�L��s��i� �H�?vh�-�s�b:-�B�\�Al��&��b]k}.�2�L�060u�(V��b�m(	�>3�8� �����(B�y��u*g`�(�
�@.V#��` 	Xf�C+?O������4*0ebWe�$�<�x��eswG�H#dS�������/��l ����@�q�����!L[Y���#�p�N&&�Z�I���Po�J���8JS������n�!�:���@�V��1�)j�A+�����<&Xjn�a��/??t%��p����>0�Іl���wS @�p��S#��Y�w�*��D�Y.1�նLoP�����kO�y�<�3dyy���М��.�-φ]a�'+>a�bՌ�e�W|���7�_�L��{��z��nJ=��19,��{Q�H���v���e��,K�%�"D9� X������ ���S��|0Լ� D�����g��#��V(a%INA�3>���X	s��81 ��dHcW4-Yr#�jZ�1�o-���t>c����[�����Z��*�%������ ?!���� ?!���� ?� ���F��+�Zg!wF��Sf@�¦�>�c�᫥��G���yi��
�D�wV�@?J ��
�n�G2tV��
wV�42��4�@�c,�]���I`�� ��І�J494j_�J:�}��l��P�9��{x���bxh^��i�}��`�"8?Q���*���H�o���� T��� \��\�G״m(v�7�Ǉ��9MNa�����`� �s.^���$2�ȡ!���ن�%���2�<�����r�<Sb]�����2�A��H�d5����J�8�Ǖn���eȺ`/*C">��A����@ �L���%�mS�B˕��8�� ܚ �{��8��*u�@�X�.%���\�$_$Ԉ!��	��x\����X_���������Q&���
���^��(�@tނzڋ} &LYԝ�В�#�u�d��4k�2`�E0�	�`l���8������-��bʏ^c��� ���l��v5 �\�$�$�5�B��xO���@�@�()���I�(IA�0��f=����&��&Xq��@T�$"�S��j�8��6��l�?0�� ���vw��=Đј��s��{\��K��p��.��iE�����#0G��E�b�
�'[��D�va  #�M�3 ���"�j`y�85�F��~��� !Z`�hR��Z-Ģ{C^���p?�3&}��Ϯ`.4� yכ=L4�_�,�A�	<�����T���&@=}�X/��N�L��"E� j;mӂ�Ķ<��@������U�b�������2�q�;ۜ�[ml�?��#�-�Ar` �<~:1"LIS����꧖KC���t�>ē�x��J`A絶a#A2�*�ut߫jғW���� c��졄����2ŌTIl���<`� ᰶQc�NV��v������d#4v��@�A�^��~�9E�\AC���@<��7����\"[9�n] [�������:�b)�����z�fpu�Zr-��u~[�@r6�io�� �fh��ߌt���Q�S��GAoPr6�xvw�UI��jz{�V��Q�P@�luN��oT`��A@n�� �Ζ������5w{o��![���%�A����8u�-��� �vg� ������6�s�P�ڑnVe-�����@P�k�䅵`��{u�j�>���IC�	�0m�������$�5-@=�ψ@�!�kɬ�=�����GQ���v�H��I�72���!�݌ Բr�f�����P�C��|Y�� &�]�����to�z gB7,�83�	" RL���S��{\�.��G�n�p�t=C�&]�61ȃS�dx!V&�ur4?��Ae	�B�
1C��<��` 1`W�����%A�������d#Twt�8[��#v�*
�ќ��X.����HHX���@�%��qr�QTgH\u�c�A~HЉ��" fQ�4�١���Q�"V�[N 4�p�.P�>u�o���ƧV[�0Q��s�����}R��/;�!�<w��y#������M��G~�'*q߯�H$����;xS���&rh|�Q��b�2�j��7�yo��<������ZG ~7@�ƱA���� ���̅�W����j�Iv����q h`�.�[CK��kDF���a5�dx� ��:aP����?H���_d��͡�> RT		�����x����lJ���Հl�<~�(  p��##�)S���P$]h$�L�����!����Q$"��36 ����n2-��y��)��8`f,��a�wa"U39���-<����F���ɠ�jfl �bT1 �(ɀgJ;����,��ٰ���q���%����T�!Ƀ��V�1_,/�q65g��Tx�5'@*Y yfˠ(	0����."<h�^��Q536Hv2!��7#� ԟT��C�0�S�r#�z��ZB��f]��X� �8�. " W�  `.ǀ�;�����5�!:��#��p�L��&�ʼ��e]-1=�~
�x�U�u�� ���"y�y�DEp �Z�B�#�� `  ��T?�H�BEʈ�b� k�tC,F|�Z�(9^R������!� 4-����zM#y�@!�!3�D���<��@\!iL'&@HD1 �(%���F�r����MtM���  %q��`���I�e��9$J�1T��jn`!T�"�;^�Uo'�_��R���$=7B�5�esl8�D�G��u�H�V��o� ��Y@��m�u30 A��!NO9�
�ɆD��w�T�;�,\��y�j��<���&f�{	���#�y)IS�!i�f9�lAT����ZP2���F  ���򣋘��h U�NǓ:�;A}�
@1(�s�U�NatC�2X �J� ���Y2z�4{7Z;cB	��/�� %j��6V�!G��/�'����%:(�CH�$�(ݓ���(]#a�f 1�!��'i]Z!���n�TWP��>�i}A���0�; ���`��y�y$�#��K#?�5l�H�����)9а��{st��w聳A�?X� ���� ?���� ?����
```

File: uploads\8398becafe7edbf8.webp:
```
RIFF�n  WEBPVP8X
      [ 	 VP8 �m  ���*\
>u:�I����!�Yb0�in��#�*�hS	�y"�	�G����[o�h�����/�O�/����c��`�-�������+����X���6��;��Ѓ���h�|���ї�����cο�o����k_�6o���z����~?�����9�'��������]�ޜ��s@�ꭕlj=��Z�Pu�� �d"M\+i����@<�Bz��7Y`̂-ET�
V�_��x[�	�����4�$$�}����H���CE%��y�?|eM|�;!�g��^��/���)s��cV�o�T�GnJ=�9Ӹ�Y.�wH�Ab��PQ(��vz�����c%��>S ��
W'��+�i�`z��5-��}�� �s���]	YT9%E�Z(Q�T+� �5��-�`(��#�l�Ѥ-pih�*Q�p_��أ�{>�?���25L���vpÿ�"��B��Uۭ�C0��n{Q�����g�U0���,�,/���T�D��>����\}�aJ��wr�O4�`�u�Y��,�=�	�#i���ψ�}n�H��R��t)�C:O�x:XV��=a+�,u���5�cDM}@1+g`d�� &P�x��O�&��L���R޷�v|C�՟��AHsAA�.!�8�h,���ؿU���UD<�L&Vn!/�|���F�`A�]o�����=py���{���I�;�.���Ѽ���X)�x�!�b�����|�Q��J�v���2�B�΋r���j}\�� ��Ԙ�7�|F->)+�@\�W����0��)5�z[�`y�%Ň?�~N�ߦ�!ۈ��D �p&՘��
.���� ����u<�K���>���¶�m$��3�R�%?�o�c��ީ[�k�"����+�N�łm�`1">��G�Ź���v��T�\�r���n_�����E�aJ��z�y#����l�aN��`#��6���xVr�_�� /�	�CAu��ʌ55��L�LE�xX�;"�\�Q$Bt������`�9}����2����_rka���cO=�@��j��X.�ɷ�c�&ڈ׻AЕ�9�˅��Poh-��O?��h���q�Ý�8���k&�B	; 7����&�U����g�=hrM����E���9��>P�*�IW��)�
�P��bZT=�������<�5���M��Rʁ�yS1��=�[D��mKEDԉ���:ф���l6fݑy h�͟�?�A
}�6�#��h����I���c�"�8�Is���މ:�몵�89�+�w{�l wQ��=�_"KaU(v�cjc�}�(֒�����d$z�J��t��W�i5*��$A3����1x��^H�-p�>t;��HP����+Ƀ��H��9̞�+d'�>7�%6~ҙ�q�al�:8�7`+�Ĉ��/<���		��>Teqw�0�(H`0�g� Р��な4�`��k?e��X�i�9wA��bue�(aAq�WFqN�9����L��\T0��\A_?�H'7������,���:\?2ƏK����#��8c�$Aj�;�k~:��s�Ϭ��s������t.NKu��Q�1./���+<�c$�0�Y�76r�r�dhu���d�Nf,Ԡ������wY�1 �5��D+-Ȗ-9��{o�큿���tn�ſ1���_���<��ѭos�����`�h�N�v
�!?9���R�Ͼ��AZ�_�&O�2��ו@U|nS-��x��+�
����o�� ��/�����]}�+� E8Av����_$��b�B�㤑A��E�;nq~�)4ʆ
��>��M���E�.��N�B(�R.���LݤMT�U��r@�;���.��I��U�6�Q
��s��)=�B{����zOhE5R�v�D�~�k��F�\<�t��#K��)��L1��Xj��N2Z�yP���M�ֵT�p���RtZ�Sf7���Cx��}X,Н��+�d�1���*<p�9�g�:Bw�w��U�Lg�S6�Ïc�̈r��श�,(�q즜ǟ:���^�����m�Y�AAQs��I�憴�qkb!s��F"�/��w�7f:@3�	?�KH�@�C�GMC�o?�^,:���ZxiX�y�Tj@�)K�K�M/lϾ'ݹgƛR��V�Sq�#S~t���S	6e
�va�2$��=z?Rh�9m���C����菽��3�j#���q �+Nɉ�ȋ�|Hf;U�r�2$b�l����փU9�OH%��y��{���b�Ӑ���Y�g\�9���q���ɜu� �-������X#�'��n��})�*��]�4�	���`�L~Y�J0�!�=8V&I��g׀`��b������/X�*9Ȋ,ڐ;��,*���ٮ���܇���G3I$U�}��d��F����`��h$X��[�Æ��<3	v�;�8�:K�:�cpKã��ϡe�/6�2�6	"-�J|�~@��\�&W�*-�����
{��]����VB!�r����U��9hu��K�#N#�ce\�_��JB��\�SZ��'ZG�O4dO���DD@(<
��<I���1WQ�Xȹ�t$0�2y�o��Uy�R�6�H#oB�U/O_���"�6��#rW�s�zDݕ1�@%�ɑ�~�q���e~t�
#�m�vIk�Z��m/$����Q_���;���,_����s�cO��x �������%����ـ���8�0:->����=~�x�_사~7�I������aG������k.+j?�4�)��I5c (V�8-��톼�p �uh9	s�*���|�!L���xn��UH�me謫�ϝ��מ��a�����s���Eaq�tRee/U�(W�����<ڙ��7�$���`��B�����cLx�+ކF��poU� �`8���o��R��C�e8=�|8	d��|��i6"rr*�v���˨����EMb �܏٪�<d�m�O
�ꮿ�\�����	�܈���sy��
��	z�j����&G�
#�h��`)p^^ϝ��d�T��!�n,,�㲙� �Z_�e��H�)�c��K�m�-'A�ޘC}���M�65SmP
�f�O��f���8�^�r����)�gQQ��;Ȃ��p����ݪ^Sy ��\��7�����R:�;C	YA��ɕ8R:����H
5���Þ_j2$��5X9ˉ#�G��� �0�%��{պP"#��j���>�.P`f�������$����d���V�����0Q� l2�i���PS�<�f�&V�Dn�3��J�	j]������@���2�'I���o��3�'�59���J��5W�%�R��R�9�0�Z��qp���ET-
r� k�H��9t�b*W����+�%U��Z�7CDM+�;�>I���bg�%I�����&yv:�~�|��j<�_R���xU��c!����'�(����v&#�`A�ӆ����Ԛ�o�?�7l(*���JHc��kG��W	�]l�u�4re	.xd��B��D��. �F"�� �^�O�Dە��k��j�{��5A(WO�B�k�<ߠ�d}4�$�5u�����E*��U�(vCI=�� Ӵ�y�OF��u�4��]�'P������Y%��/Imr���f���O���d%]�z���J������Q�� �C�Uzu]_�.� Qϣ��6�rH\W�t�
��>;�:#�wQz����f`p.���Oz:l����K��+����r�qzC����A�Q���'����ϔ����[�'�,��0Y#�>ZL+�-�D�(���eC��:�����8��%+�wv�$D1TD-��p���y>9Sx�,n���"�7�Z�c(=�_��^���������G?t�!'lР�ҽ*�K[�%Ӆ��d]+n&���w��1Ͷ�u&8���sda?��ka����K	�ҿ8�&��Q���U��7|�;��A����#�@��c3� �[~��GY�:���Kzn�H��{]�f�D�(�3|��kD��AA��~$<ub�|�cƟ<��PP����ͧ��a����%��5��MH�[�i�ڒZ�?��'�U�\��\C���m~�ɠ��q�8אq��=����N`|(��#ݬ�2��o,x���w��_[��5`��"��o�o���%6��������r#���6�}�����?W�E�)���~n#|k�p:iC�H]"����t�-��?���6���*
�@���d� ڗ�}�t��l	Mۡ]��>k�H�p�5�l���(�*��ץ�Ǫ�T���]��3C7��xâ�H�[�QW��r�IS�bV��2�M�Y�#f�q~���ܨ�x�q"���L����嬾M������Ц�^��v]p�35�?���l�t��"<��Ĳ@O�yĵ��u ��nO5��F�J-�T����I�^P��S�����E�H�<�B�2̖DY�KS����Ͽg�)�5dj*��=1n�c���^����={	�R��g���(ִ�T5�λ��x�&7��+��4@�Ofr�ک��w_+5�X��ܚ�Z��!?X������Γ��>��︴�b`��'���?�3�9"=���M���䷥���Wj�� ,)ŀ*H��@>��o+�Fx��n�d�)�WPq)L`�*��!����n��g���^y�5�X�
p�O��dr���JB�:,�蟪�׊��q ��@�����H'�L�w���B�MKF�sⅼ|����ob��'�l��Dl,�f��6 0�%+��Ȃ	D̨z w�;��]���G��-�&�R�� �Z��G��ۦ�����KG�^�某
��>!����@Z�,YF"0���Y�WP�U�iT �������!���7�*�k��[}�)�H�nf�+4�~�P�g�W�O����N!$i}U�Z���kR߬���(��:�	*���,�FG�KT�\O�@m��P��TԞ
���:���Ä=�9H.�R�{�&�����ьf�Ϲ�}R��_�O[o��"��d����Rs����Wߒ��:Y~�+\z� ��r	�SE�?����3�	\R	t4a��p��0�w����JSI�0������X���tf�=�̡�:��H۲.4c��>��/�z���+���h=
��D�Mɠq�ǁ(��`n�h��y�Z�mGYqBMO�0"b�3Z�#���=�|cT+ѷx�Cz܃+]&��L�c��5h}\�V�y���8��`�d+�	Ң1-ȭ�W��Uf�_��ƪ�����c��d{�t['��F�@7_��C�X_W�A��X���X�xg���%��{��2x^H�I ��c�e�f{v�%</ �w����E}�v{I���	w�u=��i�2@3"���cxr���a��"9���]��2]�Ӡg�$�	0�!���v��,�Dz�rv�oz֛\dI{��' ������ߏj�\f���<TTѼ��	�<N��跲��������QI�Da$`���3R�;�<q��_���֐�h�pt-�ԡۜy��/ﻰ)���k����73_�Œ2���(r���g�0I|����+�T+��
.9҂�5L,.+]y_⎳)Ҍ�����-�A3f�!ZL��Ù?౤лH�o�}B"����s��F��'Wc����YI�a[���1&F)i��pSJ0�ֆ��� ��	�ڨ�,�خ�3���L����+_���1j���
o�s�j|�b��H
^녵!P�U�5{��ܝW���Ԥ�>5�շ��R��Pi�����O������T	%,�4�/X�RL�J��8r���6��k[��	u�����(w�'��ޡ��qpxۚB�]POP�v(�tYc�������
�[�����j	�S9�S�HxM*�烰���PyLq�xُ]6���.�±X�����}{Z"
P��{����6v,�ŝ]L0��4r� �]9j�nɈwa��,�y��B�r+��d/K�]VA�U�	�	YeW��[�� 8�x��Kt٦7`Ƶ��4��II��w�-�� �s#PsL����$���Ԇfa�"��˛�C���m��+�u|k����p\�Y�~�,��"��]Ab��������1�b��w(
R���t�À�`w��`��.�Ȝ�������^`eEF?��=0c���\)|M�ߴ�0s�	��Q�j0�OS�F��E5��o\�k5���+�V�?
y�}�F�6�
�Ws��7��g��P�B "�-2TK�i�o�Yǜ���_�+D:��Ɵ�&|��T@�XD:��K�`AoX�v�lR(����B�
?�����s[�J��Z04<�Z�},pɏ�-^���N�ۼ%��	K"�$u�)�p>��6W���ڜ��\@,� �Ox����YxϨ��ˡ��%т���hP���Q ��)�ia�,�v/�f��:���mBo6���0���搾{u�V;�Ei�_~�G����L-ɓm�#�v�x�\:��}�"A��4�h����Ҏhӄa��g�?#�����=�#���J[��O)�`@�?���A���R��Rhv����s���m�&��V�DUf�>��Z BQ��Wn�R�9�ƴ��OV���&N�%���qQ���14��j�kO��,����#�kC�dz��ԣaD��P<�9�y�2_y��^��1���u�c�R����Ԭ�}�`_7ãNo�o���ٓ��~megX� ����~�� ��4l��Z��>(IOtĎ2�t�Ǡf�����c�;l,Q�=�3����&��F/W�r���w5 l�ZV�,	K4Z	��]�)�����Q/�B���R~�6;@�XMi��|����US��B@A짳|F�Q!k��#���!�2h2��yO�6�/���m��IR�=5�����)n!@:aWf��.���u}o)>��3�]�0ɦ�5�^x�͙< Zh[O'�B1����qz��P]�F?���Z�HH84Fjp�%�ah ���<���s�ꝰG|@���j�{
ݵg9zQ\���.�kA���t�5�(��U����g  ��
��9ր��.��qV�"#�b��������[�JT��@�s��?�sᠭ���~�}t�hE���3`�D���	�y�9�[�Q�����7ոL{���"��w�%�i�-���&<�X:EEڈYT5;imS�,1��e���i@�uwf4o�����U�z�[?��g��gFٴ3��O��^M_rrs��l_�:i�������|TNrK~@Q�UC0Y�>;}�a�&x-��%���M#����x�]�M/x�=o4%! ֥�1���U�ɣENk�����{�����'o�Z
HB[�N�Fn�����T�@HvԵ�(���@�%8�=	��ROl�f�ҿ�p'�E��|[_D9���������(���f?NFև��+,��%�mPh����IUc�Ҷ����{��������|�Z�X5fLgb� ]� X�=���{�:r g��=��b4�ǃ����w�߽,2���@0��.O�^�o���  ���9����YR��h�_�$���� ���T�3{揕ʶ#}!\�L���Z:�ms}o��T�ܔY��P�Ծ����s�2ޕmaz�u�~���)v��
R��a������y�*�i*�d����i/��B%8I�$��w���{.�Rad#hi��BZ4��� �ހP�q2�F y��L(��Л�Pe�8b���f���1V�/Ґ�.�gI�e��8�9�C�IS�DE��NF�ݦfpU /N�΀ ���6�+��1��1�k��A��y�9qa.��:�XI��8;"
�t���$��o s���
����%{Ͻ�g�QM��-F�Ĵ���g׭��V/k�E�J0Fi0��|�Я�:|R�~<��)��@��QN��P=�W�	�������r����vu#xU��>xN��Ǿ�F��K�SC� P�	�'� -kV��=`rDീ��د-V�i�%2���	������5�aā/	Τr����8p�G�,��(CR��ۖ�l6�[ү����#�����Z��8M���_J\�h0���
H?  	�\A&���0��XK}E-����X~��qD�!��u���݀�W�Zo',};G8d�B˴_�$����Ǹ������Z�E�y�iP(�a����ҟb����'���u��������u~��:J����C��f�W��j�������,�X��0�J�7l������$�*��N��Bf�����E���:]��ysgZ=�9�}d�^�-Vr ����3��؁�$����{g��&�а)�3���R��t�|g̀�ȇd������nK����7e����i�LdC�צJ��[�,����,0c�f��fֿX�{Ln��U@y��7�I�ͼӱA��I'|��9�&� ,4t�h"7�q]���9�(��������2� ��v+MY�'
�Ҕ�}�v0Yq]���M:�H~���\v����g6�q}7S�����}��m�#QRb��k�O��+���e�����ѣ�|�2Ht�[]�3�͓B���a`���ͪ�ִZ�H)t�Mi><f����`�fZ�|��>B������
��`�7�$�tn�h�j���6�s���xT;6(�y%�����J�����_�q>WR������©�_M��7�d���!���"�8���q+���2NV��Th�7���	��R���B_�+^�%77��"�^hR�?{ϡ9��%�-c�H�.j�ĶyMQ.�)�r;�����,O%K�2h&5oGT@���T�,PSH=L!�����t���;x0L��/�W����S_��������.�p�A�M+	L	�p?�@Q���SY�F<~v?4�4�\��&as;�裹�����C��>��W�l��1��q�9���	0�#��Ro�sE��k�?�����Q�V9'���es	��(�Q��K*�oe�y ;�?�#"G�c�2��7?W����gE����t��5rGw��,�ԍ�^�k�8ʐ�o�BIkSʼ?��9�zPZ+k�;�\�ؚ����[�1ȕ�!�y<�I�\>�c3l�D�ݏ�z ���&G�0.9˙~3��U.�����ҡ4.�*r���_���9(F!��@�$��N ��k;x%l�_5�P���S�b����s)
Yċ�2x�/��q�Jp�dYbmY?(u��=�����)�R�u�/o�F�.�Y(M�'(u9+M���,d߂���Tltpͧ'7��U���6��54h���R�	^ܪ49Nh�g�� �c�t/-m���͠r��|O5���/5M��-�[ybl�R6+�E����~)ߪ��t�a���SW��\�la�/��0��e�QKA�����8��N�,�M���wL̗
:��9���<� {�x�$c#�RE�h梖ݏ�7�\�y�T앻[�LSB� FY:th����Pm��w�B��Fٿ���?&6(���Ʉ�ME�(��.|�]c�b�b&�sb\��h���ŷA�Mn�Y<�6+84S��UH�C=��RN�����9��!�,"4����;ߨ`�ި��G���L�H��"2;�I��$�U&!�1:zj�߄J�y��\^���7L\��e�DS�ˬ�v^Y�"73i�� @�b�x���_e��
FvR��"�К)#rs�����|�t�Fb�����)r�;��g�;A%��F*��5;Ml���}��� *@!�_��.𑤖���D�m�NJ8bdA��I"�/��lN�N���w#�G"{�_ɦ6DP7Đ����ڂ�pi�,��&Pb^R�~�-+]H���)L	5I�5r��I�4���[�I�?�_�(gu~>G�������M����� ���U��}� �z�s�_u{M�9<���d�<�6�+�ٰP��hRj[Q�c�@aȩ	�UK���rg�T�x�}h�uo	Ӗ0_
?"�ͥ�JJ[&�T�n���"�ogNV���V� �,)=��o�DDT��.^����J�"���$��J��)���j�L�����W�Fk&� �(;��3[x�}��g��?I)��gM�u��z��[� �q%����f,Wf�
g >a(lB�CK�b��7eF�IG
tD��8�B$��V��}�Z�R6W���NI<Cp� >���v�O�=��PP�Ze�M�����>V0�����)k� �O�4�	{(&%�e'&�q^gi��"���L�O"+�Bj�S�l$�08[A�8��&&@������~O���'��j�8����*M=�f�3�f7@�>�\�[�	�k�o�n3`���P;�����K��.? +`&/a���H�'�%� }�Ne?��<"C��J�:�?57RA�y��)����.O&��O�Ѓ��>]R��:h$o�ި3wR��8���tw��3�\Ս�@��:b�������f:ǚ�O���j=d�������,�������! �1�V�	�0B� (|i��|$bUܑh��ۆ�`��Ұ�ݵ7����B��⳷qO4���y/�^��5:ɫs�M4�����STQq���NX�YѪ�b;��4�x>�xW����*���'r�T���R�5��&�C}JP��d"�W�����A���!�=�3�(ͯ���L�y��M�|W��u���f�-"T�	Ǐ��wҖ:�"`[Β�+m<�1�%፪��&9��/��kq�Rv�m8��Z�V{���"�d�U�U�B����!uZI����p(D����k��J�5.�s\m�)�K��#.����	ߚ;�I��������qp����c�O��I~�x�>qp �,̇U7-;��e��t��3�!l@���K�*R�u��e^i<N�����Y2������,��4�l@F���Ic��'9���"�y�ĸ`��Nd���1X�D�R7��=J�XBX����3D���B�p��#��e�����Pp��P�%[:91�X��{�x;'R���R������������rC�U;��vL:#E@;�'�mMt@�!M��tp��1.crk��j+!��l��;��PG�P���L�gF�OQѣ:�sd_>�i�p;Ջ��m�E�.n���V�U^�Cl��BΩ��gN���')��P:��v�d�SY +fW�޾��um���>�֑�h:]�Tg���a��~{���8���)���l���EZt=�5˱)KG�l[��"��N��s�Y.q�K�$0�{�'��%z�Dp�s�`Bv�{@3 K�'VF��7�IBSV�*a�iG�x��{�E�ȣg��@
V����"����������cݔ�s^�`�ye�D�uƚ�j~�zr��W(�^EEk�D������w3vsl���Z�E��a��|_m�`���~�+�1�}L���X�r`�P2> �����E:Ye�]��{����<4\���#���Po�/m*�͍��K��軞½�
^U��*��B*T-�ׄ��o9�4���?�3��Y*�}B�a��<�5�<\j�q���?!����/��N������U_g�s`�`�K���5��@3[X��} -�qh�C�Ƶw�;!�����0ʆr�����<���u�6��;����k�]1NCғ��Q��&�<�Z�O�e(՗2�kټ]���m�n�.�$�ʫ������Q��aW+����K���&�؟�6���}�A������nm�;����4C��S|�ca�Kˠ�3q��"�t?�ن�D�n��!�݅������t�r���N\����^>�����B����[�����(���fj��[Ď0ǉ�$�������:����������&����?�IڟL1meo���s�l�%T3���2�s`���ܷ<�}Jy�*�{2�FO��@	�حSt@ÿ���S�Z�la@E���K�Z�����SL��=�Dn��_L.�ْl'�įА�N4/����8}����"���Av�L ����9����,fe{����5�Ň�"�t[)�Yn6C��n��naC#I�)�%��5wI�>�r;�Ĝ�	v�=����Eb���Ut{d�Do�6�d;7A�ԗD:*�}8���`���L+|�0��<����He�o�i;
ks��sVC���/��{S�c�0�e}WAq�gy�NOl��9V|�γ�������=����'�EX�Գax��+������(`ENx�`��Y��x$��;�uo�|w%}�|��e���A������HN����x�
�?d6GlU�ыV����H���o?p�ڢk������:�;���c�1��fn;?��@}�,��M�/��;l�n�/����T`���y1Q���NG*s���N~90�y���Lz�����S�C(E�Q���C���Q�m�x�/���Aa���Eі�����1aKE�Y����ԯ�D���E��݁z+��j�	󆒥3E#Z�"���f2��ǔb����Q���lj{��	��w˦W��e����q-�����/8x���;��sM���Qk��n��{�=��L��`Z2�w�]�v�{����ݗ���|�/4�gf�PF��g3����*�m�����J��+������i�pM�h������R�/N�Z�ɎٽGzZ�����Ԃ{z�B�"�KC��syMpX"�Ҙ}�;����� �R��aϾN�����g���n�Tq��g!�/.�-����wIf���J��[S"�'�����|�`.ܯ5���T�L�ʗʔ�L*>�4 JlR���h��i��°�(�I]'�{P�'Բo�7��8Ol0�ˌHh������%m�_�{�������x�5y�y�C������3�lg�]�G�n�$�˼a0���kU��Q���4^���j���+Z�7'*��#[�dԭ�a���yژi,����P����� g����D苂�@���$J��^�ՑZ
'�/�8�;�݂=OV��\D��?xq�M�A���o����4�(^;)��w�n%٦�~�X2 ��'�Mz�C��Q!'�N%^�A�9���:y�����|$^s@�El�t��],�zƱԸ�By���@Et(-ۛB[�9�b�3��<0� 9���\�?^p|�k�weq�I��)���F�CPA���_��"�[�B�Et93���K�1t�ٹ��2�!y�F�ap�|�J/��k�!�-B^ - ��FX�E��p�QM5��3�W���9��Ђ�&�R��{8Ұ�P�YL���$1QdEٿD��7pY��Θ�pO������3�b� a����F�,(?���Y�
?2��ܼ�&a���@�Ө���x�u�����=�&La`Q�ެ\h������uBƩ݁H�l�')M�mK���5��m�G{x��8t��V��F���>x0TBL���#�.[��'Q�Y�.���������ԓ�1����L^Ғ�p@C�f'�cV��U1	2٘���qz�c�Qk���� ߾B���������$Z�G��&Z�N�/���K��Չ�� 8ݚ��!�1Y�_�br��EÑ�'�����χ���X�3����-�����Gz�N��ex��~5.')�5^iݩ��u�����|�W�k��������=�^��"��La]�R!�4��9��6�{+�yǢ3�r>Y(��(�Y ����0$b�>�.r�t,�,��{��2�H\�t��Zg�<[2��W`I��*,�qV%�$?B'���Tt��'5@A���8ԧ��~vf/�7�ƺ��?w5{����o%�;q�� _�8����ڋ8��j�+�2�I�2�*F��J��kkrP�Y��]������V0�VߙY��=���<p�u�~���:�@A�6d�sLK�frv�Y	7�����]�'X\V��X+�:nM��C�.b��Γ�V;x�}��r�%�Y�b�?5��R�s�'ۺ�&<�]����,R�.��bS)����k_ғ�qK��c�d}�C�i�����q�:%��Ϟ{�/n�σ@03i�4�EP�`8?����ЋV�<�%�Oc��;K"�`��o�ȵF������v�~`���g�����ї�E~�Y ��-t#�����2l����A�GeZ6w�*����ڴ�b*���8$��,"#��}�r]���TN���& ��?���gz⫼�_�D�Q'Y��͉(����T���"�M�3�*�[X�I���	�c�el�a�#�����A�[d!=�t%�4���Z���)K���ڙ�gU���?�i�0,+������<C-�"����($�$8,T�+.|ߙ
� gA�{=��"����1>�-�u�T��W��	�,{�@d�15$3o�Y��6:��i�rZ1l�ܼ}�%y���^����0��[�E�oǂ�T������f�	���5\f���w�29�A^b\��}�3�zB	&�Ӛl��04����zqDF��4V��O(�)vXk�ާ̤&4،�����߈>DO�����R`��17�<h&��@��g|��0��C�����f!N�lha�{����r:�X�G�-4a�e(��`�g�Pt2T�t��?�ŸLx�WD�f��]��d��+�p���a��cK���20�VGW���1�t����{�OY*�]G�����w��҆pcM?�;L��(9� ����̪���$��+�Gͮn��taj6��.*f�rgGb�P>f�% L�]��)����:�9�ذa��!lC�e��ҫaA��8����?���^S���0��<,K�y^6S��Ip2j*W',y�E�a�L@T�&���Y9S,����!�8�y�&퍪���F	>z	����7���Pq"��EK?K`�(}Y��^z ��[���(e
�c~��	|~�m���1��)��t'�*�փ>9��& D��'(��e�:Gזum�w��` V��(���v��c���O�vj$!�����O���oÌ��AX�@ao��ɰm����� �o,Q5�x�#����mW^_Kk"�L��Z,�'��D6T�"��d�7 �K!�]��U�Rjc���d�\�9��WPWN+�;�#���������|�Ν�"1��.���Auvm� uヿ����O4�����_r��G�͔�r�̓�SH=T
�U9�	�8��<aj���\��X�4�~�m�u�>G�ͥȚ@Xm@�P�tg4�1��F��jo��f���T� ꄸ����m���P��8=L��x��y�9��3�{���>g��X�~`G^zP�5�����S"��/^�D.޾�p.�(�!���7���W���`�� ��Lf�����d�fBU}�s�,9q���ge�]�1�TH&�E��.����ѱ/�,F��\7�)�r�LU��r�
�̗�<W�@�3f��:���=���)*%���ڈ�M��rh�w�Xx'G�5��G)���!��kԈR�WYK�]�'��Ş��e^U*��z�[Z��o��J��'2W��d�M�s�_��鮇�������8�;�ZI zt�q��,�x����*i��A���fF/W���8u�,,<���h�GN-c�+����:�G������{b (�RmZ�0�J������[Iv'�����-���d>���kK+��`��S�-��.B�s`��-O�Cp�=!9�_,ى�}��,T��w}�0L)��!�|�Z{�-������
j#�!%�R*i��Hj5���Z:Ø�ۖk��.��G�0@ޙ�������)p�=U�䑖u]�������ثT	^���t�"�*y���s���UK�'�=W�X(��x^�g���5�4`��z�eM��0/�Bhj��M�[~:^l�h4�f܅���*[V�b�E-J�wS���S ԰�Fؘ��V�_�����^�����`�Z%m[BKM��i�!�Cn�#x%�oSG������fX��2����8��;�1�3Ǝ�4OE�i�0��t~�ކ�(�
y�����e�d�U�<��_��e���e�E̵v�}0�ύ�)B�h)a�%�-¼9,�79R�S;�=�q��7̰���	��B��Eƥ�9��wg�P�'�枚�,�4��"����8U���҈{"z�>��o�h����S:)�C��7}~��P�Ju�%F��� �e�'~�Xǩ�Yv9�\y^)_�������9.���l*���"� ,S�@t���:��	����G�E�`;�m��>��zZ#�_��"�w ���	w>� ��)���dUה��C��S�@��:+�����l��I@�M.GU�h��YD��G� ��F�s�W��dTɶ�1$rq�/��ڤ�M�<�8T���T�e��Hj0���s=�8N��WY�r�j�엛a�Dx_��Wo-�UpPn?I��j�%�Rӡ���1��G�_9QkW!�є�y�Fk]`�c����U�WRt�' A���g�c�%�����֌�&�<��X���i��l��sJ�6uE�0F�b{�<|hz�Qn�*���j%?��BW���V*�8��`�O��gC�n��?"7%F�g �[G��VQ���d�I^��|D��s��Mtg�g�@�pmq��WW�B��Q�����w�>y�,���]$-~39LP��@�ދ��%o����#�1�x՗�����hm�x[�����hìL�<**mw���� ȍw0�o���gV�������昚�Y����)����܁��qc����	,k/�����8�K8�[����V�.ٗ+�ZfW�?��[�nsC�,�N�F�F���A�����t�Xo�����8T%oC�Ex�b!Se~	�,��jƞC(��Mj����rE��*�y$�8h�Q����<S��@������^q��[s�K�W�˄=��W�:<l�	,%E��jR#�2<�Q��U���躊+����M&3*B2�_�,���!�������>,(���ܛ��p�B#��@�Tk�Y��7Z�{w"��2�q�S��%jܼ)�=� ��c��D���$^k��6s�F���Q����`���t�7�D�tdKk��s^��vn�������bD嚷�Z#�u�0�,�}��'X�ѽ��Y�)��0����^؂���z�i7�Ut:cf!��.�h���H��	8�-�-�"o����R6�s�׌��:[����hޘ<7e�\����QB�'l�˿1��O��Sp9ۙ5�_c����b֢طQ�.�1`ȌG�.`aW&/?�9F� n2:A	�-���������A��ٓ3u�=�g�nu�كC�U^�1���1��Jʾ���"K���_�OJ֑<��$`�`�Td�ohL�|?����?2daBq�м��,�O��[W�ZSN�����	 ������#���Ud���b~eٸ�#�C��C�zׯ��e��j��je�C���@u�e��c<5�|���^_�ٙ;f��o3�a��J*
8���§��D
T�HC���"�P��_���L���uj�I2UbV�/�|�FH�	���x!�=��-���R:��/�\y�/��M��q8:���
5q�}ޙ�s�w�t|��/Е�"qn�?��Qlx	�{����Ni	l�GC������v{62��k��)_�k��(�� v�<�4�5���-�s ����Q����:�bw�J�f\o+�X���-t�������s-O~�z�K�|uj���Q"�Hxֳ��$��5kk���9+�ۋ��ڧ����\�W�H$P[���;d��eð>�������[��#��vj��*� ��=��)��$�y���љ@ti}y���j2T�jk���+[����濇�bt�����-�U���K�|���YF��*>��?lXx����TEʚh�!�$�=�M?/�����h���6��/��J�1���Ѧ$��K/��>�;# ��}�F��=���u�B��.z^e(3�N��/Qn$O�J����)�Il���{(m���D�Jk�����O9��\��M_�tʜ�)�3x�%b"~)s�48KYҎ��V�=חB�!��Q�ym*	1DR9%�T�4���dqV�H�nN|]�p�������3Y(����-C���j�K�2;�xE��&��l�׈Â� 2w_������)>�10 }���t�1~3z��c�Jy\9}O.a�Fo9ͤ!���J��Z��j(r&A�20ЎWr�w}�T&���\�3���	�5HY0�} ���p�W
��k��A ��p{����CHc5m������P�L=�\]��a}Ic%h�J�)wF�)ڧ#^�ǀ�02c�D43�|	����D��|�֐]8;F_5�P��8v�����4�����N��-����/M�JpVf{|KJ��[W����L��!��mU�@����.�D�}R= �~�;m+756�iNyځg������Ŏܿl�k��6	�G��D	��\5���}���IuD2u����,�"�j���mޭ%HP<+�gi���j��k\�x��SN�OW~ݢo.bɕ���}9GcE�f��%H�vŰD)-�������Q�Hd������H�l~>,�q���%?��W�7I'ҽ���#��摩@��[+D�����nH���RE��� ��)��%A��e��7��O�I�J���ļXXG�H��x�غ��!ԍ�I?' S��?ح�9c
�2)�% �!g0ڬ�&)s��f��L�@�8Ā�6�0��X>
��+�I,���#�L�sM�J�a����g���KG$��B�4�{��*�C�F��.ɡ���W���k��Q[V`�= �.��8[��i�}�3�*�w���H�V��{�O�$n/�./�<�Y�T�B�a����4:Z�y��h�����y�� ϼ�g!`^�(���T��r%tf��2]	�>9���ҡ�3`Mkn�!ag���r���^,Cv��I]�c�]? �`��[&I�����Ug��*�֓%����A�~M��}�Ҁ��(7��E� ��N4 R��7��U�l��{�j*��z~�A�U�*+��s���%ʿ7d�h���]~�6���hM��!�U��P\)�̫0����a�`C�@�	�ܤ1lxM�Z炂�6�4��#p�PQ����N,��!��-[ڹc��X�}���0t�D>�_���M�`V���`��S�̷�#��aJV!�"��+(v͙�R�x�}k��0��(s�W�^��f�w�ߟ��E�����	��O�E~e%~��/��BNL���Uxyk�҉0JD�����[�u����6�q�/�U��5�����D��v~_��ɇ��_���+?L�]ߙG�I����׺�t���y�(+Ը���2=Xi&
��zzHH���5�$ݎ�~C���f�V\g3⎰O��7j�F%�Uʫ��U KP89����۴O���[�O)t'rdm�8j�M�{B]�L�C#�N�r�^�tX����1��.�0d�<1;&'�%,S�,ԧ�8�8q�Ui����75+C�������l�2�
�J@��d-�,����#�����A�8 ހ<�4�5S�A(��z��\e[
���q�q��B/�a��D~�t����u���=b�� ��	i�4�1��0�V���T�Y�z�<��4ƋH� �Bǲ�p.Sfe!��'*C|&�j�z!��l��]�7����7*L ![ը��,KE��tu��l�1}���'�D^�N���f�DV�nH�9Y:WчؽOpM��h'�B����"�}ҧ`Ynh�/=�1���`����au��i���k؇MICjjo�՘�)��i�Yl�"[��T'����Ĵ��3{M�E��H��������))1T��D<�5�X�afA>YT��j�ך�0��@m�T\/��Zb�5�*6��|F�jv.މ��_k��Bąk$��5=�Zp� +���c2����?0^[��e�H�u��/2�c�i*��IK��Y�a�~���oj9��b�;eJV+�2�� �Q��΋�9�Tg�:mZ��� �>�5���d��H�����P���l��=�'�J��"Ec@TA��`)�lu4T#��6l��
`�-K����/VM�.D��	�ļ�hCD�>�YF&9dd��&P  ��M}���5�z��-�	��fՀ�S��[;����PUٱ�q�r�e�Bk8�ri�%Sxu �d79�؂i	�-�k@Pj�sy��p�����t����k'�$�p�Lm�	bh7I�1�Yvf]���!j$)�IW�R��-~�SBr6����-fR해B������_딊 ^�: ��"3���C^�1����Ƴ��侩��5�3]ஐ��`j�cE����Q�'���8�S$����_δ�S�f���u�V�����k.��S�%�7>�l��1E����A�.�O�%�g�����J�OV��#HX���I�	�s52q��)��#�����4|�m��1�qews�osvZ��5��е`��;89{	u>%�s�k��,�3�Y���b�l_�ֶ	W����>v�5�]����9_l�����R���Kv~6�vE�`�� �U��A���O�_G�l�5��7_RU�a��1��cƺ ��m�HB�8��䰡��C��h�
��S�雖�4�K��?!� .����:s3~.�����w2$v���"=y2Sd`M��[T�{�b�2!��צ�=^ �ZN>sI�\[�X��(@�#9��o}�Z`��J'^�L�� ?��ؔ)*����e2Ì��/�����K�'`�I��.�&��la9ރ��L@�.Ke~�2u�]�gYp��e�W���?ݗ��4iURh
��]�����A�n�h_p��e ��#��X Y�"E7��K7���P�j+�3�/��)���H�?'C��*�p6ϳ?g����hsx��p��ec�KTf��@����SA��1O�n{4�j�^�d��.��x�֓��A01U,P�/,H�ozqW;�����S
��t^e���M �ׇ�&�*�=4�u��#���*CV䦖8/���ٳ� �^�g�j�<�����+q��Tr���,����]�C:��<<�eˉ�e��3��R���3�Q92��������	q�%Ҳ#�oM�EP���0�}��P_ �zep*��cFʀ�hށ-ƫ���f�s��*�2� D��v�]U�C�
�mf��gL��P�lK��T[|�������S��~�Ҝ0q�����Nヅ��U�z}5���X�jG"�vJ�}��q\!�"�Ϟ�v���*&��.~�������bV!����*%�4��>5Y��6����7?������	_��)��<!�!�/Q�\��L:J=��n�(�%�|��T:i
�	N�$��mQ<Z�F��tl.���{�W�!������W� {��@�$�6�H����HS��98��k��1�fva^�x��7�h�}�R�,`D��`�e��Ԗ��ȭ�J��WQ:��za+:�a$���G��R�W���ܒH^�����ɷ��:��	h.@�0��D�Oj)��K�(h��I։L)�����Z	�$J*)�"���Χ^J���wo��d�e��J�r 4�_�&SP�Hu+��>��vH�>�4g��mp�����U��0��Ψ["bD׿���`x!��/�N0a�@�7];�{an �v˿�G��B�;���*�X�]hg'���i����x�d)S[��n�c?@a���q>-bEr�hFV[;>~��(]٬X�H�ǘi��MD ���xǽ'(�.�{pM�8ZO�/ˑG�8�&���{'[� ���1w�e(?�8�؝��3Z^@L����*�'w��P�a־�n
��K�����pL�	�rO���� S�U�3V-�ʝ��S)p�L�R�g���f�:��9���8�Z.��|������r��gyܽ�����Qw�5r���B\�a���a-�W*���ʬ��C!b����%2pT����8t����[,H��.f�Ec ��ƣ��oj���d�[�'�.!!��fG*��k�De-���ȫ0�E�=�v�q���z�܁�H3���2O���{VM�Ӥʂ~�h���+@�o�E2u-|Zt�-&�����V�b}�&�]?kH��}��"���:onl��k��G���+u�z3�[�;��M��8�#���k�1<I@+�ilܓ[-?L��G�dk�"��~Υ蔨�<v�K��T�ú�|��;��X��c>�A4�� ����ڮ��Ǜs��кzsA�p,�M���Ŵ.�U�/��B�����%�4,�x!h ��r�)r�'��%����)��[L��y0 �L�@��K�֙?t�O	�Wt�eJ���XO��]�ク^�Y�|�Iǐ5k���
4A�FWn[Q`j[\:s�'60<�K���DL�V> �����L�t�>t�.%WB	<���]CJ���;�`
� '�J V
�m�xE���^Pg�)�NÕȉ'$��ဧ����L������������}R���SŎ�XL��.� ��dD .�����������doI��ad�T������Z�9��G&�iT�i�(��	��D��Σ����t�U?YaZ}9 muvڎ�hR���0:���i 9����J��5��fү���gk���9"W61��k�2�I���K��X�\)�^B�$+��l�*�,
k�����z(O�\h���R��M�����1�YbaN�P�����Z��W-	��38���D�2�28x��\��
#���+���h=q��4
����.Tsn��V��v�L�ǋcC���g���"�0>G9��f�F��7"���p�]��LQ�c��V��Ȱ���}�GbG,D�F��G6��o���D��h	B(p�C��,������� ��h�Q��X~7�8&�8��O�ϐ����x�0ú!��bG³`,S3z�����
�*|�'3�f��?���d��,�/~טr,����b�[��z�b�D~����wx�������z=A�(qU�7\��r���|�i���h��:T�͆�I�2	���un�����B�9�'�2��,5!׭`HG���|!p�r�"����y�7�y�
��2%3SF� 5z9�\�n.��h =��^�pX����[�3R6B��>��}zͤ䞾T�֭!��Ҽ;�j�Y&B|��S>��QPa�2�\�]a�a7:�-R���6t�s�l8�1)?��l�ُ�pڐE:�p��6(��tR�&��Z��f�^BX  �3%�̥o=����8�J�W��L⥗:��W�����A0���և�Re�#3s{�ʭ����D1�݊�Ui� ��G�L�Q&:|i�����M���G*�m��Y���y�Բ�͆���.%�$M1i.�EI����;�5�)�-��c���@��kf�$"IUC{s{��x����ڸ���*`�^��a$�����VYXI|IŻ�xr!}`��]T:��f�ҢW�E�H&�4�!��w��x)�^�B��U�C𯾊���?���dtR-�l��M �r6i�PE�GR����]�EM_��-�r�sݩԙan�I�l:�П=&; ,k�>�E |R���c|5+|Lr(�OW�g/�7�����<��&Å��&0�3.�G��H��l��n=�v��Y�jHn{���l�F/�����ŷ�̛���9���-�K|����<|��Ż3�d�{�v������_g�����C�%l�y~��;�H�e��j��uI�>_O[��v����,do>�r9�OtXl�h|�@ݮ�W9�u~ҁj��*�,=���tpy8!B_�d��7�ۅ�R��ޓ0X�H&�I��$epꡦ������
��#s���K��s�\�$$O	�����9�K\t0�nnI�)�#����vk23�����M1.����[:m��ۙ��)#%�@J�L�Y��O�a�y��G�ݢ\�YK��H/�f賻J.�@���z��*ٸE�T�ȭy��$<�]�$/Vx�҈���s�{>z���u�E�hF,�t8ruU�j��v�8,y��Zҭ͵#�,����Z�ACHH�T`b�$p')9��Ul4?9�N�wv]��zW�_�����B�{��ы���lIt�
�Czh�t�p�ѵ�p|d|�7� (����|�fi��F�{�	:�-�Wb<o��N�)A��PV��TI��UdV�z�MC0$�w�Χ��"h���֌�!�Q:4��Q��r�؝8�ǵ��9�j�XKE6aQ�e\��CA�ާ8�$%My�DR�f$�u����!�c�zؼ�"�PNb�^�����7[He�������JQ�UV��!5�3��w:a�N���9Mt1�]#��N<O�u�;v"�:f���1�f\��bk���Tֶ'jD��ҤY�wz!xVd�Rvr������H����c�$��ө$��3�.<$
9������Ȭg�%
��ͅK�o����tU]/뵢Ӿ.9MSwEla�+��{��׏hA�o��bx@��QB���v$����=�/�����o��mnT��K��n!2���u=�Cx� ����y�/Cw����a�Q��׮��9|�c�S%v�B^�𐔗A� �{϶�u��uQL� ���A��hep��d��zs�h���@XnM2�n���� 8���2����f�fCݓkf�1'ԅg���)���wh4��^"r5���������w��f~8�F��r췏C~�4P?C�`Mgc��:AK�Ut��oq:����z;!/:������ꁾ^�ذ���)!�f��pF/:�R���Z��Yr�/���3����S�yDA;#��\�U�\�UO�gb3.�?WZ���$��׹f Q�sn���Ǒ�<�W�L%*�E��
�t�h��~u~�EՏa�'���S?���nא���`㜏'�}E�^`��1K�[�S6���v���q��E�!��������d�vcIN*�������9j�4���@�`-ΒT�y��$���E�9 &��ۚ��)�-PY�a�[{�e�t޽ˤ�ި �, �eF(��lKx�������e�(��%���zFf��e�� ��)�(I����Wc��ǆ'�X������'�Zn�1�,`���I�]G��,'2Ey����b�U+[M�p���i܌�|#~˭�b4ܑi����%�CIл�U/����&��dJ���~H{\�%��� ��'넢?! �)H�<�0��i�̳�t��R���N�xya�i��hÅ�X����eAv� �u�?�H�A��`�C��+��*NA��@��@f����n�=�CR$\��{̺_BJ���Ŗj{��{~؝5�KW �D����c����脓v0�Vf���]7٩�ڭ�k��&p�c��g�7#Tt0��	y'��w�������p�毗��P�dm尠�O�С�f�2���Bk�H<��į%���.U�\a��;�G�5�g"q��࡬�/Ƒ�� 6��-�Rc�nϷ4B�,�����M$W���������ԇ�H��,����p���@�Q��Y�����MC�H"�����/��A���I U=�l�Z���C�ʄ�ԇ%n�Q���|���dw�	A����OL���O�P�=�Ag�-6���cZ�#�A��,�7S����ء�G��4�u`��z� �|�)�M��I?l����>^�cf���)y��|�1����k�l��bU�p�Y�<�Z��v���^�P�F�����r�%N�^��4��� w������E�H�b�l>n���ɰ��M�ֲ�~G>4~y;s\ABջ)}(��o����:t;���\�֪
x�V���sB��g�,4�D��G!�"�a+h]r��<�2?�i����T�����%��l�AW�֪y��X�S���͇\	�2.-��qU��������|�b�g��1ρg�?�n
E�.y�GLTeJXL<�٢���Z�4b�{���$t�}�?��E��&s�̇4�P�!.���1��9=e�85* r��$�H����W�1,��1������O;_z���5A)V/��5��JO����u���X|���x�������mjb���_�N����XL�1~�1�@BF�f{~\��j<~X}*�M�$����䯿���Y"<�;�J�6�y���^�o��;ǫ�LE��|� J�꧙Las]B+:��d�S"��:���wE��Z�	U�S��p��tX�;ӒYWOdF{�di�������u~��	�q�%D�s\_sK� 𩿁u&OY�6��;�p����$DJ��v�#:#~��Xp���/@��`��������ے�g�Ouy�E��r��"k��g�y|�%��$8<� �9��מ�ؼ�b�ͯ��ZsƈT\��:f}�a����ϨX)��:�Zv�gܷ̿�E���6eR���,d���el�}������|]o����r�ݭW�M��o�4����������D�v�Z�w��"�;�����Q�XiB:� +�`D�pImv�x����x#4�F3r0�>��*�[�Wg=�j?qou�X��|~�v-�����O����������y�@`f����y-1�{���YF����9�H���Y5M<f��T%ޏ#f�`��E3x�It���y"]:E��Wwà-چ�k�h�L�� �LB�/6��x1���d�͟>3N����ݽ#��3r�#Ҫ��<b�J��^<���2U�p�ݴ���L�p��t#=�\l*_6�N��"'��v�>u^f��D\�E·(��./������֙�9w����)C���'**kM)}|֦���ݵb~hN�&٩����D���c��7�_dp��j���v>��X�0�g�%k��q�ԛ��ל�/DH��Z���5��q�7�����R}���
F��)��ؾ%l�z�d����yIH`��6a���כ�QHv��?�DF�w]@�+�0����o�7<���`��Qh�ｉ��P�b�Gh;�\g@��8�RsVe-L��� ���ܳ�>lM->�l����H{Պ��@��Yk��IGN��SK��SH�>$&H�h�px��J�������c[4y3�	U4"�_��U�9	�X�\rګ+s�A�6?��d��l	�����E��A4�Γ��Zt�7I�F�P�Yʜ��{ރ�8/X�`�<�/B^/���v��C��|�v��#!{#n�U���QH?���ރA�v/ppN�m~�|��?Q���"��"9����3fe�#Уh�q�c���}�*.2U>s�)�!)�u#��"mDx%R��#\S��Ĭj`Υ��`I�"l�8�OUkJL͖�9
�2�� �
j�?�Z�9��	�ה3K+w�d�t�w1�e:�X�%�Y��T��F�z�;N�eHg��������(�C����j�;��/U���l��v՚7�ܑv�,��ІT\��o����`#�%s]�Lp^0�J�G�#Ҡ�w��u��-�;��Ի+(�����f�NM��k�m���a�����K �A��_��XX��Z_�D��Ҩ� ,��D)���$��3�SuG&�k�<�^� EXIF�   Exif  II*                V       ^   (              i�    f       H      H        �    0210�      �    0100�    ��  �    \  �    
      
```

File: uploads\73309fd2434e1239.webp:
```
RIFF�+  WEBPVP8X
      � L VP8 �*  0�*�M>u6�I���-"pZ���gn��tOXj!�C�e�0�܏�\��,�1�x/�}x8����"���U�ŏ���O%���޷��]�h\Yb�uY����%�$��W���E�G�7rkn��sus&��y+cx
��qI��MfF��nz�4�h����fu��Q<s��e�
eK���N�{'\/�h�}�|Jmg�3�+!Jr[�/�_dkN�N�(���FH��� �����8\D�"�ZڟTL�MP�Ȫ��=�U�,4�]���`[�����@����"��%��[Ƿ��Ӝ�WE�[A�W��ω{�RY?��eσ�L�@QhE��-��\޳�%G�w��+;)����2f(�Q���8r%X/�A'2?3oϦ� ���Α�q�;��|�쪥�ѡ�0��,��o�L���g8�>n�D�Ő(4���-�ڃ�^D�e ��y�@��Sݧ���$�4�f8��� ���|ȿ/H��߿��������?�P�	��{�(Ǽ�BNk��;�Ng�~����� :s�l�{�am����<iVF��X��N�ɧ�k��(�1}y�T,AX)I�z\�bl�2\��u�oE�T���&�7U	�/>I�������� T ��),�ˎ I>�A�-��t���T�1�v��ʞ���2\������or��Ã':���ܴid"�50�`<n.�sAj#rr.�l�}�J!t�<ҫȍGsY��wtK�+D�)���F�)�����v�����qKdH�zmS.^��L�H��J5�E�*��{ojoz4��G��/[!.����\l�Ѭr�P`���r-�R:�r�)5�X�mc��u�,�巉�g�	��f<�E�v�>؏��E���#��TVd�MVnL��">)y�I�Eb���Z�˭���e8�q�����ݱ�^m7�1���ZF�~�˷��r�-qQ�Fzz�t3�LɆ��K������]��������!��J��p��噥78ռ{V�S!�I2�����������Q�Y�qe���d�����Zƽ����xH�zR��t��Q_!{|c�ѧ�`Z�SgUx�u������Ǒ;����lIy����l�&
Є��Ì�D���~��ާ��Hdy���t��
oTh~�^@䬰ێ����m��"�g$�*>��DPt ]�fS����k?dPR2w1����z��@剩\d�L�b(S���A�'&%�~q
���ͻ�T����͟x�Ut���ₛ�Ko��X�b��Նb.���z������T�?'��@�z�:������\l�,!jMa���6/��˹��cd�����}(�{7�3�-V��20�~���Z7Ϙ0��WQTul/�_��!�#��O�k����nJZ�NЫ����hrˠ�⑕Zn����]�@��@g 
����zjqO0��r�Z����Ҏһ\hT�4�����})8=P�@�1#�MCڒV8��`�n bP�{�����Bοq�-�wɪj��Utf��(���8Q~���Rk����8N ֜��
Z)?��_㗞�o|6%��x��}P�\�g�_�ged31��
�v"<]Mu&���Y����|�פּ����S��)���4<	�j��$U�2	��ݣB�_�Dx ��*�l(⪐iz��q�c�p�/�X�жLo
�T�!��>O�/,����aZ{��x���/�{��X��8�VJ�������r7�P�|FH6���>������W_x}����t�.�O�lv\�(kC�ҥ)[�n�m�
3WK��nCy�R����z��Z��_��oG��5�!#&?�r�B�g���U��T�d����U�%DK����2�<_��v��՞�	�}�d��Ċ%��H��F�CP�}�����~o�r�t���R�2�h="u�^�i���ǯ�Ĕ�A��"2��I;[ ��ґQ��|b#>���{C���٬Q��X�AK�'��x=��YG/�Ҳ��0�fJ �/7��}��zU�;���r�
ʉ`�:�R����ےh�Q{5�+�����gs�&����y���PW�G>����R�$��|�<�}
fJc���˽ 8�b�K�g��ԁ��j�V;{�Z��0���|ú(H�����  ��Y��M���5�� ����}�%Pt��(��.Ez���vy,��~�����o�G��vO�NW�3�U���>m+����
��ƶ	Bz���d����s��i���C%㷣����sR�,�2���zv����E���l�@DN8�S�*�
)�OY��D�������r�pB�?ʍ�[x��[���
P%��ܸ92?�R�*0���{ePǑ ¸D�f��G��z�db�y�k�}%F�*�]�T�T�԰�`���ζ� ?���l�� Du6� ���J��J_����W�.�"`�c�VV`��EР�+�	���^d����?�ɽn�ﭰ�K7yd��{�}%�3چv�������݅����J��~�n1xs�=����[!EE��՛���ϛ��/?�,@^�X�}�ܙ�B��.MJ�o���9�I3`9pć�D95�,�+bވ%s��1����m'd��5�|t�&[9�[����e�|V���C��Z�m�~_�e���o��5�|���H�11�X�+����C\��-����.���ع'F��E���!G�'�1��J��� �n,�\�b��.H��5����e3��oeIߵ �(��՚n���7i�W�O�<0_�ܲ�)���P��UXN�#�I��������H�#U�9�����ў`���5bw4 6L=Q/�E̺�;������a�*����8�ڕv��9�`j��:|l��A���s��z�a�(�zi;������pД斱�aF��b��v�T��������W�@��a&��g�o�����Q�X3Pdv+Yu��^+²�Xܩ�HY��u	��%l6�8i)R�"����5����W$�+���9�[�~��}	NnE6lWL��T���=$�`�CE;��پvo��c�����AG���I����g� �m
��i���3O�&k5��kKӽ��"isr�#
����O�V�bZƻ�ݵĭ�T�cD��?iy��P�s��a�9��7���M��ۀ{��[�\#b��tnk� %� "�3(�主Ob��dn�|Wq�������9Y1`T|��[)m�eޛH������:aY�w'���jFMя�z�1^�?ݍW��NyP�a��MlM���U?N����+�s?̍��s�����gYP�"�I�8ف��9�UM0[D0��� .�)��L���xR�;���eF>}xX��A�%
��R����֍�*��ڇFN��`p�x6e"�s 6�g�6���q���3�)�'R1i8U�C_9�w��O_WەEE��ȍ�Ꮜ'M�����+B��N]�D�8�
�����v�,�3{y��7_��
�(�7o�+%�t#�Jm��u_+��{�2%B����h��OR_�02�\j�-�H��=^��Ү7m��p����8���"��U�f�NX"��������S+�l�����P�"�\��4d�G���
����ބ`�jjcA2�+��4��]��I>��$�Q2J��ȹ"o�f�*�����9iA�9J���8�t	Z�K��X �P%̄���[?�GV�l��8�\�e5���P�Q't,>\*o��e�\��"~5���:Y�z#,�n�D0֓���t�tB)��_'J�T�~��̐1Pۨ�ѻ��I�W,�}D]H����9�Ru�QX��y�t�ho���(BV�8�;���[��W����
Ȁ�br�)�IЙ�ّ�@Q�A��Om)w�>��
}����F�|w��S6c��!�!��r���h>%^{�H\�i��ᝑh���3�߸~_g�HGV��;�_S�X��5�|�'��ss���p���0����R��7V��?;"������K!(�R���K�+��Ѕ��fq�/�()lp�%��w@�H����f�4q�t�E��( �)s)Q_#X�%;Ԭg e͑ү�c�vdl�r�z<��Ų�C3�;�w\R��o�5�u7����z�=��SY��v��t��E,W܈¨����D�U(���Xd9����ܒA���1����d ��R���POF��� ��}��0na��eJ���֪���%s�r䊷b�HD.&�/�K�!�����~E�E���Q[ �������qK���D�ak~?�ق@ �Ab45?Ō�b��i�����HV�d���:W1{�]�Fj|���_�ʳ�B:0�+�@���M!K%�b;jm�HtP�+uN�?�f�b�T:���sZ8�]�{5�����>Ԓ�m�@�wp��TI��Q'��Fȋf�]�1���"k���F�]Q�,��EC#k��-t�ծ�z�v7Lh�C$z���a����c��x�)�v;)0�x��&���o�JmI�*ʥT�sHx+���u9�X�-�rV��o�%���C9�#�"}�Q� ����H��2bSi�ː�1(pL����L�}P94eb'4/�c5N��,�c��Ê������y��:P�c$;2m�5ՙ4�u��!����k>�K�����=�0?K�e�ÈJm�|�@���4������g�Y~����4��톩4N�^��fጶŧ��e�7��p>X��E�{a������-x$�陜���6�K#)?׳w& 'LS�t���)�����Zv�e�T��Q:7��Y��YO:��d1`$�`W�K�(�0{� 2��h��9�%��u��yM�.Cy=��΍���)��OE^��M%�����>6]�W��$ �G�aE[8|?F}�cl�vM\cT�e���j�<�":X9���"h��>_$!d*)�جoV�β�1)��^VC|P���L�����mQ��I��E,� �}��HBpz̰#Y��3�6�UEˁ�����gˀ݆��$�\R�=
�Ojs%��/9��4� �(��"���&gkO�ںw�|�f���9�L���7�r��?ɺ�q��$���:��#��C���2^���c�-4b�vBA���T�g���8�?$ۅ˺�y"3��9�cL����ӿ��7��&�p�n6y��8&��7gWg�2��^~�FW"��B��q�з5�Ԧ�-K(U1=��/����ۡ�?�7a�5�qc��A�cvn�PK"�?�^F��a���CJW�ȧ���f���?ϟ\�W	S���o@�n9���׃`���I#H��>��%�a���-8wڽ^E���ޯC(q�|u�#��JrQ�^X��A���[Ԅ��4b3�Br�J�L��M�O~�g9N򺟠B���^�� ߩ_�q�L��!Qo�U�a̱q�?��[ǲ�~"�}LqWo���?R������KW�l�\-l&��7��
��~��X����j��,��%w2 {��Z?����\g}9�vj�H�A�3`ٛ�fz�$]��������^c�Ztb�)�_�W�g�v9���c����=1_.�g���* �>�gj��#�G�Pmw���ר���k0$U�+��A���7P�d��v1*�.jP85��i�#�Y]�V���(MW~6���h�+L��T�A���9^�[�(���=b�<�� �l���blj�b�
R�I��f�:KMջ3E^��'����¹�j�\��x:,��A6�D15�4Q�sy3�n�h�jhM�q�F?Sڑ&lۄTFU�������p6��;�xx%�� ���`[�O
 !Ɇ�>Y�<�EgF����b�8>$�e{v��.[�qp�Gg	��I�� �M�����h>}��#�.������\?�ѣ�.��aW�
][�+�i`��y_�����qne�h�-�f�����!�U��'��Q៴�'�#���L�VN;�4G��sIN9�l��6҈���w�H�J�/ ���11B�V����<�@��PIxڏ{�xFA�E�mj���doPL!4�p�L�Ҫ S'Sx	0;6�J�T࡮��+��X�U�)&�p�9e�+�|-D�F@��)���g~Zzz�r��"+��s12&wJ�y[Y��.�ԨG�Ʈ-G�#u�N��Y�ճ����Jya���x�:�p��KF��|��6|�	�wjVD"����۶+�Z��j��d��������l��6��m�"W��u`t�c�:�M%����d��ө�����.�fv���P&�������I�^5E�ɂV�x�����Pg�LQ��e���D�V��,����Z�|�f�Jq���#�ƽm��q��XIB��|䄄��%)VǦr��Ģ|̻	�� �wx0E���,`� �N��v�Da�p�Ϻ��VsxxY��k�@3laa��5N�S_W3��=e �U,�ZQ�	�7�41�2X����v��C,{k�e+"ph<�9�C!]~b:�4ŏ�S��V��AR��Epb l��6�%;Elc]���S>�Q�'YI�[~��8a�� ��ƅ��D�����������s�-X�d�ZTMl+��KV�A}zh��%�lwA�K����~�  ����lq��*o��Q���{ӂ�V������Չ�_.�QT�!w̵����jm�3�sBqw!�F���
�k� ���Y�MWQ�=t�.)�s�
�N������׃&���>�8��&z�����(ͩ�8���W$P�Z�1��CVݤ\�6�ƶLPۭ�w�K�2U~�"f�~G�Ch�ulJ�ڞ3��)����D*�?I�������+���&��9�����BO"����MT�槽�,���*�����U��~�<([�����T��5F��Ua��vn��}>�z �s�@���d��>oٵ�d(�Y[��C�ft����W��$��-
����#� ܅�ws���sD��!�P��P��b�K�-_��PN��H`$�u�Ձ�D%�b��X2��PV,�@A���R���]h�bQ(�w=���8������!�B(��{uĳ�^� ���&�T�8��� ��"ن/�N(;��h������xψ"�г�`@
yӉ�ʝ޷��Q��y,'�;���H%n��lHF#t^:�y�\��]�º��`[;����sARE�pf/C*IS�Q[BϏ�ȃ���,� �=����F�1�GNTb2*W��Ȇ�������C��p�ڰ@Mr��M�0�'�� �`��4������g�f�_�����UA) U��N{]�O�6��t�)��.(�[e�	��	qM���9�9�7�JT�<��ӣO`��o\S�i�3RAS�K�� H�u,�p�;��0�;�(]��`�0T��r�ZO&no>�r��-YY�+[���hM	ݿ�-�aH��P�JB���&�DNtԐ�2�%q�ts3���i�4JgK��0�Rb*e�/��?��f'�.�q�چ�z���F��G�}X�y�5݄gX�=�!�-��%�u}ں&�J���c��#�89�c���E� �<�����HG���S�[��=����4�!����G<CrB6��
Q�^I΀29^��S�1��!h�\�`��^h4ϔ{�O&�٭�n���-E���A��`Q�e��}XV�:�pNU��`�9t(f�n��1�ZF�,p�)pc��=U;������-��Hv���/���]0y�������Z8�1P���fY��XI�stz��Y/����t �T��i�re�m��S������׬qw�	���k|��	�����H��E�4+[��ɥ$� AC��m��u�t�+��^fI� ^#x�5[�w��_�U�v��%v����>lm��d� �k��m� �����[eA���iP7�b[nU�ԹPh#D��@R���̃d����4����侐�ֽcH6-������Gۆ�o���Fi�q�J�\{«z�v�y�{S?^$��{אַS�R ;���h����� ���ؿ�R�ugV�)`6_�Tۅ!�I:����K�^��u��S�U����HG����_%������A˒Ύ�sw(A#�Vᘋ=4|suAq�i�2�u���@M�V�V+�y����Y�ʝ�������)R��u]澺-Dxw�@���Ϊ=�~�r�P�a#�>���p(�T.�cV��*i��Dik���l�S ����|stP���#�>Sb��zU�9��*�� 
�>
�\n���3�-�s*�������L: ���"!��S�CQ�cN[S)��M09cު��b_R�q�tJ�Z�z��@F17�o�؞8UR��RR�:-���^��,�n���\�;p2}�5H����{ �a�k��g�ݼM�ZPg��d�a�A9P9�'&LE��K)n�a<�e�%1:�ձ<�~�~m9[��m'ȸ�gW;�l2��ǖ�vk�04�F�9��v���`S�l�L_U�ַgW����f,��z��d��z#�V`�K�2�-O�7���w���&�4�ѷT�V��&>e}fM��hV߻�$@��e�)x��� ���k�`�X��I�NS��W�'����I|�.A��r�v��wa/��B�������\��5K�
�K� ����q�[ְyyV��^ϯI��Q�뱶˂�k���u)w�(�U"��[��<X��e�鑰&'��7묰��դ�x\�6�o�(��?��!�}C�	#�dȄ�'��9�%�
=�粰j�������QW�W"�w�;�]�jh9*D������*�̬�~�wi$)���,�@w�G��|�lP�jx{v����tC��L��q��ʵ��洞�%~6����r�UF���hZ6BoX�U[�Y��uݹZ��<JR�maB�!��oj|vCA[�x��[����BT�˳��HRkrT�Ո��v���ܠ��v4]qkhQ��>�I�˽G-I���/�֢�qϚeg5�Ofh�«;��,�#ƬI�^Lh�� �[��IO�À����*b`:c1��?���:_�j����~�:�8jqS�:���mz����S�c7��7
<5KnU��VFg�`�V��!A����'�\+P7��i�s� ���V���?�	 Qc�����e�X��*ŲQ^�<�T+�����>�,���a@���]z� &��y�U��ڋV�ڛd�>&�/DSK
�8�H������r|c�C}��q�AUuv�[�*N@�3Xþ����3�s�ۧzr������J�F:���K�@�"�J���_r~󓻉C�����u��ӺrK��<7�yR�����l%����6�$����;t�#����'�1�d�m�~�d��kExjr_9���!QL �oIĕ�z
n� v���o$b�1�RK%H�]�R,��te��y��ħ��k/Z����
5��/�n�z�Z�t�A����yZPd��W������:�]|�!H~"!���tQ�xEh���$�1m9M�:���.��A���+!�1Ӽ�+|�[�*�	���Or�?��~`P\��l�Q��f��b/<'o[y�1�[Z����6 U�?3�����%i�r���f����\Eȱ"���US�4բT���xN,��ٖMA3k���6�c�ߛEh�P���	_G�mY���<G5�,��v�k�'5)�3{����<�����"�{��#Ƃ��6q������'�!`�㖯^�˕S�c$��*�6/`��������N̿Pz)���Q����Ce��l���@^�KMF����5�z�y�ѱ�L��p����t$��QL��)����/0��Iu���]g�5G�uU��`�lX�QR�,;�1��<z	&����`+(ao�}�������R<BYWl&-Ʉ���(���q8��I�]T�hOsH��#?����C=�;�Y�B���pYO�H*��z��p?0"�8�/]|~�R�_%梮��m�io����+eL�SF����E�Z>���٦T����i�� �\�1,='!sN&�Ji��y}_�넒�78jJҩ�'c4W�.Y<	B���}� 'ጆ��fj����%�ZI�΋&.�V���D'���/��+7	.o)j��9�t(��`M"��G�;��W����f�ٖ}��T���)i�)څ]��N��ҕ�7%�L�p�5���g�{��0x�yd��Tc���(��T�s��!�������RynP�Qr"��\��,���2����ݜm�M�:"e&Bod�F��t��D�����y���P��ڏHO4M[�(9?��2Q�e_q)��(:�'������=���VȄq�<�MJ�@:-@����l���ƵN���B��xTLBH\uź�/pl�Q��A�L��|	9�;�Q˚����_́��r��m�ъp�����^�sxP�x�*�|!�)g_ǀ�&�\���[�G-T�)
���V$.���ʨHǳ�U�.U����I�o��sӁ#��x�^�1��2�xL%�\�m\�2�A��ס�B�r���:)|Ǌ�a���,�kc%�>ݡ�s)�%��������)� �B�>��<<�|x�/$c.
Q<0&�!hxjC��(X� (�V^�FA1Q ?����:5 �=��w��q���x������:Kۯx3]g?QF'%�G��C�u�l�[6s���fђ��L=K�-�8��pO�W�eZi6ˍ��=�v|��rY�k�NI2m�;D�h�K��~��L����uG�C��Im�B�x"�R��0��Ki�  EXIF�   Exif  II*                V       ^   (              i�    f       H      H        �    0210�      �    0100�    ��  �    �  �    M      
```

File: uploads\712706c3f2297a2c.webp:
```
RIFF�$  WEBPVP8X
      � g VP8 $  �W�*�h>u6�H$�*#�0�9@�inΪc�>\��G��L�oʦ�����{֛L����Z�Zy�H, �gӟ�Y<�#'$	�8;����I-�~ݿ���~��8�,�)�Q�k�Nn秭��j�����e�H����>r��G	����w�=�:Sؼ��}#�-����k�<�N^;�z��pT�d4-y�2�^s���C�-�"�Q���n�Q�˱��:���P�s���ɟK��?d���.�m�w:N��7`S�D?:�n"�:"�`q�-�XB/2���U8�p�Y�_es��_���m�j7��(\W-)*�aj����2�s���7��'�h�S�������6cF�6(�=���y� ��s�����|;�p�r�^O[Ψm�N�jO���F�G5���B��7�����r��AU%�門ehcf$ԟ���T���2˥�Y8t�µ�<��Y��y���e\7-r2$;`����c�`3���QF6�gE�6� �/J���7V�d��$�jG�{�Pӟd:j�¯a�O�,����r�}&��%����.X��0��J@Q�!n�&���R(0QZ�U���K��34����sS��@��!x-w�oR���c�C<�Ѩt�u�Ϙ�W.Z�����L����h�Z����H-g��,��X��̭�|��E�kÄ��*��b�fG�T|�uE���\��.1r�0׸��(98h��b��DT�� �� ��a�O�N����tp�Z�1dȼ���,�����%W��(����v����"�����&9o�d���n:�0�ۘ���}HJ#��5��:?V?lC���t��$AK��Q�(ĩ_������5��i�8%=����)�G�mL3��m�:������!�C�b�3�N���#1f��.CZ�!0�?1g7�hh�/6~Rǖ�<J��_ D��J0���KJҖ�ŕ�� QR`���ط>�+.|� )�s��'h@@t�5��bV˚�u�Wփo�?��A���e`F�����?=��Ι)="��w�"F>�Rh�O�G��e�;/}���q�z�w�R�����3�<]Z "�娖�Y/㪠{$� D�>�\��1,�eL|���h�˻�n�&��Sjw��; �\����y/3�F�sz��z���X�Ӭ$���B�}?��t�P�g��Nu`B�i냬[
A�n_GokC��x�aɍP��l��3��?T�RJ��}�����Wǻ��N?WV!!�돲�;X�I�wh�<\��m@�����˫PW��+KƏɆO�'*��ʛ/F�򆗢�h{~�c���i|��/��S
���I9�pv��b�|B���\ν
�/��,_U3uN`(��~����l}w3�8E�ڗ�ab��ƕ��08�O÷��f�0݉���i,��4{"����QyB:ɟwS垞���H	�h���:�wj�-�V��=��{/ΑV p�j �Ι:P�|�Ubj��Zs��6�V�Ǻ��v1ϛRU��z@%4�du�	�8����V��.�}q# �Δ��OWP8��(�Š����$�@ÂHL=����s��r̓�N%��`+0�������hDҾgNS�+n�v{�u��QvLZ=�V~m0q���Q�Z}όK���.d�Z�j���-�;j���d��}��D�_2�<$~�f�8k����O2$�q9�޹�����N��Ȍ�p�o�P�  ��*��`�L���p��*a� #D����Pams�I�rH�9-�t���)&�l	Ncy	��Kp�F��=��pOz^���Cy�D/���W�@�L��kN�<�c�E��Vle3?#OHV�_@�/�� ��^�SǙ���G�K��Ꭓf�soE�7�Lt�'�|=K1rq�؁i,A����B���.vl��4���D]��*�n��*)O2N���Ҡ�6�ƒ�ӥ2��w�YW�&T��lRЀ�.*��wD�RM��յ���&��H�{�I|�Oq9���љ�ӈ��o��O����N��W��Y�wYq�VQy��-<3N�Y��g6"?�Q'p\��j㾁���)�~1�ꪾ���/Q�2���*0jV�.��ȶbͻ�=,�-w9^ǈ��$�������S�	J�����ԝ��͕������`�/�P��#s+³,7���m71������z��=����O��d:���sWq�p���H�i�n�f�!:���8��d2ծ��(0�9iˉ���<���3�i4ɿ�I(R&$��r�$�����U0n��p�S�D�j�3���ڠ�=pu��<���q3i&ck�dû��qZ��D��Pq,�L���Ŗ$��g�=��v��#�WP�+�x�
�u���w6�?ޗ��.�4�����eKԛ��è@�����<`���{��l>��t��4����wOQ�T{�9�=���Q��<�R4 �(��И\�O?��,G������Sl�_���,��9m�j�{c�4H��,a�Juu��[3L������V1=��0�I_��L�g�ǅd���u��Q8��k������}�=~r7�O�� /��FϷ�r�z84#S���$�P�����ו
��ӡ��I`�K����pT�ﶤ#߽;�y�x��j���+ �4k�V�y��9%ak`	'�L�n��0���ˬ�@q[��/4�m��h��fP9d~�T�<`t�.DW;���^�� ��6$��JC�#�0�;��  ���p��;g�3c�(�_0m��I:tǱ�x�ۨ�Fg�m������ߑr@&���R�p3�y�%��Mri�H���/88�̐*�<�����>M�w��MI�	xL�>������М�:��M�	�5�� ~2.Y�6^p1@T�, $���U�dxq1�չ�5(����;S�|�Ð����tL�^m4��T �V}���0�z@��o��ɿ�'�z�q��!��#���-/�!i���r,�H� 	��Q*X�V��'!�ʥ��EH�~���'	T�ſFL��3��$}ց���T�pz��N�D�抽��:��(V��ѻ���1/AW���H�� 5�b�l�Ը�#[���]��*P�+)�y|�	�����L�#��|7(@ �A��\L0@@��1�ar=8���)���t�(]`֑�qy��*��������t!���1�8�A�O���� ����	�&Zp�.�/�Rz<L"?��6�%A�\�u�6���1Bu���6����\��sRƅR�[s�S��On%F�B3mr�����)3.v��4"��!��g��J���ө����-$�&�/Z�ߖK�ܲ�� ��n�u�үB0���XY�p n���T[iZ3!��a�Ğ�X�qg&�o�T�P�s:5��0Y�)���sZ�HdR���� W�a ]��y�|�/�w4�e&m9���-ݨ�k�g���D��������p��O��!RݸG]��Ur|F�O[UMX��D�c��ٝ�eRt*���Ħi�"-�`�˵
�W`4�-��}�h�w/��jR�`|�@S�o���@I�/zF8��'�h�ۛ$�)
`�F��:e0�j.KK����si~IK��tl``Gi|ehZ��T��8R�P�{�)�j�T��v�E.�R�2!'�!�ڦ��2��p�>}Q�ؠ#@��[��M{�G�q
Y/�}ES�*n<(��
�?�1TcW�0��F�Ja.n=�K�c,�=����+��������>�I/��m�"�o<vT<T�f�cҾ���S�:��͸�v B�Mϣ~^���W��Y�Wڏar�$��TG?0��u���b̓��e�:,2�����-T��}!�B7�ȕcD��N��� �ƥM����/��� �Q�8 �5�+#�(�]�Q��W1��0<�j.��LNam��&'/
繱/�?�����v]�R���)�C����UuȻ��&���lM,'� �����yDV��@Dրt�����@]�;lAz�]X��}�g�s���MǢ��ű`-!�&{��	�c��CeA������n���5G�/q1�����V ���oY���-��Pߤ-��.Ԥ�.�|�֝����S��s�s%�|���+p���B�!C��[�V�4��h�'��b{\KD+�	y#6�m��b��|*��'y��g�&y��kUP���ЛY����k�>�
�����گ�N۶\FG7Mעo��2�A����}�2v��ny�<�.4������S�j�g0ޫ�(��c{�����?kS[��̽c0Ȳ����NfDn��K}1�w���g|����0X�NR� R�Rna!�� @���~6 "LS����ǀe-���p�����R���6@Ȭ8M{��Rn;y���F��N�qOy�p�R�H78�S�	䧍���q_��6���q���0�~��o�[��~��l��F�hv��Md�ܴ8X�vg���6������)a�R;��dҍ���������N��sGX��#uK7˖I.��<>��,�O�L|U�FU����+��q�@�&��Rɔ�L2S���V��9�08ba�B�8ٳ������������^�z|/�JEl�J����Ζu<q�/1�q;R�Q��j"���}��gqW�s+�	�	?��i�Tgs�&20 "6 ] p ���XH8�E��E�{���������u�gG~����!�`ϛj�3��Z4n���#ܱ3�O����t�JI	�ꮥ�����rD�Fߌ��Q�d�� ��K��&J�����m��A�|Ig��S铉���\��ʑ�j��F	3�Kfh2���r����;+U#�/ɨ$���v��˞��G��dR�,2ß�x�κ�B������c�,$����l@A�ܷ���;Qa]��8�O����jjh;p�a���`���?X?3�d�Qɦ�~<2��<b6Ӯ&�2W�21���}���Ӣ%�tQ�f�.s_�'�e|��������#��	.Z*{��S���w�cw'An"O�w0�Q�g�v�?�ő%N	8yLiH�팜ppǦp���+��t8�ç->��1s��$����mcy���`�jԛ֬��/�ޭ݅/����Y�
*�=���,p�����yG��� jŬ'.�@W������?�'���AG?+5��[x�˴I�w���Юp�\7B�IL�Od^R�J0�֚�[1o�m&����o^>�C��xr*j�|�u�Z���7A��wr!��(�$ZMC-��1�Jjg�t��͗ҽ���(~�[�T��j6BÌOuEyu���{�j�w���0(�_ӪƧ^5�u��ޜe��`�V�	ӎ"S��}FQqz�|ÛgQ��bp֌f���շ����O�]2m{ ��Ȯ_�>�E<����[U�j�o���������iS�PN8CG����
!�����ؽ7/0H�%�)�&��+�I x�>�L����Z��Rd\h2��7��2��:9~B����Q7��{}�f���1��'DE� ۍ���=��������Km'�ޤ����]�s+- Gl��o�BU��I�'���J�W�U�K&%��W�> ��BOj	�J��zX ]�<j�֫D��w&X����t R�Wl�qٖ��M�2e�wxso���J���n��K(E�!�?��P�HO��?�Sl�������T(��e��������6��개�������m2��o#�F�b���Jߤ�_�fN� ���t�{�1E*UN5���G_�v(ZX����=� 5�g���JVZ��t}�t��A�6ֽ��J�����=�I�����a��z�v���!:�����L=q���v[YWrW�k�(�?\x�]�>� ��6��(R�ᖑ�=ԭ
�}���O�G/�#~��vG�E��]��x��S��ϑԉ�Q�=�A�VGz�_��h�	��f��=y��m=��l(�Z���Ԩ� w�}�wjݶB��H�XfH3w��ʃ7��[◑�nҖ���i�N���8�kl ��,!�o�z����A�����0���n��b��_j��yQ*W���9�th^�ҠL(xSf��V�"e��"_ -��B����#R_6GRĳ�s��\5��.NWX��ö��N-X2���Ҝ鲴?�/")x+����F�??$9����,/_�e���yO��;t�>�l��I���I�R�N�~��)�j -�L��p�<�q�A�4r.����9�OTĹ*��(�cife���TQ9#
:���F�Pu:���v����لC줆$p��-�2�n�՟��%;ڐێ%�9�i�k�̱"8$��oD_��K�$�Ш$�eJ�jΗ_��{�),\��?��9��LlA�|Eq��\G�bF�:�?����~]p>�8�`�pZ^��m�B(UU��M�u��}�p��m�^�m�V_�p���FѠ���
x��5A`~v������'"HA� E Ǌ�hR�a<Nt5!��H�a�j��\}�]�n���x��xH'wLE�݃����v�q2�-�6��0Tx�T6���Y7�o���A��Y��nQ?V�܋;�Wգ�;���}��e���;c�ۋ�'U l��V��¬/K^�[̻��bT�]f0W�k�yQ�Sֻ7��X%�ܐF@F0%�7�L�RU=\�?�u��*KEH�	H��a4�za� |�Uid��}s�T����������U���K�9zw1�Π�p�j�I�Nm7�l)zd��`i��Ʋ�/!7ߣDť�]��n�������B�C1�<��C�IJ +�V㖥C�ɒĈV������_�NVB�_)7��̴���wA!� :�r��Jw����$0Dʧ���rm����DJ�G,/�v+C�E�lw�c�����n�&�7tE�>�s&߶h���f9��U��5	UZ����oɭǀ�R�P�v��&�D�bu)%\Y�}�w�AD����D;aLs�Y����Z�(��:z�Jxdc:̀D�M~=�������A�n�
 "�#������
E��F��Q�Ȉ�hӄ�J�օ�3�3e��2�0X���D7��$K���d����P��U�-�SfP�Y�RH��!Kٯ`1���-c��j������¤����AD6�2G"@�O�(!�s�̀�H�'����� ux�g�S�W���F�V�N��^�z&OIʎYH���l�x�	��u��0�>�L ;H��|��mC��8a�8p�⫼Q��,��3����	��ۼ���R���\{� VH�ϔ�9�"g5��%�-�&t���I�M��)��B�+�����h�{)c�{/�&<>%KY�څ!��̤J�C�)����n�)��b�t���X�����\��(G{=���dR�R��~ӓF��J�J��X�N!��b�0�22�>��+)����ϸJ�6s~�T:	B�,0���,�L��j�.zΛ`k�wG��?\B��rQ7#�4����.��Ɓ���l�4d�"ϿSCv(�t���!&J���s�gcd�[����H�~��I�� E�~_�e;�S>^�(�オ$�[�D�����喔�^=ti��+\9X2��~�o;Yf�1Qܝj��/��_�زQ����W��(�/숬��(k6Z��X���I'�`�c��KZZ<')w�#�u���!zct��1�,d�<-�݋����� �����z��?~���F��-��}�ῷf-a���׮T��/�#�MRc̨�L�~��Ԓ I26�;*�*�*V��	�N�=�س��Y!�ȳ/�Ӝ�j˿A�Õ;Ve�$���Ij�#5nE޵��!5���̽�GyX���KY3��n�����a�[�"s��z�0��D%� ��_�G��Vv�E��*L�Q��J�>��� ]p��v�5�����v�h�)F퍀β���Y71��y�u���	�I
��C���d7�L��lCM�a���gS�-�(�"�����U+���4����>�9�:��|����b}zS�8C)��������X��PU���Z)���}��M�c̼��SZ���r4B�r�%!e7�>�n��̭_�Cå��s9�n�
�G�Z��#�%l��Pg�B��m�v�t	���P�G4��J6r8{a%�84[��L�Бγ̓�D~IDA�ps�7� 3�Z|��
d���<�YX�UR�p����l����̫�a=�-�͝����~� ֎7���rIltOk��x�|@��$f�d��L�G/�iR7I��!e�<l�X��oo�ެ�����8Qg�5������<������"w�'�懠u�: -Z��Fݒ�;|?��5b�%L5�5��
�*�%�$���~�p@�"{u8~\�p}8���Bt�g|J�� �4��o[�\c���hCDA]�����DlS�߷lZ�h������+��.�7�w4Ȫ�$0�%�f�^��6��3��Z�^�d�]������-���O��E���pߍ>��`mW�7'y���-����u��I8%3�ݢ�a�R~k�S��=�N�z�;̓�^�C�]U���e2�W�8�8�$rP�P̙��/d�̀Ѭ���A�]h$e<zv�s�3dDi-	�
�!�4p�Q1-2��q��G�u�]���BX�6�r���Fs(�����s1���E;ۋ�	7��P�M�6CV�nf��\���f@b���2]^;���4��N��D���JѤ����>�##�u�2]�m�X����s��L��d����k��i �,䫣-ۖƚ�xl�	r��jHe_�����-F@��-�^X��L�s��oİ�p��7�&שb�H�I�|���GY�rX����rM=$���=��^���
�|	�4y��������غ��y�b&�ul�`�K�D�֣��h�����������P�z9��J*�h�'N�7c��>��3X(ۓ{ �A�|���g�����'23��~�>d*�A|�Y=b��b��I�����Ә�%��{b�̴Z�-OK[H��9�g.����"m��s&ǕV�*iE��K}rc�
�C�YNV��pT&
�wU!�a��E{F�t�A�/*��\�   EXIF~   Exif  MM *                  J       R(       �i       Z       H      H    �      ��      h    
```

File: uploads\6b4ce5d2967c86cd.webp:
```
RIFF�+  WEBPVP8X
      � L VP8 �*  0�*�M>u6�I���-"pZ���gn��tOXj!�C�e�0�܏�\��,�1�x/�}x8����"���U�ŏ���O%���޷��]�h\Yb�uY����%�$��W���E�G�7rkn��sus&��y+cx
��qI��MfF��nz�4�h����fu��Q<s��e�
eK���N�{'\/�h�}�|Jmg�3�+!Jr[�/�_dkN�N�(���FH��� �����8\D�"�ZڟTL�MP�Ȫ��=�U�,4�]���`[�����@����"��%��[Ƿ��Ӝ�WE�[A�W��ω{�RY?��eσ�L�@QhE��-��\޳�%G�w��+;)����2f(�Q���8r%X/�A'2?3oϦ� ���Α�q�;��|�쪥�ѡ�0��,��o�L���g8�>n�D�Ő(4���-�ڃ�^D�e ��y�@��Sݧ���$�4�f8��� ���|ȿ/H��߿��������?�P�	��{�(Ǽ�BNk��;�Ng�~����� :s�l�{�am����<iVF��X��N�ɧ�k��(�1}y�T,AX)I�z\�bl�2\��u�oE�T���&�7U	�/>I�������� T ��),�ˎ I>�A�-��t���T�1�v��ʞ���2\������or��Ã':���ܴid"�50�`<n.�sAj#rr.�l�}�J!t�<ҫȍGsY��wtK�+D�)���F�)�����v�����qKdH�zmS.^��L�H��J5�E�*��{ojoz4��G��/[!.����\l�Ѭr�P`���r-�R:�r�)5�X�mc��u�,�巉�g�	��f<�E�v�>؏��E���#��TVd�MVnL��">)y�I�Eb���Z�˭���e8�q�����ݱ�^m7�1���ZF�~�˷��r�-qQ�Fzz�t3�LɆ��K������]��������!��J��p��噥78ռ{V�S!�I2�����������Q�Y�qe���d�����Zƽ����xH�zR��t��Q_!{|c�ѧ�`Z�SgUx�u������Ǒ;����lIy����l�&
Є��Ì�D���~��ާ��Hdy���t��
oTh~�^@䬰ێ����m��"�g$�*>��DPt ]�fS����k?dPR2w1����z��@剩\d�L�b(S���A�'&%�~q
���ͻ�T����͟x�Ut���ₛ�Ko��X�b��Նb.���z������T�?'��@�z�:������\l�,!jMa���6/��˹��cd�����}(�{7�3�-V��20�~���Z7Ϙ0��WQTul/�_��!�#��O�k����nJZ�NЫ����hrˠ�⑕Zn����]�@��@g 
����zjqO0��r�Z����Ҏһ\hT�4�����})8=P�@�1#�MCڒV8��`�n bP�{�����Bοq�-�wɪj��Utf��(���8Q~���Rk����8N ֜��
Z)?��_㗞�o|6%��x��}P�\�g�_�ged31��
�v"<]Mu&���Y����|�פּ����S��)���4<	�j��$U�2	��ݣB�_�Dx ��*�l(⪐iz��q�c�p�/�X�жLo
�T�!��>O�/,����aZ{��x���/�{��X��8�VJ�������r7�P�|FH6���>������W_x}����t�.�O�lv\�(kC�ҥ)[�n�m�
3WK��nCy�R����z��Z��_��oG��5�!#&?�r�B�g���U��T�d����U�%DK����2�<_��v��՞�	�}�d��Ċ%��H��F�CP�}�����~o�r�t���R�2�h="u�^�i���ǯ�Ĕ�A��"2��I;[ ��ґQ��|b#>���{C���٬Q��X�AK�'��x=��YG/�Ҳ��0�fJ �/7��}��zU�;���r�
ʉ`�:�R����ےh�Q{5�+�����gs�&����y���PW�G>����R�$��|�<�}
fJc���˽ 8�b�K�g��ԁ��j�V;{�Z��0���|ú(H�����  ��Y��M���5�� ����}�%Pt��(��.Ez���vy,��~�����o�G��vO�NW�3�U���>m+����
��ƶ	Bz���d����s��i���C%㷣����sR�,�2���zv����E���l�@DN8�S�*�
)�OY��D�������r�pB�?ʍ�[x��[���
P%��ܸ92?�R�*0���{ePǑ ¸D�f��G��z�db�y�k�}%F�*�]�T�T�԰�`���ζ� ?���l�� Du6� ���J��J_����W�.�"`�c�VV`��EР�+�	���^d����?�ɽn�ﭰ�K7yd��{�}%�3چv�������݅����J��~�n1xs�=����[!EE��՛���ϛ��/?�,@^�X�}�ܙ�B��.MJ�o���9�I3`9pć�D95�,�+bވ%s��1����m'd��5�|t�&[9�[����e�|V���C��Z�m�~_�e���o��5�|���H�11�X�+����C\��-����.���ع'F��E���!G�'�1��J��� �n,�\�b��.H��5����e3��oeIߵ �(��՚n���7i�W�O�<0_�ܲ�)���P��UXN�#�I��������H�#U�9�����ў`���5bw4 6L=Q/�E̺�;������a�*����8�ڕv��9�`j��:|l��A���s��z�a�(�zi;������pД斱�aF��b��v�T��������W�@��a&��g�o�����Q�X3Pdv+Yu��^+²�Xܩ�HY��u	��%l6�8i)R�"����5����W$�+���9�[�~��}	NnE6lWL��T���=$�`�CE;��پvo��c�����AG���I����g� �m
��i���3O�&k5��kKӽ��"isr�#
����O�V�bZƻ�ݵĭ�T�cD��?iy��P�s��a�9��7���M��ۀ{��[�\#b��tnk� %� "�3(�主Ob��dn�|Wq�������9Y1`T|��[)m�eޛH������:aY�w'���jFMя�z�1^�?ݍW��NyP�a��MlM���U?N����+�s?̍��s�����gYP�"�I�8ف��9�UM0[D0��� .�)��L���xR�;���eF>}xX��A�%
��R����֍�*��ڇFN��`p�x6e"�s 6�g�6���q���3�)�'R1i8U�C_9�w��O_WەEE��ȍ�Ꮜ'M�����+B��N]�D�8�
�����v�,�3{y��7_��
�(�7o�+%�t#�Jm��u_+��{�2%B����h��OR_�02�\j�-�H��=^��Ү7m��p����8���"��U�f�NX"��������S+�l�����P�"�\��4d�G���
����ބ`�jjcA2�+��4��]��I>��$�Q2J��ȹ"o�f�*�����9iA�9J���8�t	Z�K��X �P%̄���[?�GV�l��8�\�e5���P�Q't,>\*o��e�\��"~5���:Y�z#,�n�D0֓���t�tB)��_'J�T�~��̐1Pۨ�ѻ��I�W,�}D]H����9�Ru�QX��y�t�ho���(BV�8�;���[��W����
Ȁ�br�)�IЙ�ّ�@Q�A��Om)w�>��
}����F�|w��S6c��!�!��r���h>%^{�H\�i��ᝑh���3�߸~_g�HGV��;�_S�X��5�|�'��ss���p���0����R��7V��?;"������K!(�R���K�+��Ѕ��fq�/�()lp�%��w@�H����f�4q�t�E��( �)s)Q_#X�%;Ԭg e͑ү�c�vdl�r�z<��Ų�C3�;�w\R��o�5�u7����z�=��SY��v��t��E,W܈¨����D�U(���Xd9����ܒA���1����d ��R���POF��� ��}��0na��eJ���֪���%s�r䊷b�HD.&�/�K�!�����~E�E���Q[ �������qK���D�ak~?�ق@ �Ab45?Ō�b��i�����HV�d���:W1{�]�Fj|���_�ʳ�B:0�+�@���M!K%�b;jm�HtP�+uN�?�f�b�T:���sZ8�]�{5�����>Ԓ�m�@�wp��TI��Q'��Fȋf�]�1���"k���F�]Q�,��EC#k��-t�ծ�z�v7Lh�C$z���a����c��x�)�v;)0�x��&���o�JmI�*ʥT�sHx+���u9�X�-�rV��o�%���C9�#�"}�Q� ����H��2bSi�ː�1(pL����L�}P94eb'4/�c5N��,�c��Ê������y��:P�c$;2m�5ՙ4�u��!����k>�K�����=�0?K�e�ÈJm�|�@���4������g�Y~����4��톩4N�^��fጶŧ��e�7��p>X��E�{a������-x$�陜���6�K#)?׳w& 'LS�t���)�����Zv�e�T��Q:7��Y��YO:��d1`$�`W�K�(�0{� 2��h��9�%��u��yM�.Cy=��΍���)��OE^��M%�����>6]�W��$ �G�aE[8|?F}�cl�vM\cT�e���j�<�":X9���"h��>_$!d*)�جoV�β�1)��^VC|P���L�����mQ��I��E,� �}��HBpz̰#Y��3�6�UEˁ�����gˀ݆��$�\R�=
�Ojs%��/9��4� �(��"���&gkO�ںw�|�f���9�L���7�r��?ɺ�q��$���:��#��C���2^���c�-4b�vBA���T�g���8�?$ۅ˺�y"3��9�cL����ӿ��7��&�p�n6y��8&��7gWg�2��^~�FW"��B��q�з5�Ԧ�-K(U1=��/����ۡ�?�7a�5�qc��A�cvn�PK"�?�^F��a���CJW�ȧ���f���?ϟ\�W	S���o@�n9���׃`���I#H��>��%�a���-8wڽ^E���ޯC(q�|u�#��JrQ�^X��A���[Ԅ��4b3�Br�J�L��M�O~�g9N򺟠B���^�� ߩ_�q�L��!Qo�U�a̱q�?��[ǲ�~"�}LqWo���?R������KW�l�\-l&��7��
��~��X����j��,��%w2 {��Z?����\g}9�vj�H�A�3`ٛ�fz�$]��������^c�Ztb�)�_�W�g�v9���c����=1_.�g���* �>�gj��#�G�Pmw���ר���k0$U�+��A���7P�d��v1*�.jP85��i�#�Y]�V���(MW~6���h�+L��T�A���9^�[�(���=b�<�� �l���blj�b�
R�I��f�:KMջ3E^��'����¹�j�\��x:,��A6�D15�4Q�sy3�n�h�jhM�q�F?Sڑ&lۄTFU�������p6��;�xx%�� ���`[�O
 !Ɇ�>Y�<�EgF����b�8>$�e{v��.[�qp�Gg	��I�� �M�����h>}��#�.������\?�ѣ�.��aW�
][�+�i`��y_�����qne�h�-�f�����!�U��'��Q៴�'�#���L�VN;�4G��sIN9�l��6҈���w�H�J�/ ���11B�V����<�@��PIxڏ{�xFA�E�mj���doPL!4�p�L�Ҫ S'Sx	0;6�J�T࡮��+��X�U�)&�p�9e�+�|-D�F@��)���g~Zzz�r��"+��s12&wJ�y[Y��.�ԨG�Ʈ-G�#u�N��Y�ճ����Jya���x�:�p��KF��|��6|�	�wjVD"����۶+�Z��j��d��������l��6��m�"W��u`t�c�:�M%����d��ө�����.�fv���P&�������I�^5E�ɂV�x�����Pg�LQ��e���D�V��,����Z�|�f�Jq���#�ƽm��q��XIB��|䄄��%)VǦr��Ģ|̻	�� �wx0E���,`� �N��v�Da�p�Ϻ��VsxxY��k�@3laa��5N�S_W3��=e �U,�ZQ�	�7�41�2X����v��C,{k�e+"ph<�9�C!]~b:�4ŏ�S��V��AR��Epb l��6�%;Elc]���S>�Q�'YI�[~��8a�� ��ƅ��D�����������s�-X�d�ZTMl+��KV�A}zh��%�lwA�K����~�  ����lq��*o��Q���{ӂ�V������Չ�_.�QT�!w̵����jm�3�sBqw!�F���
�k� ���Y�MWQ�=t�.)�s�
�N������׃&���>�8��&z�����(ͩ�8���W$P�Z�1��CVݤ\�6�ƶLPۭ�w�K�2U~�"f�~G�Ch�ulJ�ڞ3��)����D*�?I�������+���&��9�����BO"����MT�槽�,���*�����U��~�<([�����T��5F��Ua��vn��}>�z �s�@���d��>oٵ�d(�Y[��C�ft����W��$��-
����#� ܅�ws���sD��!�P��P��b�K�-_��PN��H`$�u�Ձ�D%�b��X2��PV,�@A���R���]h�bQ(�w=���8������!�B(��{uĳ�^� ���&�T�8��� ��"ن/�N(;��h������xψ"�г�`@
yӉ�ʝ޷��Q��y,'�;���H%n��lHF#t^:�y�\��]�º��`[;����sARE�pf/C*IS�Q[BϏ�ȃ���,� �=����F�1�GNTb2*W��Ȇ�������C��p�ڰ@Mr��M�0�'�� �`��4������g�f�_�����UA) U��N{]�O�6��t�)��.(�[e�	��	qM���9�9�7�JT�<��ӣO`��o\S�i�3RAS�K�� H�u,�p�;��0�;�(]��`�0T��r�ZO&no>�r��-YY�+[���hM	ݿ�-�aH��P�JB���&�DNtԐ�2�%q�ts3���i�4JgK��0�Rb*e�/��?��f'�.�q�چ�z���F��G�}X�y�5݄gX�=�!�-��%�u}ں&�J���c��#�89�c���E� �<�����HG���S�[��=����4�!����G<CrB6��
Q�^I΀29^��S�1��!h�\�`��^h4ϔ{�O&�٭�n���-E���A��`Q�e��}XV�:�pNU��`�9t(f�n��1�ZF�,p�)pc��=U;������-��Hv���/���]0y�������Z8�1P���fY��XI�stz��Y/����t �T��i�re�m��S������׬qw�	���k|��	�����H��E�4+[��ɥ$� AC��m��u�t�+��^fI� ^#x�5[�w��_�U�v��%v����>lm��d� �k��m� �����[eA���iP7�b[nU�ԹPh#D��@R���̃d����4����侐�ֽcH6-������Gۆ�o���Fi�q�J�\{«z�v�y�{S?^$��{אַS�R ;���h����� ���ؿ�R�ugV�)`6_�Tۅ!�I:����K�^��u��S�U����HG����_%������A˒Ύ�sw(A#�Vᘋ=4|suAq�i�2�u���@M�V�V+�y����Y�ʝ�������)R��u]澺-Dxw�@���Ϊ=�~�r�P�a#�>���p(�T.�cV��*i��Dik���l�S ����|stP���#�>Sb��zU�9��*�� 
�>
�\n���3�-�s*�������L: ���"!��S�CQ�cN[S)��M09cު��b_R�q�tJ�Z�z��@F17�o�؞8UR��RR�:-���^��,�n���\�;p2}�5H����{ �a�k��g�ݼM�ZPg��d�a�A9P9�'&LE��K)n�a<�e�%1:�ձ<�~�~m9[��m'ȸ�gW;�l2��ǖ�vk�04�F�9��v���`S�l�L_U�ַgW����f,��z��d��z#�V`�K�2�-O�7���w���&�4�ѷT�V��&>e}fM��hV߻�$@��e�)x��� ���k�`�X��I�NS��W�'����I|�.A��r�v��wa/��B�������\��5K�
�K� ����q�[ְyyV��^ϯI��Q�뱶˂�k���u)w�(�U"��[��<X��e�鑰&'��7묰��դ�x\�6�o�(��?��!�}C�	#�dȄ�'��9�%�
=�粰j�������QW�W"�w�;�]�jh9*D������*�̬�~�wi$)���,�@w�G��|�lP�jx{v����tC��L��q��ʵ��洞�%~6����r�UF���hZ6BoX�U[�Y��uݹZ��<JR�maB�!��oj|vCA[�x��[����BT�˳��HRkrT�Ո��v���ܠ��v4]qkhQ��>�I�˽G-I���/�֢�qϚeg5�Ofh�«;��,�#ƬI�^Lh�� �[��IO�À����*b`:c1��?���:_�j����~�:�8jqS�:���mz����S�c7��7
<5KnU��VFg�`�V��!A����'�\+P7��i�s� ���V���?�	 Qc�����e�X��*ŲQ^�<�T+�����>�,���a@���]z� &��y�U��ڋV�ڛd�>&�/DSK
�8�H������r|c�C}��q�AUuv�[�*N@�3Xþ����3�s�ۧzr������J�F:���K�@�"�J���_r~󓻉C�����u��ӺrK��<7�yR�����l%����6�$����;t�#����'�1�d�m�~�d��kExjr_9���!QL �oIĕ�z
n� v���o$b�1�RK%H�]�R,��te��y��ħ��k/Z����
5��/�n�z�Z�t�A����yZPd��W������:�]|�!H~"!���tQ�xEh���$�1m9M�:���.��A���+!�1Ӽ�+|�[�*�	���Or�?��~`P\��l�Q��f��b/<'o[y�1�[Z����6 U�?3�����%i�r���f����\Eȱ"���US�4բT���xN,��ٖMA3k���6�c�ߛEh�P���	_G�mY���<G5�,��v�k�'5)�3{����<�����"�{��#Ƃ��6q������'�!`�㖯^�˕S�c$��*�6/`��������N̿Pz)���Q����Ce��l���@^�KMF����5�z�y�ѱ�L��p����t$��QL��)����/0��Iu���]g�5G�uU��`�lX�QR�,;�1��<z	&����`+(ao�}�������R<BYWl&-Ʉ���(���q8��I�]T�hOsH��#?����C=�;�Y�B���pYO�H*��z��p?0"�8�/]|~�R�_%梮��m�io����+eL�SF����E�Z>���٦T����i�� �\�1,='!sN&�Ji��y}_�넒�78jJҩ�'c4W�.Y<	B���}� 'ጆ��fj����%�ZI�΋&.�V���D'���/��+7	.o)j��9�t(��`M"��G�;��W����f�ٖ}��T���)i�)څ]��N��ҕ�7%�L�p�5���g�{��0x�yd��Tc���(��T�s��!�������RynP�Qr"��\��,���2����ݜm�M�:"e&Bod�F��t��D�����y���P��ڏHO4M[�(9?��2Q�e_q)��(:�'������=���VȄq�<�MJ�@:-@����l���ƵN���B��xTLBH\uź�/pl�Q��A�L��|	9�;�Q˚����_́��r��m�ъp�����^�sxP�x�*�|!�)g_ǀ�&�\���[�G-T�)
���V$.���ʨHǳ�U�.U����I�o��sӁ#��x�^�1��2�xL%�\�m\�2�A��ס�B�r���:)|Ǌ�a���,�kc%�>ݡ�s)�%��������)� �B�>��<<�|x�/$c.
Q<0&�!hxjC��(X� (�V^�FA1Q ?����:5 �=��w��q���x������:Kۯx3]g?QF'%�G��C�u�l�[6s���fђ��L=K�-�8��pO�W�eZi6ˍ��=�v|��rY�k�NI2m�;D�h�K��~��L����uG�C��Im�B�x"�R��0��Ki�  EXIF�   Exif  II*                V       ^   (              i�    f       H      H        �    0210�      �    0100�    ��  �    �  �    M      
```

File: uploads\2e6279ef584b789d.jpg:
```
���� � 						
	






	


""jj**<..<t		
		
				

		
	




w�� ��" �� �            	                                0@          0@     !1AQa 0@Pq�"2����B`�Rb��p��r�#�����     !1AQaq�� ��0@����P�`���     ��N^��%��\ē�N�жګ�S]��YS?�{��YI�I%Eg"F�ёČRnm�\�|��5�f3����';����`<�4�'K�]=����ҒYIѷ������+����dq�"��J��.ns��t@�Y�ߞ�ޑD�������$������_Y's� �U�c9\�&y=ʽܼƱ#dl�*���\��;��N,��yFI#Ū���|�+4Ɨ��mt����:BI*Er���U��K"�r9{����c�{3�^|�� `��\�ߟS�,��P�<� �2��az�@���L^�I �ܝ#����$�܈�����cbkhT��W��"X�y�z���&p��y_?򼴄�^����Z����I3K�j5�+����U��F�B�>�̷/=��V�x��$��o�H�J�W�����r2aZ���U��9ܤ:r%�S���=Ζn�jw9Ȩ�k�����%��s��#���z�FߞQ_#����y��d� �4�͞�Cns��K<�L�DW;��3�9�Wr"5�me<�竺EkQ������tW>H+(��}�H,�F�c�����i�G9�9����N�E^�5������?��/H�NN�r�{��s����r��X�
,�F�a��[��{�"g"w5ӯK$�>Wr"��'1�bs����9W��o/w*�#[�+��+(2�O1�HAf�;n�����|���X�^��y�W���1#cQ�cjy.���r�9{����y\�+h��/0��1��7[^���9�I���$��,�K"�|�ֵ���IeqbC���U^�r�wrs�W��+h�8?-�JA����N���yΕ�|MH�͚Y�y�{�6���D�(�d��6d��{�{����^�F��"�X�i3?+ż���ov��Ń��w#ֳ�d���"i�Ddh��cc�8�5��s�����s�W������f���-��|:�Q����]�������l��/I4�D�G-��C(EގȉU�Wwwwr������i��/��laz�C��tw6'w"EGtN{�<ē3��G����Y#��jtvE�������s���?WJD�O��y'�����z>�[��<��w$�΂E|��939�<1=akZ�1���k��%�z�wwwwwr�#<Ϝ���3��_6��
��N�]��>n��2@��"���A;�<1�X�2�����^���wwwwwww3�:Iɞ:�l�ɼ��+k�{�v���yS���7�"����&s�p�ѱbd�v��+��i�sZ����������l~!�"r�����|�͙9���/s���XH�ܑCL��i��Yș;�Vt1�a����][_��U�����������nt�=uS�s	F�����C�������(�$*�%�y�{�Ȣt��"F��Q�V?����|��������l~0��r`������y�3�n��vڝU�1�Ȣ��?s�,���Z�}<s�iM�9�y�������t�$�^������l~9ϒba���y����H,�צnu����R�28�ޘ�r�2��9���*|���7��AqN����wwwww#c�t��5mKϼ��T����n�_�����87�]�"g5k�Y#"8HWU���+�Q��&�If}&8o�/���������l>R�{���#��E�JIeo�;�5�]V_�Kz>�{�X�tӒ��h��rf�I�m�A���Z"F+���]�:i^�������C��#��Z������&�������_���H��Y7��T ��+!�Ҵ�!b�dL$e2���H��Ǐ�RW9�DTEz�ws`�7K#�-N)�A���}�w��E��-��n�A��z� ��G!U�Άޜy���~!�i����1t^���]�H�c�Y���7�t�	U���ߐy��$�G�M��Qy�������5R�����j�J�o<��j���,vC��@����drt$M�O���wD<#��%�ws`«���=���g�Q�������^d|�J��,"�}v��
A-�5��Λc�����N�ή+�m.��
�n���${� y�EM/#cƫ���7���G�Q������\e~v�OR�m�Aue\�70S���s~o���6EV�X�aA2_s�w���V�V��\YK���ʨ%No#�>7�.���/��k������2&��^_�Ȍ���{�@����v/�Z��:���Vyf&A��`�ȒIU-E{����4��u����5���� ��G�}k���!�����4�Qd|u�9��mn�]��g���*���Lu����l���A�X목���^Xl�W���7����$��Wؽo�>/�q�ZX�dq�g��^S�s6&���7ie���wҋpL��ZMFu����5q2
ڰ`IL��<�˙��F�Y��y��ySH.��}�ҷ���׍�Xi��צ�+O>��eA�;�Gb|� ɨ������ڪ[j̒z>��i�+�  !��#��"SlK�D��l@��<��|µ�/��O�lm'���S�Sb��t�"	Fne����ϭ�%���Y�����2�|Mn�[�4Y�s>"w����&Y�J03͝�{ ��V@z��R���l��=۩s5�����2�F����k��d��{Mh%��m֟Ԫ<��8��:&���d6���7��.i��$�������8��o�c�����8{
l�-Y���i}�NJ�A�O�r6��C��SM����4ޮ�5��7�������ٖK���ٛ�pU�jK�(�tF�����̴�/M���4G��^�Eٜ�,��K-�he�q�_,�߰����ک�E]������i���}�ŵ������,(����3�v.l����i6E@���-���ʟF�� ���y�i�?f���C�I$	�����M���s���t��mۗ�`j��K0��w׶��G���#��u᪼�ýo�,:8���z�ð�����b�����V_Z�~�Q3afs��'��v��޳��W\�}��/Ev.���GK4�Wq�6�^3?��+�@%�g�x'�z����}��{6��x/R�*<�-/���|�yG��Sz����
O��.�>m��O��]cR.�u���hU��1����K;��|��'ЊG]�j�0>���=�A��ߥ\ek�x��9>Q�3:���~���)k���<��[=h���rU��_��M�eH�b�!��������� A:E�� �}�Ki9�� �}�ج�~w���39�~>�u渟5���<����l��BL{�|�.؆ψډ,�s7W�?R�q�1�F
�[gkh�uO���;2fx>E������>�^�tQK���r)eq�r���e�_W.��$��wC��e1�u֒|�ֻ_P�cG��� ���cof��S�oNْ��1��^��Rf�7�zׯk�+���ڪ���43���[�������M��zw�OщY��x���鉠���=�P�Ftc�  �6֖/���|��7����yW�z����>#�~��ׅ���̹G ��ݕ6�W��<G����g4~��|j�� yl.K+��)���]��q�(` �[Y�[6��|��D+�*��Os�\���y��ފʷ���̩��7���w��$+��<��k�:le��f��?]�CD��A���0D �ׅ�����t��� C�9���oĽ�ҭ�]�}�,�v�3\�����[�4�DOx� 9#iuhi$��U��q�8�m]�q�{W�`b�P#2����ٴ��_Dz-����=���r1�b�[Bk�>B FD��O#Sc���:��sI��>Щ�5�zz�lü��S�Ѻ��x��X[sqc�}O�P{^�̉�����="�dh��k❈ËNQ0��n�D8�AK������̛
@��y�sgi�����g����b�8��_���LU�K���yR���엤n�.�X�Oka>7�s����!�����Q]Q��^F~�����@Ǌ��*ΤS6zVQf�"FI	Zk�k:�)<[ν�q#`����=��7gg1#Zi$�: .��3N>���v��׏MU���� mn�YN�Z��q��}���#��o#U�j%�������|�����(����=Ca+�4�eg��y�+�38z w����V�I�:ͯ�%!P����2,w�æ�T�GI4��!v�v������E9YO�yg�k.dyCհ��^�0UՃg2��~��)��TV1��"*:�(���.��Q)�tI1E4��C�)�bR�/�}�'�CS��c�{m9<jj�5��v��18ʊ�����Z��!��h�1G,��$i�d������U�#������'��5��2��𾽷*Abp9����Ʋ�3=Mea���j�-\�"Y�,��2w1U��)��ls�D�;���s��Ԯ�,���l�t�x=S�L�!*�KJ�W�^�b�8h��u�!d�sa�U��s�#�[K+	S�_Ȯ�@(���f�=W��ǭn���S�'���ܡ�@$y�ѕ�����|���#��N`絰L��:9ղ!����1��s�b���<l��/+��A"! �ǷԴ�WI�U�{��je����O�hK�膒d2��,m���WF�XN8�]��NƲ>wsQ�� �RR��<��oE1C�>V��@ĭ��ڝn��`���$��E͍�/s\ؙύ��%��E��?�f}��F��z9�ѵ��:�ü��H=�A�͂V�W"�������%x�=��ֵ��X�5�z�E�X��2�߬=U�ֹb^No/1�|�|s����IR�F�� ���$�/]��t#^8�X"��mV2�%Y<�J.��1��iӑ��DNUs~@&?4������
4�c���:z�ɺ��oMs��`�dlc����6&IJG>u(������ �c�;���D��r���'������!�U�c[���YL�FE5�U�D%k�JAx�oI4��%<�O���=Ǯ�y�b�1����淕d����{^�O 1�M]H�]N��W�"4z���4�vq� A�P��t�V��o4�E"D�5��jr1�F���3��N�Q��ݳ�i�����q��>E�DdA�P����J�2�kB���dnU��ķ��K��"��5���h��µ>��;�vW�Ɓ�U��[��5US��@�|m����VQ��P�r״�'>i�.��Q,��1ֶ4Tkz4O�R��-�VW�@�R)��7O����wr�p�S��C�>��;�uXE]e�Si;D����쾦g5,�zCZ�mV7��o��V�O4��ݞ%8��M]^r�m���I��ܑB`>q���쬚馫�͌��䆇�|�s?sۙ#P�'��F�F64F����p�4giu��}D!T�Гq���N^���"h���ŏ�/�}�� ��::���w�}�臑;�ք�#F��Ɖml}� ��ccwr�w6*�*ZF���Mm����dQ�b˾����k�j�d\��(s�-��?�L�X�d|�b"1�kcdlc�I#���&fWϭ����_��h��r5�������:������IYǒ6�/Ǜ�T]9�s[-����r3�F1�2.�)"EZIq�1�	Y[L=��y�:Gr$Q�׹�6:"�_��3��H۪Jp�o�}0�K�&���29�dJ����Ʋ8�b3� e����9£�RVWRN^�Y�א��ǁ����G��~v��_B���e昛�a�OP�-�$�)�r5��DkR6G��K+#���u���M�������z~���sb�͋��e��=�u�o���9�>����ˋ)c����lle��j"1�����J���kkK+�
��9���^����*��a�>���j���..S��W��=su��.��y�$Y%�k2�U9����lq��?�ף{���ƺ�w�����Mv���%t�dc��</U-��������j]]x{Q`���\��H��W$q������VKm�~���4�@y�A��B��<�U#+cFJ8K�w�d㡓(�ͩ��#��z�Qd��XZ��b��̍�*1?9�/-l-��ͳ�J�,���Y��,���m�OlL�~H�{��ͺ�z�nw%y�޳wk.*�Z(�,��$����NTkY#j��B�<�kL*(&
J,�]q�]���y�c�G1�l)�����-�m��Ui.4[Ӄ���%|�Y�̌c��^�lqĞ-UUOES�����!�
l�n�����*fA6���#����w��5��{��˲"�v�d�S,n�z67$mF�����y�O8�}A�F���T$C��@�/�B+u�(� ��  �y�z^�苓`��k'�� �+��cX���ow:>��5[��.� [a_^|5����sy��h������Z0�0y�p�j1�S�����
:����|��cnk�lj��Z�j7��ƖԒ��E5EU]D���:Zዳ���笈��H��(������k���l��I	t�LIGXZ�"5�F�Z����� �j��	�m��ڗ*21����H�.�r���6>�HAXU�nd-�lms[Z��ЃU7Ic�:Ig�%}@����z݃ѐ��48�x��8 �'�B	��c^ѹ�9f�E�IL�s��Gv&
#��kf
jz$@��Xn6���{a�[n����X�%�D2h�r�y�Ne���cQ99"F��z��l���>?g�e��Z��_��#�X`a(�HkA:��:ck�@��Ϙ��0�l-]�o#y�����U]}p�E|]e&{?YL�燳����/�n�kb&������ֲbz9���	���s0�'.��8D�yU��ȑ$<UV�"�z����5n_/F�5��e4�z� C�Y���C<"F��b0BX��8�5���4�'��W�0܈���N���@��6�ҽ+^[k�yz*�`���/h��M=�-Xb�@��F�I	�:h'{Ȗ�B&"�����KY� b���wsZ��WF8���?E��8u�WReA*�4�����!� �0�Q�𪧌�t�JBҏSX��*so�xA���#{��Z���o4ZC�K���TUU���}���]ݤ�� ��#@��n��2�='`d�N\şrd"���m^G*�7����y��m� z�g���6*����z��A�tI@ \-\Ƶ�g#z�%��2r&r,-���p1���[�0��§&��6AW�3� J��K���e~X�
$Mgp�B8�W��d��rȤ�cRKS�.rH*s��tG5��5UQS�����_�������.`6� 4~��ۻ�Y B��Q�V��<̒��%C���Q%NY6KP�N�(�g/w|nؚ�:�o�vdk��R�����?��_Kb�+`���G�J:�,���*���,M�� �-tqF��1�����X�%��K_�Me�isX?������k5F�^�ZƆ�+s���5��G�ᜇ�q��Qdu��75��Ud06)S�Qc�"m���t�UK��a�2����5��C bǚ��j��<A�X�7LIS�qe�1�5��j�ו�������pP�c2r�*H�%֯Cba�ȃ� k�����A����hs�z-M`��_�U�g�lĔI�G�`aR�yZ����Z4,棔��3zM%���æ��B5]i��,.k��*�s�<�F�t����hmΰ�0�(ì��V,�?�\������آj��G[[:{��E�ӿ� ����7SA<��B�|f���&�a���>�ȳ�(��,�|H�wK*�rs��y���
C_[O��@��9��!�j���/�{�V
�*<���@屺�4�m��nl�-	4�K$�[��T^Yd�syy݀���`5���/W��Mp2�I��D��.���u���������ȋC8��:��Z��EIG���ϗ�F��8�1@mu[�@�0犕�GU�����-N��F�&[�^\��^�$��8,�ˋ?F3QdY���/g�܌� �q���.7��k[��>)�N��#��	UA�ߎ¯������ cw}a!�Yg�9o��W�w,����s�0y�#�\�!�u��F8�Ou5��A4p�(�p�������t�Y\���6�+"8�:Ĺd.�� �s���syﳡ�&2 GF� #å���Q����[z��H� +�Y[���R�������t�e�e��e3�`̝l�$�:V�_q%Ej��(���4j�����Tf���ƻ��+��aA��a�r��>��������]}g`a�魑�LFPH��;���6Tb1��D�0�l �Tv��!�����G�4,�� ��#����[{[3o,5:�ì�����	K��jr:EFs��-Ri-���c: ���6�����UE���B������*1C�FUA��� ��l�b�8C�;�2��O�tf�裁����Fs��xX1�0aU����	\5#�s�W�Y���s U��V�<灎��(��*�;c�����#�+ix,��4s[#�I��a^L�� �A ��]Gk��:hǬ`�����+Sh�h�CY+�|�,�|��bTS����K�)�.�.�Kf�/*5��j�����B�1�ńI+��5X��� �v��Ov���^mc���9�o�(���L�W�VZ�:5��k��v��Ɗ�j9]�S�	Y0�2�Q��(�k�Z��
����5�����.��M;��O)��h� �����}@q]Ȩ�5���YҰh�d�A����u�Xj�~j�%����X�4ǔ@�:.s'Y�8a �s�H_#�I�v�"��64H����"!r�����A��q`:֥[�����	-�`c�4wt�4t��>%��F̆[�n�-\�#���+����h�<Q@�8Z�(�Ѝ �8�do*�x%k��5��R�!WJi�2ts��.�ElL�5f�]L�7����	$��0Ɖ�Q �I�:n��ѵ�XmR�$b
y��%u�n6Y$��6k[�"d�D�R���2�OA�e�,\���xa>�=8�=�<x�W5�F,�Ĵ�^Z�E$HB4�s�&����rʭ-��zCޮ�kfp���Ì�$C^P�Џ5��������Y1Q�,Ѳ��Xǘ,Đi�wV���gs��==�p�֚|��h���q@<PB��1�Rcl�X��>c��@ys��<� �(�#	2i^��X�#S�s�h�`�+D�	����K$�\��^�.����Z�,x�1h�Jt�M���̍D������    �a�v �!��T��9ӗ�(%�ӗ0�����¥K;B�"��f�s1�[tg@�vB!�R�UDr�]�N�yDF^�-U;�Ll)C%Ԑ@��Ysr�P��/A$maq�rI%Ir��E9y�v2IW~�H���Zj�W%ԩr���ss��d,��1�t��1�RPԹr�"^��������x�UDR�J��)*KW5BIK�b�"�v2���J��m������I$�Qw!I%��uKl�i��I$��\L��W"Ĭ��*]���V:yR�I~�U$�VS����2@��!R�?�3tPI$��wS9Q�_5l٬���T�*6�Ǒ�%I�L��W/��Ml���vrٟV젶�*�z�-6���SX��6�'ا2O}o���]*�6���y\������k0B�t����=�ǖ�����s]�磜�LkEV9g�gv�i�L�@S7�\��g�{^F�S�6⺥��G�����YxY��l#3M�)K��M=0I[�����������o��.A�
��l�U���M-��e��b9:�ϡiu��(>�˛m1���R�1\��NOd�Q�;�^�����MeW���9�E'<�'Yԕuɀ��h��eA�����n�R��Ⱦ�W��U65@��`�Sf�Pa�4�J��o�+��iӪ�"ֈ��qBF�:�}��$�A���7J����H��-QH��p͐cz�.��7'�.��1�q0**�eݔ����!J�s�M�Y:���1R�P�	�;��3��r��`�<
��ìV̙���,UW*Ig��)i�������Ye�v��U\����F�ٹˊXF͘ϡL�:P-�r�K����w���
�Z��GC�إ�Ȋ+ �T�r��CT����C�1�_C�!Rl1�]�����Uo�HL�g[;��Q)h�5b����Q]IQU��M����@�+8�e���t5��CKp���&T�
̥k�}�Ґ�R�)I����s�C~���Ԩ"P@D��e�:6��u/{y�[�2�F�H�K��z=�@ƅJ]���7G�cԅ$j��ҰX�N�ǽ�����k�)"����%�mЍK{V��@��_M�\��)`��/��4u6m��ob��������U"�B��R�G����U$-6��R�]��.ͬU� T��,Gf�I*Y�fe.
֮�p�vٝT�*�
� �$�U������3�{lϔH�Vq���,B�Y�k$�t	X�Y;݅�1+#��V�]�;-�Z������U�:�Q�HUEU��m�wЊP-k�.�]��.ETe�8��J岪�rˠYD�+�K�]�P��T32VA�
�UY�ܴ*H_<�[��s�[�I�2AZ�J�2���J֪*_>��jʕ��̱���*�8����J�����K�@�=)��e��G[����̕�v
/.,��
T��T����s�=�l۶��%iZ�x�.|\�}W2��R6|�JY�QH,�м�g�+�LN~~N1=�G� .��B�ٗ.��B�kʐ��9��Ńt:�Z���d\iP�oI9N'�@h 3#��(ɓ��E�c��K�O��ǣ���J=�D�g��şlXӗә�Ô!'�rk^�qu�[�'s�RE��a��2�ʄ�H!%�;,\�(/^�z*�Sg��V��1gǝHęY��zrc�M�7������;o��Y��E�12�ϔU�(rgǋu�z� Wz{~��`L����ymhF��3�]�:2�ƅ��Ҷ<z;����t�Oc&ZCkR�gZr����y�����j���     �Ȕ�L�lWrbI�[c�˛cN;:TE
� @4�zj3X��z��ؤ�")M6�(b�{[e��u\��:�A1v�  z�˨�.@3:��e�@��ޘ��;���3��ќ�ZH�}Xh;	ˈ��]7�<�֖Ś5�)J����t,�d.זSUt�9�X� +N�t)ºk?>�%u�Y	V�L�,�M��sl��/��D��2��'�v����e4y `�j�[Q�Auuu_6���@'�Ri��<��7-�]z폞X ��9�����6
�`�!V�=Xye2��x�1v�d�,��P�_gG?�id���v�e}^޸s�M���:�8i�n[�},J�:t}��c�2YRmp����Z�s�5��ǣO�\�XS�l�Ny����g��N�z9��`�c��	����ni����҂�9Y�A��L�{��}b����z�9��2E����g˄@���u������N�)�BV����n�g7.�ٿ��^pz�^.���+Aek}{����s�g9�GG����'�y�ƽ^N3��%��_1�`\�J��}^���~�������������0C9��H5�{t�Q����̇T��O�߁�9L�ܰ��^�(~����n�t4��b|�\�.L	+�z�|�]�YATj�w��L�e"s<��{����|�]\Q�3�WT˧���H�tkc��/O�5����3J�(,$I!�zQBW��׷�\��3[:���S�?_�i]'��ӷ�&9�ѝl�n�l�H�=�JJ��ߴ�xq�bij/DӺ���*�}� �>�0��/;'ZL� �Mj�	�@.��
K�������6���46B�cam��m:�ͫ��g�n��My���̈́�=}	뭔����?��j�ldx�ޟ�H�K��Ѷ�ߵ1��p�i��T�l;.�׎^� ����]�כ������T[lf/^{Um�m֌ �;�2�ڡ;(tt��j��llzӪ��wV�'�īM�IE�~�o�� �ut3�Xxl�]mIM�ٯ�����m�J�������|���H�S���y�ld
��4mž_=]V��i���@�4
����4�/'=m��H�Sun�jm�UU�k���K֪�H�k5@���n��;�z|�'���R:�V�0Y�i��wO�����^�U
V�ǫ�$Na���V�e�����l+ZbHr���.�]c��+�J��ҬR�(����S},χ�B��{�,ef<�z�2�\X�5t4�������2��Kn��N�۟�����+�ߧW��B̔o�UQk��On�8�h�K2��3����>)Y����a��ӣ���kW+�3���<q2�Li�E=mx�]��tnr�<iݵ]w���!C袝�)��o}��]o+Ӄ�ѧ>�u��`4�S�~Ѯ�o��kV���d�W����8���]9�¨��7u�]m��Ã���߿��4i����uG�t�]���^��{U�ءh�,r�㒹�}�gZ��]4�Zh�ޚ�ѡ g����'��(�kMw�Jo[^���ş'<�u↵5��֕�ڻUz頛�j,ϗ������   �� ��.N.f�68qpdar��*d��1��ǋ�y��?��0b`�?���}G�br �z�����}F����yÜ�D�>Y˂���������T��E��=(Q.�$���# ����>�#�� ��'�?���0��9�϶��rL�,���]���+�����2�C�b��.&�2��8�.`��<���p�q�YL_����Ã#���}��0g��qw6�...&kr�S�� �(�0b`�0��\`�����F�G�������(���Ü(�2Q`\،\\\Q��W�2<��q�q�u�3���}s�0���E�����b5P�z���\D�.X�6^�.!L�i�_!���&\Ϯ=��?����d9&/����8T�^�B����R	r����z���C)�XÑb� 0`����>������� ��8�E���=�G�u��q���K�2�lsg�@����U5L9.r ���{��z�pG�\ǡ�z>���`�0a�ɲɷ��R11r�Sʂ��F`1p`���,�߶s��\Ǣ�q������p{?��c8�8�?��&6�6xqpb�e��2�A�`���{w�7#�q}|`u�l8p��pdY&c�Ͼ8����9��C6X�f�l����	�E<��������G��I=��e*T��8θ3�y���I�X��r,L���oDg0���c-��l������LU�.��`8X�<��`A0b`#�Oby��<�bX�uhX�=�c�<��-����zq6N-����G��2�V�Q�  =�G��R
������A'�Kv$�7b�дE�0z�� ��=.p�U���`�Ppb��f�Rʢ�±�^�B����dg9�������$�I<��I%��.\�mC���?�� U���a-&�v�B���LTD"5U��/^�T�$�P���10Ç	f-س�пbݙ�ȌL�� �<�<�>��@U^����m6)�G�����HTZ�Ĩ:��ԯB�0 ���^8  `��$�I�A:B���y9�}u *�VY���	�����p������8+׎`W�WP8� P��q����R�:��pk���;������ <� ���8a �Z������@S�� �(�^�u�0���
0
� ��C+�&pT�

�SW�������ɪo<?z�� #g �s�k69�ɱq1r<��LV�!W�8�0�8+��
(�8!��B"�(T/͚8�k�;o,�0�ax��Yc� ��B�$�o69��}&.&kE��D/�3� �x�
q�UUB��чUU_�Ȫ��ʕ=��ʷӵz�Txu�x��r?�� ��q.Xˇ`v�@1q1�(e<��d!T(R�x`AR�p1ӎ�*�P��T�^�,l
H*��m����T�E4o[�/ǳs�� ���p ��\��3bw_K�"�X��TU5�P��	OG���:��(^�B*���/
|��)S����a��ldl�:��֓a���6J܆p��z�ORd�g.��7& �r<�f�SrW#���y��G�F3��W��A���GPJ��D\�q}���=bfHmKr?�NL�#����(
9�,e�؍�>..�5b�R���M��ϐ�xnjﵞK�@#�N�
�_>�I��/eo�؊s*�}K�ݘ�l�E���8���e��M%�#s�<� ����`ì�`\͐ۇ��#�׊KXV3ͧ�z��x೭�m_�4Ez��N�#���]��<v� e���v��$�:���Jm@����E,�%�$�R��d9�����(^��J,屰��I�Ś��Zb��j?�������9kEgǼ�������.<�L�I3ʹg�A0���d�;#�[׽��r����]M���Kkc���� ��g:��S��"�l�q��&E��׊�Uk
��
hmәr��e�Y#����?�ly��%ؒx���J��3���[k-s�:ȀV�rD���i6�����X�{��Q>����r[�~C��q�� `8�Z3e��|�2!��x�+, ��c��T�q��.�j9�n��fC�eml1�-�}�dk�I]�f��+2[��һ]�a.�M_ �����$�)Q�a� �	f2�D�"�<�8�רP�xu�Z�nq�bbdY�즵�����|��u��fE�i�t�WJ�n3�QrU��R�|0���u/��f�q-%��z�����j������-MfY�g��_�F$�vwy�<s���s���:��^�,�d]͞n��bb�R5���X!�����O��$F��Z1j��۞���Kvk0K��<i��A�f�k�JiIc%hi�2l�֊%�Gk�klӳʜ>s�7n�Ҽ�I;XY�)�D�?<��z���Yqh]1�W�����kE!U`����b�u����E]��	�>ǫ��o$��ڷ�ĝ+�����Ҿ�}+���6�,�O[zŉ�4S~���X)���~���I%�if�F�'��S�2L�,�Bݺ��׫+��e/��d�1@:�V��X3h-$���,vc��k[�,���d�=��]���04�Hb�F;U�ɡ�6s�jMbň������]�Zv<jɰe�}�`̶ْd���b�eI�Q/џ��z!�t��Sf�� �rҍbQ��P���|�$i+�Y�O׆3j�ȍw�kBݷ]e���S%�Gƹb+�f�����Oz��������H��&���j3]*�g{Fٸ�f�-�h��SG��*L���[�^�z�e�-Gy6��Y=. ��D�GA+$j��<׾Nj��@�2��3��O�H�Jd�_�m|n$}8�Q6:���Wm�镲1�&���ֆ�%�Kpd2В9�Z�̷�a&�]��?}m�4n�+�Y#�9N���:�D�={�ݎ�m�x!������4�upЎ��ҍ��j٦`N� {�}<�`��b��+[�O����u^�Z��;�X=������ �Jмu�H,=-�-NS4�F�Vԓ�'�>�Ck�� �9b�&	��)��.�6��Ŧ��9�9)� �t�h_A� �������`�~?(�k����^�ZOӂ��]��j������^�Ӕ
2a��[�Ku��"�&����W�Y`��v.U�J#M�I~[��f�g�M���43$�?�g�XZ3�Q�/������y�~e� �� �/�ǽ��;E�&�=�{4�G�[��<����YJ��'2�h�Z���[�$��ԹNȹ:�zp�}I�>>Qom���Я��f�[<6���}���R�T��k�j��PEpGF�wC-y"h�cx��Ս�*����6����j���|�y��<~\�h�n�s�C���>a�m�slu�)��y�}aec��%��F� �P���ӭ�p�ǲ���1l����~���
�J�<3�g�c��q[5�p�gj[j�SZ�ւ�PĊ������\:��]�y%}e]f�t�ⶑ�o��C���dZ��������4V!՝.�sew������(ٯ�W�I$�w�!��Go�G�k�W��Z=�~E����m���������Y9y$-��\���6�٭r[d��R�VJ�Ɗ�W�K\@#�?3�/,�@�����o�5��~C\G��_[�w��T��u;=m�u��&�k�3le�B��=I�aZ��lv7o����!�A[O{�����,j���sm�n�M�}&���Z�94�c^u�4�V�2�f)�C�{V'Y*Z�)
��+�f�GE��9 *F�<�x�ӈ�/N����4�t1V�a�Z)��Ŵo�N��������z_�]mMv��%�ن.��]����ЍG-�Xl�<n�M��J0�]D1x�}\2��ڌ�km[MR���mu�����յ�֒���`u�|u�@!��9��.�]>E�8�-�
��@ u+*�eSǫP�(��*&��+���j��,Ov��<�܁6�O�h����|Q`Lgi>��$�ͯ�y7��
z��x��I����aZsm�d�t�4N&C_�~M[��f��4	�5�E����� Gc��kz	4�!��>� o��<��U+�z�nF�<m�ے[9j=N�Qu,�<�lٱ^)�E��
6"Þ7R*�mW���[hO�)O��M����b7&k��gu=�-Z�h��`>9�����Z#��dttu`B��,L\��~��͝]�^���n6����o�tli�U�&�v� ��oqj���Uh��5�\X��k3�=�b���[��Zm^�i��+x��|;W��#,�X�&��D�FOV���ֆ̶ֶ�(�ղ�M<�j�E4�*��Iz����A pعC���Xڻ����j��K�?X��71�ڻ��]�ڮ�m�o�ڵ�ڳտb�T��ֺlڒzڻ5h�^��U��:�I<���<SS���K��߯�3yW�P�M$��r���5�[x��=v�E���Ean��A�ȵ
��q���d����F21��j�Tzx�����ͭmu�v��pj5�j� �:��:�5�z1S�k�T��1�,�j����Y�h�r�WJ�]~�8�6n�m�:��u��h���ᓇKL�X�hoБa����dվ�hU]VB�?�3v,��!r�ːb1�ao��&�i�	ӫGj/$��ib���sTԚ�ү��=��RB�{yb��&���g��(m*ӧ�4��������n��*�2}���{)>N�Y%vR��w������̓w%ݤi~�V��f���,�ǋ��g��4��B���iV��ԭ��m��EYU�eb������ZR�P=*kƋG��f40���ɍۻ����;1�M�����dsn�R�NΧ`�E��_ѧW^+����%���l�w��wyH�,��������MiZV瓖ǒ
Y��ع�b'M�ӯ��22S�m�����Զ�-{�k_qV�X�T��J�K%��lXm��K�K��D�G$��4sD�	/���-x?Чr)5�AZ76g��Z�����gi�v��W��1�b����}��X�l`�.�l���[���MbId����}iԨVx�m�/���vay*�57�bz�u�hk�k}eY,Yyac,���=m�HIGj;)<�ZJ� �� t�CgW5J4bMa�Ҵ�%�I���,��S)��,њ�@k���֫&�x�E�x�,_�]�]]�vql��6��Z8��`����Hd����ٵ�R��v��4q�p��~�X�e*S�_%J��,R�VHd�Ell�-�F�ѧ3�qB����K;�$���$���)���<���N�=Y՝Y՝]�v֌p��TA�m
�xdj5�׎�[x�8�Z�E5{v�Gj��S����1����y%���+آjך<F����3��ZŁ���^��6n�+{sٽ�_�@��j����~S�t������V�]�US]R:� ���V�"��Ŏ�іX��T� g��[����U��2㵦93�u�,@4o]�,1���)M���5�bI$�l�}���XTZ���x�AQ�_Y�<҈T/B�..�U�Y�b��Xr)3W�"�N�͕kz���rkW�ɣ�M��R%�ċ4��whV�"�an� )"�>2��cD�c=��XwQ������1Yk�o�,J���Y�<јp�o7��Z��`f\8����E�(��8��f��-�ƭ���dzq�<��`���rp��1B���N!�0����љ����R�RZ_����a|��+ת��� �{g���i�Ayo��lܳ���i�Jʇ;�b�N�-e����2Sj;�j�Zo�%KbHu���b�6	���e��.es��ɍ�₪8P�i�=qMj-D�+�~&#���n�����n]�Q�Uz�D�� �sez�C����$.��L� �J��;,�X�,1�"�)R��#�a��"H2A�
,dx街���G ���)��&Eh�����qB��C#++`a n�Zu�5��u+jhG�4��$Vx�Ǯ��F���D��L�O�Z��W$�$V�.�# ����e�c��H�#9�� �� �8��㎧�y0�Z6��h�)���^���j�KV:���z�՞��z����1>L��CB��J�r�u��&��a�2���9`p ����qǦ�F��HU%�������W�O��oG(�4F.�z��_']>i%	ѣ�;QM^������2�(��#Y*R��B����<Q�c�Q�\$�=�B���p�{��*SoC�M֏Ǫx��p�?�:�(P�ص����� ���dU�(� �#MI�� q��������JMF��GVB9�<�pc�9�I=����V5�ᱬ�.��]_��$�	=��s�vW6GwP�k�?s3�kR�/+ٙĲ+���ZUkі����0�pc%����z*W	,Y�6>`£*��/��߶l������83���$��,��Z5{Z���)�]�{X�GY�L��aNI,YZ�HkC`�陱�g/��9�iYKd�a�w��C� p�����;z��t�A܎��9?�`y���� �y�H�oy�w�w���|66Iϛr�G�Z�D�0.�ј�GRq̎�Qr�U��DS���zu FiSF"TH�ֿ�� �tu�㎼G�g�nI'�A�B�צ�=n��%�%U�1�u�	d�z�*OQ�q�I���ϒy,w���ā�h�E����Q(@��P�C_�)�)�e�8�8�p�bO���Bh�uu:�TI��fYe�kZ�Tu���� ��t�ⶻf%�̒����*)�$���"Ç(*#H���* ���p���8?�Ǡ{r=D�N-u-~����z��we`�Y��<�ז�Ɲ�61y�}��E��k��%�}g�xɯM�j�S�%���/�VS ��"a$�u�Hc�dl=#�q������?��+��zH���i�(�.ҲUb�9rf��b�z��ԭ���l�f#����k��e)�x�G�H�N
�!�C&Y�?�U�� �x>�,�\������a���^/�K�X�*��#�&�}O����x]j�[����1�4�)x<�G��$���;?�$,5h�d:؊��i��aNב]�s��DA����ފ����A�s�p��][4�(x���j7wf6JLmX[�*IZ�Z�B��q�-�>n�`��&�� I�O�'we�@��"��ݥ���i����b�$�"=�G#�p�8K�3;)�b�+W�If�Ӭ�$yZ�LFH5�Z�*�?�$��`��ނH��[?���;vÌ�7ֶ~]��_�]��� O|�pa��p�$�j���)��ä~��n�^A"�&6=�Zx+�VXc��K��<�ķl!�d������K-ښ}��y�VN�.9.I>�?��<wk忍�W��퀩����Üu�\ ��lknK&hJE?$�Z��+�i%gdY$���S���Y�`�OI2z�� �
�պ:o*�yLv�����+n�y7�l<��|O�lx?�ha�p���#tpp� '�#�#�{�jIb/��Z�"�I~�3؍�
Z�i��2�,�=k5�ѱC1,p/Rނ�>�-��n�5��m�㚾a浿)M�S}䖿'��-�a��^�żBb@���l�g#�����'����5��-�0�}�c�p���"�k��#�m�#�a�����8��$�qԒ��]�Ic0�k��~��w���gj��y6-f���?��������8�0�����ȱ���#�y�Gq���-ɶ���Qڼ�`cfkcb�9e�9��a�:�*k���]d���3���8J�Y�v�C+l,��4ߒ�ɨ��>���x<�)x�mE}Mmq��
H`�`���V�с9�'�Dů"���  _��s�#yO�ê�(��c��1#J��viݯ^(��H!�)Wp#�	c�\��$�**����ys����Ǝ.�pEZ�ג5�PK�>�(�S8-���8�����MT3��=N��0��a���2�m�r�}��9��C"@�n};#��?I^D�sZ���Y���6R�G^�h9!�B��=1cۑ���2�s�C�a�;s�<�����!���שM��1J�UT�{�4�3�f��Q�OJ�"|�ܳ$�0�.�Yj�\�[��[g�'�Mw]�>9��#���$���vlVA�!�?�A��8G$�P�ዿ޵�l#������Ld�7̳���[_B���X�pݱ�^�'����]��؏gr�f�R��u��4_�6�����֚���"PC� ��z9�<�A�f�[2ޟe>弃W���W+3%��d���Ũf�m|�]�״n�׳1����rOb�پ��-��b�R��ٶ�����^UA���k��O�.�	���bdIap��?���p����ϔZ��>Y?��{���G�M�����rv����$�����u�s�Iv��rϏ��$��_*5�7���y6�����4�$A'�b���3 G���s�!�+��¨�:���/��פ2��K#c�'��ye�R9�IS�u�����y8�K����vʺ�˶�q�[/_�j�� X��L˃���\\L�c��I'�p� 9'� �Oâ�M`�,=*���vb����*mO�[P^�=�r=q��f�&B�3��B�P�dDd���Ju)$I$/%��9 N�F =)\L�S#�G���'9'	�}r�ٙ�yY���Iu�Vg�h콯���d쵡��Wz�� <�\�l`ťy���YVN��7ۓ�j���T#;K�#"�P����Ϣy�|�-ܴ�[��ׯ�z��8�%r�g�5�^V$2ִBT#
0%ٗ�Á��
�+��H̝VGŒL8�B��`��xIb�����y$�{v�I$�I}��`M����Wy�^�ؖH�!j��j�C�@ ���:�U��,����YXd�
ʫ�C��pW��2*bs��;v�y���,�!��Idܭc]y,�װ��BA"�e�<�T*�dv�r�1(8�q���ñ~�)<I����Cd��`����9�g~U�ԪǊS! 8[�ny�y�a�ގ�ܷd��d�,�j6`0��x�:�'�]T�5��B�ԯ�oӜ8r��oG#��u�O�&a&ZGDg<���(|eBŋL� @�qB�dD-�s�y�y�{N9-�.Ie�B���JeGI"�I:N����5�8�Y �d�b��2�]��X����qI�.p��b�cb����IGȱqr �@��șp�cz�b��y���i��3�-,�ء,.%/+�Y�U�&�{��Tv�`�i-:�MgD���V*A_8
ጯ&W�X�b����B�"���c*U�R�
(अ��{\���>�f����7�oY��v=�ڛ�y�z�ӱ��ZKSN&��u�k�a�q�.�N19�^�\�lYr�9�`��8h��x�TF����-l��d8A���<��ny�d+(r�.�ׂ�J9$�:<�%���&M�����1EVΦ�kq�r�ŋ0.8vB�$�k�+F�Y�&s�ie�J�0��.p�11r,�,��I�g9� ���.N:�B��oV�))���6-���,�+2
�'��0a���"�91��3������p�\��x�8�R&Ώ<���hq`����	�de��a�a��=�d)ѢF��mMA�;�%Yş���������OJ�h��c#�ca�3���]r��e�*͑01-��f��,LB�1B�b��/8�{D��s�nxd)�H�+�+O>sE</\�1�[L
�an�Ӵ�M�Sj���R�cd��dÌN08�� �ʧ;��?5�����dE��d�����ȱ�����>���qäY]5�Vڟa�6�-!L�MSS���y�ͪ� .�]ʖ+�,�q��q������g9+4�<8Zgw2��ˇ�)LB�qJdX	,����0�yÍ
���������w^Ҹ����T�ˮ�UkR��pӎ��y&y�@$c�n_$ɍ�$��Ha�d2G#��}�r��r,2�����.>�r	�{s�e �y�b)�B��c��n\h�-vN�EN�Ԏ���I�^
���+!|q!� �'��i�����S� ���r�<��1���x��b��q�<�o@�=�Ä6q�-�����4VCĕ�`vu֦Ep,�R���n���d&>��3���pٚ[M��ioe�؋�.�.k�U��VEd	����D����̫ s�s�F0 �^]��^�ƀKn��F�1�xd�*�P�+G,#��ܗq0��zp�0�m'���.����&B���h,�.&. �,kƹ!�ٰ``���y�8*ch�-�>B?����訖U��Zhr5P��J�!��Xl3�n�ǎW	�����;[Lѕ�Ȍ�!�+��4x�0��UT�+G&6p}H!��}s�l8G�� h^�Db	��$o�0�:1���_����l�f��eΎ�`��mI�ˮ�LL�ԠE\�"hr5�P U�"ƪb*�Ӛ����A�<�<��9�D#F�u�^9VH"��W^"���&����%�2�q":��(v\l�Cp���2���1��4��Qa2<L@��Db<������y�<�	����<�@�z�1���1f�d�MY5��NJɜ0���r��jxz22� �q �o�n+��16��x�v�*�C���)���(�Kq�%�n{����^5p@2#�������"�h�ie�l�����!#�X# Z�X�
�l8p�d�j?.־r0dh��H��W���\SR��
b���	�K&=�vV�\��&��CJ�V���&Y 4��W$�#����`�$�!�C�8�a$�u�"�l��;�V�H^���^�FFS1Lb2��
K�,<��0�`�۱�{�,�0�l����R�IF^hۥ����F�Iѱ4���wY��m�ϛ�IZG|-ˤ��� ˪ή��Fk�ZZr����x�%Fe�T`����jI��܌8=��;m�SD@_
�x挆V\!�5Wh�Z����ڞܻQ��e����hfբ����2�wW��E����o�"h�@Иe�"2�5�\a]ğQ/hd�杘����=/�댋(ڒ)j���rT�3�:6q$f7E���_&��/y]O'��&�z��K�z(�K�Jl��1���z�ՁȢ�a�$�4��J��4f3
�r\{}"e�Ke>��Ca�Cr�n�b=[�&��+ԣ�Df8�I²F�IZj�ThlS�[5o�z�emE�{%�<�O�J�Okj3�	�Q�vȫGQ"�Dxyj�*l�؁��v����ܾE$ҭ������I�o@�1"A<�"��0&E�I�@�d��Z�@*خ*�_��J�F׏X��v����$l�#�?����]bX�Q��e�z�v��)*�3C�N����ے�v�� ���ٰzۛU��J������E� ��3�	!*�I�J�%����Y�z�y$�午ae!��Q�Ʉ���y-� M`����(B�����ަҧ���o����[B7��[�m�<d�}v���� BPGʱ���VWB�� �"8���j�3Z5�n����^����=&���f�6��v��DQ���?:�X�"�#[�6�p����-w�c5����3������� )��81�!�F��U�t� J#����=�1u1v����um��{*���v2ng�[�Z���qƱ�(� �X�>/O�j��Th�uE%��I�������p�����@`YZ7e<��ل����,<:2GL$n!#,q�2l� g�P���&��&�-��B����a���&��G�FT�����%VD�qV��șpݹ��>��#$Cx�ܲ2c����ey!���DW������*���:��)5X(%Xj�-P
�&5���P8Nbh��P
닊���[#�pA'�s��O�-k��;aϢJ�ķ<w9<\ɇ8�x�q�2�z�>d���1�F�ܒ��1G�q�h�;wV1�%�c?P��2p0a�4B�4J�_\�`���b�l������Y�3+�f��Q�X�6I:��#c'W<c$D5ĈȢh�͠�z����L�4N���)J2(��Z&T� ���,���%�C;nd�Gzm҆��YJ�#���Iϓ)Y����0�G+F�Pc,��xc�
A<"G�a��U*Ug@f�y�ք�~G#��q2&��E8��h貊�A1�k�~raf��0���Y�v?RYq�
̊��Yq���4m F�2X�<A�9��gN �,pر��;t��'�>l�;8)$J�dr�g�@���.���fX�D�x���,���)�Ov�����]N�C���!�z��G$�+D�AFN�9A�y#W��bb0�
aI�#8���R��\���*������1�1��b����uI�����x�v�Q0\l�Kq��t��~S$G��!x�U��W�
�x�W�d.;c+�m=v2�؊����r$F�:ӆ,�.Bb��VW-�~Y��dq���  �&M�a�UU3$0��Dӂ+W�@ñ����� 7d�gB$��4#�#�Q@Ti��*݉��#�P?�љ!�k�&H ��˿5_�A>���bd�e�����i�!��y?�Jh�����a�J��v5UUPL��,� B4!��[����!�a�C��#�P��Ʋd��C���·���@R�$�nݻ���Ӷ�#�7Y�r�؞��U/��E��������h��:eٚT�ר�+C]� ;z:�#,o
j�Wp����M؁z�	۷d��!r�(YR���̭�Yb�hA��clO��۷lf<L䜰X�{�5߿{�(:|�,1��a{v�l��"�3��"�����7p� 9  ���|�0/~���+�,Tx2����*�9}��lÙ��9��������*�J�Z;ǯ�q�0i`��Vq�^�>|�����~2b¹b��v+(�ƙ�b���0E� 1�vI�y���	���@�3��yM-[� wj썍�Ca.��g�w�;�n�r# �4f�r,g�;�C�.��8��Q�y�O���ɏ|�y�������	��k�;�X�(�Q�L���]�Ƒ!�l�Ȍ�Du��@���]����)Cs����L[@AB,�Y�$���a����^�
2$@�h���Eܮ�j�bU�g<]c�Y�uF��wbcQ����)����/;qM�iE��{ �(jw9O�p�>��^,�@���9P0�ʻ�UzTK$�ep�0�gJ�E;��h��bP.��a�Z�.�b
��E���Ї�Z�,�r�;::2� e���9+�A�I��W�R�T��S>I�e�8W��J�1c�Է�;X�D2�����X�h�t��2�Gm	~(�!�)%��ن2�G$�J]�[��fl/�vH1W+�M���D�h�I$لi�$�p�&l]�� �r��&��?�Ë41��Ɇ�ş6_�\MNϖY6,���+0*��a�uv͓6O�����s�;���a��n��WŐ6�x�����;��8�W���0�0�x��1�C��������4㴻�$�.�����D���vta�Mf��i�W�a�7۶�m�C.ϓ���o����.���C��u"qʘan�[��ba�y�",$ã0��WM&|a��M��B,0��&3;}8n��X�C�ww/��
C ������nerMݴX4���:��J���l*aS����#F�{ht|��`�L�N���*��XLbš��\h��<&�F]ل��q��ܒ�]�	lO�	�Չq �u`�+��rbn� ������ӿи"t`��9:0�;w��O�ϯ�rq�J�Ұ�wس�;��>a�ň ��a/�����8��� ���ha�Z:��\DC�$]4 �	0�VL����c9�a�ìe��X�˻%bf�m�.	�2�y�8�+��nЈa�l8�*�"�lNc�`ɦ�f<p��@B�R�lز�0�]�9W.7ˡ	��nůF�Ι�BX�x��g�~�����m��f~O�3�!���yR�b4`3��cFdue��q��x\��1Й�9�M�gǓ�ٓ���I��<�����7�l�ęY��+�h�R�����l��s2~W�����g-�����x��$�=�uU�pe���N��\��ܖp�ec*������݌-�:�Zц[B4`t�ˢeudde "S2�T�`L
�^�{���{ن8`���4�X0!�ա�`t�d)��z�&�s�b���$ha�tcóhѴt`���gb����� ! �٥Lpi��F�O`}'��ǌU�x1"Ɔu�!�B_k�n��$1t��Ht�0���>�BX����z�]��m�/��TDC�J���h���j���ذn���hEІ.�������M��"��;vR��I�_`�`�	۰�ۢ�,]d���Ɇ.��nŋv�:�C қ1��5�EH��#CLI[�n݄EU�%�&	m,�O*��U�R��!��(�17wd�D�vV�ф��bN�h�4ƈQ��d�/Z���K�0AQJ���L
��@2,�؇р� �|}XR��k@t	ӡ	D��$�z�������6N�+�^�k�U�]bҨx"(`wZX4ǰ8�8�aVB�j�E���n��Xڡ/@��&9�[��u��u0����v9"���^�e�4�x�Օ�C��7��Y۳3N��#5P���ʧ[ee1'����!�5U�2�$K����_#��O������#�7��V��̪��R%������ۈ8��q�y�{����.Nݽ�`n�x���FTH�N#��Q�s�9�g�js2ryG�1`�p�$O4xe��R�dcjx�3\C�s�6�5� A����+�\�⡖�������?�L8�ZQ�R%��� D�"c���B=�:�"�����>�@�l��s�F���q�q2/ �y�^Q�
���,��x�9�C�41W��\S�������5�WP����׮�`�C^�� c���/0"^�F5(-l&^s]���ln.��0kř�yKF�DUBr4���se�8�ٵd ��iB��^��cG���8Ǌx���5z�P��=�`����.7�8��0.1��;F�8�τZƏ/m@��6�ѕFZ��64t�\f�à�ݯm	B]�����Ix�?��>���p/7Ò|�hK��4<�gl:��p��;��0�y|7�?�$0K��T��m��fكV<��)��]6��2�fM�|,B����W 7^br	:Q�yu�����L'�e"��� �i �W�B�t`�XlNN,\�<��ل�˛/Ձ��7)Z�f����PU.� cG����#�<}ҁ����s�ܬ��s����`�uY�X8����\�y˒�hhA��j�^|�4"��j�DD���O��L �A��5G���p��D V���v͋�A�UT �T �D���a�u�L&����dZ�������C!�e��/�͠h�.ƪ� ǅ�_WzX4��uB>�A��#CBc�c�NVj��F�lxL�̚Q@A*�o�|4�JA�JˮS�����(j�x2�D>CT E
�х,CG��CK	>*�F7�0 ��q�/�/� E�gcCB	_�ñ ���jo0�cx����h{�Dm��]��i����Z �Ђ �6e�h�BPYQu�rJ�� <:0
�7��1�݋��P?��4"�O�a�H�����:Ɲ�v�>'���`ъq�O�Ûi��lx��K	����E%��T0%��cq�
�A��բ�e�sq��:�A���۹ɕɇf"Jx�hE�D#��:��j�a��5�10肥JĂ �z�X�VX"��\�V�|�k�͌�� �B:��!��B.�����,X%��?�^v7�@m&,)��#��L�z B((���¸�vX��vV��g^O�/�7qgN���熼!��,�� ҬE��YYJ�����\�3qW�8C��x��u֫�XG%Nǡu���4!�b�
 Z�*|Y�R�����M��VV���pl�f4�r������gX���)])��m#cl|��$u���ӯ�W�ǃKk�B4���1�H��X7�� ?� ���O����F#� ��GS��WW��V��j��V<�.�q��!O4����Q�̦�O҂�1����A73C��F%'~*�P��ꌽQҖU_痪� (ġ��_�UQDZ�V&��(TXB�7�6\��D���Q9L�(E���؍�?$�U�86�U�(��0Y>v�#|�
��w۰����v���Շ���B�<W�1w�� Q���
����xGhQ{�0!<�.�a�O��I�ں��^�LuR
��Z���x]�21L���ы�S�}הmg7d�ZS���g�� oEUȡ��&��ؼ���CI;��9R��kևbm��d���glHCs��i�'����r{0���U��mI����?z�H�DjE
{P:�r*i�c枉�%I�M,ԗ�e.��3D��Y
ep�UX��.�{��<ͩ����~�^Z��{�H�HP��A�`�C{�9!Ȫ�J!=�^��W��MZ�UB��w�r>�qdQnq��SB�՜��!�"�,��o�?ʪ���������9q6�E�{�!��"�� dr*���Z�UPu����"�������jc̯�?��W7zg�y�����)�9z�:�&�>!��h�/'�_��ۊ�hf_އ͓�_S��՟��=�\�HfP�����&������O��d���Qh�UI��l^���1�Gg��?y/E8:�[��3W�Ό~��&�}d�C<�r�wa�(��A�C��L&	���U�n �ɓ��$J�P0@'��w4���E+9�-q����hk}��S�&[�[�i���0�L��(�C�˪����2U_g2�{c�0Cy�
��
��k�a�&l��>J�zH]��K?�ІC�vJc�fk	�P��?T�t��?�T��B��}2U����� ����Z�1�%Uch�/u��']��G�n��F^��%8s!0u`<�;�,U{g�l`��4�?t��&����d�PʴT:n�U:�u��L�X��C�g8�T1/	�#�:+g	��UB��a�;��9|áL ����&�����K���ЖL�����)����=��(�L9���aM�=�j?�LS�RY_5U�P��TP��D%8o�a���2R0Yxȩ �Y�vG_5ڃ��z�H�)�/u�|d���t� ���Ey/��h�:j��]��Q��x(�Q`���(�����a���w�VZ�v�'L^A_�Ȣ��)��>+�^�]umV���*�8����_�%��P��W�7�N����#��A5�`9P�#�Ǌ��i+@I�z#���q]d�y�.3�I�2]�D��Y�U�s�Mu�����u�vQt���$��,W���4��&�o(nEp� �9��E��=!���1
�?�{0L�I���� �V��
߹�ۭ�*\��W�Z�*�6#��XD��4��{(}h�]5��F��(��J%Q"�(Ӟ��Ja0X.�[$�*,?y��"3
V��;X��AA��5*��%�Φ��ľ��z!W�9�c�%�P��Ex�S���K$�n��j\�Y� �vRL���:�SCd�(�K'>*S�+�}�����T�K^Iɠ��/��}ӣ����h@ޤ��#K[�Q6�Ce}���ݭ�T1Y$چ�*���� YN% ��ς�Jd����֘Ly)��}�h�tC��G��p��{І�f|�<J�@~PJ�D���Q6x��jI�oݭ���*�L�F�E]?d:�4?���#��m�E��i����ǽ`�g5T��9'��DtQd��D"����c��?�*��(�l�0sQE(B�ڄ6�6M���~�ʞ�統���
k]��j���^��gDUjV5]����!2"$t��&�N�����4A�Qh�����@��3`���SB���%B,�E��( �ѺQEo��׊zo�����K�])4V2�5�ৎ��3�R�)_����;!ꀹ=˒�����D�)*�Jq$�RY�����������=�Ò0��C�b�X��:�f��BA5�������H�ߔ#���?������d˭��v�(��s���Z�VIu����X�٪�(���<��l�Z�b,�h[�؉��|��I�S�RrM�T�8�#��F�����NS�g�=��&u�D���'��ؼhj]GqQ��@�17 k�S�h`�
#r�f�O�����l�*�!w� #�}ހ�E�o%�sP�l]6���X�>U���ȓiEf�Qx�!ըQM`u�u�S���B�Y:؞�E�=C�I�v@���J+�	�M��n9��`�QbY�7�L��~��9 �]���!V�&L�2d��KjȌ�Ĵ
�X��uY2z�O`�2ʗP�K���Y扽s��ϒ���B�UP�Y��Բ)�+*��Tj��D�Y&�u�Y��wd.e=�8��e%�谄�rX�)��x���,�d��$V)�dQ7�Ϸ}RQ�Q���S�օB,x��B�D*8�$�SP����m`k�� =�Oy@_�4�SyB�S.��ܖG��*�(t|э2}I&U�j�����c=�'���K.aK��5��Ezy� �]a�{IBCR�f����c���E�M�S"��Y,�:+{EV�u6O�v��d��[-q�x.�:%_KF㏳z9!�'D�(}Yqy�mG��D��d��n9=��<���?�(�������>�=�l� 2���B/�%��kI	����{�&B$8K�rҏ��B�A:�{�CF{1��xl�纷kP�BpZ-%�� ���U�v}wO�t�:<0�Qh����Wj�"'�u;7ٺ8���h;Њ�]�j�&�^��zZ�F[cf�E��Fқ��ߞ݋�(n�gn鑿o^�G*�b��@"���{-6���.��YW,.�	Guk�H&�U���z��l�� �!3o.I�2	ܴ���,�y����O��w�C���с�b�٪�m�cK�n�P�����tt���fx�A@P�j�GO��"��&W]���q=],-l�|�(� �f�	�z��j4%�SGEr��nGMd� _>$�6�#�y_䎂">O�+�:�6U�!,5�4�8{p�l�Uy�����k������$��F2a��W���2I�GB D��������y~�
��}☋�CIً���2�)ۙ��r���0ClR<�VGH}��*w*ɻP�H�8��Q��B+���/ExGHD <F���!�����C��'�kIC`/���"��s�v`xO4#�A����k����E��Q�Bo;�&���CS"�|�g��B{p��P�C��^1��l�EF(�bK���h �yC5~ł#��7��T8_c�C���Q���U֓�=�(/��Z= 1�֑�����'ZO�^���)�:+q����;��	����[~��~&��?.��I��#aB�S���'��Q(�o�~pG��� ����X���Ä!�ZJ(��:��	����}�?���7P�W�$��Z�|_�ok�N��bh�1_d�቞����G�:��Z��wE��_��)Mi�qT�DV�TL8C�`�~��qF&�p���0�sg%��P�	vm/j�n�!��
�4M��;����<��6*�:�8OQ:��,Q]����1sړ��
�w�������`Es�xʈމD�h	���Pn�����Y�1��i�F~rJ �����Z�f=¿"���ֆ3t5Oe�������K�� �qd0Yn���j�aifU�Xo������N@s��/�Č������p��h�����خˢ�[��	v�d?�b�U�<a�(�z8�n�b٧�I[`=�%nW�� x�"��ܴzY�07߆+G�Eb�9�
�0����=�����~`��V|��w3���� �e�Nq[t8�44�ޏ)�����^�-&�i?ӑ�-���o�UZ���2TEE���wga�y}�"��,z�����%���@���k^��M������j��H{:M=����G��#��:����D�4	�j�CQ���g��zM��iD�͉����DVs_e�&Y��XEX�2������,�*�!�VA>����'������}-��Gَ>&N�� 5[�VO���q��U��eY7�d�OK!�O�㏨��agCt���.����e>0�잖E��o�������I��[wu*d�$�����7�f,>�d����YO�	�m��?�-�}����Cp7d�̞�ہ�o�e�jk8M#A(�ۄ%7��=v3��O�j���U���ʲ}�P:�nϸ=pt�6܊#P�Qݟ{}b��ڏ�7}�k�5
%?}��-�N�����%0۰}�nM�}�n�"C/2�"�|�L'i�W����VM�ݛ�Fݪ�A�FV� ;��5/��d�����e5�I��گ�^N��M�^a5\Ӧ�eeٛ������П'C���n��odٱm�l*��Kj>�ъrp!�ql�XJ�[5��͋�\�n�Sy�Θ�s�Ya�~�e)y'���SZ��!���0�NͻnJ��V2����M-AN�E���%�h��d�G�-f��٨8��(��ya~��Q��� ?� �(��� �F�q�������?�O�� "?� ���A�p�����[�7��~���� ?!� �� �%��� �%����ʯ�r���W_�� o__�s;����I�|/����w���|��M�ˮ�z
�� n����g�	7{�p�0Ӈy�*�
N�\����*��W��~�PEE��T���,9Kk(��{J���zaD��)�#|گ_��Ep�ݬ[��t\M��8���Ȭ�S^(Pk�������d��M�ɸ`ݼ�_v�)����މe��"��� �_V��A;??Z�>�H��/T���Pb(����J�-����{��M�E�vV��n�	u2�fB��ꋀ���[��'X2���:��;�4\�M�7����"R����,����;�t �����1I%n��ܯ�R؝_��*-�9���sTLXuܥ��A(�$Խ��T"{�|�o�%O�-�����&�uJ�!Q��fVS�˦�F��*J�ԕ�*p�ES��b_�+��d�b/�bF����v����~G��u_#Hi�+S��R���?�N�]���pQN�(�2���Rv8���8?�mW�+����O��"
��Ip�&�_UE����� 2L����8-���<�F���I������صw�F�I�� �r�M��(>T	��AS�%o�K��,5I�r.[�B#ܭ7G7!ç��+��mr�����|�����/g�!���^z�/�,y���Z����JZ�Q7Y��dS�3�&q��=��{��
�Լ�q�KK*ufJ��D�� ��_��r�ꆭU�M��%P�����_�9O����e��W�Ť�*a��@�;�A7V� bj�UwU��Ov��)7��9�=����#����'�c��K���ߑ�}�_��f|!��p\we�K��g�b�v��x�hUu|{������D��'�+*�T�+���s�u9c�n�呚��ϫc��չ���rmj�H�pT��_J�;	����7����T�йr?�iY��48i���(?���t��G�}e�HS��
m��P�f�yMm��A4S��s��sN�,�;���~S���pG�G(DK}�2��\���R{SN�e��I��V��K�gC�;Њ���U�6�a�R�EJ���됞�7n��X��[���(�U�D���������!::]V��D�m���/#=��U�� �}+语�Ċ�'�u<�����'x�/��F�0�WX(7�v4��aL��%�$���"��9D�*��(�Y��ef34{*d��k{	�W�V��.�?etAZ֟�������P�iA��P;i�������_��{ԇ� @JV���?��£s��tLe[��|(��Es����(I$2C���Nf^+$(�Z��⊺+B�}n7D�V�w~�E<�+�W�������,�?q�����OA�,nܭu��ΔVz�#`&�]��%�]���L�:��ݔ�{�|����<��\�,��]���!��\���"��� q>�K%�j:F]Eeګ���ݚk.^?�O��Qi~�fN~j)���q�.��\�̓(vv�K~F�C����"'��l��a+S��+�>CN�V�й����G9|pR^m�ږ��-؎O$�Z�%�
H�� 
����	�f�!�ɻ�����ʉ�۪��.It4ԫ��075$򣇔.k~2>��� z���d� �xt�~�L�(�z)���s�/�4R����/��QCi���-T���H���� P��vh��U�Is-�%y: ���g�2(��T�ɊUT��+���A�Z��ĥ0���9�:�B�tSOq�<��6*o)�O�"�p8�خ�~���C7GN[�"��nKrCH�� �_E}~�+Q�ZФ�0MWq&�c}�+8�N�����_̯>��Uz��A��K� �ϻq��S��X�r3��-�"XK�J��AJbgS����ٿج��\9�	��a��+˻�e\�'�G�&�r�,��'�_��+;���cc؋H��KvBr���R���]-uZ����a��㒂mw~�j׌QI��Yu]z��rp��#��?�!#�]�2�?�k��D�dB���\��r���!���6\䕁�7/y�d^��Qb:��s��1�n��$����߂��V��Z�-��]�x#�?�S�+ZvK�C���a���)5j;
� f4�
�D�Ci���^�]�7��<s�VLA��Dܩ%�{,,��2�K�� �n�<�s3�7I|2r6It2���\�%�_�{h��ʢ�}���*X���.�{�`�߱�BM[�׺�{���"�qEUG_��:�v�7��J� �J�E� ��w��E]���U��;�{�n�]�9��+٪1g����*%��	p�����wk:S�;���tm^��x�mO�U��[��K��q^��ՇY¾%n���II����(͝:�0�\���B�z� �Uoԅ$+ߎ
�Æ�BpX�>�F����B��GyE��L\��dqxcU>������]Ļᒸ]2��"����5*�Ց~�4J��h�ؠ�l)V���7�ߡJS���+@��!��n� n���2V�:5�$��bs�r�mdS�� S��]�&ꮵ��	��[�E\6٦�b%��o�E8��rp��3A�Xt�®'��8��rr�(W~��'s�TtE2.�q��]�RCj�
-�n5�������E��!j�&l�f����������i8�+���j��?~H�/\���ty�_����nB���bM`Ez�%!6��Ű:���dӍ�νʒX۳I��M��4��F�۪kނl���0]���i^�j	�tv� ��v��wV�u�D�Jb��;�Wș��j\�#n����~Ȫ��+�?�a�+H#vV�ǿbPt����}�	X��f����1�e�M����ȷ��d�n&�v�!B�䝷
%Q��p"R�\~����+*�v����,O[���� �P��B�H�j�\��+�v� ҆�&����U6���e��M��ry������������߳6��$�"���S���!t/L�	u����{���`l܍͉��U�f��4�jF�U6��6��}�r�7Y�Ɍ|��������-��f���_`���z��&X�2��q2ǻ9�Ȟ`�8'���Z���9M����9�w!"\�1�qP�VU�PČ�Jr�)�0��/s��D�em�s�arQ�9L�j�q�(�e�r�=���/o�.����aE$l?��1�"�����2$wF.Xk،�ʑ�3�E��9�9[/��Je�� ��lF�AA��|�:��ْ-�_/��D��zv�ppq�mUpT�2&|DE��v�L�W%�^Y6_��o.��Ѻ�N�Oa!�������8�\���}�9���	�(��K&�8��
�o�%K�8D8D�%z��"��HA�I�Yښ(M��p5��	�P���Wݻ�vj�Q~�|~�s��v"6�K���/U��ܖ�/\"D�5[b$u��s�E������Q�1;���2�O����Po�%?�a�8_�-s�I��pM��+� ʥ'_��&�PJ�?y��/;)�kNó5����x��q�$l�.�D�a�>YT�A?�v_�5��$��͍�#%-�~���3���N�ߑb^�숻��nT���跮�J��5DۆU�U�t� $Y	Q�؈���d�M���	W�^A���#���7$9&�ȴo*Om�E��d�2�UB�\�6�;����\��N�A8:l����XS;6ذ����2,�~J�BY�v7$�,"b��T��`���P�ɐ��7r%��'IE���9o����M��థ�� C���+�O��&��X�]q�:��*+��Z-�'�L5��ee���HȫZ��И:�:�m����. �Z�$�L�)C)����S�D7^�pI=����#�"��v��L���ڭǱ�X�m���"T��z28P$��,'O�e�}�Di�����ob-PӬ�Cq,��:3�9�z�n"�9��Z̐�B�(����ADw)d4F�ؽ����$��{�V�dX���� q6�K��]|�(�AZik�*?q�;�Iia��H�7p�]ؗ�5HI��X�� �d���t��'%�%�[��Sw�L��,-�9.�Ѝ]�<��"�l��W�Ȟ4N�"9#�?]�m�	�1�B1�O��Lx?�,�"���v�SV*���A3�B+&�%q�.�b,�H"�N�Bͺ`R�E�1��nM��
z��TBT��5^��v4���&� �N��+��I�)�6d�)�,���&�>M��8}p@�]���c��i�c�Q�H,E(�q���W}ȯ���s��[K�n\Ql�!���Aێb$${1���}��c*vE�b0q�V��.�!){(���Ԙ���肟�[[s*l�#����r|A9'>»��,Έ\���"�𴟵�%�D��c:����*�qx[��)��F��|��=���ȗ9BV���).�4N�(Pe�p�6&�� ��s�$T���2l�?�P���H��PJu!�J�J4�D�6¾F.��lgJ��_�g5�ܗM{�;���Sw]S_�J)ެz��ѕ)��Yf� ���a.^�F��$����Ty�{M�#8�Z��I�ˮvwܬ��Q��eyos2��p%��zE
Ԕ
9�'�fTV���.�b������W{uO؜�TN�4kFW�Q�+^�'��N�bX�=��t�x�B�C���tCr�<	uW�	�Tݍ�H,���wv�%�{t8���1`a�%B�.�X]��N�0b^E��%�J�,Y�v�� ����,����7w$4.P��m!}�FT���M��jF�H����еK�� ���J\�ͻ�Od�Ee���Y;�{�B�s�RL�( �0g��&Å_r�D,l�ZI�N=5*5����k��X�}��77<�)���y|4rdͪn��9���΋rgM�U��!���+� l?�@�'����ۅ�oj(�#yJw{��e����{$�+��6*�_`��֍����cO��%EQ"w0������K1=-u�2�S�*� ���YO�Ll�܆����#��Bؑ�4/D}F1Ɛ�1�c��'Y'JZG�w����%�͑'xw���p8�n�mbl�{#u#6)	rL|���Đ��Y�u��.7q+�KC�'D����i^��:$ٛ� ��'�x����cb�����%�Mo��\��ւ$S�tcCC��_�]�h=��//�~�֏��{/w�h��n�x�I̋�ʱ�?�I���ϙ(A1>K�*��4d��z�&óưA=Q*rx)M2����� ��O���B.�cd�*O�~�R޸'ԍd[Pt��}Zvi~��{�����%snt� � !��s�Po��t�i��ȵQd�i,ƄX{��4I�C$i��k#�=�������)� �^)�UÿR�N��vԪ��e����+^���8*_8�K��mtY_���ȧ���&R��B#�{���1�'������8�z�#���&�ܒst![�g�,g�e�|\�¥��ĥ�X�B�~H��� ᝉ.�!=�k\�%�7)DM݄��i2C(�rT�#X�?fD�-]]���I�ߝe1��ڌ�djج��%���'f�l�U&4����*K�O����I�61�����F��]u�ލ���}�Bbܝ?�!~�t�.���Y�}�edT�W��KI�}�iꟼ�"ڱ�zN�#тI��Ÿ�c�����#M���n��Kw�]�N^�d��g�)� 
С}�j�u]��A]����Ϥ�D���K+Ц��� iOVŅ&��](��R�j򈧦	�zk��j2RLШSį^=4ҟiB���ބ�'�OV��(�z�b����ʺ�^�ĽI���$EP���O��>�w>��K�FF�Qӓ=���F�C�C�˯�Jdw�Z/D��A$z&��'#X�� %�p��0��r{\���Y]Q,$}�':��s�Z�� A�6м�:Gط��}�i���Q��M� �)�/��OٽoF����ϡ$z$i���知A,�Ln��z�H�D}U5
�I�	�u�Dj$�XX�����#��CnE���/�Ĝ���#�4�v,���$�J�#�������b��hD�'xND���N��ۅ��0�rl-67�u����� �#z�=�:&@�iH����g��[T{<�O~L>j���]�\[<+�y�_$j�#�g���M��ݽ�C�H�����'�2q&�^�/��ϫ%"��nG�SSj&��R8�\�{��!��^��I�=(b��� �	Xɷc���2Y_��HKcD�+Tm�$܋	�4i��_VtO�jʍ�hx�u�*�� "��ԜY7��:k(�������W�+Ҥ��O�:��Y���i��M������x���Z�\��t�!}\��c��>��(��-�N����|��#�$��qR�R��5�'	C��e�� Iܥ��ԟ�(�����ˣh]K'7-j��R)��N�>����X�5�CՎ���QQ���_$���2˒�`�3�=��z�$�qԊ�6��,�
з[�s�V�"I��cM:'�f��.�`��j6���K�� U� �/�,�4�a��4{�?`�J�l?�)SM9B�m������w�%ԭ�;�w��$�NOu�Q[}�c}�Z�eb0��4l�^���.\���D!h�'�ϥfL�!,+�䃳�OF+���o#ץ�̹�/E80��>	�S�u�^K/x�pIO�!)ȎD-��
![E�*VhT}?�"�]q3�6�;w�+��Im�F�$&Q�X��~��1�X����Y%s���1>���Q�d�� Ӱ��9�B,߱v ���$��%�+Y!8��+@�_�U*ީJ^h���Jz	�~�Sk�/H��1�"��R�	ba��_�Mڢ���]�]�z�ʍ����I9=��� ꅢ�uhn�H9;�!9,�^})���zT�J����-I	�5H���U�9�2�LG�� D������*�L1��n4�(���,��_� �
*�|�rD��x�ݒ�J�m�Ĭ�㐰����i	&E���4ZI#�H��<�vy;_c,R6^� ]&ڂr��nS~���I��3���!��+ ��}G:U�[�j���Q=l��:����6]��D��S�l�F�]У77y���Zm)U"�S��$�G�$Ⱥ"�c1Q�։�ԁ��NDO���ʻ�Q/�'�i)Ӛ.�E%��?aㆪ!���VƠJ��K�E5PL%��ҁx*7�ӎ*��p����(N+��%�'�.���OI&���!z���F�N>��w?�m�7k�$ʨ�S4�' �d��!��D��B��*]��]<�!-�ڸ�qL���٭�w(pN�b��݉G�zK$�a�O��&��6�#V�0n���B�rG�t��1�*҉�H�rT��b3�W���r��!QD�N��[��`�;��Ԥ�5;�)3����
���~K��a��&r),��N�I-�ˮ��̛��B�hB�h�;����j�P#$s�K��:N�"Qmk�dm8�\]�GNN��ӭ�+%D���h&'Fi���\*6$�_Ai%V�UJ�!T�]�fww�H�畜�PBNJ�%�^�OD7Bz���ֈBY��H����*F�ԱS,^��t��:YM*BR� C���b�$Kg/ݪ���ݜ�H�V�;�[�#p��-�(�{Pcq4�y�|��墙8��b�߰��>�,�r2rXD�&GD�#�# �}�}���~~���4�MӃ��r����vD���T�u+���.X"P(�!D�1���g"N��[=���3���-%%�OO$������0�/CK<�C!=v-�PO�5t��l�Z�R{r#[��{����M6
'��	�*?�TY����۹#wAl���U�5kz�1ꟿ\	�0%�!i$�tB�����ᅄ�Ϫt���6�C�pnKO*�A,B<� �%�KF�H$���$ɏ���5�����>�OY]H���oD��Ȃ�f�����'X��x�
C�h{A:E?�W�z"	$ZI� J>��_.��=�Ϫ�o���}��h�F���uԍ`�D��#b�[Y�����<�֢$�X»A+z�nN~�k�*�:ԧOL�U�-�(�� ��#v@����ԝ"�J���oLi]$�D� Ýߢ}00�%��x�?aR�ДW�])�J|i��Bȵ��4��0��$�V�����QB�I~��oL�h�9�!�M�2�		m��ePT�/�R��F�ѡ�!/A#���ѻTB4$��2�_��%Z�J�+�ZW�I� ����0N�A:1��$��t��J�
��+�AN��P�1�Ѳt�#Ka�y�������_�1�4=KY�00���GKn%<�S�lN�+�J�+� 24�"B'Ҙ��O����Vc�/�$kWO���Ϧ4�tk�@�}�� �B5�:B]`�Ԕ��N��*�g�'U되�tc#��$C$H��W���u���H�B2/�-�u��Q;�T9'Z�Z�� ��+�Xu�:G�=R�[����G�X�D�䟦����4c�'�$�/�PK��>�蟥�D?Ӎc��=
E�Y�~��oO�#�"j'��	ѝ������ jO���#&���1����	�(�(�"�?E_�{�q닢�/�?F}s�*�G��0��)���\$�,�\���)�`�D$9��m�t����N����f��

:���1��¬��!(կ������c�F����M~����$9ѐ���/LiG�:Ћ	��@�"}4$��'���;z��O�HW�b� KK���t�{?D�M( i�~�����L�h@��	�8"���3�k$h�I�ֈHt7�(���~Hֺ@��\�}ю��U,	�C��m��8�ďL�%
C� �$�H�{��А�&�)�Cv����>��YF�!�΃�2G����:I��Y �+���N�cY
.'I���*�F��=�W�k����� �!��aשd
Z�K#�?s ��(�'�O������zcT�Az�V��ˮ9"��I.��}t��F��q�A?kPm^M��iO>�$�B=;�s�Lz���4�H)��ϢH�4k�Ƒ��֓����1�X�Ŀ�������)eU��A����?G�+�NI�}z�6�7��\IRdmᑪf,�
�	_�5�\lOB	 Iz�iAg�F��]Q�����ZÜ�iks�?P���&�Srm��'H�4}�y]Ъ^�6w�S:ej���.� ��F�bx2%�ƕQ6���T'GtB� �p"�rk��t�O�(�؊��O��L��ë�+	��r��J�RQ�uUk����b�B��C�hPB��,N/-
S�,��p�44���K���WBMm�v8��I��䇤zoMW�	\�rH�>�C���鰜E�Q��=PH�pPiI�顢p:�7����Q�����q��aX�7��J���
}�3^��b�l�	��ItJd�j,T_���,.'Y+'\�3�J����!���D�4��*�� �e8��L׫�S��؃a�t�P)�~��{H���$�붳oS$���)%��u��ŵ���^xA0��M}QTM�n,�%G��1��<��w���F�O,B��ɱ�\	-FIq�F��Lڍ��D׀�w'��i{�&r��٫�}�$�>})��8�Q�Ș۩x�}	S	�Dm!h�T�,��r�5�R�uNT��V�WIŉ�ލ���>��� ?!�؛��~�9� �c�8F$��HB�m�x
tSR�Oz�����]=�v��-�|&Z��2՟��Rԟ
����t�Ip'�7~=.w���:)�n]n���%7�
;�2RLN)n��&�$	@Y��
�B8s'������'�̜}:�G�eh����#\�A7�&�bB�O�(��Bv��4�u��?�� "?!��߆�o�_KQ��(bC��Q�M��IE8EQEI9�Ku��������z�Ֆ��Ֆ�����M NwY��I)�Sݧ�-���ԗK�P�?}����m��~�p��������c&�0�w��q��eyۍ��ܦH���F�ZQr�wS@�)�۠B��jiۨ@,;��!>�7F��:o�K�����5�:m���ޒ�-�`�/Cp����8`(!�G�� ?�Ĕ.I-��ŵ�Ч� r$�_U��~�H�
�#��(�7���[J}�z��ү�Z2���iB�^�S舘˕��C�[�dF���z.D�����¹F_ЋZ[��?�їҾ�ҟ�����3���� ��6oI���+� ���]�s�z宫�ۗ����lc�_K��½���� �Mh\�_M
/��"�?�;�+�ף��� g����b_���OR��/��x�?gث�R�io�_J3�|�h�}Y��H_/���J�)(�� �r�=d�ž�S��W�	��9]���n��o^��hIB��~�ː�,[K}X6�%?�Of���
�%9'�][Q>{����䜶t�m��'[�I�^(����֌���b�[�?FhL���Jt+���4m�Ncs9?��v��B�r�v�c�	�u�bÓ�PR�=�
�}IKﯭr���ҋK}Ob3�5�l��JcMz$�/ ��&٢\	�|��Dj����2�u�:�4�E-`��m��k���:QN� }}n\��,[J--�l�H�����B���X�����
��)���daL�d_%O�>²CD�/$y�ȅ^§�d_���(�HkKim,?�n!�V+��}��a��;4�m�2Ri��,��%e]�6��	!��g�u(W��}�UkeR��Lt������EW���?�?���� 6�2/l<4�Ʈ5��73U�i�4�c&��E�y1c	m�-}�).
�'B����l/����ը�^Q�m06{+Q&��H�E,�d�bBr�~�	nHN� ����&J�,X��������H꯱�A!���,��鏡^�`�43�f��)�����풍���Et,"Z��I�Y_.�j����_-� �#��^�1Kt~�M�� ��(� 	%�nF�q�܃���`p��{}o�,X�b�C[���U�:�������,AY|$��<��N��{j�^�=�8�$�rĕW"Jq�M��}�Y؆����L��(�NW���J�(��]y*GWRT:�S
�h�_�qH�-�
��+���ܶZb�f�����{ȸx�:�)��o5Q�a2��\_�6�U�t+�r���&,KSB��J��ݬP���.��
�F�-L�Jb�?trz�����:a�G�dNZuJ:��E�V�~����8�r	����Xjy�(�c�6���~�6`I��K� �D�(���4u*�n�B�n��uc�&��B���U�)��I.����m]�=�U�W��ߨ���q�
��C��[��7�>��?�u\п�_E^���b�Ey������ ��㥚��J�zy���=�IN��uB���<VӸQwC\�zn*�td{�u��U�!�5��������{tCU�)6�\/t�.jY�J'�wD�hy�6Ǥ�輙c�Th���5~�g��9�.VS��_������H`f�%�<|�*���-اUa�_�X�eĉ)�_�WJ�ʙ{�J���􏕊C��XPՃ򾈻:|���a_����Ce�}����W���,D ������nR[�h��K��
{+�s
�φ�Yãapn�iw�@����m���l�)�W}D���>����ѵ<+$�sK�w��|�ɇQ��#�:��t�%��y��o��p\���/І���9EE��dp�@�'�����Lȟc�;}��.V�[�*���	is��O��IDn( p����d/,	R��!�l]��O�{�j�+IR��[{"Q��/<�J�$��G�!��z��f����-�(�,X��	�G�Y��\�u�WؾOlU%��6�� 7Y&�v�L����\C�y��2iQ����S��� �l0��3�A~���a����g��)*\4<Г2[��$����VxmvAX��2*�U���IK(���MU]K��®0S��#:TÆ*d��k��(��~D�qx�+w
��� �k�"���+�W3w��/wf���o�¢aO��!B娆� !mҡ׆���E�;.¶_�D����Jj5��d��!*$({���ƟV~�����z(,Q-�BBޢ$na�X�$�	� �e��a����"٩T��*��GJh�'�^�Sl����iϱ=��T!肆Hv�B�i�	ʈ]J�9*����>F�I�r7MP��$� ����n��)I������3��H���,
��'~��dn�0����`��+P����"��C�f���7^��Eu��<4��a���ڢ�tP"wU��*��7��
]��J�0P��+�*Q��������Nh@�?�$�\%����6ad�K/ �����Wh����3�cJ2�*�蠱DX�ң��b\R��[��.^�PL/a�������r~J��q��t�x�E��!��8|�q�B�q-�$n�T��8�i�!�1�kI���7�3�7aCF��[�Y�:怬�e�+�|��%����	Id�!E&�-{���I���߹r�#��_�	{vɽ�m������@���R�����Y���1lir�+�?� [�=���ȒӨ�D[W�K#|K~�d�X%O�+���ﲓ��¼1�$M�ї^7 z�u�eS��RI�[G\+���qȫu}F��a�n�O?F�'Y�~�)�%]}(�֍4��'�h��~�?e��)�MZ\���T��V���s«�\�k`I36�ݱt&�J��`�yN�����`Q�����RS����J��A�'���9��V�]�D�����>�� �B*��.e�
��	���:�E{����A�D�� 
i�Wm�v�-��C�'�]$����j�"i�Q
�IT-�\}��6Ҟ�3re�3�*$C?��X�L-�anJ�*/��U��*��ߒ�˺0��(TI�^�-�μ�oG?R'K���,Q-��G)
��2(9!w��*�BY0�a2�O�D~�����������!���`��HI�iYQs��Z�0}V<���T���ha[�e����P.���~�!:S�x�N@Kg��<�v�N�E_���7V�K��\s\�OÖJ��)�!��t$c��d�g��\����:���­��kZ��?¤ʎ�(6�T�ڨ�������
�)N�R�.�HS��m�ގ[����+��*ڊz	�*�<Y	��������nrR�:�rO������SJ��[��&*+�UKC��Su�0�Tm�vO+"i�X���/���W��K���`�;j��Tt��[��ex�+V%ql��'IO{��d\���h{75� �Gq'�~B���0����Tj���CN˧�[�O�4�d����17�O���ɐ�
��ͷ�[�R��A��� ��S�|$��K?sЫ��������~?kR�J?���B�r���rn˞F�f0�h���
����,��j�V�
r�m�J�@��~[����(���NNNNNI�:T���WZz�4SE��gY�"u��h�x�	]=�w_��/��x2�s`��hӣ��t8UZ�����Pt��N��v<���M8����JE����0��?��yA��Ɗ��crhZR�P!+*(~D����c�1�-�y/��:_�?�4�%��m�`���_�i���+p��.G/���(�V���a�,��	����a�m��v�Q6EQ{��ߩ��2ZCTm彇y�Cc��d���h�:J�� <��T��Rnr{�g�0
=�m:���d�[�d���LB~��/\���z�H�t�k����*�2��)�%J�5����5��2��
��	���[�Y+tv��Kc_xK�S�w�V�wئ+sabI��}m�RH��/(9YI�*	=���u�NE���������$����� �aw����A.�w�����,/�Hm%��nnwG��k-]+�2��i���D��	�g���@X}dXU�7fV&q��帪�$���eP�G�،��~��b�)��qW�%P�D(�̌P5�<>䴡oF�]Q�A7�[��A�t�IQ	NŃ&Č7ܚ��t����#q�.��u��rއ�^EX��O��^M�����{����6���⍉����hAm�	����}��QJ��8;�U䰉bŵ
MSS
'ܣ���ZNH��m��M�9��d9��/3�'�m�Ԡl)fw+�\Q	芊록��d��q1ʫ�(ю���y�\�~@Ơ���Xo�sACh�f����������x5���?�8˹p�زr��6�ٮ�jJRw��g�<�Er���%T�3�A,*�Mĕe]��AJH8�6�y펡5�B>Ge7�8�z�[���*��k�#J1.��u#�܏���Ch�ؤ�x�� ��� ���n%��j'�b}�p#C���*{���]g�kɴ6W��>M�o�o^H�y&���Q�=���`T�S�wGi�@��Y�����wQ=T�S�x��W7��3��>��Q.�&ς�: .�y}�_Eg*��$L�!$-��d����5ܡ�S������[�Q/.��)�Og�q5uV�����O8��Oa�?�ΐW�h9��S�uN��oF���m%��5_�\�n��[�����t�1&�o���rxH���6���d�V_�����.
St�ߨ�'�C����W_�ȜvM{�����	Qd\��d��c�a��'�����}��EKka�L�����t��"�=)��T�i�����g��� ��Y�ܺ���ٔ$:���BUЃ�3t�k�
��.�߁ۻr,H"Yxkn�T�˻�Ad��¬[����׬5��$�i�v@1� ��99��=VB���Å|��/��
�ر��v&�#�*J��Rpl1�|�n�9�̌�T��?"b���t��Dܪ��O��!7�^ �nW+��=��%a�§�!]r�`s&�^Y0x!�V�g�F�'�*��}�%TUh�6ۂ��e��jՃ`�%��[���(u�ٸ�Ҕ�l?��&��������WҶ�I:XK�\��D-���Qd-�����
��ա�5�&g&uH�{:�3�����z���n��GnәO����|&�L��Į-@^�-T.yB�����g�: �q�@l��yf��ED)�؂I���w�a�wX�P�'�,�\����s��	Y	�=plC���w7� L1���r��$�{	�u[�K����Tl|��O2��R4�X����՛f�7�ep�4J�Ų:� A`���P0N�naщ��I�4�����)t��B����%"���$�Vϑ��N��#T-+��P  T�GAF�E�A����AB�0�Z��͕#,�E'�ȚJ4ᲊ8(����U_�J
f�u	�4�!a`i^k�W4���~�*�9a�ȗ�T0��� X���W	c�l:�l�"P���W������$���w��I��D�Ϥ�۵��CU���9�z��ʦ`����"W�%��怜J���Qߣ"�u���i�T��c�Z%O�$S�JǘW�S(KȚ����N0�N�BݶnMЯ��pl�+	iT]ձlEb������>Rƽ6�Q�(h�E���IBW�
�#QI��ET�RKV�� ��2nB���%�Ob�uՎhSZ� �(�ED��˹���r�=��U�܁D���#���L�7h������>4��~Z� �L;�s�w������eA&ÆQ�/q��5���c'Dr�|��ְ�k�����"�\Su�=�J�,��P��� ���hnH�j@�%!/2�V��Y6&�dVm����׎��D�h'([Q�n��Q�^£S|����  n�Dc��w�y:~�����ʁm���⋱O�}���E
h�P� �p���w"��k܍�*�
/���\��P's�R��;��=�ĄQf��T]�e��h���d��ta:���D�n.-�{�|C%QN�s�!.��K�B�5������nS����L֔;�ճ��ކ�^aj��I�7S�F�܍�^1:���E(&��o�tb���)*g_Є����G> �?��I,��|�D�o�a��QR�Q0��Ѹ�^`x�����(3���gh��<������������I7hB]���<���5Ĉ�M?�EHآP5�؊�{�$���b9��[�I*�ed"�w5�]�䪯9����Iu=�cbm�����9ك�� �k�B�M���wɱﱿ��7_��%�h�$\�Ĺ%5$�+Rj�&�J"�.H淄���aV��\\��[FgT�1��_Ap6�f��!
��j�"w���������鲹*�W��`�Ĺ���'fd^��I����W6Kvn찪���;��i���y�t�&K�	m.r-Ÿ��Z��"�E����A���)`����_)%�Pd%^J�����Hʘ.�H��]��2�Z��YĿ�!�վD�T'U垂rt�xl�d�Q؁�\T�b~�]��O�V&�:����蒓l5�_^���Z���|q��Z�h�U4�3�"t]Q��ȜP�&hچG�R�r�ɪ�N�䂙�nz`sjH���"&��"pTM&$������b��I\ɥb�D��H��j'�9�b
�{�J�mN�R��[}'�:Dt��#����E
���)���I��Dɟ�kE��Mm�c��������9���F6�U�c��o�KuB\1U	�pa:�6t���J��� #O>��"�tD��냆B���FQT����X�'�X�]d\�`XB�vC+|T8!)�J���S���ap\��Y�?t;&�N$)N�:Uw�EF�#*D�S�:��U?�wo�{���*n�4���_}/�P���ڡ! �&�-���	�'E
X�p=�"6[%�[��Q(C�J�����/�#r��qŝŕ���QM��w^�"#E~��h��e�6�XWǪ��F��t����blB�R���2�L��w$P.�m
	`1��`�nَ�+�0�?���R4TN̜ԥ�2xQ�K}�B��nqH)�K���WB�.�������U>EjR�-�~�P��
����O����.�j���z:�W"�:���z i�Qا�E�U�P�жڨd���[H���v]�7��.�čCm�Fsl� b�Ř�C}v�U3�����%��,FM���<�ed	N;"��8�2L5U����_�1P��d�d���@Ԫ�B�F8�FF�t���2����WܛPw���r�M��62_���E����
��"���3)	{d�)W�=�D'��$���c��d䜜�����SZh��.����WԢ)>�1��6�䝁���yF�7c�$C~�ͫk��sS_%Ց�ԗ'Q�gEʺ�c�+�`v�q�(4��1�s�0����h�aGM��S�|`�R92��D�n��>t$��s�@��H�x�a�A.'��Wd� Chj�`n��/�;k��L�����F�B^B]'�1imY|��+E���"���й>F��=9:	֤�B��l����$*�B҇�WԠ��p-�1����y�)*�My����%	�t*���¿�q"�א��M���d:պ�$��6	������Τ��)ˑM��T�&%D8ǹ
Xm�X�1����L���B�r�cp����$��%Қ�$�r�R�j�cJ��.�ȷ\���c1�C*�`�%&�ຬ�ė���a"еd�7GF'��v	!��4�w�cv�؎��N�r[J"�y�GZ�P��Bqn�� �*�D�HLF�nA$+��#��Ov�����d���;=ʄ�c���=� ��7�6(��l0��éb4s�&�B�����u&eٿ!m��<ad�I�P�&����vQ
�Mv3���T1Ζ`�\���hS�-�v��\L��d���	�Eϑ�r�$B�y��W'�*���{�(�x���l->�z���CwD(���u7\,{���D�o\;?a�>�e�ꜛ	�����ob��o\i��d%Ƌq%�DA&���=y�{�Yڦ`��'#����iC-�Օ[��y��:.&��U|�I�K��1�yhT'B y��N�c����_�����~[���B�D��$��d��1Wl�����R��	��Cp�x2I��z�y#
<�Cq:�5tHn,����t�����}O�mJ�Ȉ� l��C�8J�r�
G���v�����4�|� j�Ls,K;̒���*��$���*X��-��$b'M2R������
�]I�9�M,d,@bQ"�kbt�O��y!a�y%���v���rh��*�һ�j!���|����[��X���%K�vĂ����	�5�P��C �a:�����R�F�)6�Ԩ؃dX�D��ǁɼ���S�+u%"j8wCIT.qTj��<�4��;�gd� T_ٻ
���f�4��)R��C�$$�\'n��K<����Kx޺2�(��Al!PA�,�Q����F+�$t��� h��fw0cU,�*��NMPj,����!��h�Y+�2��tHT8� ����B5%V�W�-q�*�������&����H<����%�X�B��7��n(p��)i	��p�Pi�Hd<��ב$���ldL��t���6;
��.�+l�>�X�BE��>���,{�`���5P�	-Ԣ�/L&Jdw�RF	 Q�&,p%_�y�VBYD�E5w��Q�G��/�c�k�ʑT��5������?i%G#��B���:
�R1T��1:������)B݉l�LfI|�"���E,�	C%Hڇ�H�&�P�+&H-*��<��t+�O(c���?�a�/{y+
�`l����h�3����J�[��*�S���zѓ$�Q��b�6*hU�˶_S���X��_��P΍�oވh��'=���KW�d��X��G��I'����Ee܈�ZtI#��}j���۹(C�� �&.�2�&�X'sX�a���m���}D��D��P��5��\�V&V�8 ��3��&AAa"�H�f��q<i`�D!zV�dQ|	*�2�lJ�E_s�n.(b�q7-�8�n[���b���+H�A�%�L���T�uH��XA"��37|?$5k]?��دG,�Yݲ~O؟��`�%�l�l�V�j"vJ�E��jHu.�6�؂{R}�rgΔh�%�(k�'-�腶�GS��iϡw��.�65o7*�q�I�'�/r$SA5�&o�"��nJ\-�#��WY�x[�_*_��\q���*�]�	��Bm���|�d���3vN�O8X[b�/=Gd��K��b=���KpB���!�� ;�li,�P���+J��Ί�%#�0��7��#��Ǥ�Wt�Y�����d8T�6!�:��:5��j&C�F:N����cq�JU"a�a�*)�u���zS&{�ٷ��� �*�8o�]�ԣyn�܄�Ȕ�I/H;=N�Ǫ	%�!���F���	�4=S��v(	~��'�lppN��TP�'Bu%@�%�A��U���O�^wᵂ������	G.��U2X,� �����4�P^�m$K��ƈ�]'��IT6�Х�Q�' �Jf6NM�����'�Ǣ��n��x
=2�;��(7q'y����!�OQXhl�$�N>DM[��*J�(�|�إ��B�!��ԳVb���Tӡ5�;�	5�"ՊM��z���ܕ��2	��)�,AMfb:#���o�ŲR.�(��TX�)���J��ؑB�Z��'H$�ĵB ܑ�D^��0&��7+���z*^7Tme�Jt�ZYȡ�g!*��Sp�!X9�����`+�*�%PQ[�?���#�u�"s3ꮐCld�IBH'X�
��t�����I&4Hq#��X��AQf�۔��6��%�{� ���4��9��ȕTP��D��,�T�J���E��P-�b;���V9�)u���.N��tGF6FfHVZ�
�~�D4�� \��-*t&R2<�أ����dd�bd��U��L�������=��sGQ�D�B�3�`�����y�mވ��td#M�n%������*�r�:�×�#�b9s�d���p�Sg�䕮äI���yԖ�bn�p9Hi�yT8HO�hCa9���·�>�n=G饆J���
2��*C:P�5��*o2>]L��_J�9��T7Ң3DW��ከ�f��U�&�����%(b�,5^�NYu�$�}<��]Ư]7��ErLK��ҨN�Z!V ���{�;�V
.�B*ZA%_0�◹�չ#�pQ�IJQ�ǀ]˕d_cL��b2�<d��AA.
	w�#���%�cьdg	J��a�~���h��<���I� j��:��ы�X����R��"�W̱��	��x-Q�֨�%����<�̈`�c^�a��#�S�l�%ܱ˙!h�Hs}aѓ+���#��D�t4k�pB���mf}�Ȃ	T��C;#(F�hyX���i+�4�,P��Ccn��[�䓠�#��B*���L���7�r*��)E�*�tB\S	�D�ѩFw��C%򋬸-�/#��e%ȡ��m	X�Y����h,-�!&)()�cC�M��T�ES& ���N�:U"��Oҍ]�>�}P4䩓c�w����
�e��z�]]�u�	u��:�zF2��ة�h�
WLh{i
ITjq�7
��-�(�Y���ё,2�*�CH�eN�Ģ%d���Ϣ	�RX�-oH�d4�,:R�(ȥՊ꣑��5��)6�DD}Di2�?�p����@�H(lrW��|C��2�O����	�H(WI�F�;D|�{��j^�9i��gm���������Wk8G�W�l��lox$1�o�<h����^�H�X�*<��N�~G
g�Ϧ_J(eGYC"�(2L6 ܏�#pt��sD�n��>���+������� ڃQw)���هF������ڪq&YBWj��j_�y�؏�d� ��$"tI1a����W��e�Q�R�m������K3����͸����󴿖��pU1�a�0�~������K�	-]o�Q.Bv_��A\��n��g�-�+T����Fd~O��j��"k��G� ����*�B)��j�=�H֗CJ#�,MMhS#or�U<�T��#��gBʪ��6� 6-�
��01�Ѕp4������,Y��.Pª��̸ꢂޕԶEU"ݒ��KV)9\����?�9=�t� ���a�v�+u�9��}š�s�ZOj�� 2bEŤ�\��tCdɡ�"�H��kF�i��	�j�H�>�����H�	Pm^}s�z`N��&�:t|�2%�99[��Ʉ�q~|���R�<��gN�/U�~B�UDҘ�d'�'c-JD	j�kv�`����ЮXØK�{�_P���Dc� zv!��d�[�c�F#�y�{		�c`��B0lI;�1��!���6#x��ԦP����:1���z�H'��PN��.��	x��Ex��v�@F�-'3�N�z��n����l�t�Bx!�~�[|� � ��p�=S�LϤ�Ё%JBD��*i�(Dk>�OןDPE�f$��'@�1�6P$ļ	`�;Yp喌0�*N�3"�$��a�R��w7A:%ϡ�D�	!%^x˖� Y(t��⪠��J\�Wo��6��&�c���E)�X���d�H8
���s����\�2-bZT*�{/� �Q	mEMĪ�Q��A�1���O�ù-䚏"�S�`t(&����I�.�!4!	d�)���\�-�������N�c���2�K �q�6bIR�RB��t �RsT+d�A!А�7N^R�C�j@�kx[�����r1(�YE:IBNu�h0�G���(�lSO�� �P��>�)B>�Isxre
�V`a7b��X"�ȓ��	"�dj�6�4�b�z*%�*��@�m�����ԕ�#V��%��D&�/0�M`�b,uq���Qn��®��)A��9p��ԡs� ���A&D.�>7��H� �� � �jUa�Q"�[��e6o�T7p>�CHӝ'Y�S�&/�B��bx!i��,-���݇(�b[ȝH��6��C�/�6'V2��Յn�3�ܤ�"h��j�H�ـ�x�? �$��j\�JVld��f�ѡ#�@��->^Y��agE��
���ӫ"��Jn22�0Q����T��q�����EN���F���#��%،$�lk��d[\u`��"ҫ"��XBT�(��d��.�m�7PJ�iR;I�3R��9X� �R=�n�B4�؎��oZy��,�"u�Tvb�cd�e�"��\���"�U�|�C,�s��`	3� m[�)��z\���Tn� "�Y��Ntd��G�&D�&`L��	)P%t!:'���c��D�h.v%�BC�܍�W��%�1����L�n���I�J���\�qQ5s��I�ӷr���#��Aܙ��9UwP2��]C��dTͺjOCK��@�п���
S}��p �ݞx��ح��M������[j���E�ãd�ߦu��W�%��L�s��A�����o,����O"��� j�E������Ki�K�@�B�D�t�%-�m�Z�r�$E]��*R�o�2���S-�T`qA�G��PՕ�`�ܓ�Y>otQ����X*w-�wV*��vD�H��X��t2n�C����0S��Aq1uLV�ژ�#��Bc�\hM�70KE�((S<H�NSm%��mP���7/�t	[��� ����K-�
/"mnd��ˈ-4Sv��s�ƅ,Jl��q�V�7E��,�;�Ϩv���<E#r���L�Q�;8!n��"M5Ш��J��Y�G������,��-�
F�Tm�!�uTR�ojGy��Ta��	R�<|�3��E��H�h�7/�O��?C��K]�櫿�R��H�	B�
jz�ָ�wt�RKn�/�m��n[}EYR�g	��%%�	�\��OqA�"�R���4,��}��q���P�bYK&L��-�.�32'����QF8�����H�:OQ	�d<�&�Ԓ�!r�U'V&uș$�[�P6&�8&U��,u.��PV$MUE�m�>�I���M��4J!��qΖ�
�e���*����Y6<h�e�� ��B���h�%md�Ca=�����}$J�{�t%)ʎ��T�x?n�p�9[<I�bV�����D�Ѹ(�P�Q��T��ձ��4(I�'f&DT\TWp'�KZ�^�B�+Z���*��Tw%�EO�#�ݵXQ��-�ǃ��T��b����?�1��>�,�dU���1�D�@∐�ub:T�VZB	�)Q�'��������j���6<":��b�._��*���bHTK������ ��<)�|��D3���I\oG�&�{JJ$�t�m��9/]�RXcnƮ!�IZ�7B
ª�nË�h�$�%F�*��T)�i:- �m�!]�So�ޝ�o�5*�N��=�=(��N��}����*��j�|l1�>��I#�Ώr�EG�r$���5QM0U�5i	��JI!-n7��tj�,QMc)�5�d��6�]*�NC]L�����|*�=("���3�I�ػ�R���w/D">��E~�'�"(�
D��E��IXv�ܥ\�S��4��n+� ��\x�%4�H�$�(�:�R �,������rCh��z�I!	�`�\?D��
"��L�I:J�43Dt�*���z�U�!Z�J�m��p�h���q&
�G�u��t�V
�ķ*H|�u��9$��[� �e�E�~䓒_*	�����J�D��&t�?@�X��;��B��ڂ�ڃ\��	7r6{�M��ܫ�Ւi�Zj����i(���2�ݔ�'�Q�&�4�M!��1݂KȆ�Ҧ�Mg�%�fZ��u=���\j�(J���ʎ��>��7,�+M���dA���_�5M��i:B'X&r�d��'�c&H�RcH�(�8���m�B0�U䣧ѩR��:;cI:$�Vf�.bJh�*��*�A���s�~D�9����{e5�P��	�,;�'Y#I��ܱT(Z*G{%>-���x�(|�� �}:N�!��,Ӆ����! �:�Fäwv�(�#h�)L�N~D+>�*����!$�����=��$5!6�%�k�K�%G=m��}�ĉ�:	9����W#wC���F�$4Q��C��3����������NM��D������`�6,�F7(#�OB����
���}��8�C*BC���ؓ	K�h�c�<h�d)��4:Q-��=��%�J���.�Ԃu��B�g�iT�("��>�7���D��ZN����ꮿ�}r41�L����nP%TSB��bm�.�`Oe
�b�G=e��٭t���~BN�7�	�"M	ٸ'9�Ȯޏ��II������j��Ӎ"�B��#���sQ"hA1-��"*Av��*��UY��=�A�5Z�)	��G9c��
�A�C+�i@K�z ���#H�~��9#j�ZAp��3��`Bm�dNF�b��:1�y�L�%	���9\]��:��Ȟ�"G�Ke3Z�,]�4�-�}t���v��D�q�Y=$�*IBCQ���>�$�Dk�JK"Z\q%�vIK���!уٖt�R�Kcb�tH��T��l���$��5cZ�D}%�B�Lؒ5g���4�&���4�ҺƑ����žI����D.�%ԩG�˄�M&	|��'�R�Q�I�P촢Ҿ��-}�����v$I�\UI �K)������wp%����V�IEHp\���
2��N4�	$���GM��SI'B>��:G���!��Ƅ�\�ҏI I:�Ih2�&����"Y�D�9�\Di$F��t��������GW��'�ŴZ�6��$1.	IV4�4�dH\�����ICm��H��_�-�}�!!8��(;���_�t�KM��E�I5�,5�J��
�2W��ՠ��zL�S+��d�=T!�f�	F$k(҂����B5�B�H������9dh�&��m�Ĉsa%�*D��K�4�rR�!�<�Q<��:��)��n!�d� �1�$d�֨s�҃$�Q��V'H�F�6�?B	�����|��������f!e�M ��rT�FTW� �(%�9$*����p(N��"VIq�b�b�.H kV��(��(P��j����sh'�?Aj�1A�Stƥ�z�M%= �/j�]h*	*\8s�� OVs�}k�m{�u��"��أ PKr�I^��%bQ��U K��ܡ����Ď�"�(J#О�b����M��Q��C82��I��V�WHJ�P����!Ƹ�r8J:+ƨ+��A(�^�q),�d�R�$�V
�%`�h%��<Pr�kTD�N�R��Q[��CvNJ�����>��ui����Q��+]2IB�"�JL���*�rD����%[%�cI&!)�Q�3��-"��b�D���n�ɸ�.",-���(@Ғd�mI�e�"�q1�TBBn��dK�tZA:?��9�G��D"IT:��$���u7���5�i)t6�%�%Z��ө,H+Q`Q�X;!�T��J��MI	�N���&钋k��TpB��b
s�
�$�2�[B�#Òc���ܫ>�BeE��>��%,n���?D�'�\Ŏ�m6��d�T�Q���	`B("�3��*�8~�`d,Y
�;47��J��?�IiB��Ы|���^�JJ��@MR�.<��C��Z����x����8h�	�%�V�*���ԟQ�� �]"n���k�>���v�Dv�I�b#�]�[E��t�h��@Xž
J<�'�D1p.�L����So�q����-��IL��E�U�Pd�>L(p랂��#:Н�8��A�A"s�x%Bk��D`��a�MrF�O�DPl.,�D
!5��DOa%i
I �(�GՃr	#E�%)-���T�T��h%�	�
����f��P�yeB�Cڄ!c�ѐ��g�鋋��L��)��q��|��
QN�-��:Ib��	kF����t�24�S�#t5q}�K���$lL�qCX�����&y3��R��Ⱥ��B,�Lm(�[@�;��(�S�K�O���#r(4V�c�ƛ��O)L��M�Q	�
c�VJ��;`�D4bt�.ɸ��_AW�#w:���H=�i�v'iiI�(ߨ&Z�4N��6$m*�y�-����r-�N�%C�ȢSq�t�{����z	3+E6�P�t�Ԇ�Q:�G�9�8$w��M3�b:�q:��D�{h��MR
����'�n6��%���^�Ȝ�4�o�dPU'�a16�@G���U�'H�}im9 �tU*D-݇��yLԆP�W�HO�����n,K�dX��m5B^��HL�V�u,��Nv�iC�p>autĝ6��V�'��Ca.G]�b��ɬWbTy O�����C8_�Y{�Җ��$ڳ��P�����
t����&'��'`)���쨍�	U�%���	�l:��\���!R�b{�&����E��1��23:��mA,��i##I)A���[�C�����M:'z!q$��1�or�'���?~tE��̺�*{�k{�˥]&a�[�n��G$�`�\dY:�t"�(W�rq�䬔Mh�ظ�B�	VK1 G�N��FE�7TF6�P�d�%6���O�$I1��Hr��1���M�n�j�&\!��S�oԉ7�]:]	��jD�g�� H��پ��*I.-�T4�m>P��i*��E��&�ΌE���m�-I�U��6}�%ʼی��^L��T��b�j�-�2��y١��{���s4�eT���a$^0�apJ]��\��cE�ւj�3�2bc	�:�Ih��~�%-Z诐�ɩ�'D�\iéK�fu���=Ԝ)�V&���Y�R��4�8q<T�mD��n�GuU�G%z��Uh��f��&
ncU6�l\��y��DՋ��ߑ8S���;�}J)؁-�M�0����%�Bhɚ�IGRb�w��w��IEk�UA����^��,p1m��ZS�~��f��\��^7h^|��Kqnx±ô�u25v]F�Q7���Y�fч��-�1�iY�s7āE�Q]1*9���������	�&���r�z-�R������P������P,��N����m�.%@Du���AZ:��.�T���
gi�b*���،�J��w����ND��:.�C�-�{{��o� ��J���nQ�b��W�����;�n�ɲ���,/#ؒ�K�'-��f������K��'�=O(�vt&��G�~�K���FCd1E����փ�8%VT��8�6�&�Tj�f@���oٝ�ԅK��A)9EGaD�@��Ga5����:�{���ku�P���sb ����A!.T|�ɂ)�x%�7QfMr���(� &�w�W���h�F�R���Ӎ<°!I�R�?&6�d��Qt����B�.�p'�
���T����Fǥ
$�$�Q2(���\��]@���J�*�5*%�څ��	PS��VJ������Ң5�:#K(B���� pL�E*��鰷�51�A*�n��S��UF����JoRPY��7#�I��2���!�2N$)B`�gb���&�:�*@�U��4-�6?D�\9��M"�'�*�� &       ! 01@AQPaq��`���� ?������N�t_J��WN����_N�H"~.c��&�i�FϷg�l�N��_�_�NoD.�E�^�/�:�{W��}i[����BP^%u��<�����z=o#*bݑa:�r��/G���Pz�#�ޛܢ�e6Ӛ/CBx>p�����pV���(�b�A%f�̌N�(B��c2��
��+Dn^^��nh���=�([U�Z����?��C�ޙ�KQZ����Ǫ1C�{֝i�4W��oE|6�oI?�؟�HD���N[�����'�7�U�~
�1Ƨ������:��Mr1uM�}NC��uGؽ����eRz�ŕӼ��]B^����稬{�� K[�����$O"k�x�^�d��޽�bDw�zĐ��N� �'�B�hX�N��bJ��_�Q|��[�s�$<���5�;S��R�g(E�z��yaD��HB�l�M�޶���͓��)8�
�j�$�<�Ƥ�N����r���i,z��o�Ia����:9����-��ce��#���Ɖ�F'*$���w$�kO��<�I�1����n5��F�^���  ?�{U���޾�m^���yt)���}��s��9�~�V�o�%�K��������>�k���]j�>3�h���Z�굥�`��6�Z+�G=*��K��J�SՍ/\f�W^6��ğC�B�Q�f�;���z1�ݠ�Q�9����݂FGL��{�o�*��{�V%�~�8��[���c�k���	�J��$^����z)��Ǽ7�}b[����S�
X�)B����ؾ�������~m��qG�#�����i���e��$���ֆ/��/�om�7�=[��B3�;lo��>���6�:(�Ww�!!Y�qؠK4�c��>���Z�pX�#j�1}�7읮G�>{ˠ�9�	�� �?$t֩�/zE�7�{P"P�݃�D����� �~�=��^�>ϲ8���D����g�t�9rO��o��k��Q~d������\�	��GC�����$����#h�G�M����Ӓ�������	��Vca㨞q%��H�N`Y�>��!d�w�b�-∯���� 6>���}��GFF29��$��L��s��|���G}=h��	]��b����A=o{^�1��Rt7����hB�� �ro�H��#zF��4��e ��,���� ��{��=zԎpGBt��x=�'�VYO�,�q��b{R1��o���
```

File: uploads\0f02690b0640df10.webp:
```
RIFF�n  WEBPVP8X
      [ 	 VP8 �m  ���*\
>u:�I����!�Yb0�in��#�*�hS	�y"�	�G����[o�h�����/�O�/����c��`�-�������+����X���6��;��Ѓ���h�|���ї�����cο�o����k_�6o���z����~?�����9�'��������]�ޜ��s@�ꭕlj=��Z�Pu�� �d"M\+i����@<�Bz��7Y`̂-ET�
V�_��x[�	�����4�$$�}����H���CE%��y�?|eM|�;!�g��^��/���)s��cV�o�T�GnJ=�9Ӹ�Y.�wH�Ab��PQ(��vz�����c%��>S ��
W'��+�i�`z��5-��}�� �s���]	YT9%E�Z(Q�T+� �5��-�`(��#�l�Ѥ-pih�*Q�p_��أ�{>�?���25L���vpÿ�"��B��Uۭ�C0��n{Q�����g�U0���,�,/���T�D��>����\}�aJ��wr�O4�`�u�Y��,�=�	�#i���ψ�}n�H��R��t)�C:O�x:XV��=a+�,u���5�cDM}@1+g`d�� &P�x��O�&��L���R޷�v|C�՟��AHsAA�.!�8�h,���ؿU���UD<�L&Vn!/�|���F�`A�]o�����=py���{���I�;�.���Ѽ���X)�x�!�b�����|�Q��J�v���2�B�΋r���j}\�� ��Ԙ�7�|F->)+�@\�W����0��)5�z[�`y�%Ň?�~N�ߦ�!ۈ��D �p&՘��
.���� ����u<�K���>���¶�m$��3�R�%?�o�c��ީ[�k�"����+�N�łm�`1">��G�Ź���v��T�\�r���n_�����E�aJ��z�y#����l�aN��`#��6���xVr�_�� /�	�CAu��ʌ55��L�LE�xX�;"�\�Q$Bt������`�9}����2����_rka���cO=�@��j��X.�ɷ�c�&ڈ׻AЕ�9�˅��Poh-��O?��h���q�Ý�8���k&�B	; 7����&�U����g�=hrM����E���9��>P�*�IW��)�
�P��bZT=�������<�5���M��Rʁ�yS1��=�[D��mKEDԉ���:ф���l6fݑy h�͟�?�A
}�6�#��h����I���c�"�8�Is���މ:�몵�89�+�w{�l wQ��=�_"KaU(v�cjc�}�(֒�����d$z�J��t��W�i5*��$A3����1x��^H�-p�>t;��HP����+Ƀ��H��9̞�+d'�>7�%6~ҙ�q�al�:8�7`+�Ĉ��/<���		��>Teqw�0�(H`0�g� Р��な4�`��k?e��X�i�9wA��bue�(aAq�WFqN�9����L��\T0��\A_?�H'7������,���:\?2ƏK����#��8c�$Aj�;�k~:��s�Ϭ��s������t.NKu��Q�1./���+<�c$�0�Y�76r�r�dhu���d�Nf,Ԡ������wY�1 �5��D+-Ȗ-9��{o�큿���tn�ſ1���_���<��ѭos�����`�h�N�v
�!?9���R�Ͼ��AZ�_�&O�2��ו@U|nS-��x��+�
����o�� ��/�����]}�+� E8Av����_$��b�B�㤑A��E�;nq~�)4ʆ
��>��M���E�.��N�B(�R.���LݤMT�U��r@�;���.��I��U�6�Q
��s��)=�B{����zOhE5R�v�D�~�k��F�\<�t��#K��)��L1��Xj��N2Z�yP���M�ֵT�p���RtZ�Sf7���Cx��}X,Н��+�d�1���*<p�9�g�:Bw�w��U�Lg�S6�Ïc�̈r��श�,(�q즜ǟ:���^�����m�Y�AAQs��I�憴�qkb!s��F"�/��w�7f:@3�	?�KH�@�C�GMC�o?�^,:���ZxiX�y�Tj@�)K�K�M/lϾ'ݹgƛR��V�Sq�#S~t���S	6e
�va�2$��=z?Rh�9m���C����菽��3�j#���q �+Nɉ�ȋ�|Hf;U�r�2$b�l����փU9�OH%��y��{���b�Ӑ���Y�g\�9���q���ɜu� �-������X#�'��n��})�*��]�4�	���`�L~Y�J0�!�=8V&I��g׀`��b������/X�*9Ȋ,ڐ;��,*���ٮ���܇���G3I$U�}��d��F����`��h$X��[�Æ��<3	v�;�8�:K�:�cpKã��ϡe�/6�2�6	"-�J|�~@��\�&W�*-�����
{��]����VB!�r����U��9hu��K�#N#�ce\�_��JB��\�SZ��'ZG�O4dO���DD@(<
��<I���1WQ�Xȹ�t$0�2y�o��Uy�R�6�H#oB�U/O_���"�6��#rW�s�zDݕ1�@%�ɑ�~�q���e~t�
#�m�vIk�Z��m/$����Q_���;���,_����s�cO��x �������%����ـ���8�0:->����=~�x�_사~7�I������aG������k.+j?�4�)��I5c (V�8-��톼�p �uh9	s�*���|�!L���xn��UH�me謫�ϝ��מ��a�����s���Eaq�tRee/U�(W�����<ڙ��7�$���`��B�����cLx�+ކF��poU� �`8���o��R��C�e8=�|8	d��|��i6"rr*�v���˨����EMb �܏٪�<d�m�O
�ꮿ�\�����	�܈���sy��
��	z�j����&G�
#�h��`)p^^ϝ��d�T��!�n,,�㲙� �Z_�e��H�)�c��K�m�-'A�ޘC}���M�65SmP
�f�O��f���8�^�r����)�gQQ��;Ȃ��p����ݪ^Sy ��\��7�����R:�;C	YA��ɕ8R:����H
5���Þ_j2$��5X9ˉ#�G��� �0�%��{պP"#��j���>�.P`f�������$����d���V�����0Q� l2�i���PS�<�f�&V�Dn�3��J�	j]������@���2�'I���o��3�'�59���J��5W�%�R��R�9�0�Z��qp���ET-
r� k�H��9t�b*W����+�%U��Z�7CDM+�;�>I���bg�%I�����&yv:�~�|��j<�_R���xU��c!����'�(����v&#�`A�ӆ����Ԛ�o�?�7l(*���JHc��kG��W	�]l�u�4re	.xd��B��D��. �F"�� �^�O�Dە��k��j�{��5A(WO�B�k�<ߠ�d}4�$�5u�����E*��U�(vCI=�� Ӵ�y�OF��u�4��]�'P������Y%��/Imr���f���O���d%]�z���J������Q�� �C�Uzu]_�.� Qϣ��6�rH\W�t�
��>;�:#�wQz����f`p.���Oz:l����K��+����r�qzC����A�Q���'����ϔ����[�'�,��0Y#�>ZL+�-�D�(���eC��:�����8��%+�wv�$D1TD-��p���y>9Sx�,n���"�7�Z�c(=�_��^���������G?t�!'lР�ҽ*�K[�%Ӆ��d]+n&���w��1Ͷ�u&8���sda?��ka����K	�ҿ8�&��Q���U��7|�;��A����#�@��c3� �[~��GY�:���Kzn�H��{]�f�D�(�3|��kD��AA��~$<ub�|�cƟ<��PP����ͧ��a����%��5��MH�[�i�ڒZ�?��'�U�\��\C���m~�ɠ��q�8אq��=����N`|(��#ݬ�2��o,x���w��_[��5`��"��o�o���%6��������r#���6�}�����?W�E�)���~n#|k�p:iC�H]"����t�-��?���6���*
�@���d� ڗ�}�t��l	Mۡ]��>k�H�p�5�l���(�*��ץ�Ǫ�T���]��3C7��xâ�H�[�QW��r�IS�bV��2�M�Y�#f�q~���ܨ�x�q"���L����嬾M������Ц�^��v]p�35�?���l�t��"<��Ĳ@O�yĵ��u ��nO5��F�J-�T����I�^P��S�����E�H�<�B�2̖DY�KS����Ͽg�)�5dj*��=1n�c���^����={	�R��g���(ִ�T5�λ��x�&7��+��4@�Ofr�ک��w_+5�X��ܚ�Z��!?X������Γ��>��︴�b`��'���?�3�9"=���M���䷥���Wj�� ,)ŀ*H��@>��o+�Fx��n�d�)�WPq)L`�*��!����n��g���^y�5�X�
p�O��dr���JB�:,�蟪�׊��q ��@�����H'�L�w���B�MKF�sⅼ|����ob��'�l��Dl,�f��6 0�%+��Ȃ	D̨z w�;��]���G��-�&�R�� �Z��G��ۦ�����KG�^�某
��>!����@Z�,YF"0���Y�WP�U�iT �������!���7�*�k��[}�)�H�nf�+4�~�P�g�W�O����N!$i}U�Z���kR߬���(��:�	*���,�FG�KT�\O�@m��P��TԞ
���:���Ä=�9H.�R�{�&�����ьf�Ϲ�}R��_�O[o��"��d����Rs����Wߒ��:Y~�+\z� ��r	�SE�?����3�	\R	t4a��p��0�w����JSI�0������X���tf�=�̡�:��H۲.4c��>��/�z���+���h=
��D�Mɠq�ǁ(��`n�h��y�Z�mGYqBMO�0"b�3Z�#���=�|cT+ѷx�Cz܃+]&��L�c��5h}\�V�y���8��`�d+�	Ң1-ȭ�W��Uf�_��ƪ�����c��d{�t['��F�@7_��C�X_W�A��X���X�xg���%��{��2x^H�I ��c�e�f{v�%</ �w����E}�v{I���	w�u=��i�2@3"���cxr���a��"9���]��2]�Ӡg�$�	0�!���v��,�Dz�rv�oz֛\dI{��' ������ߏj�\f���<TTѼ��	�<N��跲��������QI�Da$`���3R�;�<q��_���֐�h�pt-�ԡۜy��/ﻰ)���k����73_�Œ2���(r���g�0I|����+�T+��
.9҂�5L,.+]y_⎳)Ҍ�����-�A3f�!ZL��Ù?౤лH�o�}B"����s��F��'Wc����YI�a[���1&F)i��pSJ0�ֆ��� ��	�ڨ�,�خ�3���L����+_���1j���
o�s�j|�b��H
^녵!P�U�5{��ܝW���Ԥ�>5�շ��R��Pi�����O������T	%,�4�/X�RL�J��8r���6��k[��	u�����(w�'��ޡ��qpxۚB�]POP�v(�tYc�������
�[�����j	�S9�S�HxM*�烰���PyLq�xُ]6���.�±X�����}{Z"
P��{����6v,�ŝ]L0��4r� �]9j�nɈwa��,�y��B�r+��d/K�]VA�U�	�	YeW��[�� 8�x��Kt٦7`Ƶ��4��II��w�-�� �s#PsL����$���Ԇfa�"��˛�C���m��+�u|k����p\�Y�~�,��"��]Ab��������1�b��w(
R���t�À�`w��`��.�Ȝ�������^`eEF?��=0c���\)|M�ߴ�0s�	��Q�j0�OS�F��E5��o\�k5���+�V�?
y�}�F�6�
�Ws��7��g��P�B "�-2TK�i�o�Yǜ���_�+D:��Ɵ�&|��T@�XD:��K�`AoX�v�lR(����B�
?�����s[�J��Z04<�Z�},pɏ�-^���N�ۼ%��	K"�$u�)�p>��6W���ڜ��\@,� �Ox����YxϨ��ˡ��%т���hP���Q ��)�ia�,�v/�f��:���mBo6���0���搾{u�V;�Ei�_~�G����L-ɓm�#�v�x�\:��}�"A��4�h����Ҏhӄa��g�?#�����=�#���J[��O)�`@�?���A���R��Rhv����s���m�&��V�DUf�>��Z BQ��Wn�R�9�ƴ��OV���&N�%���qQ���14��j�kO��,����#�kC�dz��ԣaD��P<�9�y�2_y��^��1���u�c�R����Ԭ�}�`_7ãNo�o���ٓ��~megX� ����~�� ��4l��Z��>(IOtĎ2�t�Ǡf�����c�;l,Q�=�3����&��F/W�r���w5 l�ZV�,	K4Z	��]�)�����Q/�B���R~�6;@�XMi��|����US��B@A짳|F�Q!k��#���!�2h2��yO�6�/���m��IR�=5�����)n!@:aWf��.���u}o)>��3�]�0ɦ�5�^x�͙< Zh[O'�B1����qz��P]�F?���Z�HH84Fjp�%�ah ���<���s�ꝰG|@���j�{
ݵg9zQ\���.�kA���t�5�(��U����g  ��
��9ր��.��qV�"#�b��������[�JT��@�s��?�sᠭ���~�}t�hE���3`�D���	�y�9�[�Q�����7ոL{���"��w�%�i�-���&<�X:EEڈYT5;imS�,1��e���i@�uwf4o�����U�z�[?��g��gFٴ3��O��^M_rrs��l_�:i�������|TNrK~@Q�UC0Y�>;}�a�&x-��%���M#����x�]�M/x�=o4%! ֥�1���U�ɣENk�����{�����'o�Z
HB[�N�Fn�����T�@HvԵ�(���@�%8�=	��ROl�f�ҿ�p'�E��|[_D9���������(���f?NFև��+,��%�mPh����IUc�Ҷ����{��������|�Z�X5fLgb� ]� X�=���{�:r g��=��b4�ǃ����w�߽,2���@0��.O�^�o���  ���9����YR��h�_�$���� ���T�3{揕ʶ#}!\�L���Z:�ms}o��T�ܔY��P�Ծ����s�2ޕmaz�u�~���)v��
R��a������y�*�i*�d����i/��B%8I�$��w���{.�Rad#hi��BZ4��� �ހP�q2�F y��L(��Л�Pe�8b���f���1V�/Ґ�.�gI�e��8�9�C�IS�DE��NF�ݦfpU /N�΀ ���6�+��1��1�k��A��y�9qa.��:�XI��8;"
�t���$��o s���
����%{Ͻ�g�QM��-F�Ĵ���g׭��V/k�E�J0Fi0��|�Я�:|R�~<��)��@��QN��P=�W�	�������r����vu#xU��>xN��Ǿ�F��K�SC� P�	�'� -kV��=`rDീ��د-V�i�%2���	������5�aā/	Τr����8p�G�,��(CR��ۖ�l6�[ү����#�����Z��8M���_J\�h0���
H?  	�\A&���0��XK}E-����X~��qD�!��u���݀�W�Zo',};G8d�B˴_�$����Ǹ������Z�E�y�iP(�a����ҟb����'���u��������u~��:J����C��f�W��j�������,�X��0�J�7l������$�*��N��Bf�����E���:]��ysgZ=�9�}d�^�-Vr ����3��؁�$����{g��&�а)�3���R��t�|g̀�ȇd������nK����7e����i�LdC�צJ��[�,����,0c�f��fֿX�{Ln��U@y��7�I�ͼӱA��I'|��9�&� ,4t�h"7�q]���9�(��������2� ��v+MY�'
�Ҕ�}�v0Yq]���M:�H~���\v����g6�q}7S�����}��m�#QRb��k�O��+���e�����ѣ�|�2Ht�[]�3�͓B���a`���ͪ�ִZ�H)t�Mi><f����`�fZ�|��>B������
��`�7�$�tn�h�j���6�s���xT;6(�y%�����J�����_�q>WR������©�_M��7�d���!���"�8���q+���2NV��Th�7���	��R���B_�+^�%77��"�^hR�?{ϡ9��%�-c�H�.j�ĶyMQ.�)�r;�����,O%K�2h&5oGT@���T�,PSH=L!�����t���;x0L��/�W����S_��������.�p�A�M+	L	�p?�@Q���SY�F<~v?4�4�\��&as;�裹�����C��>��W�l��1��q�9���	0�#��Ro�sE��k�?�����Q�V9'���es	��(�Q��K*�oe�y ;�?�#"G�c�2��7?W����gE����t��5rGw��,�ԍ�^�k�8ʐ�o�BIkSʼ?��9�zPZ+k�;�\�ؚ����[�1ȕ�!�y<�I�\>�c3l�D�ݏ�z ���&G�0.9˙~3��U.�����ҡ4.�*r���_���9(F!��@�$��N ��k;x%l�_5�P���S�b����s)
Yċ�2x�/��q�Jp�dYbmY?(u��=�����)�R�u�/o�F�.�Y(M�'(u9+M���,d߂���Tltpͧ'7��U���6��54h���R�	^ܪ49Nh�g�� �c�t/-m���͠r��|O5���/5M��-�[ybl�R6+�E����~)ߪ��t�a���SW��\�la�/��0��e�QKA�����8��N�,�M���wL̗
:��9���<� {�x�$c#�RE�h梖ݏ�7�\�y�T앻[�LSB� FY:th����Pm��w�B��Fٿ���?&6(���Ʉ�ME�(��.|�]c�b�b&�sb\��h���ŷA�Mn�Y<�6+84S��UH�C=��RN�����9��!�,"4����;ߨ`�ި��G���L�H��"2;�I��$�U&!�1:zj�߄J�y��\^���7L\��e�DS�ˬ�v^Y�"73i�� @�b�x���_e��
FvR��"�К)#rs�����|�t�Fb�����)r�;��g�;A%��F*��5;Ml���}��� *@!�_��.𑤖���D�m�NJ8bdA��I"�/��lN�N���w#�G"{�_ɦ6DP7Đ����ڂ�pi�,��&Pb^R�~�-+]H���)L	5I�5r��I�4���[�I�?�_�(gu~>G�������M����� ���U��}� �z�s�_u{M�9<���d�<�6�+�ٰP��hRj[Q�c�@aȩ	�UK���rg�T�x�}h�uo	Ӗ0_
?"�ͥ�JJ[&�T�n���"�ogNV���V� �,)=��o�DDT��.^����J�"���$��J��)���j�L�����W�Fk&� �(;��3[x�}��g��?I)��gM�u��z��[� �q%����f,Wf�
g >a(lB�CK�b��7eF�IG
tD��8�B$��V��}�Z�R6W���NI<Cp� >���v�O�=��PP�Ze�M�����>V0�����)k� �O�4�	{(&%�e'&�q^gi��"���L�O"+�Bj�S�l$�08[A�8��&&@������~O���'��j�8����*M=�f�3�f7@�>�\�[�	�k�o�n3`���P;�����K��.? +`&/a���H�'�%� }�Ne?��<"C��J�:�?57RA�y��)����.O&��O�Ѓ��>]R��:h$o�ި3wR��8���tw��3�\Ս�@��:b�������f:ǚ�O���j=d�������,�������! �1�V�	�0B� (|i��|$bUܑh��ۆ�`��Ұ�ݵ7����B��⳷qO4���y/�^��5:ɫs�M4�����STQq���NX�YѪ�b;��4�x>�xW����*���'r�T���R�5��&�C}JP��d"�W�����A���!�=�3�(ͯ���L�y��M�|W��u���f�-"T�	Ǐ��wҖ:�"`[Β�+m<�1�%፪��&9��/��kq�Rv�m8��Z�V{���"�d�U�U�B����!uZI����p(D����k��J�5.�s\m�)�K��#.����	ߚ;�I��������qp����c�O��I~�x�>qp �,̇U7-;��e��t��3�!l@���K�*R�u��e^i<N�����Y2������,��4�l@F���Ic��'9���"�y�ĸ`��Nd���1X�D�R7��=J�XBX����3D���B�p��#��e�����Pp��P�%[:91�X��{�x;'R���R������������rC�U;��vL:#E@;�'�mMt@�!M��tp��1.crk��j+!��l��;��PG�P���L�gF�OQѣ:�sd_>�i�p;Ջ��m�E�.n���V�U^�Cl��BΩ��gN���')��P:��v�d�SY +fW�޾��um���>�֑�h:]�Tg���a��~{���8���)���l���EZt=�5˱)KG�l[��"��N��s�Y.q�K�$0�{�'��%z�Dp�s�`Bv�{@3 K�'VF��7�IBSV�*a�iG�x��{�E�ȣg��@
V����"����������cݔ�s^�`�ye�D�uƚ�j~�zr��W(�^EEk�D������w3vsl���Z�E��a��|_m�`���~�+�1�}L���X�r`�P2> �����E:Ye�]��{����<4\���#���Po�/m*�͍��K��軞½�
^U��*��B*T-�ׄ��o9�4���?�3��Y*�}B�a��<�5�<\j�q���?!����/��N������U_g�s`�`�K���5��@3[X��} -�qh�C�Ƶw�;!�����0ʆr�����<���u�6��;����k�]1NCғ��Q��&�<�Z�O�e(՗2�kټ]���m�n�.�$�ʫ������Q��aW+����K���&�؟�6���}�A������nm�;����4C��S|�ca�Kˠ�3q��"�t?�ن�D�n��!�݅������t�r���N\����^>�����B����[�����(���fj��[Ď0ǉ�$�������:����������&����?�IڟL1meo���s�l�%T3���2�s`���ܷ<�}Jy�*�{2�FO��@	�حSt@ÿ���S�Z�la@E���K�Z�����SL��=�Dn��_L.�ْl'�įА�N4/����8}����"���Av�L ����9����,fe{����5�Ň�"�t[)�Yn6C��n��naC#I�)�%��5wI�>�r;�Ĝ�	v�=����Eb���Ut{d�Do�6�d;7A�ԗD:*�}8���`���L+|�0��<����He�o�i;
ks��sVC���/��{S�c�0�e}WAq�gy�NOl��9V|�γ�������=����'�EX�Գax��+������(`ENx�`��Y��x$��;�uo�|w%}�|��e���A������HN����x�
�?d6GlU�ыV����H���o?p�ڢk������:�;���c�1��fn;?��@}�,��M�/��;l�n�/����T`���y1Q���NG*s���N~90�y���Lz�����S�C(E�Q���C���Q�m�x�/���Aa���Eі�����1aKE�Y����ԯ�D���E��݁z+��j�	󆒥3E#Z�"���f2��ǔb����Q���lj{��	��w˦W��e����q-�����/8x���;��sM���Qk��n��{�=��L��`Z2�w�]�v�{����ݗ���|�/4�gf�PF��g3����*�m�����J��+������i�pM�h������R�/N�Z�ɎٽGzZ�����Ԃ{z�B�"�KC��syMpX"�Ҙ}�;����� �R��aϾN�����g���n�Tq��g!�/.�-����wIf���J��[S"�'�����|�`.ܯ5���T�L�ʗʔ�L*>�4 JlR���h��i��°�(�I]'�{P�'Բo�7��8Ol0�ˌHh������%m�_�{�������x�5y�y�C������3�lg�]�G�n�$�˼a0���kU��Q���4^���j���+Z�7'*��#[�dԭ�a���yژi,����P����� g����D苂�@���$J��^�ՑZ
'�/�8�;�݂=OV��\D��?xq�M�A���o����4�(^;)��w�n%٦�~�X2 ��'�Mz�C��Q!'�N%^�A�9���:y�����|$^s@�El�t��],�zƱԸ�By���@Et(-ۛB[�9�b�3��<0� 9���\�?^p|�k�weq�I��)���F�CPA���_��"�[�B�Et93���K�1t�ٹ��2�!y�F�ap�|�J/��k�!�-B^ - ��FX�E��p�QM5��3�W���9��Ђ�&�R��{8Ұ�P�YL���$1QdEٿD��7pY��Θ�pO������3�b� a����F�,(?���Y�
?2��ܼ�&a���@�Ө���x�u�����=�&La`Q�ެ\h������uBƩ݁H�l�')M�mK���5��m�G{x��8t��V��F���>x0TBL���#�.[��'Q�Y�.���������ԓ�1����L^Ғ�p@C�f'�cV��U1	2٘���qz�c�Qk���� ߾B���������$Z�G��&Z�N�/���K��Չ�� 8ݚ��!�1Y�_�br��EÑ�'�����χ���X�3����-�����Gz�N��ex��~5.')�5^iݩ��u�����|�W�k��������=�^��"��La]�R!�4��9��6�{+�yǢ3�r>Y(��(�Y ����0$b�>�.r�t,�,��{��2�H\�t��Zg�<[2��W`I��*,�qV%�$?B'���Tt��'5@A���8ԧ��~vf/�7�ƺ��?w5{����o%�;q�� _�8����ڋ8��j�+�2�I�2�*F��J��kkrP�Y��]������V0�VߙY��=���<p�u�~���:�@A�6d�sLK�frv�Y	7�����]�'X\V��X+�:nM��C�.b��Γ�V;x�}��r�%�Y�b�?5��R�s�'ۺ�&<�]����,R�.��bS)����k_ғ�qK��c�d}�C�i�����q�:%��Ϟ{�/n�σ@03i�4�EP�`8?����ЋV�<�%�Oc��;K"�`��o�ȵF������v�~`���g�����ї�E~�Y ��-t#�����2l����A�GeZ6w�*����ڴ�b*���8$��,"#��}�r]���TN���& ��?���gz⫼�_�D�Q'Y��͉(����T���"�M�3�*�[X�I���	�c�el�a�#�����A�[d!=�t%�4���Z���)K���ڙ�gU���?�i�0,+������<C-�"����($�$8,T�+.|ߙ
� gA�{=��"����1>�-�u�T��W��	�,{�@d�15$3o�Y��6:��i�rZ1l�ܼ}�%y���^����0��[�E�oǂ�T������f�	���5\f���w�29�A^b\��}�3�zB	&�Ӛl��04����zqDF��4V��O(�)vXk�ާ̤&4،�����߈>DO�����R`��17�<h&��@��g|��0��C�����f!N�lha�{����r:�X�G�-4a�e(��`�g�Pt2T�t��?�ŸLx�WD�f��]��d��+�p���a��cK���20�VGW���1�t����{�OY*�]G�����w��҆pcM?�;L��(9� ����̪���$��+�Gͮn��taj6��.*f�rgGb�P>f�% L�]��)����:�9�ذa��!lC�e��ҫaA��8����?���^S���0��<,K�y^6S��Ip2j*W',y�E�a�L@T�&���Y9S,����!�8�y�&퍪���F	>z	����7���Pq"��EK?K`�(}Y��^z ��[���(e
�c~��	|~�m���1��)��t'�*�փ>9��& D��'(��e�:Gזum�w��` V��(���v��c���O�vj$!�����O���oÌ��AX�@ao��ɰm����� �o,Q5�x�#����mW^_Kk"�L��Z,�'��D6T�"��d�7 �K!�]��U�Rjc���d�\�9��WPWN+�;�#���������|�Ν�"1��.���Auvm� uヿ����O4�����_r��G�͔�r�̓�SH=T
�U9�	�8��<aj���\��X�4�~�m�u�>G�ͥȚ@Xm@�P�tg4�1��F��jo��f���T� ꄸ����m���P��8=L��x��y�9��3�{���>g��X�~`G^zP�5�����S"��/^�D.޾�p.�(�!���7���W���`�� ��Lf�����d�fBU}�s�,9q���ge�]�1�TH&�E��.����ѱ/�,F��\7�)�r�LU��r�
�̗�<W�@�3f��:���=���)*%���ڈ�M��rh�w�Xx'G�5��G)���!��kԈR�WYK�]�'��Ş��e^U*��z�[Z��o��J��'2W��d�M�s�_��鮇�������8�;�ZI zt�q��,�x����*i��A���fF/W���8u�,,<���h�GN-c�+����:�G������{b (�RmZ�0�J������[Iv'�����-���d>���kK+��`��S�-��.B�s`��-O�Cp�=!9�_,ى�}��,T��w}�0L)��!�|�Z{�-������
j#�!%�R*i��Hj5���Z:Ø�ۖk��.��G�0@ޙ�������)p�=U�䑖u]�������ثT	^���t�"�*y���s���UK�'�=W�X(��x^�g���5�4`��z�eM��0/�Bhj��M�[~:^l�h4�f܅���*[V�b�E-J�wS���S ԰�Fؘ��V�_�����^�����`�Z%m[BKM��i�!�Cn�#x%�oSG������fX��2����8��;�1�3Ǝ�4OE�i�0��t~�ކ�(�
y�����e�d�U�<��_��e���e�E̵v�}0�ύ�)B�h)a�%�-¼9,�79R�S;�=�q��7̰���	��B��Eƥ�9��wg�P�'�枚�,�4��"����8U���҈{"z�>��o�h����S:)�C��7}~��P�Ju�%F��� �e�'~�Xǩ�Yv9�\y^)_�������9.���l*���"� ,S�@t���:��	����G�E�`;�m��>��zZ#�_��"�w ���	w>� ��)���dUה��C��S�@��:+�����l��I@�M.GU�h��YD��G� ��F�s�W��dTɶ�1$rq�/��ڤ�M�<�8T���T�e��Hj0���s=�8N��WY�r�j�엛a�Dx_��Wo-�UpPn?I��j�%�Rӡ���1��G�_9QkW!�є�y�Fk]`�c����U�WRt�' A���g�c�%�����֌�&�<��X���i��l��sJ�6uE�0F�b{�<|hz�Qn�*���j%?��BW���V*�8��`�O��gC�n��?"7%F�g �[G��VQ���d�I^��|D��s��Mtg�g�@�pmq��WW�B��Q�����w�>y�,���]$-~39LP��@�ދ��%o����#�1�x՗�����hm�x[�����hìL�<**mw���� ȍw0�o���gV�������昚�Y����)����܁��qc����	,k/�����8�K8�[����V�.ٗ+�ZfW�?��[�nsC�,�N�F�F���A�����t�Xo�����8T%oC�Ex�b!Se~	�,��jƞC(��Mj����rE��*�y$�8h�Q����<S��@������^q��[s�K�W�˄=��W�:<l�	,%E��jR#�2<�Q��U���躊+����M&3*B2�_�,���!�������>,(���ܛ��p�B#��@�Tk�Y��7Z�{w"��2�q�S��%jܼ)�=� ��c��D���$^k��6s�F���Q����`���t�7�D�tdKk��s^��vn�������bD嚷�Z#�u�0�,�}��'X�ѽ��Y�)��0����^؂���z�i7�Ut:cf!��.�h���H��	8�-�-�"o����R6�s�׌��:[����hޘ<7e�\����QB�'l�˿1��O��Sp9ۙ5�_c����b֢طQ�.�1`ȌG�.`aW&/?�9F� n2:A	�-���������A��ٓ3u�=�g�nu�كC�U^�1���1��Jʾ���"K���_�OJ֑<��$`�`�Td�ohL�|?����?2daBq�м��,�O��[W�ZSN�����	 ������#���Ud���b~eٸ�#�C��C�zׯ��e��j��je�C���@u�e��c<5�|���^_�ٙ;f��o3�a��J*
8���§��D
T�HC���"�P��_���L���uj�I2UbV�/�|�FH�	���x!�=��-���R:��/�\y�/��M��q8:���
5q�}ޙ�s�w�t|��/Е�"qn�?��Qlx	�{����Ni	l�GC������v{62��k��)_�k��(�� v�<�4�5���-�s ����Q����:�bw�J�f\o+�X���-t�������s-O~�z�K�|uj���Q"�Hxֳ��$��5kk���9+�ۋ��ڧ����\�W�H$P[���;d��eð>�������[��#��vj��*� ��=��)��$�y���љ@ti}y���j2T�jk���+[����濇�bt�����-�U���K�|���YF��*>��?lXx����TEʚh�!�$�=�M?/�����h���6��/��J�1���Ѧ$��K/��>�;# ��}�F��=���u�B��.z^e(3�N��/Qn$O�J����)�Il���{(m���D�Jk�����O9��\��M_�tʜ�)�3x�%b"~)s�48KYҎ��V�=חB�!��Q�ym*	1DR9%�T�4���dqV�H�nN|]�p�������3Y(����-C���j�K�2;�xE��&��l�׈Â� 2w_������)>�10 }���t�1~3z��c�Jy\9}O.a�Fo9ͤ!���J��Z��j(r&A�20ЎWr�w}�T&���\�3���	�5HY0�} ���p�W
��k��A ��p{����CHc5m������P�L=�\]��a}Ic%h�J�)wF�)ڧ#^�ǀ�02c�D43�|	����D��|�֐]8;F_5�P��8v�����4�����N��-����/M�JpVf{|KJ��[W����L��!��mU�@����.�D�}R= �~�;m+756�iNyځg������Ŏܿl�k��6	�G��D	��\5���}���IuD2u����,�"�j���mޭ%HP<+�gi���j��k\�x��SN�OW~ݢo.bɕ���}9GcE�f��%H�vŰD)-�������Q�Hd������H�l~>,�q���%?��W�7I'ҽ���#��摩@��[+D�����nH���RE��� ��)��%A��e��7��O�I�J���ļXXG�H��x�غ��!ԍ�I?' S��?ح�9c
�2)�% �!g0ڬ�&)s��f��L�@�8Ā�6�0��X>
��+�I,���#�L�sM�J�a����g���KG$��B�4�{��*�C�F��.ɡ���W���k��Q[V`�= �.��8[��i�}�3�*�w���H�V��{�O�$n/�./�<�Y�T�B�a����4:Z�y��h�����y�� ϼ�g!`^�(���T��r%tf��2]	�>9���ҡ�3`Mkn�!ag���r���^,Cv��I]�c�]? �`��[&I�����Ug��*�֓%����A�~M��}�Ҁ��(7��E� ��N4 R��7��U�l��{�j*��z~�A�U�*+��s���%ʿ7d�h���]~�6���hM��!�U��P\)�̫0����a�`C�@�	�ܤ1lxM�Z炂�6�4��#p�PQ����N,��!��-[ڹc��X�}���0t�D>�_���M�`V���`��S�̷�#��aJV!�"��+(v͙�R�x�}k��0��(s�W�^��f�w�ߟ��E�����	��O�E~e%~��/��BNL���Uxyk�҉0JD�����[�u����6�q�/�U��5�����D��v~_��ɇ��_���+?L�]ߙG�I����׺�t���y�(+Ը���2=Xi&
��zzHH���5�$ݎ�~C���f�V\g3⎰O��7j�F%�Uʫ��U KP89����۴O���[�O)t'rdm�8j�M�{B]�L�C#�N�r�^�tX����1��.�0d�<1;&'�%,S�,ԧ�8�8q�Ui����75+C�������l�2�
�J@��d-�,����#�����A�8 ހ<�4�5S�A(��z��\e[
���q�q��B/�a��D~�t����u���=b�� ��	i�4�1��0�V���T�Y�z�<��4ƋH� �Bǲ�p.Sfe!��'*C|&�j�z!��l��]�7����7*L ![ը��,KE��tu��l�1}���'�D^�N���f�DV�nH�9Y:WчؽOpM��h'�B����"�}ҧ`Ynh�/=�1���`����au��i���k؇MICjjo�՘�)��i�Yl�"[��T'����Ĵ��3{M�E��H��������))1T��D<�5�X�afA>YT��j�ך�0��@m�T\/��Zb�5�*6��|F�jv.މ��_k��Bąk$��5=�Zp� +���c2����?0^[��e�H�u��/2�c�i*��IK��Y�a�~���oj9��b�;eJV+�2�� �Q��΋�9�Tg�:mZ��� �>�5���d��H�����P���l��=�'�J��"Ec@TA��`)�lu4T#��6l��
`�-K����/VM�.D��	�ļ�hCD�>�YF&9dd��&P  ��M}���5�z��-�	��fՀ�S��[;����PUٱ�q�r�e�Bk8�ri�%Sxu �d79�؂i	�-�k@Pj�sy��p�����t����k'�$�p�Lm�	bh7I�1�Yvf]���!j$)�IW�R��-~�SBr6����-fR해B������_딊 ^�: ��"3���C^�1����Ƴ��侩��5�3]ஐ��`j�cE����Q�'���8�S$����_δ�S�f���u�V�����k.��S�%�7>�l��1E����A�.�O�%�g�����J�OV��#HX���I�	�s52q��)��#�����4|�m��1�qews�osvZ��5��е`��;89{	u>%�s�k��,�3�Y���b�l_�ֶ	W����>v�5�]����9_l�����R���Kv~6�vE�`�� �U��A���O�_G�l�5��7_RU�a��1��cƺ ��m�HB�8��䰡��C��h�
��S�雖�4�K��?!� .����:s3~.�����w2$v���"=y2Sd`M��[T�{�b�2!��צ�=^ �ZN>sI�\[�X��(@�#9��o}�Z`��J'^�L�� ?��ؔ)*����e2Ì��/�����K�'`�I��.�&��la9ރ��L@�.Ke~�2u�]�gYp��e�W���?ݗ��4iURh
��]�����A�n�h_p��e ��#��X Y�"E7��K7���P�j+�3�/��)���H�?'C��*�p6ϳ?g����hsx��p��ec�KTf��@����SA��1O�n{4�j�^�d��.��x�֓��A01U,P�/,H�ozqW;�����S
��t^e���M �ׇ�&�*�=4�u��#���*CV䦖8/���ٳ� �^�g�j�<�����+q��Tr���,����]�C:��<<�eˉ�e��3��R���3�Q92��������	q�%Ҳ#�oM�EP���0�}��P_ �zep*��cFʀ�hށ-ƫ���f�s��*�2� D��v�]U�C�
�mf��gL��P�lK��T[|�������S��~�Ҝ0q�����Nヅ��U�z}5���X�jG"�vJ�}��q\!�"�Ϟ�v���*&��.~�������bV!����*%�4��>5Y��6����7?������	_��)��<!�!�/Q�\��L:J=��n�(�%�|��T:i
�	N�$��mQ<Z�F��tl.���{�W�!������W� {��@�$�6�H����HS��98��k��1�fva^�x��7�h�}�R�,`D��`�e��Ԗ��ȭ�J��WQ:��za+:�a$���G��R�W���ܒH^�����ɷ��:��	h.@�0��D�Oj)��K�(h��I։L)�����Z	�$J*)�"���Χ^J���wo��d�e��J�r 4�_�&SP�Hu+��>��vH�>�4g��mp�����U��0��Ψ["bD׿���`x!��/�N0a�@�7];�{an �v˿�G��B�;���*�X�]hg'���i����x�d)S[��n�c?@a���q>-bEr�hFV[;>~��(]٬X�H�ǘi��MD ���xǽ'(�.�{pM�8ZO�/ˑG�8�&���{'[� ���1w�e(?�8�؝��3Z^@L����*�'w��P�a־�n
��K�����pL�	�rO���� S�U�3V-�ʝ��S)p�L�R�g���f�:��9���8�Z.��|������r��gyܽ�����Qw�5r���B\�a���a-�W*���ʬ��C!b����%2pT����8t����[,H��.f�Ec ��ƣ��oj���d�[�'�.!!��fG*��k�De-���ȫ0�E�=�v�q���z�܁�H3���2O���{VM�Ӥʂ~�h���+@�o�E2u-|Zt�-&�����V�b}�&�]?kH��}��"���:onl��k��G���+u�z3�[�;��M��8�#���k�1<I@+�ilܓ[-?L��G�dk�"��~Υ蔨�<v�K��T�ú�|��;��X��c>�A4�� ����ڮ��Ǜs��кzsA�p,�M���Ŵ.�U�/��B�����%�4,�x!h ��r�)r�'��%����)��[L��y0 �L�@��K�֙?t�O	�Wt�eJ���XO��]�ク^�Y�|�Iǐ5k���
4A�FWn[Q`j[\:s�'60<�K���DL�V> �����L�t�>t�.%WB	<���]CJ���;�`
� '�J V
�m�xE���^Pg�)�NÕȉ'$��ဧ����L������������}R���SŎ�XL��.� ��dD .�����������doI��ad�T������Z�9��G&�iT�i�(��	��D��Σ����t�U?YaZ}9 muvڎ�hR���0:���i 9����J��5��fү���gk���9"W61��k�2�I���K��X�\)�^B�$+��l�*�,
k�����z(O�\h���R��M�����1�YbaN�P�����Z��W-	��38���D�2�28x��\��
#���+���h=q��4
����.Tsn��V��v�L�ǋcC���g���"�0>G9��f�F��7"���p�]��LQ�c��V��Ȱ���}�GbG,D�F��G6��o���D��h	B(p�C��,������� ��h�Q��X~7�8&�8��O�ϐ����x�0ú!��bG³`,S3z�����
�*|�'3�f��?���d��,�/~טr,����b�[��z�b�D~����wx�������z=A�(qU�7\��r���|�i���h��:T�͆�I�2	���un�����B�9�'�2��,5!׭`HG���|!p�r�"����y�7�y�
��2%3SF� 5z9�\�n.��h =��^�pX����[�3R6B��>��}zͤ䞾T�֭!��Ҽ;�j�Y&B|��S>��QPa�2�\�]a�a7:�-R���6t�s�l8�1)?��l�ُ�pڐE:�p��6(��tR�&��Z��f�^BX  �3%�̥o=����8�J�W��L⥗:��W�����A0���և�Re�#3s{�ʭ����D1�݊�Ui� ��G�L�Q&:|i�����M���G*�m��Y���y�Բ�͆���.%�$M1i.�EI����;�5�)�-��c���@��kf�$"IUC{s{��x����ڸ���*`�^��a$�����VYXI|IŻ�xr!}`��]T:��f�ҢW�E�H&�4�!��w��x)�^�B��U�C𯾊���?���dtR-�l��M �r6i�PE�GR����]�EM_��-�r�sݩԙan�I�l:�П=&; ,k�>�E |R���c|5+|Lr(�OW�g/�7�����<��&Å��&0�3.�G��H��l��n=�v��Y�jHn{���l�F/�����ŷ�̛���9���-�K|����<|��Ż3�d�{�v������_g�����C�%l�y~��;�H�e��j��uI�>_O[��v����,do>�r9�OtXl�h|�@ݮ�W9�u~ҁj��*�,=���tpy8!B_�d��7�ۅ�R��ޓ0X�H&�I��$epꡦ������
��#s���K��s�\�$$O	�����9�K\t0�nnI�)�#����vk23�����M1.����[:m��ۙ��)#%�@J�L�Y��O�a�y��G�ݢ\�YK��H/�f賻J.�@���z��*ٸE�T�ȭy��$<�]�$/Vx�҈���s�{>z���u�E�hF,�t8ruU�j��v�8,y��Zҭ͵#�,����Z�ACHH�T`b�$p')9��Ul4?9�N�wv]��zW�_�����B�{��ы���lIt�
�Czh�t�p�ѵ�p|d|�7� (����|�fi��F�{�	:�-�Wb<o��N�)A��PV��TI��UdV�z�MC0$�w�Χ��"h���֌�!�Q:4��Q��r�؝8�ǵ��9�j�XKE6aQ�e\��CA�ާ8�$%My�DR�f$�u����!�c�zؼ�"�PNb�^�����7[He�������JQ�UV��!5�3��w:a�N���9Mt1�]#��N<O�u�;v"�:f���1�f\��bk���Tֶ'jD��ҤY�wz!xVd�Rvr������H����c�$��ө$��3�.<$
9������Ȭg�%
��ͅK�o����tU]/뵢Ӿ.9MSwEla�+��{��׏hA�o��bx@��QB���v$����=�/�����o��mnT��K��n!2���u=�Cx� ����y�/Cw����a�Q��׮��9|�c�S%v�B^�𐔗A� �{϶�u��uQL� ���A��hep��d��zs�h���@XnM2�n���� 8���2����f�fCݓkf�1'ԅg���)���wh4��^"r5���������w��f~8�F��r췏C~�4P?C�`Mgc��:AK�Ut��oq:����z;!/:������ꁾ^�ذ���)!�f��pF/:�R���Z��Yr�/���3����S�yDA;#��\�U�\�UO�gb3.�?WZ���$��׹f Q�sn���Ǒ�<�W�L%*�E��
�t�h��~u~�EՏa�'���S?���nא���`㜏'�}E�^`��1K�[�S6���v���q��E�!��������d�vcIN*�������9j�4���@�`-ΒT�y��$���E�9 &��ۚ��)�-PY�a�[{�e�t޽ˤ�ި �, �eF(��lKx�������e�(��%���zFf��e�� ��)�(I����Wc��ǆ'�X������'�Zn�1�,`���I�]G��,'2Ey����b�U+[M�p���i܌�|#~˭�b4ܑi����%�CIл�U/����&��dJ���~H{\�%��� ��'넢?! �)H�<�0��i�̳�t��R���N�xya�i��hÅ�X����eAv� �u�?�H�A��`�C��+��*NA��@��@f����n�=�CR$\��{̺_BJ���Ŗj{��{~؝5�KW �D����c����脓v0�Vf���]7٩�ڭ�k��&p�c��g�7#Tt0��	y'��w�������p�毗��P�dm尠�O�С�f�2���Bk�H<��į%���.U�\a��;�G�5�g"q��࡬�/Ƒ�� 6��-�Rc�nϷ4B�,�����M$W���������ԇ�H��,����p���@�Q��Y�����MC�H"�����/��A���I U=�l�Z���C�ʄ�ԇ%n�Q���|���dw�	A����OL���O�P�=�Ag�-6���cZ�#�A��,�7S����ء�G��4�u`��z� �|�)�M��I?l����>^�cf���)y��|�1����k�l��bU�p�Y�<�Z��v���^�P�F�����r�%N�^��4��� w������E�H�b�l>n���ɰ��M�ֲ�~G>4~y;s\ABջ)}(��o����:t;���\�֪
x�V���sB��g�,4�D��G!�"�a+h]r��<�2?�i����T�����%��l�AW�֪y��X�S���͇\	�2.-��qU��������|�b�g��1ρg�?�n
E�.y�GLTeJXL<�٢���Z�4b�{���$t�}�?��E��&s�̇4�P�!.���1��9=e�85* r��$�H����W�1,��1������O;_z���5A)V/��5��JO����u���X|���x�������mjb���_�N����XL�1~�1�@BF�f{~\��j<~X}*�M�$����䯿���Y"<�;�J�6�y���^�o��;ǫ�LE��|� J�꧙Las]B+:��d�S"��:���wE��Z�	U�S��p��tX�;ӒYWOdF{�di�������u~��	�q�%D�s\_sK� 𩿁u&OY�6��;�p����$DJ��v�#:#~��Xp���/@��`��������ے�g�Ouy�E��r��"k��g�y|�%��$8<� �9��מ�ؼ�b�ͯ��ZsƈT\��:f}�a����ϨX)��:�Zv�gܷ̿�E���6eR���,d���el�}������|]o����r�ݭW�M��o�4����������D�v�Z�w��"�;�����Q�XiB:� +�`D�pImv�x����x#4�F3r0�>��*�[�Wg=�j?qou�X��|~�v-�����O����������y�@`f����y-1�{���YF����9�H���Y5M<f��T%ޏ#f�`��E3x�It���y"]:E��Wwà-چ�k�h�L�� �LB�/6��x1���d�͟>3N����ݽ#��3r�#Ҫ��<b�J��^<���2U�p�ݴ���L�p��t#=�\l*_6�N��"'��v�>u^f��D\�E·(��./������֙�9w����)C���'**kM)}|֦���ݵb~hN�&٩����D���c��7�_dp��j���v>��X�0�g�%k��q�ԛ��ל�/DH��Z���5��q�7�����R}���
F��)��ؾ%l�z�d����yIH`��6a���כ�QHv��?�DF�w]@�+�0����o�7<���`��Qh�ｉ��P�b�Gh;�\g@��8�RsVe-L��� ���ܳ�>lM->�l����H{Պ��@��Yk��IGN��SK��SH�>$&H�h�px��J�������c[4y3�	U4"�_��U�9	�X�\rګ+s�A�6?��d��l	�����E��A4�Γ��Zt�7I�F�P�Yʜ��{ރ�8/X�`�<�/B^/���v��C��|�v��#!{#n�U���QH?���ރA�v/ppN�m~�|��?Q���"��"9����3fe�#Уh�q�c���}�*.2U>s�)�!)�u#��"mDx%R��#\S��Ĭj`Υ��`I�"l�8�OUkJL͖�9
�2�� �
j�?�Z�9��	�ה3K+w�d�t�w1�e:�X�%�Y��T��F�z�;N�eHg��������(�C����j�;��/U���l��v՚7�ܑv�,��ІT\��o����`#�%s]�Lp^0�J�G�#Ҡ�w��u��-�;��Ի+(�����f�NM��k�m���a�����K �A��_��XX��Z_�D��Ҩ� ,��D)���$��3�SuG&�k�<�^� EXIF�   Exif  II*                V       ^   (              i�    f       H      H        �    0210�      �    0100�    ��  �    \  �    
      
```

File: assets\js\tailwind.config.js:
```
/**
 * Konfigurasi Tema Tailwind CSS (via CDN)
 * Mengatur font default (Inter), palet warna natural (Teal & Amber),
 * serta sudut membulat (border-radius) 14px untuk komponen PetRescue.id.
 */
tailwind.config = {
  theme: {
    extend: {
      fontFamily: {
        sans: ['Inter', 'sans-serif']
      },
      colors: {
        primary: {
          DEFAULT: '#14B8A6', // Warna utama (Teal)
          hover: '#0D9488',
          light: '#CCFBF1'
        },
        accent: {
          DEFAULT: '#F59E0B', // Warna aksen tombol adopsi & progres (Amber)
          hover: '#D97706'
        },
        surface: '#FFFFFF',
        background: '#F8FAFC'
      },
      borderRadius: {
        pet: '14px'
      }
    }
  }
};

```

File: assets\js\app.js:
```
/**
 * Skrip Interaksi Sisi Klien - PetRescue.id
 * Menangani inisialisasi ikon SVG, pengisian cepat nominal donasi,
 * dialog konfirmasi aksi destruktif, tab panel admin, dan grafik aktivitas donasi.
 */
document.addEventListener('DOMContentLoaded', () => {
  // 1. Render seluruh ikon Lucide (<i data-lucide="...">) menjadi SVG
  if (window.lucide) {
    lucide.createIcons();
  }

  // 2. Sinkronisasi dropdown "Pilih cepat" ke input nominal donasi
  document.querySelectorAll('[data-sync-target]').forEach((select) => {
    select.addEventListener('change', () => {
      const target = document.getElementById(select.dataset.syncTarget);
      if (target) {
        target.value = select.value;
      }
    });
  });

  // 3. Dialog konfirmasi untuk form aksi destruktif (takedown / hapus user)
  document.querySelectorAll('form[data-confirm]').forEach((form) => {
    form.addEventListener('submit', (event) => {
      if (!window.confirm(form.dataset.confirm)) {
        event.preventDefault();
      }
    });
  });

  // 4. Navigasi tab 4 kartu metrik di Panel Admin
  const adminTabs = document.querySelectorAll('[data-admin-tab]');
  const adminPanels = document.querySelectorAll('[data-admin-panel]');
  if (adminTabs.length && adminPanels.length) {
    adminTabs.forEach((btn) => {
      btn.addEventListener('click', () => {
        const target = btn.dataset.adminTab;

        // Perbarui highlight kartu yang aktif
        adminTabs.forEach((b) => {
          const aktif = b.dataset.adminTab === target;
          b.classList.toggle('ring-2', aktif);
          b.classList.toggle('ring-primary', aktif);
          b.classList.toggle('border-primary', aktif);
        });

        // Tampilkan hanya panel yang sesuai
        adminPanels.forEach((panel) => {
          panel.classList.toggle('hidden', panel.dataset.adminPanel !== target);
        });
      });
    });
  }

  // 5. Grafik Aktivitas Dana Terkumpul per Tanggal & Shelter (Panel Admin)
  const chartCanvas = document.getElementById('donationChart');
  const chartDataEl = document.getElementById('donationChartData');
  if (chartCanvas && chartDataEl && window.Chart) {
    const rows = JSON.parse(chartDataEl.textContent || '[]');
    if (rows.length) {
      const tanggalList = [...new Set(rows.map((r) => r.tanggal))];
      const shelterList = [...new Set(rows.map((r) => r.shelter_penerima))];
      const palet = ['#14B8A6', '#F59E0B', '#3B82F6', '#EC4899', '#8B5CF6', '#10B981'];

      // Susun dataset per shelter penerima beserta rincian donatur untuk tooltip hover
      const datasets = shelterList.map((shelter, idx) => {
        const warna = palet[idx % palet.length];
        return {
          label: shelter,
          backgroundColor: warna,
          borderRadius: 6,
          data: tanggalList.map((tgl) =>
            rows
              .filter((r) => r.tanggal === tgl && r.shelter_penerima === shelter)
              .reduce((sum, r) => sum + Number(r.nominal), 0)
          ),
        };
      });

      new Chart(chartCanvas, {
        type: 'bar',
        data: { labels: tanggalList, datasets },
        options: {
          responsive: true,
          maintainAspectRatio: false,
          interaction: { mode: 'nearest', intersect: true },
          plugins: {
            legend: { position: 'bottom' },
            tooltip: {
              callbacks: {
                title: (items) => `Tanggal: ${items[0].label}`,
                label: (ctx) => {
                  const total = Number(ctx.raw || 0).toLocaleString('id-ID');
                  return `Shelter ${ctx.dataset.label}: Rp ${total}`;
                },
                afterLabel: (ctx) => {
                  const tgl = ctx.label;
                  const shelter = ctx.dataset.label;
                  const detail = rows.filter(
                    (r) => r.tanggal === tgl && r.shelter_penerima === shelter
                  );
                  if (!detail.length) return [];
                  return [
                    'Donatur:',
                    ...detail.map(
                      (d) =>
                        `• ${d.donatur} (${d.donatur_email}) - Rp ${Number(d.nominal).toLocaleString('id-ID')} [${d.kampanye}]`
                    ),
                  ];
                },
              },
            },
          },
          scales: {
            y: {
              beginAtZero: true,
              ticks: {
                callback: (val) => 'Rp ' + Number(val).toLocaleString('id-ID'),
              },
            },
          },
        },
      });
    }
  }
});

```

File: assets\img\winbox.png:
```
�PNG

   IHDR         +�   	pHYs    ��~�    IDATx���y��Uy���y��꽧g�a�fD���(qW�`��5&.��˸櫆$^jLH�"�/b�;��b�+�bD�m����g9�?zz��������~�����zj�SU�����}$                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                             @�� �x|�  P9�� �\����  �. ��	= ��  ��"�I?����3�w
  �W���� �Hp�t�Z�+~������%�j�� Xt&����w�5\�Sjȓ :	 �3�gy���o���o�$�u�=��o����H"� ��v��aI��ݲvD��8�I��FGv��sv̗08���� ��H  �g��۲�{���t�q��u�} �'� �]햵�3I�$�o�I2��g��{��,4�') � @�[���s�{��7���6�8ۍ1�d�F� ��억Zkw�$�;��v����,�؅�$�F hM�|6K>�=��
�wc�I���  @�����I
|`GM�$�C h��ﮟ�t\w�1f���)�}  �pòv��vW�w��)[v�y	���  �����\��~  ��9���	�@�  k�A��o��� ���~  �T䧦����KH -� P�|�J>���u�%���4�\"icMG  P;Zk�K�x��=����<��@�d PG$ ��XP��߹e�gh�%�qf�~f� @���^g�d���O]����.��@�  j簂~�q.�t�  �9��.I��H �G 8|�}�J��W�s�%�뾊�  ,��>��g.x� � �0�  fA����'۽ �&�� �"7l��.����ӷ�]�~��:  T����?�a�@���2��&��  �؃6I�}���~�Y"@" �	 `~��ϝ?{���o��  �B�^��8턛J�[�+�xD@G! �W�l��}��~  �8P�R �
	 �PU�o�u��TO�{Y�  PS����r�c����S,q?� �
$ ����<���]w��ٮ�W��Ә    I�����W�^ry�4w�O" 	 @�>�7��ὗ9��fc��^�  �����$���S��F�{@$ ��- ��2���J҆:�	   �ٓ����8�x@�H `1"�  �$�
� �bRu��N  �v�'����� �, X���q�=����W2�   m�jOG����H �H �ӕ{����~�Owz~��2��~   ����Q��w��K�%H�c� @��*��-wo�ә�g;?  �c��0;����}�H`�#�NSU������t_�_�\V�A  ���M�Ɏ����;u�H`�"�NRi�o$�/�����I�@]G  �V1���w�q���8�'	��F �����/n��N?�����  �X�	��W������&�E� �YU����{��L��G�1��wX   h���F�������̡⇔{j�F�	 �������y�{�C�?   1l����v<���H ��T�����;�T����  `����ɉ�|�9ϸ{�P�C�=���j� �I�N��n����ڸ��q�T�a  �S�$������_q��̡⇔zZ���	 ���f��|����3�O��  `��'��z�Gwn���⇔{*кH ��U<����3�  �ڙ���+�@g �VUɬ��u��ݵ-���e1�  ��ړ{��;e���A>� hN� �Pnֿd�����yo���.�  ��6�zz�z�m��W������c�������Y�����K�~��   hk�O�����GT�� @��x��$�g�~�/������   �e8��^�;�~]�� �n�;4	 ��J���|m`�Q�?b��   (�&�5O�꾷~��V�� $�T$ �LU����w�g[���Ӕ�  �Xkw���^�s�I�@� h��J��|�O/s��#2��  ��X�a���x��׈%hq$ �������٭�|�q�7�}T   �%q|�?�y�[��dI Z	 4Z���+?�Ǟ�%c���   8,��]���g/���_B_ �$ h��J�_��;�����$c6�y\   @�X�';:���iw�%h1N��E��Y��7���W���K�  ��c̆T��w�x�O_�����G�zf#��ō7ꭚ���M���=�뽧��   �+��\y֖hzv�%h: ����[���q���?,   �1l_s��_��I�Jn5A �Rn}�m#I/��+��z�1f[CF   4��v�c?���/���f�$ �� j��fF�.����]���?   :�����#����9R����\ǀ!�Z����E���m�K�~7�Jx�˛   �n8;2|�'/<m���& �B�T���?�{����EI����<eR�<ϭ�@  �&�O�����K$�`$ PU�/�򭗹A�C�`��)_=]�z�   hQ.w�ǟ���N �@]� ��$�?� xɗn��R����QW:P�r�V�   ZJ��^���m�+	�
n#��Qq�I��_��2o�࿐�yJ�|ߕ�4    �'�e/�j:	 U�$�$ � j��Vɿ$��˷���W�K���u��J���-  �������sN�r�M� ��),DU��K�v����^v8��u���t���   @g�I|Ϳ�}��37E u@ ժn�����|_]�@��R   ��a�����$	��!zB5���pG����   @'؟x�& H�f��P�j����~�S�࿐�J�|��1    "���}���_.� �1 �DU�����27���!#�dd于R)_�T@5    �^��z���m��"��6�$P"%�g��V����|��j\�_�ueҁ|ߗ�R   ��e�^�)� �! �KU���^{�e^��B��W:�u]9T   �M�٩�~�$ j���T�7s��1
|_��/�c�    ���$ j���T�_��뷥�,�aCF� ���s]e2)y����    U�x�S���g�I  (�������1��a�Q&�R:��a�    ������8�$ 	 �*�?��/l�]��j�࿐�8�d�t"�   ��Ⱦ=�>���]�H`��ƌ������s�7d̆������ʇ��8�M����8�   ��ҩ���ˏ���_���\����K��"�5{ h	U��̲�g|Q2[m���Ha+��J�ʤ��  ��f��y�Y_�t^����rS�z��X�X����K�p���8g7bp�f�UŚ��kllJQ7{H   ���������j����]���6`xha��R���_��T.��-ot�ԇ1�f0��`��u]9,   @��rٷ}��m���= �����R��H�,n�2�%�������/4jp��G��*�����   ������>��S���� �~� �a��UI���cι�����ҕ�1m���py��T*��r]�   Z��F&�x��|����$	@`b�ũ��ߜ���勦;��$�
�X�0���z�(   @I�]ݧm:���7s���Z�[�6� .>U��̊�ϼ����kE�Z�q��ɬ��kb2�8N��;    �s�l]�㹅M�C��%� ����K%��us���n��݈��c$���N����   hq>w�5���:t	@�m�� ����Q�v����_,��b�R�� ����   h����_��3v�t/ � ���QU�������돺S����B8���y�dRr=  ��F����Ӯ����Q�k� ���1ŗ�u�� ���$�U.*����z{22i    4E�GA�i%�iH��H�t�����d.��>�x�1�N�8�2�@��Moȧ   ���?�wNx��`)�"Fh�٪���s�7�N,�v#���Q*�
|�.;n  ��&�>y�_z�͚���I,bD%����'��o�޲KR���x�Z�Q�(���t Rn   h?�yA��M��s�s�K���=�"A�ŧ\�Yq���Z���ZN' �8Q:����  �L��������u0(��/�@o�E�i� PUu��d���Mo4�sv�Ʒ�$�U>jttB#cʇ���+   ��8�Y����A%b����{j�����T��o�?u[����]������|ߕam    �Ǝ�?���_��sw���� ��ڦF��,[�I�7���[Ne����)��f	   ��w�X�I�>�������Rm�s��n~���ՠ��s��1�q��  ���\��k/�~��
P8�?W% U �@�z��YW~y{����7h|��1F�T�t*���   ��F�s�7���ݚ� (N�T��hC�#���j��d����Oqk��j*;�$ H��=_�C    �ѳj�U��P���r;���6D�q�h��9���N�8[=8T&F��jbbJ�\(6   @-�������]ZX? �9�A�_���O��g6�u�풡�_0���JgR�}�v   p���S��>�o~Ń:t)�J\���uA@{[H��;�ث�ۇM��0�����&�$I��  ��f��6�x�J�T���8��x��\yN�ؙ���O��^W�U��� �Τ�:�b   ,H~|�u_yѩ������� l�����$��u��?ꄯc�#�$�Ea,k�����   P���^��ӏ���l�a��SL�� $ �S���%��o������j�QoIbE��0R[y�+��  P9��[wd������J��;��ĳ�֞*)��� ���/l�^����d���{
R���o�p   �FF���.�p�X
��h)�~����m�Y���|:;��V�|�\>��J��wpr|   �[���t�f��K�Uf��������������n�-6~�+<��O"    sʍ���u/=m�!`�J ���2�Ѣ��^�.�?��w���2l����q�(���6��v   @iN�ښZ���ySv�GsVٮH �����Kr����j<�����Z�(N���8�n�v   (fL�M�_\{խE���`ֳ�4*�	��Q��#ɜ�ޫ6v-_{���oѳ�*�c�r��X#�Ȑ   �~��m]���/���WG��kW�r�ha4l�5�+y�;r�;%�ϊ̰�jj*�|>R:�    L��c��S��t�qivR�&�m�
�ַ���I����]+�~�1CD���*�GJ�D��r��   �qݭ˶��{n��H��⠿���4,Ԉ���*e��+�����P>jj2���I�sa��  ��t�3>��F1��6�?Vk������M�$�3��kg����fc��N������r=��   ������x�͚��O
~J�T��h� hs���i$����w��BD�Hcᄂ�� �u  ,B����t��������k��;�Ù}�d������}�+gg����a�D�r\G��)�	�T   ,6�}����ܛ5���(u�Q�:Z �i���?=�?��|�Pq�(��X~�)|�   ,"�e��!��^~\n����
�QК������+g���G��u]��/   ��0�ۇ/��kT��
��@�o��Y��u5�XEa���)���+��+I���  ����
��n s��9��I�i=�����ꇿ|vz�Zf������ ��|  t������מ���
�MQ�Z�]�_�6��h8k�+�S9e�r��H��v  ���Y��\@���b���1ZK����$���_��g��[6J���:�_�t �!�  �iF���]o~�OD@[c�ֱ������'
�ǉ⩜rټ<�S:���:,   ���6����k�vhaLյ���g|���?�w�ԥ�07k��|���)��PIL�@  �N��KO{���5`3A-�
��P���K�1'1���ű��\ϑӍ�   ��%[N�I)� ږ��@���o|�6��qɤ6R�
IbG��(����:2$�  ڒ�zǸ�����ݷe��s��bH 4_��Z% 6���q��E�(�VR�$
�Ha��  �#c�=�7=q��?u�B_���A�8o-���9p�z^_�!�G�&F'591��@��   ډ��[�p�~ �-�@s-x��)��E2�����!k��ټ&�&55�%   �F�q�?�3�}�*ح��K�}�(�&��������K���ά��e�
�\�U&��㒓  huA�Х����e�^ D/-� ͳ��Ǿ��3����F�'k���*�cI��`H  �*���o����n�~d�/Q��bL����f�{7�ti��4��VQir|Jc���esJ����  @�[N�T��P��X�^�/�8��WR?�Nǉ&'���|ߗx���=2   �p3ݯ��w�,	P*|aY@��9��˖�KrN���.�����Q�%��q,�X��l  �2�1�k�����5�[t�|� �DT ��J�h�o��,6�����H��*Ȥ�z�-  ZA0��T3@� ZSj�WI֫d`�%�p��º�hQI�(�5>:���IEa�$�o  @39~p�W�a@�hL�5^���R�S|9���GN�~^�
�+�Q�(�e���:2�   �4=�~���~��2w[�* k�7���Y��]��������ir|J�l^q�P;  �^wo�� �':�B���� h�J������~ԟ��̚M�m�@�v�$��(VE��r\W�"   �a��,�Y�����[#%�.���&1�:�����w$��-��q��<k��(Vv"���	E���C  XT�N:�u*SŬ�qN1�. �Sn���cg��?}����S�'��ށ�   P_N��PһTz	@�(� ��
��*��_��ط_u�q��M%�f�0�����&��CY�g   ucg�3���5G?�2���� h�j��|@2�z�%9T�&V�\^Q��=�@���'  �z�8���~�C�J*�@�����d�d.� ,L'
�Pq��}]�Y   ��rK/(��/�hf�}��c��(�����)��l~�Ƿ���~s�
t$�XEQ�0����UP   5aL��	�������VS�:����}�j��^��Y5��%I��DVScS�M��I��  �2k6=K�{��C��@,h�R��ŷg]��WR�^�J�%I"/���;   ����>��˝��4K ꯚ��Y�#.����G���c�8����(��8rX   � �q�w�>��'��Έ�Y�� ��R����UF�Q۞EJ�?�X%�Pa>���
2�\ϥ"   �J}ǝ�,I���gqxC3�c����Z3��;pa�,nQjj|J�\^q��Z�  T���P�:b��)� h%��7�A�4��eǳr�P���Or\�   �q����w6_dS�*� �S��~�G�    IDAT޵�������^��?l�P��$v��X���� ,   ��I=�9�=v�A|�aJ���+{9p�Z��@�v�Q`v"���	��|��  ��R�WVP��BX�|%�t��4oH JI�DScS
s��t �se��  r�z/��!��P�2�e uF@}T���e�9��;���p�|���Ieǧ�B�4  0�w�.�W���Ee@�P�8��/9���-��*Ʌ��X��W�N��J  ����Y�^���oη �
��*Y�����hI�(�G�Mf��ʱm   ��`pYq����WZM�`�����_�q���@=�Q�8�����O
ҁ��i   X��T׳T:�)\�/�濡H 4F%k\V8�	L"m�Z�'s�����xr=v\  ��q�-*Q����#� 4O����������D��ٜr�9����h)�c䱃 �ζ^qm�2 � * ��\@���A� t�X%�Pq��{�R�<�Ɏ_�����r��/��#��f	 СR+����_�\��c;�:�L��J��/��Ԓ 㤺H  �&V�\�|.��
2)��'�,��w�y0��=��Vv����;g]�v?5�k�W?}zJSQ�� :���.n8_3@B�:#���{y��q�x��+ce�)��@~ʗ�šn\c�����z����'�u�st��n�����{��O���c�?D ���x�	*��`�)�LU[�* �8��՗�cCf��oh�p4��NDa$k%c��a� Ԏk�Vt��pc�.?a�.>�_}A�?�}���W��e]J{���F�  &cR��/���F4�
��%��� ���������'�M���r}O��Y ����eG��5=�ԟRƫ��o�3�ֺ�@�o���r�n|xL��D  `�z�9i��=�7�B�EuB�����o�}n������Z%�U��"�z���٣B�:yy���+ud_0����x��H�ݧ�ҥ���~B?��bv�  ,��7�E�7�߬� �@�Z#Ir��g4eD Z�MeG'�x��LJ�Q������]z�уڶ4S�%���7;V�������i���,  T���)�
���&"�XsV �?���8��M�K��O���!zW'/���˻tɑ�5�e<Gm��s�����ƇG���9����> @g1^�E��`���6����dÿ��������|kc��$q�8�Ǳ�q��	��~�L�O�-�K��3�w)h�{�w�6�t��n�0�ѣ�y=9��� ڜ1)�o��?�U�Ъ|c@�	 �5W�Y	��S/`��!���a�?��O2$�����й����7P�mle�k�Vu�J{Z�������͏�k�j  �2�Y��F�R�RB�!�x%K_�ekY��$k�w�O�f��Ӂ���qvX|�hu���V��%Gjuw�D��Q)��Uz:���W?xlB��=4 @J��p���| � B�q�-	ؿ�?X�;�|���[�Cy�'/�qY�թ�����>���G�-I���J{��m�u����pT�>:����� ��?�Ns��+"9PC$ jk�S�RK �ox���@�J�D�8�$�r_���8,����㖤u��>����n�j�5������:f ��<4�=1�|�� @2^P� (�Ez�r��@$ _�7j�o�����XP�0*
#��+?��K-|�w�������y0��_��D����:uE�~�����gT�=6��a ��x��N ��@Q7z��{#���?�v�/��z�[6b ��J6I�#�Q<�����	#i0���]z��!��������wՎ���Hݾ�cӺ`c�6��4������q��� ���T���>=��Y��	�@� 8|�& J%�$gŋ���ʗ5l� :�M�����8�Z��m�K��G��ۗ�ĥ�f��6���}yF���l��\� ,B^W߮�o��Ú;��OD���1��
и�KX��f��
�y��h�?@�����������K��}:{M��h����'Ы�ҎUݺ��Q���I�7�m��  ��/]���I���-�m~��:�D���/<6o� 'ݽ��� j-��S9E�P^��KT����Ջ��yzuT���\#;�ֆ�@����փ��ʯ�5���=4 @8���%�N��8QR�� ��R3���O�� �"��r�g��Ӂ��t���h=��~�ޱKt�@��Ci����联�޾L�;����o���'�=, @�9A��N *�N�� $ �ܞ�F���w;���V����|$?���ցu�i0����^�yPg��i��Z�P����[�����r�~��&�X	��Lo{^�ni��# �W�M=��x�x�h�$������KR>;ԁ����W�n��֥i���[ΎU��<��~3�=>�o>8��,  t�x�� Hl�P��4��Y.ǥ @cY�8��D�t��T /�Ԗ�ε�1:}U���Чg���`�w*1���#��sm����[��r��ۛUH"  :��j��F�X  ������w1���ʆ��8Qy��)�e���t���ЧUݞ2�/���z޺����&�o�ث�Y@��+�/w�T�D2`���X�r	��S�3sY���=�Z��F J��NWdC�$�G�1TT �������;V���=L����-��-�x:yy�^xԀb+���&�D1�{ ж�7�rǾ[�{X��{���uD@c�o h-oq -��*���#y�/7��qz��:F��}]|D����W�og�z�\�i�2�pӀ��gT�x\���6{X ��֖k��!�X�T��Cl���$Q��+�c��'7d��>��wt��^���[g��Qo@�=��ё��~��%�<��u�����d�4{h �*��f���)�:!P_ų��p2=�a@s4
���t ��u5��m^��k�,�)+������zG�Yף��u��Y]s�>�����y" ���w�`��IR���@��jx�b��y�Vf�U���#9�#/,������3W����������li���kztƪn��؄����v=:������=sU ��8;�	��W� ���z}5 �I'�Od�%Vn��qݎ�H{�6��:cU�.?aH�l��R|��5=:ue����'���q=>i2bi  ����;4	���o{�J�cL�9�w-�vN���r��wޟ�c�:wC�.:bzK?���.�����t����7��1��F� �rL�����:�
�e �ygl�e�7��xgh_6�J���z�������3�����o[�3Wuku���K��\c�y0��}����W_�X�?0��'�f 0[5 �1 �S��^j�K h#6Nŉ�|$?����6�-O�Fѧ??i��f��خR�����z�r��%�菟��*�� �����h�p��7��� @G��*?�U��}y�/���xK3�v���EG������jhi��;V酛�u���꾽Y=��h� �⸽�l95� �@�̷��q/� ��b�X��Xq>��ڿu��z	��Wۖf��#���u=t��`����֥��q����nzd\�}�ь��P�P�/�:!P_sm��m �)#%Q��u���L��C:�k{���td�%iO���/p����W'-���#���_��G�=, X�*��K"�H �G�oj�� :��V6�ec+[�)_�׼F������W/:j@�z}:�/2FҒ��g��֦�@k{|}�W#zj*j�� `���`a`�:���@�𘢟���=�;�b`�DI6�0���HӉ��)��联.>�_/>j@�A��%@}��Ѻ�@o9y�.;n���gL_�հ�ۗS�� ꬒF�Ł�T:t"P% ի�iE�Ǖ�� �8*�b��7]���O��3���t��^����{�ޖf<�ޱ�:kM�����zt\�ܗSD"  �a&V�K�NH �A> �I�(�W'r�DN��8N�
zW���9�{t��._Ř���@��2���u�C���ȸ�fY  uRi�4j�@}�5�?����E,#�Q,'7�(�M2��x�Q��`c��/˨/�r6�������W�,��E����<�[�h�� ��T� uB�qJ. ���Y�8��ټ�Ljz�@�����c����qK�����ԕ]u0:��ԟru�n���[?:�O��i������b�, �Z�$�g)@� ��J���% t� IR�$J&�J<W^&5o�@�1:aiZ�8fz���P[[��z�i+��_��G������Q  �y��Q?�)5ǁ7v8>%'��>ow ��+�h�Q`*��r<O�9�%����gt��n�`S�6��u�4����8�կ��7���#9�c p��5Jg��NH �W�5-��GټL.T�{��M� Z��V�TN&g����L �Z�����9�{��Ǘ�=Ec,�x��C:oC�n�̈́>w�>=<�o��  �	��)��,V�'�I>T���O�{�2@ h6�JryE����4��<�uy�� j�w�6��y0��o���x\_���f �M�����WP!�@�A5�!ozc��l^٧�Mfeㄷ5 ��������W7?8��\,�b���<G�c��q�z�Q�Z�ż
 T�pz P�w��K�p�ްս)9y5�V
'��s�\ߓ�Jɩ�6 t��ݿO?����}Ā��4����r>����㖤����G'��=����	=55{h �I�U�J,8�^qƪ�>�3����ŝ��y�￱�/��U�J�p���c  H����I��Ȩ�{jJ�zu�r��&���}�N]٥��e4����x(��l�����t ���9�5F@mT3�?�q���m�(������w�e<�� @��u�/�����4�?ؾBi�#�x�JVV}��g��he�r��r\��?�{�f�=< h'��$j����U2�?3�`���œ���_V�ۭ��+��=* ��������N�Zߧu�)�h���OO��Sՙ&����s����i�X��|ܴq@+x���7K��_��d�Ϲ����b	@uJm�W���\����\K J���Ɖ�|8�$P�a�@ �$e�D���m�i_6���@*P?����c�����e���[�z}MD��? ��k���g��Z ��gE�1W�ˊŹ�l�M9A C�@ P.J��'&��hN�����C:kC�����[8�?s��a$������OG������z|�F� P��uB���]m��$Q2�����Mr�)���l�/��)����NYӫ7��Z'���w$jĖ�#^\�ZX!�F���Ҧ��~5��W5�o��d�4b� �J�M��G���\�J� ������������p_�Fg����O2.�] 0�w��دWn[���h��6��o�FA����g�>�?�$�䩬>{ϰ�~jJ����0������`��^ I�ϙ= j��:�� (��0!�wT�`��Y)�G�I"9��0� ��կ�e��u��v���yl�(���3}�������Vty:w}��|GOLF�[E��L@�����Y�o��a�� �N- �.�M ���Ҁ|�$��6��( $M7
�uϨ~��q=9�/�iy���a���sN妡J��*6�t��.����硱��#��A���
���@�K�	�B6Id�HIIư,  $%Vzl,��f\7?8"�1�8�V�mQ���8�/�(,���2V�H�����z��Vv{zh<�H��  :��7>�1�]�O���{��B{ ��x����ְ����T ��K��W �ey��w?g�~��!�H�����K& #I��T��~=�O�|��H ��������µ��z �	��թu�����oh����Ɖ�ln��c�	 �En"L���G������\��,����c�+��z~������R�stҲ��]ߣ'�"MEV���  �ltz	�L`_I j�3���|	@c �0��")�2�#C�@ �n�7���o�ؗU�:Z�(pI�bZ���
3+��܉�R�Gg���	C)�=��NF��8'ОH 4{ 5G�m��`*�$���=�� ��F��߷Ww><�m�zt���:���fM4_��B��̪"(�d@��<G�,������[߭��?�o?4�\̹1 �r$ ��\9`#�����X^WZ��m �����_�ӯ���/���˷.g� �d�{h_.IP�uKTt�Fۆ�Z��miJ�z�f�  @���N�� z3?����_4d䕲V�s�v����DE  p�`Z�?vH�?vH'���w�P<�_Q`o�������<o��m��&�D�{x\��3��<��dD�  ���m�i�|#@� �	= �S� g�^Sz �e�d��|(�$z�  i8��G�t�IF��h�˗�wd�*��_e�
�S�f���$l��|�h�`J���hI��Td5�O&�hM���/� h" ���@O/���cd�1  $M'~����ge���?�ց�\���*	�+�#XՊ�R�x�����W����l��j  ��@s� �΢J H��ňb%���� �4&��nxL?�͘3��L7{X����~���R����cv��V�s����u�5=���u�ʌ�s�~3�>� Z		��"��N�� ���r3)9��� PdǺ^��5z��-���9|G���{km��ُ+��9w(� (^�?�c��iIb���H_��1���I=:U�? � �E@uj_p���]P�#)�%#� @��Gr���Q�b������@.I��U���\�_��\�c��x����1RO�h�PZ)GOgcM��� h"* ��@u��R��M��\x�d�� @�&��|xT�?4��|��._�F�m��5��?IP<�_�Z��ng��W�{��k�\����}=wm�S��b����� ��@s� �	�B�L7
#%a$�8��  �F��Q�����t䒴��^���y�+��o;���/��)��+��t��x�@��R�$�5:f0�g,K��>_OO%z2��; ��H 4���V6���)����: ����~�����G�����_7{H8��깒��+�+\�?�����{�y3w$���t��n]��z�q���9�ł
��ԡ��z �c���"%�������  �/�����)]�����Z��;��p+�o��c��sU����o<��I���[8�?�+x����:meZ�h<��� � �řGu���� (d�X6J6�N� �$VO��u�#�œ���Vk�RJ3�2J�*�/hm~��!e���kg����!�}�������u�P�$�&�Dcy�� ����'�D$ ��. U�Q,�Rb���@R.J����t۞���1-�
��/ŎM���~�kHe�f^k�����}��u�/~�J���JKR��.M���{�"�	�� j�@sэug�8�WErS)9��C��0��t��zh8��;��o]�#�d�=,�W������2I��^����>����n�~*H�{���1���R��������t�HX�H  -�
��Pp8�$�W���1@��P `����w2������~\c�HC݁�W}T�n�����
�_&I0����=�B`����,9�_P�_j��-:n���6�z�=Z��k$�h"�
�Lv @1* ��@uH .c�'B�(�������? �T�X����xhT��ԛr��/��a-��n9>+�/�--?�u��
�Y�,ؗo���~�>O�,OkyƓg���D�@ E��X�l��-m%��Ǳll����� k��'&���)���I��)��5�Z���Z����!�K�e�%�X��2���w(������Ʌ�Ƀ%iW���1��e\��ؔ��J�G Z������)��eOnWzzy  ,r�(�M�ާ{����C�晫u�1C�]J�j�ܚ���r���DB����z�!�%	l�;�g�K=���[>�/������kMw��\�ѝ�guÞq���  � Z��V6��"�    IDAT*���f�rR���k �E����{Ft��^���ktƆ~-�Ħ7ߌ}�cʮ�/x��';P.�/�ѿ�ր�n����K�+@,�<��*�mYh˒@/�ԣ��ֽ��zb2V�] ����:� �7cd�H6�e�9�,  =6��7���<H�����QYg_��t��sa��'� x�E�:H���!�Jki����]��6b#�pH^��^K�a]��)��(�&P$A	��903��黮�|�G����^fVOugu���Q�]��u�TM�~���{q�!0R�1�7a��Q�P��^�z�=�Vt�?z��]�s�I����@"����?zݸ����<W,,7},6|&�(� � �a`7H~Ӆ�\Hχa�L����%|��̭4a�G�Yw�/hG�U�}�<�輦( :��ۖO[¯�rڂz�������6,C`�d��<��� ���`��T� � ��~���1CzdӃ�t[��JD)�����.��7py��S�E�9�/��\?M`�T�]C z�n�?iq@�ր�vum��E�4S�[
*�"���pv��ኅ���u/q�C",K�L d�	��0���_f_¯7�כ��P |)�Ts�K���ױT�pv���wdZڠZ1�_�$ж�Pv��]`\�� ^uLS��lVӷ������M��!8XD�6�ֲ���{x"ja [L t�	�,	H���!��0!85���b���o,��/���H9�@)g��w䦤�������FГF���P��'��k���s��������P����[Fr���"<	,4<4=���<�@c [L t�	� ��t=�F�����""ZS���<���_3C�9�s����n<)8VV$�׷��h[هH[�u������uS�f9S��X'Gl�9&V]��:�$TL d��3ǿ��%����k4`�l����""�j��So.���+���_����g�ʺ[��Vٽf�<n����mG�����a=����ʂ��p.C���꼸�Z����9����<���
��V�J�� "���@ָ2�͓>�z���,�a�rY���(sRJ�Xk��o-��B/\Y���?�ٱB�]�D\�~'����n�W��f�_�|�C8�JtvO��
P\�����x]��~�DM��go���u�@D�KXؙ��YN�i�o��Z(P0Dk� "�&%�Ts���%����`~�	�20V����SI��r<�$���_7��^5�ZW �K$���F�U����ʂ���&�����J�g:�#9�4}��u.@��8 [L t�	�^'�f" �H	a�\(��@ӓ���%<���W�+�-ذ�|�T��~�9�64ot�<m鿮���2򃴥�[�UI���ѤC�y�6�I	�y��E�7��t��CSyLL���y�D��	�lq
 �'!�7���=��u�mg�+"��pm������8w������á�|��꺤��B�U��׭��Mh��OJ$�j/>XOZp��xB���u6��<�,LL�0���������3� �+ ���Q�z�M�� L���� ����׫��[���[����p`8�7� ���E��~~��>܈j�?z�r�>��P�����IJD������<H����������
���q�>9������
+ ��@gv �& v�����Vo%nHD M���:�������5�-cE���,L����L>Ԇ�]�-i��6�r�o�v����'M?��=�2!��4I���Tk(�k@%g��1L�1�XizXj������_�_L d�	��t?� + vO�"��� �[��-T]<���V��rPq�=�P`��蹝��k�>�?�'	B��ݚ?m'@�IS���ӯl/��c�J��m�԰�����k���Lwa"�IK_b KL t�	�~��P`�	麀�D��%"LMO�++����q}���e`���sSts��͍�(�R���m݂�m�� U�Җ���]F�����W���¿G���9q�/<4^0q׸�C��z>s\(�h�b [L t�	�~�KȦ�ل��G�� V������_���&�9L�sYw+Q��^_j�@'.b��?�}݊���e���zu�!9yn��<(���G�gmm�����:gL�,�2b�İ�UW�j�S�DԳ� �����@�k �)�7�M��iDD |)�Ts񝋋���\�e�sphoT$Ǫ$A��s�7��׶3�+���~8m߂����7���;��x?�^�P{�)��`�]���xk�Ś�'w��z �b�3L �����z�F���]��  ��"���<��F6Ɗ���jh�?�s4I���`Y�v�<�����N���=Ԇ���k����ם>�޷�����
=nO*[x`*! �V\	n@�ۘ � �a`�9- RB�0�D <)����x��|��,�@�11Z�>�C?�z��q{�#�fE�T�D��+�G������ut#�	I���)FR`�K|�vL��Fs�u4��	,4|Լ�Te�	�l��?{	�J�&! 	x���a�0y�@D��$������Y���">�4>}�J�l�#�#�?�HlFޭ놏u:G>8� ܮ�����+�׍>G���v{E�%t��}��U�:&
~�Hw�s��BO\�b��5����  J }�����X���~����,�\<yזx��"�����XaW��*׏@Sd�Ӭ���GR_�V�V)�-�k��X�uӴ�I:D���u՝�z�#ϋow���8\�0�7q�d�O�X���fr#DD�	 �����]^��U,@��Ɋ "l�/qq���{�
~�+�����{�q�tŜ����T��/Q׎H��̑��9����5ݍ$T��迶������샣�i�M�iV7m!i�?H (Y���89<�K+.�|��W�Xjp�@"lL d��T<eK ���˄��0��V�&"����e<��u|��I���(>xj9sg�#ӎ"�OJ1��
65%ꪹ��ٕ��	��D�I}�%>B�ILJt�'�>�cq1��Ӟ|	>n[�!�;[8\��wO���B߻��w��{��"���@���Ϟ��z��3gC��8���:~��K��[��T�'�Lb��ۑk�V��E��nK9��� 5؇��P>������o� ]q��n7��_]`�[���|�{8V0����p�la�c�{����r� "8�X�n�_o�o4a�̼Å�� 4<߿��s�_�x��܇��o#]�1@�X���b�H	yR��z���y��(��~�u���F�;�^O1�(6�(������xN[�P�~��5�^��1�CE�;��[Wkx�:��8-��#��t���`����Z<�4!�h�&@D4��ą��|}��w0�X��&*�	�&�O�J������<�FR��b\�N[��D��L>��W���*��CR�긮�_�恺��'���K����C�h��5k�d�����y8��BÇ+� �yK�o�`�� �L� �1�O�����ZqX�02�QoX�6����x}n�F�9�ο#�,��A�?���C�I���ɧj7Ṫ���iJ�e䠮�:�*���F����+t���k��g���ER+M���v ����I��� ��Z(�n���c ѺՆ���2��//�ѓ��ۧ�cc�
ԕyǖ���oЃ'��`{���.��%�A|��������X�HH����<?m�#�F�"��i�~���C7�"p��m#6N�xi��o\����;Q_b k�i�1�� W�Qp`�s��n�EDԓ�-��{߽�'_��{fG���*0SL�J*�$��n�"PV���AU&�j�=xn?��@Y�_)��m<�$�^7ͪ���jF�5Br�.�nV�~H ���q�l�ʚ��]��Ņ&<����0@��Ze�>��5xk5�#N "Zwy��?������s������@�c@�r���DB�
�i��G�F�ue��������~h���A��!ҧ��q�k��-����C������T�����B���U�י ������t} 羟� �b}T�[�A�>�a@\(�� ꮏo������eT�J�����U#��$Ab��f�8)H���x��aU@>�`w����G�u������j�?�H�O[m��!q�_�����N	�票�ϛxh2��)P��5Wr�@���5 ��@g� ��'��A6���Hp�@"�u���'_���py���a�[��{m���wb�|0�OXW |����uK�#�m<P�����_E�ǌ�GNJ�G��	)�6��_H	�8R�pr�F�� n�"�hۘ ����t?p�O30���A6]Hυ��+����K\X����x��y�-F��ۆ�V��`S7_\Y�ث���[���y��^]Y�Nv��.�Os[���A׬�"A��TI��B�MYY�T!�o�EK�p�ĉ!C9�+k, ���_�& �Dd��I)�՛p���U�wDD����ѕ����O��Gx���P��f�8���2I8���=4�э"G����� �����E�cm� U�[�}�S�s�o�$�굎k7��`�uI�Hæ FL8������a��.�5�z��w=�M�ZV� a��:����U\�Q�W^���N���ug��)� �G���͏Αo�yr����U#�	����j�����)�㤊�4k���~?��h���������	UI]����QgFm�k��W.�p��a���֎�z D�DH)�\^�a�0�'a�X���������̛�ȭ���)�kv9�P�������d�]̫
6��2yh��</aʁ�_���q����4}���G�wETA<�&!�}�ND_׶]d�yq������s��7W\|�z/-6��d��z D�H��Y�A�ǆᨷ�""4�5�����*~|n
�::��������Q��σ�5���s���jN*�O�C�?�}��	��?����N��@���R��+^Wݯ��D�:O����C�8>da�1��h���\X�4W%"� �c���Z�4�7��:�R��ǖ���%�{q/_[��!?��a|���(���`34���c��l���2y]���9O5��uNre�n���}��1��h�N���'�mGG����r�?r,�@�~h����J ���ꤋ 0�x�d�[xy��o^k�:w ��	Ɲ�. �����I߇Wm �@��.<DD���I�Xk�o^�ß��*�Yi`�dc�hC�,�r�X�q���Aj���`S(�B��?����5�fE��y�5TAuR5�v�=�8�H��֕���J�h2�L?(Z����;�r(���\	��>DX�2w� ��~�& �3�� M@`�� �Pu���%\X�bf8��e����(G��>��:�l�*�O8�@;Y}?�b�ivJHJ|h_�S�U����?��''��>D��?�� ,C�p��ᲅզ������$i�  �b-1�^#$ we�m��?�p�@"" M���\�����|��)���(���^j.�w����O*5]/rf�#���������7)�n7�l��|��UW!��Fs������.I�T������ֱu�������qn�ù%?\hb�Q�  ګ�hm�z�̂�J�"���W����;o-���
��#�p�����Ӕ���iK��s�;En�D$�NgHy�W�NI}�h��P����4���vL��0��mI��y�+,T	��!pz��l�ęO]k������D �& ��0��I��k���2���u���2�K�w��xb��'^��O�5������P�ihK͕#�i������T�$�������H�u�TU$����*	��F���O�$o����&>S*�J��ߪ�J�;��� �ف5 ~�k Pw��_9�րl�0L�U�� "" ��WV�W/�AJ�2�+�B�����x��c�=���Ǖ��ٖ/n�_ۮ�9iF��m��V(F����������{��K���F��}�4h+��	�-P�����1�Аh��B������s�1Й�' �f��M@����|@�@��/�`Z��x��<��� �h�Fٱ ֿ#�[&-�Ojc�z�?��_�^[p�O'U�*��}蹚�����_kM�U
��!.���*��N�@�9q6~l
`*o�D�B�hx�jS�p �K�@�8��OI ^�	�لi[0y�y"" xs����y����=����h�����|UI��t?�*���u��C}SSt���@pW��h�1�՚i����=���m}O172~N��{D^���	U�7����䐉�=�p��UN �.c4@��$�5\��*̂3�pZ �j�Ï�^���^���_z��>]���������h��~u��U;(�΄���v}PU4���iX�$�S��c}��*�m���Ǻ�*I��o{߃�	H���1&p�l�����rZ u ��� 鷶�֪0�̼aq6_J�Xk�k���[��q��~����cf�J�UӮ2�fex����	0�{��z�>Ɨ�'��G��sB�E�E;]B�n���>DF���jTM�$�����|��7�y�O��J�Ë�.^]tq���F"�9L Ѻ��ju��&̼#g3@D���x��tm����؏����`o}G&��Y^l�K�����I�Ts�S�����8���?��h�#��?.im/���y��-�D�� �g]�%zH`��d>��ϻ���a��D m DJz>��jkǀ|��u �a���W�py������C����xq�+Rl����Ѝ�wT�	�U����!z<x,nN�[��|<;b(_����� 2���1�'�RWfl7p�d�l8���Eo�yp;��FD& ��/nʐDk�@��B��J�4��QOx��
^g��>vf�eF���'- �f�_?"�F\BBy����G���iG�5}��W�A5�@�N�:�9�	�T�ޏ���w�@کI�����p�c��l��[��~���&o&�(=& ��u��z�_�3g�,`�+�h�5=/_]��WW�o��~��G�c�,�Pȵ���䃒F�;	C�*J���q[�	���I\�/�e;� W9ҟ؇�Ќ�G�
����кhn�qU$~�3��}R����-pf�/�h�.��|pf %a s��R����t�/��* ,�c�����������_;�o�q;3���`����y���&pՍ�+���=GS>m?m�T�U��+�H��F��$	B}��=:�_�$�Q���wy谽�fՕ	gF,L:��o�Z��\�Y "�c�/�	 R�]Y�������'�^������s��߿���/����v����ϵA*��F���&�	A�����H���w27?i} U�68��>��x��}��C�����)�:���z�_��5$0�7���+�o�V�@D�� Y��*�,�I�O�߂O�5����5�η/`��f�1"��-W]|��9���n�,�����#�(�Դ��qA�6�W4=@�J�u#����B@��q��D�y��^wO�(�W�=9�׽��DLB�c���^��6i#�2q��(NO�`���?�O��!" D�`�`��ccx��>s�����>^���u���z��Js+�x��<>x�8�Ǐ�D�1�s�ã�[Ҍ���'�Ie���l^#a�>��|�`�j �=E S!���?Z���M�����Q�����/xp���6���~qJ"� & ��
 �C�LW��_zO�v����÷�C��DD��o^��ߞ����{?>r�$f�a���Tե����m��I������*���Eu��[�o='iN�	��$�f��O�9���T��:��~���u���B 9��x%�{�N��d%���� & z 3 ���r&>r�$�>4�'^��ﺻ��    IDAT?{ϼq���5]��g.��n��[�q��!�}h@��^�j�	Ҕ�o�O.G��m�(Q>U���n�U�u��a�Z�紵���h`���@���̗�$���t�>�!0;Q���2�O���n�yoIDzL ѶLV|��x��1���y����sj  _J�>���nT�g�~����ؙ����۠M�=/|\;�_S!��^tA?]p��Pտ�~(*4�I� �9�r{�}{_�U�?��c��G���~�;1���G�qx_Ŝ	�mz�h��  ��rh��}��Ǒ}E��o_��t7�8-�����x{����2^�����6����كI9G\S�@p�$ͪ��f��s�����i�c+4s�S�:/<:�O�h�&�:��l=ϱL�=8�ى
&��Mn�ED7�	���J��@1g����x��(֚����"�~�:�-�Qw95������|�:�|�:n�_��=|''K-�Z;�jn��������۟����#��Ǌ$A�����?�*d�I#�I}�d�_�nbb��o�)�05\�{oُ�m�_����=�� D�U#E���g��x�9��w/������ED�~te�럿��������F�v[���ˮh/�r��J�C�%�AU��M@ȭcq��E���U}���Q<N
�}�&bǢɓt���s85=�SC-90��Qw1@D]�X>>����86^��<s�_X�j�ͺkDD�[�7���s87�������	/HБ`��S����mk6t�����C���������s�#���ǝ���U}�?���}o��6�WƱ�
�NT:�'"J�	�̱N���X)���� 8:�g߼��|�<������{"l�.-T�߽��_�ǻfG�w�`���Vpr;Y�?z,�.��qڭ�:�:9O����s������T�d����B���BL�q��}84VB1׍[s�KDzL ю;�������ĝ��ګs�W�*ν����h�5=oͯ��5|��w���&q�����e���Swć�',֗�'�χ�h��2��$H�-=I���Ots��I��
��i�Wݺn�613RĭFqh_	&W�'�]�@֘���3|��$�<0��s��Wpa~.+��0����<s_{u���c�e����#2\�~�
����6�؇�O���>M�u��񁽦��?ō�����c�B�4���ce�7;g'J��O*�`��v�d��?��i|�i��s�������奬�ED�.-��+�2�9<�����=��0R�;���KDK�ۂ㘑��cu�e��$Aڅ����r���*�ו�k�P4�� ��1;Q�����
m�"���@昦��d���2�^��׾������Z�B�DDզ��_���/.≗��s��}GFW�O�0�-�����8Z! 5mG���ӿ��>R�Mxlwn~��?�������8�����sd���+��ޒ���  �L�'&����܅_x�1��W_����iDD V�.�i	/]}	�����;�c�;�$&	t��Ŵ����B�UI��vC��G瓒���*�VL�:@��q���869��OMuiq?"���o#"�gg��럽?u�A�����k+���Ⱥ[DD�k�>�q	��_���Nჷ�cz8��m&.@�I�@���h[�FR-֧-�W��kڊ�ۚ��=�O�Wt��q�61Q��̡1�D�[� Ț�u�zK�4�['q��a<����{���s�@D����G߽��^��w߇�Ǳ}E��s�F��?o=ފx��S��kK�5�q\B�}��д�X��������)	��O�;ۦ�c%��`vbhJ�5X@GD1� ����T&+>u��sb�<7��ׯp�@"�uW�����o�[�o��Q<r�8f�7���/�\?1���'�HPT$�F�}�ⱪB����������~��hK�HتhPO@�8<^�-�����B�����W1�9& �t!0Yq���&ql��?y�~���\˺kDD�s}�Kk�����K��}q��aXf����� ��ӗݫ*�AtL���D*�HwwW������@[2|,��B�©�øez��'V��%�1@D=/o�8;3��3C������>�o����Z����-�\�te���_��e��d�Q��GG�u��*�IE`:_�;�*�v�QU�-�F����?O`������MV0T�%�ID�;�  �=ev��_��Y��[ſ{�<�򣫸0��]�h��R╫+xcnO�>���N���F
[�{�9��j+�O17?<G^1e !�o���oѧ&���T-F+�Ml3��h����"N�c�������1@D{��x	����8{`_}���W���B�DD��.-aa������Q��*�6[+�Y���	З�o�h�y�b/�Q� iʀjN�nڂ�2a�ɶi�о2�Oaj���mj� "�mL d���D�6^v�3��c�N��=����/�o-d�-"��pa���5|��<tl?q�4F�v뇚}���2y�b}��{M	pῸ��z)#��=����c%�v`�C�B��{K"��@��-Mt3!0^v�ۦ���}���y��7�������J=��e��%�-����/��_�c�N�#�M��h���w�rN?���j��1���>t<M	��ϓV�WN[�m��c��*�����z�kxoIDzL Q�(99=�3��[O�ǟ>w	o\_C���QOx�w���5<~v
''˘v��)��S�[�&���Uh����'�B �+B`_����n�A!�[e"�/�V#��3Yq��}�4>v�4���o�߻���Y���h��R��k+8��U/�÷N��CÛST��������ch�[m���X\]��lK�GG��n)M$!0T�1;^���!��OD}�	 "�[g��T��>�?y���Kxk~-�ne��Z;\�Qŉ�2�ŻO�C�6Bϋ��Ǖ�w؇�xN��$��i/�o�,�R���q��(�G�)�`"��DD{ Y�$ю�Y�88�;�~�~����'^��u���z�j������E�Տ���?�#��m��u$fN�.I������s�UI��nJ-����2�(��%�`��Fɱ���������sO�rז�P  �1���g/��##��-�pt_	�zE@t�?6��P��R��Ǵ��t����09\��G1Zr`�>
���0�5�I&�U�i��ӓ���(�~m���7�s��ȺkDD�[�7�W��.-����x`v''˱e��
��+���cъ�``�z��e82^��}%�."gm���[� D4��
6�}����O���_y�;�_m�+?��ﾵ�33C�ĝ�1Uq l?��:��RP��J�xtg�`�0���%����P��"�dL �@��c����}%��g��o>y�u7�neΗ�,���s�T��N����(�,����͗����#�O @9oav��c�C��m����c k��"ʜm89Y������_?v
��S��G߹�׮���� "p���//���˘r�ɻ�q�t�[95 qN�y���`[��q+��i(;6f'*�ufd�V��%�`��(��X����#�'������5<s~>�n���Ku����ĩ�2n?8����b�dHW��xNF��e��󶮵���JG���?\�H1�"�& 2�4-Q�����1;^��G���:�o�6��j3�e��I���.ި��*�eG�a"9���L .��)�$(�,���85=�ɡ������ޒ���  "�(9>pz����7o��s����P ��jO�:�׮���D	���đ}�U�h��_���P|��ӣ���p�A!g���DD��  "J09���O��ۧ��[7�_z?���w���'�+�5\Y��[��q��(==��Cy�7�q���:����!ga���mF���t��!"�kL d��ўr��Q���݋?x�-|ṋx��2�^��""ʜ�I��k��ѥe|��8{`�E�����?B�3��BG��qr�,s�K�5xoID1� �������!���	|��������^���QOX�6��߾�g&n��ø��0&*�r}���+�G���c�p���(�m0�'"� �c�h/2���x	������������o|�5\[�e�5"��5=���,��x���x�I�sd9�h�������3#8���B΄����ޒ���  "�	�i��T��T��� ~�K/�K߿��� ԛ>.ިⷞ~�x}9;����[��I�N���z��f'*(9�e%"�~�uɡ�"~�����GN�W��C<a�+u�>Gc��^���s�Vpzf����Ԑ�bd�~��X.�pǡ})��,Q�b����n�ƿ���/^�W_��/��m̭Գ�Q�<_����*NM�q����*ö8�������1Vr`�F��ݓ8A���0�5n!FԗJ����9�����O?p��w��KWW��QO�_��[�u�xy���������S�1\�!g1�)��$�L �C�sx`v������`�
6�z���l��n�C�Oc����#"�Y�%"�a�!��x^}	f>���0M�w�D4�ꮏz�g�OD��  "�MB��5�כ0f������ & ��vCpJ�h�ѫ5!=���pr��;������1�5.�B48�w���o�kuX�<̼�%��h��v�{xoID1� �����D��]��K+pW��
+�������
Q����\YCsi��B�LQw� k��'�?�~�EcaFΆ�ϵ
��DDDDt�  "�Qҗ�j��ۆU)B��@DD18�DD1� ���������K	x�&ܵ��Eؕ��������h70�9��G48n��.L�Z~�������Ɖ�(���D��;G"��DH)�.������9N """�DL �E�;Ta�0f� apj �1@D��������M�#�;��êu"�]�@�$��#;�y�RB�>�׮�plX��$"D��$�L d���D�AbW>�B�o�h6WZ��'�D ���%�1@Dԇ���uH׃�z0
$�Ơ��h70@Dԯ���z��*�Zfс�w �@DDD4��  " ���_Z�X��,`:�[rf ��` k�x#R���]@J�]Z��7a��Ŋ "�~���5D�˘ Ȝ�u�h����] ^��ހ��0��Ņ���3 D�� � Z��Z~Ӆ0MX�bk�@""""�K��$"dB@�~�Ec~ͅ�{D�[gF��~|�#Yw���������Z�hM�R�U)�t.H���X������=�_��-xg��g�_Ϻ[DDD}�	 "�]�G�d�Op���W�0�̼a��9�ŧ8�O�}ӣEX�z�I����;����hp�ϻ�z��*�jf!�X �P��NT�s��£g�qd��T�L�c��&����ג�b0@DD����[�A�.�B��˺K��ٖ���2�_��i�3;���$""�L Q<! ��Wo«5`X&��2�iB\K��1���P��>������辬�DDD4p�  "����h�/���0��|ns� "���">5���0>xv9U�?�8& ��vC�M�lU4�nkj 
$��OM����nݏc�Le�wkY�~�= �]!���.=�����"
�-���C��̻��W���fD��g��b0@DD7MJ��*��5X��\+�c������{O���9��Ӎ�f�g"����3""���nwi�]�U)A�
 ��?R�'&�_>v+�#""�QL Qw|�Gca�c�pr0�S��!���� ~��#��ٙ��DDDD1� ��i��������MxVV��i}�s�9��~�n��p1������$���������()%d�E���{�a񟟽��1���܇�OMe�"""� ��2�,-���ϻ�]��X�L�[�%y��=���ه��33�*d�%"""�（�h	@���jf>3�D@/sl�Ύ�gf�wg�ODD��񎋈�v�����V�W��,�a�1���NV��9��6���E��""���	 ""ʔ�%���zV��q������L|꾣�ܻO�̡QT�v�]"""�.` k���w6�1�fKJ	���0lf!#��09�[l���p�=�����qb�P�]j-���̀���5��Q& 2�./���Z#^L���.��
ۂU,��� �ߏ;ir��O?0�G���]'���f�]"�m`�ODI� Ș�V�l4!]F� a򦋈 �F����5`�0l��w�c�8{h���(>u�QLs�?���?u�	��	�'�� �uyV��u��hG�N�#B��<�U�ހ��aU X-�g�����ġ�2,VY��� _��"�& z��%��:���rFށ0LN ��Q������h�����`��������>0��q���3Yw)�?74ht�6��G��:�@���[[d�]^��l���a�l�[c�ީ�,apW����0+%�ͩS)��w��?z�JYw����}����4O"" �K�jx�L'��۶9�E���K|χ��ö`�0�y~?j+�����w½�&����P��V9�v���!�L ����Y�р�lBX&�r�� "�֎�
�Zf>3�U6�?v�|�='p����Ӏ鏨U�����F�/5���x�h�1�'���M���0KE��2�"�S8�y��֎~��j����G��?��{q��X�]�I��Poc�OD{ �����4�Uk�UX�Rk�@�o#Q����~�E��;0�y��{0
�X����0��{O��>�u���N���[?����u����E0r��6��E�4weF�#���X��z��v���W���7`���|�O���]���]����)�(gݝ��ǆ2���u?�tt����bĘ��I�n쑽�Q���*b��hO�0ͮ��w�
�V��80Kž�1���q|������������~nh��ƈ�v��o:����`�OH߃���l�, '�.��Kx����\jm����c�3�>�Ͼ��Na��˺KD=�o�� "��@ֺ�m��c@�	�Z�QpZ[Z6�at�"DD{���t]��o�0MX�2'���-���}%|��C��Go��d%�.��nn����.؏kj�� "�a��z�ހ��0�y�Bֽ""ʜ0H)�\Z������0
��NX���h	��}?~�Q�|2�.�"�8�N�����螿���0����Җ d��y0}���2#7��z�W��o4`�.�b�'
̙>t�a<r�|��Ø�d.?7���������!"=F��NHχ��
c�
#�
���.��$�0S�Rn�`�6�J�g
<{x���x���W
0���n���c3"�s7K�3�c۱u��!�L ߗ�W��U���\�DDh������5��֎*�e��b����ON�x�<5����h��z�J��s�㮑�V��st�`�OD�xg1h���@sa	f��-�aۀ`E  6+�JF�ޕ� �6qh��{�O���{1=Z��k��~��Yu�:�?u�	��I?��
Ӏ�h@6������B�DD�R���"�\�����۱D���2>��1|��c8���S�v[(���������:DDQL d.�om		Y�C6���*�J���v������ۄX3`�0��K��s~�3���0;UA��E3�Y��� �Rn���*�ߍuZ��N	����#����w���%�z~m����B�D��8fϒRB���%xkUX�2�\n��Y����6���3���.��O�s30�ou/���p`�:	""0�z�[Z
�Z��U����z��./�E�z�N� |����<�|V�y���    IDAT�&D�d�H��C���>��u9�IV�MR\w}!��3_8���Q& �� Dk��e���a
=�5���;�� �Z~��Z#�P��.�p��	|������qe���s3d�5������XG�u�.,ȏu�w!�'��u�Z��w`U���Q���ԩZ~�öaCD���� ��n�G�a�h	��j*"	��4�Z��|D��?m ��_����W�h�MX�
��Ū�:�7>�ԙ�*���[
)��ѻ�~�N�pe�m����_��V�AW���!"=& ��g���Ⱥ�Fmf�iM��X QZ{��N�����B�85�_���̾r֝���)e{���J�����b[�'�	 �!����ju���b��q�@""!09ZD)�^�:֥�7܍��������w(�=���Wk@z>�\F� a�m_��������9"��5�9B�w]��Q��,[;N ""�t����o��?g�R� ζ�DDL P���/�.-KK���<�ſbD-�Q|���A*)���V�]l+�:��� ��;�eM�Y�`��K0uX�r+	��i�I�.�h;������/�vF�����`�v�0��h6�a8�BF��B�DDD�F���׏9�~-��0_;;l�_DDq� ��#$ �^��h��m����d�3ꀔ�����d��@���d����� �܀|�K	�рW��,�`U�U�!LѮЀ����0���R7��U��5�"�B²���ظ��Ll�����,���!�O�O��ꎷ�c%�;�p ?3D�� ��������5��"���j�>B����V�����MQG��R��ݝn����~�:�	��- �6F\�! =��
��5�<�b�;�_J! ���q�" ���L��{3���s30��� �����~f�( Y�4 ��<�kk��&���z����z�/�V����\'����-~ ��7r޺��C��c�E=�5��5�p�]�Y(�,�a�6 X�%?�G��[�?&P�'ڮ�(�o]�[�`b s����рl�C�Nf��u���͇X�HlT LQ�����wcn|��#{"�& 2�/m)Y�B6����( L3�n����2��i����@�ϊ�r����m�2���@�;�u����Z�/�KD��@��O�.èUa8�b��"\�O���PJ���F��<�� ~މ:$��͠P�]��4�~N�1'�'+�4LD��	 �#|׃�\���{x¶!Lk�#ʝ����~D� �N@F2���3�v�È����'��?e;S'�h�0@{� L4n��Je�
�A���t���MX?��Q��{u��N��k0�'�1�9~qo�a�o���0r��#υw���R)!���s�D@t� ��b"��b���A ��/t,À?�r�����QZL d�_�7CJ��U�7j�5X�
��˺[}ŗrs�>"s�% !�v���u�fs���Ƒ~N��N�N�Rn������"����Fu ?3D��@����d��FmV�sh8�N��>¿�wR�]'`�� �˭�Ї� ~�c���k9T�~	��9���$dP��� �a�][�W]k�P(�
�m��nfK��7�X��FA_'��(Lv/�����3�'��adD�G� ܕ��|F����R���7J���	P��OL��͍}������tt?���.��r���w�$�N0"���w��t�+k�0K%����;��+��{�4��z� l�I���y�����8�W�F~�����|�A!!�GλU���-�Z?�N�`;~�	 =�_�;N��᭬�o�a��\(���?x��-[�� ���BR���LԱ`�W7���� u�	 B@���@�:�qZ;�`Y�����  xc��0���'GJ�ofz��K���3, (���[���og�Bb���!�L ���z��9F�#��27��� )ek7��D���)��<'��hOD*6|���&����O:G�p`�+Tgmgǁ��( 4����^��ua
0E�0��Yω�ꊀ�m���?8R�T濙���*���0@D�w�F9?��@D�` s��Δ��we���R�FD���Z?[�#���"0¿�n R-���X��9�bc�@h�A�9�E	�+o'k������� ׿�{����k���h���" L d�_ҽ��=�KK�V�a��`�r��u�2'e+���#���Q�͑��� �����JN "�K�H7������_���ĝ��I"J�	 � ! }�]��Z(�2a�=�y��?V���m��H���:Id>=��f���5Q�t5R��_�_=D� Y�uo2L�M��a�0r'?����H��\�I`+,�O�ؚ�_/ۏ&:��1E xNܖ������u���� �W䏻N���4���"���Q& �bH	x�5x�*L;sh���C7 �9���R��15`s�>Z��F"�u�pb!���$�F��֟��	��QOi%��ӝ.ȗtN�#�ݼ�j+E"� & 2�/�=AJx�:�k�a���F&jT� ����̹O]-��門�'o% �@��9��v�-������׻GWN���k�~~f�H�	 �N&�j~�*�RF>a��Ǩ�R����ω&��x�D�Mn	(7:�����*�^�@D4��a�n����^7�7��5 �(���\�v�z9����V������vj���I� ��	h{~��ͫ��o^2�N�\J'����ω�\��� �q��H�b;z�Gѳݏ�N�?�}"�L d���{���&��&���b	�S #�u�ܨ��9�q�l�ƈ��n�L,�^' �؜-�U*������0�!�~nD���>0���P���!�L u��y�+��5XCc�W %d��k����R��s��	���ѝ ���#�*`�wԭ�jS�"��h�h+ ��wk���k�]g���h�� Y�uߐRB6\4���X��>boWl����(�O�NM�*�T�w����OS��@Ԏ_�D���������N��'~�Q�� �����a��V��k0r�b	"�dݫm�Z`�?�@<T1Ilk��TI��xt:A�-]"`���"`cj@'������s��N ?�D���f�fIe����~���""
b�h'��g�jUH߃�l,��>r�-���HE@�~C$���	t���rp��2�������A�N�\�s����{m�d����;o��`�����	�ل�lBT�`K0
�{Ց� :tSXL/��^0������Z�$��q���`c�)C��4��m,���FW���Jw�����U�V�����Ō��SS_���%z��v��DȲ�;�l{@DԎ	 �]"=ͥ����a�ި�(��
�7� �*`30�̡��:��vpK���l^#�g"�F���[\3�2��OmW�G}�_�e=ht�n�,4`J0�\�/��wT*J�7���z� U��Ci^#fE�`[���R��9�uT�`f� �k���|���+��:�@�������^MrdY���zj�Т�в�B	tUWuMwOO�ΰ�����>�'�'��k� H3���������LO��
U@A'	�	 R�_>��{Ͻ~��=2"#2���P�p���#�?�;�(���<��P`�?�����]���X�=v���2urE��_��G�4=�(!�PK�S��$�L�5�R�P��t*��᪂��i��/��=>����� Z��Fw0
:�X[\@���>1`����s������S*������5_(GX�:~�ҦD�? ��ԇn�xhk0�L/Ԭ`���P�f炎��~���A� Zk�w<�]���y�m�G���(B�" Ah9
:�������W�B��]�^������m���fM����(_�������S��O��'�V�
�O��E@���\��"�c]����/+�C���)
��т !� �j�GZ�k󯠗�� ��mQ(P�z��5y�]�L}(��<�dЁ�j�� �"�bp,|Z/=��G:�~��X A�˰���.�+۩�i �ǩէ)�_��W� ���Z�xv����tQWK���x<�܋�r����u|C ����P�z��4��u��2�A*"ߝN�Z��O�6Vn��96f]� >b h9�-����s��^!N�l9����f����6z�V� �[o��u�����9��62�Ӧ�ɊqjO����r���Q!s,4�B�� ��:79�����*^�F>r/o��%5ȣ_OZAA���A�$�  mM" �5�W���K�ڶcC�|��f�g�ȓ��pz�?y���	�	�����1����3�@ͨ >� ���������h&By�  ���KKX[x�����vBu�4="�	��F����y�My� w��u��߀:�P ��#��L�:-����ok�TN�B ��و���b��$��D}��z��j��5I�@� U8&7:C�S����<Q�Ђ�d����! T,Q�͘ ��uZ
�VV�OvRh���#� Bb h9��-ԇ����+��K��_F��pS
:79o�& �� _�+��kE�����fq6�?]_�$*lp�V�턧2���Is`���B�%<�Ӑ.롪�߈p�v��� U@��_ma�����Z����C@�ܧ ��0��HS&v)��/�N`cf
��T,��׶��{����������3-��16��` �N�
Y@�^�������B�s��M��DP�י�U+��hm��" �8#� b ��O"B��*Vg��67�����R,�
 @��-��{���	��)e�d���Q'�~g�^��	DG$� �p��H��U<��4B�й�@��w{u���%tmK
FQ�C&���7۽�����7Ԫ����2�nz@Q���`���H�T��Ni�{3A���t:�@'��������������"V���k`��P�4W��z���F�g��u�AMW�N�k\�&v��P����}�0N��ӧV�A2P:x�����.� ߛ����6_k�v��ž|gA(@ ���� ��//@uu�{�n��j�c/�<�$�ݜ�4?^��z��oq��k�	�c��^A^� Jpr��[2��_T' tL�ן����q�
rW&���.ƍ��7�q{v��y�s�� Aj ��#?�B�ѱ��������wTzb@�]]���a_Ԋ
 q��:*���c�
2Q�c��p���Mg`�o��;6ak!׹����_a������� ������jks�,Y(P��~�$�w���G�BۯP��|C���("���� ��Pz�����*0�@A�C��9ۚ*_0��Z��9�V��S���,b �N�
ξD�����Q�`�!@CC1�;/�G��d�S��� 0ѬX{�ST' ��=�)P�N@���_�N�ܝ	� �J�ߎ������I��A�@� �j�Zh*B���xeja݃È�3�;��3�Ԟ��>�8���_�N�[{�Y
����w7�S�N�|��2b<�(����:���ɛ�=�MS+�.A:1 � ���չDK��ڶ�����i�駨 /\���s�zn�8*���d
���}q��l:A2H�N@��AN� m��(z� �P���c���� �r��[h��X[^�ڳ��D48���'���! .��	���~� cX`C����������N�1�h��:�	Hs��@�����3(w�C����lx������E�2��;#B>b �%�����xy	Qo���?�>�%�1�����`c�E�}�:���ȸ�(��u�>� B%��-�#�����'��# A�(�D,�g#�B�{�}C�������P'� ����+�M^D ���C@h~	��:��NG��s���/=� B-� �j�\���(�	e��K������=9 ���i�{cP`��4�?T0���Ty��y�cڴ�ßSo ��_�%1!_��@�� �E���/�����7H��  B!y����L�?���׬��i����}Lp/�W1=�į���/>?�܌
���C�e�`��K^�.3W�qZ�ѯ�!��� Z��|�M^��! ��r�UZ���0E�\�YP3= ��͗�� ���͘G����!! �P���͕�J�}��A�t�  B!<�?X�.���=�ϊ�4* �<��VD ϧ����ma�
� v��D��p�:�3z�����D�t��ވp�м5ǪC�WMYh�B�! A
��p��������@#��^�:`�N =9 ��	������u���1i6F��Lm�q��v��) ��>�+�$E k_�
����z����Q��A�C � Ԅ?	@�ҍ�<}�ߍ
���N��,/Y' �����>~���1��Иy����� �P�u�I��� 1 �����|��@B<�2������y��vjH�����!�"B}2�,��1,���Bu�ؚ��C�۹�� Bb h9��-�7E�ds�! iT�P�N@C �.H���(o����j��	 �� Ր';.���H����:����� ��@�B���<x��N?��Oޥ��3[x�dl�N 3�m�v �cC��:~����ۇ=�l�@� g}d@HR�3��/�N�܎	BU$o���Z;�&d��m�G��Qq�Ƈ�稖V ��� A(�r�ɓN:>���U'�)������	0��s�yQ<"��;���=�LT��솕�	�cJ�� T#)g��[�a��Wz#B�;��� �� A��Non���zɓ���y��:��� �>��x׬O(=�G�2d���O�ޘ&�@n�:�օT*r.;2�d��i���:AH@ˑj��q��t��o�w�! T\�Q}C��NP2"�����,�"���a�R�Y$V4�������*��z�k�ɛ�u���uA�  B!�G�1!̫�W1d�'͠L2(�q���I#�l��O�>���}�c�.(v����ck^�*⾲rk�2�:��i��oר���~Aև Z��j�M���yA<��� �� Oy�P3V��/��N'�#4͝6����ႁ��ŏ�oO�i��1�v>��O#��9��ڴ��MǠ����+��(�.�A�@ˑi���^�܂x&��	0����'$C�D�P�p��`�N� �N-�:�dڧm�����.4����&;��\���A�MK�r7=T�h��]���K� �E �F~��M�������1�!�ԇ{�ˆ��F����4��-�Yo�An�9C����Z� Dc��V�eƶO:�8�߮!�u!*�%O�b �ǩϢ�m!�w&"����xIC@�#����xd���"��O�|�~C@�X��Q��q)�M%��\�^�ya_}l��+@Rt�%���f�H��M�"�/�A
@ˑ_i����3�Y�?��I����e�P���:��UT'���>yu2�M��u����N ��	hXCT�N�Ծ^���+��f�6��)�Z#.����t'x��� � � ����7�ty�5/{Qu��:֓nF2s���P�t�`{?ԟ��S�������9h󟷹�glq��h��t,Q�/�O��l���(3A*  A
qr�sB��	H^�)�    IDATBC@�x�����!�.xz�o�-��^Ԫ����pa��ٟ�ݥ�jb�}2~�����7Q�-K�)g4+���p``_��8�@P@��|SA(� A�	�k_O�?m��P�<C ��~������I'�3����~� ���P ���j]�̧�=v��}�����@Z(��*�B�|=A�1 ���m�a�-��1��s�Iy��5��9� [' S�n���$`<p�
����M-V'�����4�h���=��T�{{��6ؠ�����t�R�ң_����G�E�;#Bb ���M�"����TT����I�栮I{�_N���O0�#��y�bO�7= �q�v�����M��o"q�]k��t�Y�_e��_A�b �'����*�i���%E���`�q�Ud�/��}��C��Xe���*� �F����Ak �q��1�����������(5Ө�z������A1 �P�dg�Z'{#�ǯ���e����w,�!�Ys	C�ܟu
ص���>v��TDM��_�����(�~Q��# ��@ˑ�k��)�����7"�d�?�/.�m���Ԉ�}`:�_�?��7�ͯҜ ;����_�S :��]�K��m�ov�3��F͈�A�� Z��zm� �"{\T{���
�%�r.U�����c���,�
{�F�S���x�,U�}�N����;F�e*�[���&
w��y�}����jȗ�Sȉ�i��/�T�'�eC��wF�� �r�WZho4�x��D<�AO:��3Կ�y��f:c<p�	{��HO��P��M�?V��	�9�^��w�.���,�<��B�cWl_%A��{�1Ԉ��*����ק}��wF�|�  B! �o+�ͽ9�Wۧ�9�>/Կ����ݬ�l� ��g@`~?�Ze�C�y��.[�(t"�Cm��a�~E�o_cA� A(D����x�����2�v��8:���,�
�P->q��RtA�#y�LD@�������z�!�3��F�3��p���#���o� ň@�B����+�ow�h&����X��X�^�N �9�QJ�	���:��A�>汃��#t��I� j6�0f�5T�3�Fk�wa��� ��y'�A�@��_l��!G�u��=�y�~� ���� ���OQ�^�����]a��9n�A�� ~�R̬���O�敆oq���]�<
����"��s�wF��  B1���|!�lNoNH�Sm?�_�#ˆ�󈄼:������}iD@�P��G�!�"�`��*ѫ�¾�k�J��KR���"��/�a#@ˑ�n�����!�����! S'�<�U��O��u�G����	�n�?�v������VF��^m�9m�<��W��&s���^��O����# �A�� ���\�Tg��<}.���@�p�ݭ�$�Ӻ�,��Z�H�g��s :MpjT��7�����>:ֈ����Ǣ�⽙�
�1h�W��`9 �Ӎ�#Pԧ�ᡸO�$#BU�  B!�W��GVM�R' �ͯҮ��Wl�Zul-@��H@�N�ܥu"�C�VZ��A��>�(�7ģ_�I�AX/b ��������T1d�.�B�Vx{��t<�@;��3�����N@�_K�Jh�ʀ�*쫎�h�G�N��t[=��.#Dű�;#B-� �j�wZhs�<ܡ��U'�	�/Y'��T����z�h��w:-,�����}�1�\؜����&�E�[�_�X��|gA(@ -G~��6'�c� ��~ �� �ׁ>\�+o�	��m�Q�8@2B�A�4M�[���)��B�Lj �߽7��{GP�2oVq��5�#lut���m	���
��*� �A�� �$x�8�5+ug<��������w�����lL�O��7(��#�b~���lV`0�����E	u:�Dh��BgA�̚)܁v�5ږX�H��C���B��w	~^G���}r�� d� ��(�T@��'���P�E�y���R�f��#�:��Y�ɨ ���Z����̼1*͹I��-� t��]1_��K��r#�zu��e�b ����t�aN�{�P ����s!�� ��y��v��E}�xP��g:���#,Bm������A�Qh�T�~�*������� �p/:�L�;�,t�F�y�j= S�����9x��� ?5��N@YC�b�]:瑇�r��1���� ��:B.ߛ�#�W�/�SU�72_��O��>�� 1 �����zO�佃�K��	�I���N X{�>~:A�:L��^�N����J���1R���;�38������@�\�Ѫ^q�YV�����X :����lH�Fx�"�k���#�  AJ��S;�Iw�����~z���H�{Qp���
�s�+���}��O2�� s�Ç_��(�ܹ�ىq�8��u�ǃ�M�}ƌ*=�Ë���tuE8v� ޼|
{F�Y�G#�p~��"�%]F�*�@�B�}y���2�C<yQo��O��i�P-��P��G:Z>��F�um�uwc癳<p 3c��4�k��u�+��ѺD�:u����+��n�8���%a300ЇCw���8���E�������ո|��^Q8P�� �0=�:���`_�:�!���1�����jԌ �c�_'�0�?����z�����/aqj�Ϟb��Sī��٧ 䶬P�q{���wڗ��>�ݳ'����{�42�X���:Dz+�G�1Q��A(B -G~���&���g9�	*W@�u4���O�� �<�^�L��ޯ�k�GjkT�u��:�lt��l�	`u|Ta`�>��������M�_aӠ��n�6P���I��_�6�5�wr+0zd.�?�ۇ��׋8%�L���&��EZ�D�	�P� A(F[����O]�Z{�L�u�� �u�;��#k�	���Y��	�����w;����.��gh��ǰ����Z�,Ԕ� ��� :絰Yپ}�G�ԩ��R���̣�!^E�W�E!� A(Ds@MC y�(�ؓ��:NA�:~z �)�P둀:�����a����?��G�c��!,NMb���g��X�ĸ5˴,?j���#�u��'�fs��Յ]#�8u�Μ>���n�Z�����^�O���f�
��>r/ܫ�F��>U{��_��@��gB<��x�}C�_'�D����H쫷``�:U�� �1�AC@	�z�0t�0�Gvc���^>���K1l"4�S�O��h�Z���Uh�Ha��v�8~Ǐ��m�i��},&�D��c/C��ю���y�
���# ��� ��:׆����Y�lD@�pz
�7�j�����O3������<c����F~���=�`������ǰ42��Ǐ�0�4yb���x����,! ����?z �G�'�����3��5\)�_;���FE���� �  A
��c�m�?K�U�����قy/ؗ�C&l�/�Gc��װ�6��%�>����?G�FY���jr$���QD@=��.��B��6<���1�?y\�`�Ƒz;������{5��<�^u�z��s����?s'Oƾ�;���c<����&��7�H �Q]L�N��SP!�!i_�.���P� A(Ĺ�����9�P����Ԍ
H�!����фG��	���K��H�:�zzзs};G�||�c���|��req%4�����$q_W݀*m�Tc��˧�=�"���ݽW�<�={w��~����6�@L� ,�C<���T�G!1 �P�F�� ���J� �@u���D���p����>�xW���"��4Qz@#�ކ�3����,L>���4⵵��/4��q�3~����E8����#�00ЗD�0�>ͽ� 3�
�4 N��V*(� A�" Aj����@yC����{�:|J/ԿVD���{�S����gC֊0s�q"PH�yo��`���<x����Xy5'��7��o/=B�Le�z3=���k�&3��.���pp�^;����P?��U���?]1'�{�����u�1� Oz�F��)�C,k� �@ � �<}�yO�d��)����}L�?��
�	�Α�A�H'1�{�x�s�Mz�_' �A�ѫ��4�fI���>9�����<�3woce�Uf�B9�5��1n���Ʈ���T5:��ovl�[�N�䱃H�yx?���4 ͅ?��|��G�߽�[ݣ_q�±j�'��"�V#�Z���F�����H�^��P�N�/�PXq�����7���ꯁ���y��N�sդ[3E�B����ǋ�0����զ�'Ԇ>*"�s�Vi(V���w/�o�Fww�D��1��Ӿ䅉����@� �a�0���s�֣���ν Bb ��x^�>/�G7w�:	Hv��Aob>�?�}���>��-�T4l.����]���'0s��Obua�����'$wˋ{�^w,��E
��8>�W.�ƞ=;L�?y�cG���f����^���U.�ڛ-����u�%Z_���@�B� W�f�;@`�N�zr�m�����ZQ�Bǒg�3�!���O�!`CP
݃C9�:��_b>-�������x46����4�澝"�U26�n&0���q��(�ُ���C�a�W�wE}� ���MWZ�~ޗ�8�_�E���Q�� �~�'��|[A(� A��i�y�<����V'��Գ}���9��� �U�`'+��X`c��	H�+���N@+<4*��?��۶c�������'б<1���h��{3�{2~��+�����F��ӍcG��o�Ɓ�����e��1��os�y���ש���[�ߍ 0�p#��S��i�G��������I� U� �h�����鋒Q<��Ʋ��&yQ4���ϫ�G�2���t�� ��F� ~���A����?2�����؁�GX��i�b:�z/w��{�}8�w�}����mC��_F�sQϼ���Em��:���2Q�~����/:�z<��]a=�@�B�� c0�  �`�I�	ۯ����B}|C@��V��ӧ��O��� JE�����u�$f��afb+��X[Yn��"y¤�]{=������Rr#K,@�������;q��!���ӈ��`r��B֋��#/�S��Ͷs�nH��k,�T�߈}���}��;#B>b h5�-�9�\�	�W,��� JH6��:/k���mi�PD@�!���*�sC P��V~ͣt!ʬIa��ض?�?���8^={��n=�p���:ƫ�~��p[�=m�'��#�q��(Ο~��},�	{ �I2�� �����iC#����pC���SM���F?b���?�6���P� A(D���t�T${��dc8��nP|C�ٗ	��z�]���.�2�>],�_���q����-�#S
V���J�[��z��74�������ҫ�_�V��n�j��pۊcC4L����ܩ�p��ntuE��Oz��u�5<��c(�1x� ��!��,yf�-.�"��9Aj# A
��<��[�_�����y<*��a+��C"��=O��p�����b�u�v#�����3*�YB�[qg��+��1 ��PPP0�gw��������ˉ	ī��ح���ܷ�x�\g�����ki��C���ƥ��x��T�w1o|"�}o=}Z�ȷ�_��>B���{����O�űf���tB�<
P�f" Aj�܌��܁�$� g�ĵ�s毙�3����`�x��>p�����+�V�G�fڧ �ۋ�ݻ�m�n,�?�'����O�<?_Y,
���>�����[}�f����x/���PJa��A\83�7/���k
��ɧ'Wh�-��1mG�͊y
�7��qz!c��k��6j�<= ��]Y�W�EcU�E}�h\�@A�ڈ@�B2��m�y��y�efB���Ԫ��"�yux`@(=���l��4S@�: ��&" ��?<�cW��Խ1<�w�/^`mUX� X��m�o��/�ظ���( �صs~��\�|Ҋ}&��)��G^{�������N[X����N�f��\�#��E�ȷC�z@ˑ�o���ps��! �W�(��_�����I6�@�l�~�:��Җ�zr�x�D]@����0F�3�ϟF��vH
�;~;�Ë�	�<}�!��=�a3{�+��Һ��%�N��ܩ��ƅ�8��>��z���^k$O[ ]��"�d�

XX:��O��5�(6���N����5�%B�" A
!��͡�b7��s��י�ת m���>��:�=�}x��l]� iTv����s�i	�cm��o<�`~���m�=�
�B���9�}G�bj|��������$����C�9�1n=Q�@4LyF��ۗN�ҹ��6��r&�I���� Hi���v��v#��Ab����\a�1<�~�?U�t#C�7£/�X� 41 �P9���G���#���J���\Oz�H�{s�I�����5�H��`����� .�# U��\���|�R�0 k0��;0��g����xzow��
+KKw`��--jSi��%��,E��c�0�{��/�GWΣ�����Ȇ=�Z#��wĹ6� ��N1?&�ݿ�A��7`x��鵶F��W�Ş��^�Q�M��A(� A($?Կ�@}\��_���l�Qv�@�.���I5Y1`�S-C@昴6�t����lĽ���J߈{�� ��3��?2QI�H)t��൳�������[L?}���9hIp��V��[_����'o��Evn��F���{�6�=�"�
�hwC�c����H��l\n�B�131,ضi�b��8�d���/���Q��X}�ܱ]�|A�\�  B1�c]{�!�i6�f�����>�x�)���! #��>~� � �1��E	�MWn��&c<���_��<��X
�2��H�Ԙ��-1�}^�]̽�ƣ;w�tl�ssr���86M���lq/�����}xo_<�K�Fq��Se���}gB�:e��'��h�}x?'����֗�x���:fh��E/�-�����]�:b h9��-�7$x�L�vs�k�	���{�4��ԕ�D`L퍩43/�N�����9&+�3}h��Z��8u��UWF�������H��e��T kD ܨ�hA�Յ�{wc����9���^���w���)���M'ֹ�����V6u��@OO~���q��(�߅��nϻo=�`� �{�gO��tzc�gF��i#��xlL0��Ɓ�5��8�R��G�h����K�3�   A
17$�B���L�����n� 
�_Oz�_'��U6*��( :X'��c�yk����g�-L�+���fE�6~] �?i��Ӄ�w��ۗ���A���[LO>o��9��)l��⾨�����pp����.����0<�(��t�c�'�a�3A��4���� \�<�z����a��Z��lu���h���P1 �P���]��C��?9�wx���m��	�.~$`^z��vL�j�Ӝ�4�W`���g�o�‮g��~������6v���жao߆�'���{��3�gcue�)���p�h�U�M��m(�˵�\�z{p���샋8yt?zz�O=y�6��"{�h�ֳk��ξi��;�4�o�q�}m�
�5b���Ywr�62�����ml���s���Q��Ѩu	�й�@�B�<�$��� 2$mi�+�}C@�x�~C �Y'O�}c	�    IDAT�҆ _ԛqmg���F�1�Ԥ{�Lq?6�������W�0 *��(��~�j��ۃc�N�ȩ�w�&&��������s�f���o���UܗhJ����@Ξ8�3��o���@���wD;���x������Fz�o���g>jonڃ�K��7 �K�V�o�w?��1��pM����2b ���1�u�x�k?"���!�{�����̆����;]@�0�P����)8?����x��%�5���=�pˎmӏ`mzz{p��9�ڻO��ލ[���mڹh'�3�Goq_=⠱������ʞ�mx��I���I�߳�]��w�klD�yM<�m��Y�>�6iO�`���צmְ�_��Ϳ%�%�_�� Bb �W����x@bH=�	O��=9��p�`sY�A �`�
��"4�F���$�k�sL��kȮ�18�E� {������7�~
�O	Q��18x����������{`��9�k_|�wư��Ԅ3�N���g��3�/��9⽞��$������6�=���?{�^>�������;}�Lؾ֡��\|[�X�$��T���5d�	��l@J/��V w���@��� ljC����O�~]��z�[�;#��� ���C��>:u���7a�hQ� ��lh��=О7j��o�Fߎ�D��J��y����0�4_Q�t[�c�b�?=hz����(z��28(��tc����ѿ�)�g���W�b��}��z���NT�����W������Y�&���{wmÛ��/>x�G��B�mu@�0��l���72����D8���V }�t�]��ƅv+��6z������T�w�S;�LV��f���e�h�X� �  B!��E�!�'r�y(&5 ������E��Z��<��� ?��k9��}��4��x��=�'���H zM�������}T���oY@�xZS���;��ʇ����a|������4�wrځ��q�7v�έ����q��A��3x��1DQ�>�ƻnŲ5P۬p���6Mה��Ìj�r�v��m����h�^����k�#�;U��s|[�"Bs� �pm��WL���:tSEB��H�'�șˏ��g�y�v6e�<!�и۳P�?g��^��b�|#���J3��ɴM��G#�uwa��Q:rwo���k7���C���5��.�����%�۪�`�q=窝���#���ۧ��'���c=�-·�7+v�5��k��\Y��B�c� 9E �q���`��/�ݵ�Op��Ȱc��ƈ�����p~�� l$b h9�.�7:u�k ��O����uzC}��A!m������Yٛ!~}`������飙�?p���1`�M�b���Ocpr��F��	t�> J�!����vs4�1���e����񠯯�.����#xx7��������Vas����ж��{n��kh��U\>?��"���;�������H2���ܾ�����g*�@Oۀ��"�GO
�y1�c�`�d���ho���9��ѯ�O�T��h��?���A�" A
�^��~��M��$�}O�b}4��L�Tl���Q����E�Mޘ�>5�h>?�?a ��u`��|+��PLm �gQ<���x���a��|�(mc�d浏���(-`v�q�8�������M_(пAoq_u�f��2k�
���!��.���w�ȍ�Nr���:�w�q ��~0����3b�M�� ,� 4?�aL�#n��=������U�ꂿ��l�o� �@ �F~��M y⬇���m��!��Q憏���'9�`����B�,k�ޘ�ƬxWl�o�둀�{�+�M�>eύi���	v�O��
�x~:L���O'0���5,��� ���q��y\��:n|wϧ����7�}"���TT��lc�������o��_��2����O�'�|2�W����5�" L�>� ���-�m�X�<1��l���N���Q��!o�M[�6%/t�U�7�X�H��1���1n�� � A(D{o�z��A�lI<�|L�OC@2_�N�_��Y|C@hL��5���"r�4�z�Ǭ����z�Y������ӹ�^��7� �d�Z�6�Ɓ�l��Xʀ1V�1��މ��Μ;��_}����1�lj�gp��:_DT��>��u���:�r�p��.|��\�x��� ���B�IX{��X$@�8 x����4{o�y�Y�Zm�?�wݮǞxm��Ykf[u1�!���C�z�l_���Y��l�� � A($f"��iWJ����ux��(� �ɩWV��%��0�c������DΘ��4���8V�)1��[3��=.���E;`��L�sAOG�18�µ�� �R*IOp��b)*?e�"���Ǟ�������|���XX�O��]E0��\�m%^��oF�M��P?���K���3=�J)��oD1���6�y���a�t<�1���@Z@P�g�
<���56s�u�5��V6��.;���Q� �:U��}��}�1<� ��@�B�F�H'x� @++���YO~r�Kjӝ����h���S�p� wy���r�L� �L2J(�qP��(���3�a�5��TAsq�{����Ft{�v;��l[�w}�ù���h���n��������p��~������:�M�>��e�\��J�f��&6/����EQ4�+��g�_�����mx 
 �{mvz|��ljX�����yՙ��	u�����[�Ss_��||�ӟcxЬ��׍ÛH��c�h�o� � Z��\��?����y#{v�p ���B��$tu�װb[��~��t��!��wh,�?���L���*�Ͳ� d��f�Ȭ�ί���b�	�z�C^{WhG�oƴ�n�?+�����E�W�#�m� /���4> l�6����s�u�.>���� K�Km'm�vcnҷ��/3���^�7��W����5�F�E���S�L?Xa�ͻ�E�+��U���y� �+ġ�ܾ�!v��>�"����x�u���0�_�P�;[���AF�Gk`yeS/_�����	���@�B>��op��8r�^����9U3"�{�CuB^��:��n}�e�5���1��>�:dЁ���{
�z��
��3o��a�6���ne�Z��0}U���a���߄��n��t@j�9&� �9{��ǭwq��]\��{����q���.w�4q_��Y⾞Ͼ��ng>�zWo��s���3��'��1A����nX�<��gE����m� ��l���kjC�P{����f�5d��}����"w���!t�7»_�g#�: 0��%n�=ý�),.�n�/� -C � ��Ƌg��y�/''1�rGN����#F�=���7� ~�S#" $�M���e���/�;����(8&���Q7��ފgw���g����FX1m�d��mʛ������߯5���
~n�E+жmۇ���K=�m�C�~��?�F������_�>?#M�4S�W;'��ť|��m<|�O^���q�����g��&z�g"�ɝg�"|�� �_;B[�bf�A ;�g�оa"� X��ۥ���a]U�ױ�������pw|
wL���,��Z��'B�# AJ����������#�9x o��.ξy	�}} R!���Y�b� )m�+�``�� ��\˃K����:��m����+o?cjև�M���Ύ���vb�P�6�����yy��g| kO�?���� #����[Ѩ�Z�q�?�����+�p�����o?���B���p\q���8R��M��ذ����, )?������n�����g�_��`�'�5�{��+��۞l@���B�-D� ��1�_:���!#A�4��bz#~Q���i��XY]Ý�)\��O����b ��xp�.ܹ�����'���p��(���DWW��z��o��N �;���X ��7kEȌUo� nx(['�7T!S������a���i^3 b"=���Wi?�Z��c|n� ���(��7b�y�1#�c��Y_oo�9��у��O��?���q��-<�++���������I�!+*�f����V����d��1�Na�����9�{�~��e�ڹ��Q�s�T�~�΄�����M:W�[� ��h����籯�tl3�Nך��'�@S��V��o�YMW�zUlf�ͣ_l �=Kk�ZX�����v�1��6�QAh?�  Bݼ������\z�
���=�?|=�=P��/'�IhS�N@�=lH��LS�nƔ�Ͻ�<���
�^��S��ȘB�O�<M!��_��H���~�g������ݬ����h+�a�Y$�2�d���d�y��084�_�۟������>Ý;㘛��p�C��ʵ�@q_��у��@��_�?��*�M���_����6< ��Npo<�}����  O���\����W������6 p���ص�K(^�vǀY{��
�����#���*^L�������Aj"�V�y�k���ǟa��]��x��N�ԥ��3�+�}!�k��>F��QF��ܸ*6?��'}��l~+LC��И�z��&�	���+���<G?��� �c���{�C�gl��
t�$��\��|#��>k�0��k1� �������8q�5|�>��*�]������bp�i�}�� ���V�w���qw�)N���[�N��׏�������wD6{��3x"ܭ9��x��~dI��h��|63��u���zu�_�`�/u�<����]�s4W��>k�����71��O�1�J��� �1 ��~����)|��?���_c��m\�ɏ0�gw�������Z����#� C�{��:$������S�o�dT`^feo��>4W�'\'��Y^�(��Wh�}��p=�t~�큌`�)��ژ��30�}�@�1�q]���򎉍��=0�*�v��YD�ap��\yg�ý{���=��y�!�5l�vp%-�\��,�^�n�Ó��*̽Z����p{�1��1�+o�����)#̭p'�M࢞=�t��h�Vd�;hE~�8 ~7��0<85|�{cd���!�ѣ_<O�u��Ϧfq��S�����JuÙ Bb �a�q���|����Տ?Å�����``p ��Q�~/~$�_'��8�_��vv�t��/�ir�;w^5��>��>uYo;<�O������o$y�&*��O�	���mf=��!���y�~$9�Hz��v��ԏ����������9���bǎa�u�,޸x
��k��?�O�]���5��W�}������j��_�'_��g_��ٓ����݇�9��$�����h�q�5��w�����}g���w��}�߻Ԩ n(u����3���Oc;\^Y�g���w�Iq?A�BW���P�תƟ��O����iCV.���*������A�� zz�����" ��7x�[�Mm��B;�=����:ݧ���G�x��A��>���lq���\�P�2»K)�Ȧt1/��YQm�0�R4�(����
L;&�#���Z;��p�CzL;���g��r"�1Ì���m]]]8v����5f_-`yy��7�Ǐ�ۗϢ�����yv��}=����2�/,�ڭ	ܟ����́���g��71���mC����I>�L��'�D�6�ދ�P7E 5�y�S��v0A��q�:�{�[�/]Z�m���0k`�������T�9��^p�sǪ8G^�z��8���"n�{��|t�^��_���|���������#4� h9��6/�M�W���������/���c�(@�z���	�*]����X/��Ǐ�J�g
�5:uj}�)�=�����z��o^{�qe�
������D����z�֍>��T�#��/ٟ� �y��ʫ v<l]~违�;'���A���W��{o���7��W1v�Q�����D����Ƶ����[���E��o�ķ��p��q\83�=�w@uE^���=�m��y� 0����oV�{F�9�M[;/`��
̼v���IU{z�~��/��>Q���������Xk��_����ܟēə��	� 41 ���T�k++x|oS���g_�ʇ���ۗ��� 0u�HO�{�Qk�����m��+iþm~����m�À� �����#R��]p�K}�0{o��?�����`�xF8�vzo��s���`�!����Z��4 A��y�戺"�8��9��{	������aO AUئ���Һ��=�Д��uh� ����<y�S�g����8s�~��7���g�4���zҹ��� �D=<�Z��/��� 4��@ �P �G�G��1*�\�V^����/�S��z~Q�����x��Sx��VV��P�A � l+KKxr����n�ƻ?�	�< e4sS��	H:�j����=���  V'�D?�EP�N �ό
�� ���z�~����\��o�0��|o=�=��=�渼����v�cN���	�V9���=�hg��1���?����	@OO7܋���҅S����~{��k�/\b&ؼ��Ֆ�@��F��e'����g�Ә{����3�ཋ8xp7�(b"����d*�k+��?|��C��m`�7:����*�`ku�	�5h�f�|�����L�x���O���R�O�G � l,Zc��sL�7��g�|�޺�ѓ���ח4�LT�e	�jy�ٴB�?��j(=@!\0PÊ���;�or��ż[�����#Q����<�y���[O;��:h�L?��~�֙n�]�S ���+ʬlݙ�ؿ����=�v�`s�����G�َݻ���;����7�7���=���ٺnε�w�~��ze��6k�S����߸������]���9�8~��}i$ �o�Z��;F��f��-*ȟ.`khg\G�;}���oC�>����G�#��!���'ƝGO���͇x�l+�52
� ԉ Ah�K˸�ѧ����x�wp��E��� �HX+�	es��� �)&{��۟g0��|^N֋ͼ��o�&,���m�����G��ϙ����1^0��fe�7�y66���X~�4&?o���F�t��';~�"��ۗ�����ŗ����Ͽ���������������(q_(�:�P��c��$?�.�?��#�q��!����K0y�����`<�ڞ_^X�����i[�">f~������k�c} �(j�HX���=�y}%��9��W���K<z6���������t�ݍ  X^�Ǘ��#�>x�c�����obd�.&�]C��W�~�j=�jyk1Hļ7�S;5�}��Å0�I�HM��0ۙ��U! �=��w��n�������QΘ\�;��r�=+��u���:����yc�B���v�+p��n=�Ͽ�׾�W�&�p��W�*b�������u���\��b|��]��ɩi�={{���"���"L���o� ����~j�k( �g���sk������
��3v�� �9�s�3��Ɵ���<�O��@ � ��+���6���Ͽĕ?�	�\����^ �OzN�?ŋ&��ޔ���&F#��k�Ϗt~eFwq��0������zp����<5�3308k��KƲ)48�������k�Ll��Ч(��9d��JY�6�r��S� bv�ıC8z� ��'W����ן�ŋr��+�k�xo�W��mi�l��lM��/���g�q��8�=�w�{�}�V��P <Q�ܣ����]R��"p�	�a���wS��
�#���v5��@Ύյ��x�;cO13���U�� �]�^�&C^N�R    IDAT���?�ۏ��Y� l�5���ŭ����g�#�c�b`x 	=�UT� ��ݾ]G����L4���ӷc����[2�I�:ϰG����m�Y�J%}R1e���#�_�r���{�hx��ۏ�.n�P,�^�||ek(�j�I��u�m�k�~vn�y��4f��u�(YSW�<�ף;��c�޾|��[طw��󘙙3�2�=��o�EoObc�$�|�ֵ��_\���'0�p���:q�����Ǐ'����XZZF?����"eC�?}�"<��k�n�u x?}�c��A�=��jp����@�m}���۳-=�j�b�|�<�y;4��8���"n�}��}|��'������Ng��_�g$?G��]�Gh  B[���S����w�s?��?���{�?8h�  �P:�?���ns�P� �(l��[D�f9�>Q����.fnp/6����3��io���ɶ��x����<�f}����<���޾p<󊯅��{������΍{L,��0c��:o�:���\��������?�9.]8�����[ܾ�/^̚"g�0�A�q�7v�y��|��٧����K�:3�C��G�@��@�R�߯P�>y���^}�kʢ�/���^�� ���������*�9K˫x�l��=����c���о�@��fmm���n���˗p���q��1t�t�nW��l{MC W�:,��4`�FH��g�7{넸�?��z���fރ��<�~qA�g�����|�$�Md_�#�B����������' (oݮ�������GQ�	�ع�p�(����?���w��?}����k̽Z���b�]�}ձ�)UAH��L<��у8yj��F�@����n#��w��Az�'���;�,� l�ڍЙ�����!���Ԁ��UL=�Ý���7>)�A�����ݎ �aqaW?�������O�»Wp��)����PU��'A�X�'�l�7�4OF�z��B���b8=��d�m9mX>��1���p�Q�c
\���I`�w�	�q���Ή��y�{,t.����]C���m���o�K������������w�|�)*�D�|�����_v��;Y�xmcw'���$v�܆�����晷>���E��z?`�	�k�xA3���d�T�g�h|6w��d���U�hh<|���~��s�_X�]� B�!�V#�^Bi�Z���/p��Op��O���p�������R�<�Oȋ
Hސ������LE�}�
�I��'����n$ �̣���w�=�n><��7k0g#���B��c�$���-g�5YA����/�Gۨ�k(��IB>rڄϛSS�_�H�_;�vl�?x�{}������th��F�߰h'�\(���X�_���p��Q�}�v���D@{E��z��KoŽ������#M kl0�$�d��ǖ{̅'��Xy]��eaq7n=ƗW�
FAh_�  ¦�������\���]��]��"��Txs��rU���{�y�<C ��{�3�u0�8��eKMޞQ "o�+և~_��	~��`^+c�pDz:�2k��)2��<�*sl��S�9I�az�'*�����o �5��'Z l�a ��+p��i<�Y(,��.��^��L�[>y��swǟV�Q`ܾ9��cq��Q�?�#ۡ�r� ��B�c.��=��Ժ0�a��p7���8��ؠ�P;�#�#UG~ʁ�#�33�ĵXZ^͝K��� ��O�⏿�n}�5.��.��;����:�nLI�rC@=9�~� (��x��m�İ/>��͆Ȼ���	�(#r�~w-L�+M��2<8F&�1���<�� ^_��:<c ȸ�����3z��y���'�T�Gf=nT���F)�˝(�x:9����7���ϰ&������
��z�a��8| �vn���z�p���I��.|)�?.�>a ;��o��礑�����WZ�3�7>��)�|��)�)��� ��8��d|/���~�	ξy��C�p~ P� �����O�{U>�?������9���+j3�y���e���f���6%�z��Xu槡C�L���X_��'�M+�kq��х 7�i�0��!|#�o �	4��\�ΓR�c `���qĿvǦ�o���4��W��7�O��ɳ��_X��S����+\��{�ߝ��#p��	���o<�B��u�q�"�X��&���E��fV��ق+z���y,-����G�7>)�_�-� A�2,/-��	�MO��G��_�{|�<�ȓxש4�H�Ո
p� S���>v��t �Q6�X�_�sc�+hI�������oO�:�c7c*/̟���������
��91s9�7��5( s�kw���_���Ȩ,�"ݬh��S�����)��5��3s���&�c���Y,-.b��4���cGr��I��]I���~������-���\�V3��ж~����{�)=~�ť'5Aa�# A�Zk�����O?��O?ǉ���O~�C����?`�`Z)
Hާ�������l�t�}��N����9"3-��{��I �wS�/]����� X~�J�s/�58k�l�`�:m��?�H��:9�xon�^9��& ���>66����k��ɫ}�]C*"X�e�ǥxw�C{���F3h,/�`��3��k��g�+�'���e<y�O>���q=s�;�������^� ��@S� A��Kf������R�C����v�K+x���ݘ�ģ���	� lr�  �������8��?�������ݝ�����4^��P������Ke�f<�L�O>�����k.rAK����jsQnD�2w�nH�R��	t2~(�8����֞�l$�r��"���5��2��������{����]��x8��Đ���7���kk�����5�/�����j���)̼�����?z{H�����U��t ��@����F 6r ���2 E��P�h�α�I��?���,��z� lz�  ���,�~�	�����|�<v�ޅ��+i�5�֠2���c�2(���L�Ҝ�x�}#��g\��<��������Y1�
~+r��lLĮAe�c p֔5bX#���ϕ����c���-3��8��>��:�����ؘ���f���3~��3�������'����s���UZ��<V�W���$^-`��F���������������.����}`��������˗����4n�~������ [1 ��1<����_���_����և�c`h0��g��@��l@��k,0o5 ����p̄�35�Î����C�����n`�ӆ�(м�g ��ߟ��H _��sγ�ď0c���9�#��l�1�����ߗm�H��L�^}�TIE����2���5|��]�O<���J��ba��_��'�bׁ���z���E �z H�(�?�����9/����(�α��˫�~�!�Ɵ���VW�%B� ��S��K�u����G���ѽ{��_~�~��8v�4v�څ����'ߤ@9ۓ��Y ���� ��GL�FJ9���\r�ڈ�a�qw����	y'�n���{F	f�X>�Y�gx��x'#�ߏ�V#A)�KO��S�<E���5Dμʩi���{}�<��������25 �OJsC�+5��P�<�cL>��ݱ����Ϧ�+�-��8^���&n�����8p|�@�� ��L} [���y�@9�>R�g=�Z}��b̽Zĝ{Op��c,/�!J��D � t,������[���8.��}�v����ZY?
^�����o������^s�33������t��6��6�	w��	3JOsy^�����N�x�(:'����ꟓ��o�������7����h�>x}���6ު�>؞�^XXG����~��`I�֦%^[��[w1�l
�O��Ν�z���
��St�-��!PD�?5�Zcyy�&gp��#<�� t8b ��YYZ��k�����_8�so]�ѳ����gR��ru����N�2ٯ�`�� nA?w����� ko��?��.���s����b�1(x�Ɵ`���>.��>c��r�Ĕ����Cy��y�����]�0�
�F���;x3��kk�{�1>��:�ݸ��9ɩ�*�������ax��w�`��P]]iJ������c(��8����k5_Y]���gx��=y��՚�*���@�� Ah��p���1~�&;�w�3<����5�P���|j��r����S������0���+��DP3��/��H��zc�?>?7f\&�aŹ9G`������;����3�ʿ>�s���b�@�хl�W����⽟x4�_��+ܺ��_�VK����b��3�N>���s�9���;�(2�}2�F�3A�O�1���c��Xc��,�]��Ϧ��,�_�� ���,n}��]���W����gصg7@^|d+���
`B�{�)����<xWp;�Y�b�+��N�쏘����)ξg�
_;��8^wE���ƌ����q��wב�6k��[�<�<�ƃ(bZ�g�H�6\�u�Kob�K������"ff�����ſ��k,,,U[��)���0�l���cpd'��>���!�㟺����U"g�
/����w���K��ť�K�S@ˑ AhGVW������_|���/q��El۹��= �!@)/=@�<P�	�TP*��z̕�1��m"b�������u�@��x[���4�1 ]l"佐��1�y���sh<�^��ټ��v�߮�ôa}��l�3��5p8獏cB �gi�����WW�03;�[w&�_��w���߉��榦����<���Ew?��L@*X��_d$��O���b��.����ڸ�A(@ � �,.���op��/q��9����>���	����� ��rİm
�s悝y��)����m�~3�/��:����q9�=��@�x$D&��Ίgİ��h�ޱ�)�Ӟ�'To��>0��-�<�-bd�L3�}��+vHg�z>�Ͼ���`��c����:�xy�O�bp�n�݇��a���� T������ۻ� G�����DUWw����}���Ւ��%괴�HZ{����Llx#����D̋y��ߌ=�8vǲ�1�Yc�gG�mr�u�w�j6�ͣv�}T�u�U@U�����L<��$�	$��'� � �b���yr� �o���k3R(c�b 0h   �m�2}��ONʅc��W��e�����7��`9� @�6��1!��Gkp��T��G�E-�Ŧ���v�^�[TK��{F�u#�B[�c��[�x�a�=�����E4��X�_��1z�ҷcm���� �x��}͡��Y��I3�Ĩ|2����JEN��W���%�T��q��o��	Y�[�m��"7�s��n��=�3㿧T�ȩS�drjA
����  ��˲0=#��U��9+��?|Yx�a����N�Z7n�F�5E�(�S�k���,����4�	��{���<N�g����z��V�����럋����F��|�I��Q?����+|��"��}<�&�q��}��Jq��������Y9xhT�\�����xO������tYʅ5�~�2�{w���yB�L�,Ʌ�27�B 1  @L��%�/-��3�����O��W���7���?_o6�/�~�y��it�v{sA:u���{n����3R.�㔑}݈w�u�{�����w���R�{G�}!����&��X��}_�s����,�{|Vc1��}����k��3�n�B�cܠD���,�a��6dv~Y^?p\N��"�*��0gW*R\Z��ҒlٹS��u���r��FFB��ެ�#�Q,����\�:#�S��7   h�cW���3r��E��'���'>#>���lݺ���N����Z���@->E�BT�Ū�����7�M����4
eK9��6w�97�a_w��9��/Jx��ëa@��z1�MD�cs��u<�k�n��&�O@!�ǹ��4޷��g��<h�s�O�W�T���I9v�������R� |�����
�u��z�m2�{w@�_p}�$ss+r�ڌLL,�y~M @  hS�\�K'N����ON�G�>*�<p��WGŃ�qK��ƾ�s�O;�>^�[�;���okF�w��[#�������}��s+��&(��^�-����v?_�s�r�����SSX!���|vb��}��ũ�'P��0=�(�/^�'/ɵ�3��#9�#�����I9�*�n�M�������;7�"ׯ���̲,/X� @   	�m[f��e~fFN������������yW���ז��TG���lwo�	��vu��9LPJU�9��_?F%,����F���5k#?hZE����R�ю/���}�cȩǢ�Ϧ���]��b�o_������K���8yI^�,-�J��)ԐǑ�ں��oHi~A��}�l��vڶm�n����7�ƍY���چ8��@b   A�rY�fg��_>+��:,�|�q���O�3���pn��{��D)�-i~�ZLKs�����HӜy�s*��}���ci.��Ep=$(�=Ev��Ma��l�n�f�r|�o>��s�������A���H�z�q{>�ڿ� ��F�c���%25� �N_������s��!�#�bQ�W�J���v����;��>,��r�ڌ\�<-�2��@   %��r���d��%y�+_���]2�}�l��nѨ��bUԑ�F���v���gy\�зO�	�'���+E�����M���#����k+��:�������>'��-�c-�}Z�qJ��{������i<fs �S�E����\.�emuU�}����x�Vt�S���ԔT�y��|D�^�����n �5  H�Եk���?����ȭyPn��~ɍ�x�b�F���/^�X�O��3���ǻ���>N�����w��v�����in�W
hu��q��Z)���T/����!�7��C�X����Զ�W������ڎ�� I�a�kWm��>!;%�.^�K�7�P��e�����n
 �=��c^0*�t��ggd��e�{�^������W��|�(ſ�hm�F�(��E���WG���R^�j<�[8׋a_�-�zc��;�@�ﱱ��
��z���4�<�:eA}}��~������sܢ��~x�屎vA��گ��.�_<(G�����E�Vm�z�=�^H@�  ��*Ţ,�ߐ��r���G?�9پk��ݼ~;��V�U��Aw祻#�����ѳ�y��������8�%�Z���G�-�pn<��1��k������9�}����/���A@�Q{~u�B�sj|��0�&4:76��/g��Hs����o<ʩV��{��ɿ�y�  �@�v�AS�]�"+S�r�޽r����o�M,R
�FA��jo���"J����mmw��Z�ŭ���Ⱥ(�Ҵ����� DA�{�ja]?^w�u5�!j�+���U?7OX0š�ҍE��� ���w\"�pA���-��"��%�8�(׮ܐ���#cc7�zߧ �:  ����\9zT�/^�{yX����i��"V�׊޼b���to{[�}�Z�w�F{��#@�,�����1�F�5���բ[���Xb����=��D�K_���WD���?�?��#rJ�g �����/ȅ3�䝷��إkRb%u  �   ��/	�W��ʱc2{��v߽���Oʎ�w5����F��E�o.�n�\3�/M��Z7�>�c�������������
�q�������'�5�' t���v.lv��Am�CN�=����������8P)����Y9z�\�pY
���舸� �  �v�*��y�X]���Yy�K_�[Q�od�?��"�}�j�SL��'��D^y~O�	��R�SD)�k[W�'�    IDAT����#�������y\=L���h�4�O=Ʀ��}<��}�rgS��U�ߨ���@H�@a5//?���=;&�˫R*�͟    ��q�\,��Ĥ���d筷�C��+r����75��Kmd]����X���"5�i���6�������|��^�Р����Ҳ��uSr������?Ny~�h,�gy��7�\��9=�Q���}	�����)�~��w�r�$���r���r��)��׌�  .  �(�j��윌�qPn��r���Ƚ{>*[�o�f{���9�"j����{��%P���"�X-�E)�EW8[�9�bZyO�^{��{��od�s�COG��9�}N���Q	
��Z9Q>��q�5}+�}�J�*���e��i9v��,..?K/t
3  �#   ��ŢL^�,˳�RXZ��yX>t�m�!�z1,����ޯo�i.��������@������uw���5a�(��4/�9��V�S�9���؛
OGB��h|&j!��DD� ��l�D6�kr��I9s�\�x��  @l ]G���~��V����c2~����ò�{��[>��o��VN<�tNSԪt�'@SKcD_�߾�Q{�s{Fѽ#��1�2�/����B��|�����s�ƻ��O���}���}a�zY�LG�6��v�'6��������cr����(F?����,�  :�   :"�?l�jUV���w��{G���|J�|�1�u�n��M�T�Ww݀�杍u|Űm���i��Z87Ӎ0��NA��b)��+��B��-����5�coAce�1���_��)���g��4� �>�}��L��߮v�*�+y�~�����219k�\   A  �GU+9��1Y���?������k��ԁ����UG�k7=���6u��Ԏ�1BPL[�^�c�i �׫o��v˷�{J@ྙ�!7w*4^�i���_9.���iK��{l�� ��Hq�(��僣���{H�X��     ���ժ�_�"S�n���'{?�)����Ȏ�;}m�R/jE)�=ű(Ű2�y��VF�s����5<��� �vwoO�����4�c�P
o�B�먯'��ԏY�������q����c�27=+o�vHΝ�(K�+� �et�@G  @���n�R�񱫲03'��V��gU|�!򌢫#��)��1j������7�R�]�_�^�3���	"��j�/�½��(��	�G��#��B��u��۴����O��8v5`�q�3 ض#���������q��6z\�(��5|O@�  ������/����r�C����ߐ�o�]/Rs��Y)�݂[t#侑uK�we�i]��;�͹����%�Sz�3�F�����a���M�"�ǫ�	9�j�M �	!r�q�;�:&���/�!������k-����E �  �O]�xY��/�'������O>&��y��l�R+`}����a�vw?�迯�@�S�{�Q�׻,���֮�	��z�Ǡ.�'�,F���p��yz� (�(�}O"ͥ��`۶�W��ً�⳯��J���  �  �	]�:�ֻ2v�<��G�����G��R 7
g���b�W ���{���~�k�OZ/���jMᎺ�!��8W=Dж�+ź4x��h�,������C� +�Kr��Y�p�\�.�R��R  �� t�n����ϻ�8�4�(��zOΏ��G�+����eǮ��ȸԦԊw��3ꭌ�7� �h��\n��{>O�2��|:A�Qh�ϫ��9���A9�v�~���)�'j����c
�Hp߷��m+	@�T��'����ߒ�مl�����%�  ��   �Q�VeeqYF��@���O<*�=�W�nQ�Zi�.w��q���۾�po*��Bۻ�2  h�W��j��/��B|ǧoc
B�Ⱦ�0����PX"�8n%�8279-G�9.�G����b��   �!  �������ں\8u^.�:/�8,_���ɝ��)�?�[d�j��{�ai��7u�F�k���Aβ��ծ+���uc�=w__ǀ(��4��׻j;4��Vx����-�� ������B�����@d�_���!����o�ųcR�VS�7  0A �u�)
 �-{?�S3�ӧ~"�>p����>y쓏ʮ�wHc�^iq�FQ-J�[�PF�=g�����^�{m���o�������{��D=^_7�/��>����_}����o�ȑS��/ʹ��dvv!��dd����9  �	  0�JŒ\�xEV�evjF>��c���z�x_�.�-�j!�� oq���^��<�)j��	"�/Q5o���Xt#��c���x>O��-������Y��ˇ�g��+Ra�  d  @Ǒ��y��w���Y���{勿�y��[���-M�o�%��ݾ�#@����z�������/���5 ʱ�;D���q��K
k������e�ڔ�6����  �  �:۶eiaI�~����|��O�'L��ò}�VO1,R+��Q��jE��|ų�HS������jϯ��w��������1�4w_�O# p����za)�l��؎��tM�|��ק_��kS���   $� �눻���{�[�bQ�|�-9s��������O<,�v�kh�;*_둯��{��
��]=����j˽(����#Am��v4���[�k���Vc��˳��ز��&�.^����?�WO����~� �{ �F   57;/?�￐G�>$=�G>����[n������Z�����[�{[�=�Z�{�5D�N ��<#�j@a)ϯ�&P�D�)AAm�������qy�����k����r��;0X(��   ��Œ�?-��\��������ʣ{��[�x
gQ��{G�E����=_m�W��ż�2�4�ހ�ݯi_�>F��GJ��rlg/\���?����K����  �'   ��%�xE���#��w�����?�={@Dj�t�7�o5�ϫ�M�o�޹�9�?Z�t���=۔���B���.��%�56��O�ʟ��g��ޓ��B>a  ��  @��Q��]����	��o�����׾�kr�}w����Ŵ�s���}#���Q���_4����s��6wP�븏o��rE���ʫ��}�y��K�3�>�~D�eR �'   ZV�(��ߗS���s_��|��O��?([F�(����ꈼ�Z����um���_� ��_	��'�v�Y,��q���iy��w�gϽ%��]���	  �*��#�Co-/�ȫ�ʱ�'��>._�����VZ���5
yo�o)��/�=��I�����xua����u��	��K�gߔx�\�|C�֋)~ZYѿߏ�E��; ��   ��jՖ��y���r������o�O��-C���j�{
~������D)�=E��xNi��N���u*����.�_|�9u���-,�mS�  ��D   �0@5e!�&�����������K_�U����{ﾣ�6�:��P���ߝ��9�>���<] ҘJ �i�Y����ɋ����7�H�\��  �  �Tض-�.^�+��ˑ#'�k_��||���{�h���Ⱦ����;�����w�zV ����o�؉��3/�;G��
+� �B �m4*`0U���>}Q�������~�s��#ʶ�#�i���m����_�p�Sf4:j��-�n��7ޗ��G���i�����?��  ��    t��̂���a9q��������ߒ{�ss�>�_�߳ȟg�e�Q���Y���zQ�~f���ŷd����uT[�  �  @�T������+���+��o|���?�Ɨ䡇��۶�PN)����D6[�s� ���m��Y�T*�11'�x�M���$���.�c  ��    t��W���W���ߐ��}T>r��24���W������������r��Uy�������\a�  @�   :��V�k�&����S��G����_�_��g���v�����-�'�5,�|~M�?vV~���彣gem�Q�P|?"k����   ��\�ȅ��d|bF�yT~�K�"����"�vޤ�*�j��r�*o�3*Ͼ��9~N�旻�v �E� A �u�,pebmm]��8+�O���^~[����������������e������'�xԽ��Gd	�#�   �t��u��������+���~S}��y�)��r�ʸ�����k����l�  �'   2k}}C�|똜>3&_��>��o|A>8q^^|����f�  �   ����^8(�9-K+R.����N�%�  ��   ����vM��w��ߏ��' m�n  ���`���N       `       0   ��n  @��`�Q ���w ��H H@��;`0p�+dߏ�~G@'0     �@      �        ` �@�9Ϊ���ۇ eLmE��=�,a	 `08�j�a� t�c�k�s�>  ��" ��c��t�S              �.s�a   ���ج�m��mN��䆿��� �LoE����,a@` �����>�AG@w8ګ    з�}���L���#K�~D��  �@@w9ve��n    ���:��>�~]@      �   �GzۜJa����ȸ ��+�L�uk tYemrb����} R�8����#���w$0V��=��ctt t��   �A�-�� �Ǽ�w�,   �oٕ"5O tI   �ABWt��@wx�����54��n  @�Q }�.ޓ�t��� �㈈���5_Ї�چ���Y��H���g&0 ������u���~'
    ���:��<��w@gh��m���Ƀ   �N���)=5AB ��[�m�l+��K��     #ϿtV����wPا� �uAm��<��c    �;N���:��ІOc_�`��.�'�� Y����5,Ƅ,q�'�>��U��	�7=K ZD@�9"�����    @�O�4�B�"������xwv*:.    �jyͭu���e �K��Ne�5     ����dX��$% H	@:L�a�g8�#  @_�O}��-^x���W�; R�"����=��{���S��2�א),�+� ���@D� 蔠��s�8U�    �v�4��.  HW�7v�: v��    dN�Tpk��) ��w@|�ߘQ��M�8�     }�\�;��4�  H@r�R+�3H9���
    �e��/ޗ������b" h��4N�J��c�    ��� 4���S)�B �.�7u�7��B�    ��])���A���;M�a@[ �Y���N�x�C�    ��l,������H@zL���B�ji�u     �������f���! �t��eucfB�Y���   @B{uu��		.��.�� ����i v�i     z�]�8"�ſ(�)�;�  ]A)Wة.�.1    @Ϫl�D����#H@ktߘA-�����c�W�     г6��u D��� aA ��/� ���X    @Or�եK���7��B �>����}��z��    S-ސ�E�Y��K �e:U�y���     ��������D�N � �4]VK�     zNa�L� (���  }Q-/���n�N�c���Q   @��j�|~��{S���&� �֥q& �: e�     �j�����|�Z9 ZD ��8ߘ����K��#��   ����� J�e����� @0�"��E�|)۝r���t�    z�c�Ο}V] 0��� :� ��L��g��t    �<���D:%��'H@g����8ve�     @�V'��%��a�." HGbV7���w�    ������i�* �0��D-N����6; ��Ǯ�     ����ť�+>�5� SF �Fž4�;"�8�u     �U.��������}�"���� ΅��O     Ȭ�+o� �z�o;:�  =Q�V�@S`��    @UK�7���W%~�?��F �>�9*q��~ٕ³�6    ���r�Y�_��k$�5���1�!�~�W/q�=b    �����?9�ޒ�G4����WH�0�� �{���hX�     K���;�?j��I��� tV�7z�4��
�     d���XT�?��3�  =QsX���8��գ�ؓ9z    �ؕɅs��֊�Si�A
 �a:�Ť&t�.�    ��*k�ծF�QS �ZY+  ��4�U6f��<    t����n��Hs�bk�uF�C :���Ս�	�.    �j�p ?�������r�v�.! HWT��O��]��    �k��ן�S�5�I�>H	@rZ] �Wyu� �   �ǮLΝ��	�[¦ ����O@w�&c�?8N�H    ��+o.���`&�� �3Z����b�    �!?�~+�l�m��  Y�6�7��Hh�L�87��%B     S�X~N���i�P  �m	؆ dG�P�.-     蘍����[4uK���Nht@�������U.\;�8�c9z    �.�[8��1iq�4�?�0�t�����͓�9�5�     ���:���j����]@ �<�o\]�i�=(�\xN{*��    -ǮL͜���%~�� ���� ��L�� ���v%��:x�    Lq���dZ�)껈 �s¾�MP�a@em ����    0P;�|���?�/"ڂ�P�K �aڶ�J�4��V���;z    �)fX\_��iɚm��g@��<�~U
�~D    �D9v~���?�FAn�y��H� tV;�dB�5�     $�T��Qm�?v�"��g@z⶯����~�B��    ��������g@w�� D����ٵ.�u�=    �c����,E}& t�����X����    �6��/�A���q������t���6���l��    @�J��W&t��A�?�� ��w@w�$_�� 6]     Z�9�����p�d�3E~� tVT���迚���v��O�=    �cŕ���F���$�NP�t a �3-��������yn�V��H{*�7   �9vej���=#�ƒL���ɼ! 輠���G7��CgWV�    `lc���٤�g
@F tF���4�(�\|�q*�z    ��]^?>;����|���ܯ+��t@w�M�t?|�n ��]\�    @��̩'%�������  莨o|���[D�r��q�.����    �*K/,^x��D�A��a����]�� :'n�v_T��᫬M~_8-     ��/_~�I1�7L�,�)�	:� �{/���t1@�Z���+�Ϥ�N    ��R~����)1x��#i�H@g�|���Ʉ%nF�9��3OrZ@    *ǮLM��D�q]�V؛�]B �A?8��������jq�O;�v    ����oIx�q���8Ә�t@wE}���a�r�)�悀�ɿ    ��Z�\���q	H4�54_~aS��! ��o:g&�Q)�SY���     0���/����b^Wĝ��� t_;] A?������)�\x2�w   �g��o����_���0�����  �4� t�qj� J+�~�8��i�1    �f��>�>�ԏ����3�����]@ �iu�l.�>����    ��r�]��_����DM@� tO'� t?Ȏ�ؕ���ve�i�1    �TZ���ʵC%�N�\�;��   �#�. Ӥ�.-���8Ջ��    �cW����<�	�ow��$ ������nrF��+�S���   �=+�}K�G���C ���5���y*@y��    �>V\���(�Z    IDATZ�P16��j�a@ t_Rk��]PD����;v��   �.SV���a����OE��! ���Z ��
����o�8���   ��q;�xq��I�(��\F�� @6��`:�?��ǩ���E�    �����o�OM�~@0��?lz�Z�S���lJ� ������S-����   �y�������F����~F�{ @v$�`��ms����cO%��    t�cW��N��<hh�П�藀m�CH�}�= ��J@�@�a�_ڕ�����M��    ��+���:����{Ӗ��a\�3�� �%�� LZw��w�ک����   ���)�L��[)��� d@�E%haE�i§J+��z    @o��/�4s���H���q�k��j�'�0��1�����щ�C�}��z �Kɾ=    i�+�K!��M���u
��.���! Ⱦ��5Q��q��4��ە�|e}��D�|��   @��ί\{�ۥթU�w�R�� }��ێ�! Ȧ8�g$h����Ȼ   ����S�^�v�?������ Dsۏ0 ���} d��oW���g���.-�ȍ�+7�+�� ����t�0���m;�}@�������>�g�V'�vv􇿔C��(�{  �e�V� `+_ڴ��|�o��vB�   @��շ��<�7�oُ�Y����D �m�.��n'�˫���E  �l�+�K�'�����'Y�G�� �%� �@�@�O�/Ǯ��˅k��E  ��r;�p��?R�kg�X(5�O�C �/�@�-,P��ʗ�t�jqa��6�    ��8v~���\�9=%���i����P?���*F �{Z-��N�ߩ�O]�K���;   hc��_�V��u��:��J�O��c8@�;+@�
���D���Y���ZZ��4cm�R�o	� Y�Y �%� 0�>w��gO��E����J�T���8: zG����Di�ҋN��R�o   �^e}�ٓ?~I��Ə���@E�߃� �-a] A�����~o'��̡����e�?f�6��C �� d	 @����K��՟����_aS~���=����0臺�.�����t���r"�w   ��.��P�ݼ���t�?����ӭ� As�lqʫ�H���'   0��J��̉��#�^���v�/��Z��S zS�S��u��M�����]^ych�O���5����� dS �%L ��J���O��:�*уxI������O�ЛL�oZ�
`2_H�î���V��N    �=����J�Sy1���;>�@W'�h��C ���é^�
��)���� �����ǞN��   ����ӵ�U�G�� a#�A�=��λE' ���ɗi�o��Į��V�'�X�ɧ�^  ���8v~����������As������gX����`�V@�i�B��=Ʋ+�E�Hnˮ_������ �� @�� ��q����뿷r����<26�o��4�/�\���߇ �����gR�m�/� CB ��  YC �,!  B��v:vÂݨX � @�{V���tŽ.(;+����`x�c� ��  YC �,! ���+ű�s�~3?y��DO�u��F��N���)�z@�h�Ԁ�zN]w@��[""v��h�Wm���b�n	|@# @�  K 0��Jql��S��X�� mK��~�(����(�� @	�
����4�h= �.����� T � d	 �[����Q��3	��0=�z}� ���-�n�
	"����B 6 d ��  �(����_��_�v�?���_n�G �����=6,<{.5(��7r#�����C�	�+ � d	 M��rh�����R��r�?]�_y��� ��>F П�]@�<Ag���].W7f��z�]Vn�c�}�  YC �,! � ��/�<q�?��j�P��_7�T��]��ż�A П¦���o��aa�I��%"Rݘ94����Vn�c!�� ��  YB �AQ.��l�ݿ�O�ܖ�TQ�X �\�3�� ��8E~T��=,Lh!�=b�4������ =�  YC �,! � X�;�����/��� PG�����,�g�@Ї ��颀�mQ����P���]Z����冷?!bQ!�/  k �% �g�c֦G�t��/ސ��?���[�G��gѿF ���Y0l�о���ۦ=s�]Z�!b�m��UB �# d ��  ��q����뿷4��	�_����q
��� ��N��#� C��~&�	�ϴ �q�K�RX����m��	N�~C ��! @� �ٕ��̱��Wks禥��?l@�Q .��(��wQ@u��k���d-���i��|g@?! @�  K �o*�/ώ��O����R��C���LW�g�� # qW�7=s@T�`��u���m�Y���>!@  @�  K �O6�|o�ȓ�WN��N�+��N�����@" ,q4)���a �B �jq�XC��-;�ĺ �u � d	 ���؅������_������^�S�����O�-��'�j���
=��2�T7���8���  k �% �uv�8�p���_���%����=��?jοHs�/��� �I;��)M��4h�ǩn*�S�m��n+7����@�  k �% �e����ㇾ�oʅ9u�P��J��Z��� &��~����j�Ouc�5|�Lnh��L	@�! @�  K Ћ�.�ϝ������;	.���N� � �t���4�c��D��s�;�2% ��  YC �,! @��+ű�+�d����%���Z���? \'C��K���RXڜp�N+�屈� 2�  YC �,! @/)�g~6q�����2�(��A@�i��-�]�hB ����@��ߴ�����Q`(Qݘ="V���'  k �% ��cV���s�~�I����  ��O��g�" �H��3������.������r#�﷬����8 d ��  YW-��9����O^���{]�o��?�?:�  �N� q�?t�.��3o�@ ��  YC �,! @V��;�7OVK�����+�����Q��)��  �N� Q����A�����.-�9Ս�-�>fY��"��( d ��  YT-F�=��W�<Q�5� ������ @��� ��f��'0~��Q�nL��mٙ��F����  @�  K �%�c�KW��z���Nym./�Ev�J����⾕⟶$�  :i� &�붇-�Q-.����qk  �5 � dE��rh����4��	o�7��*��
�$�  A����✂��86�fXC#c���O��n" @�  K �m�c
S'�5s��j��"����V�o���G* &��	�/���^��>��|�./?�۲s����X�c�T  k �% �r~�糣?�w���c�/�u-���E����u��?E �(��`r,A��B_˱˥���q�C��M��H :�  YC �,! @7TK����o�����_[�_$��ߤ��t�߿���H L$�=�_�� ��cW
KՍ��������6N��! @�  K �I�S�����'�WZ_��Q����i�T�?�?RC  S� ����X�����]^~���d�Fo���X �5 � tJqe����?�����g%�� t��Z��,�G�T  �vC ���y�q�!�_Դ�r�87�T7�s� ��  YC �,! @�6W���.�r���5�4�����v����" @\i��G�V��~�g+7jm���� d ��  i��
����av���V�*�E��3Y�/�Q�$.����d+�+���E���=����)"bm���/���/�  	޶C��Rp!;���W�#7<"#;n��a��8��ta��Y8��a�ҭ.��ގ�7 ¾D(��  �*N�^W��  *�o�?�.h�j:�-��|ch���%@ �5 � $ũ���ƞ�;����\@�:��T�m�wo�ǩ����6�  �h'�H�# �y�:��H ��  YB �v�
���8��q���2��t�*��ۀ �+� �n����n � ��  YC �,! @�6�KOϝ��Z���Q�������^#j�?�?RA �$���dm �N�v�
�ǧ;v� ��  YC �,! @\-�����<Ψ�.�&0Y���! @R�
� ����I �0`�i����{|h�m�k��3��0� �5 � ���
���ѧ��^;Q�6��;�Q����Q����(��n�  I��8S��r�"��)Q�t�\��vמ�m���5��� ��  YB �(�����G�z㽱ڦ��_�nZ�'U���-�G�# @��tŸ销VB���p/�Fn�kh������kG�G�AB ��! @� @�q�Biu����ݿ6{v�ݬ��]Ze?���¿Ֆ��m@K ��$B���<�  l���"�x��GD�ڲk��s�;��� � �5 � ����hq����S?}E��{5�T�'U�ǝ�O�# @Z�B �v�|{�)��A�a�tܢ����[��~��X�۾AW�`# @�  K �8v�\�ۿr���+��"��A�xſ�1q�����aۀ�  m��_w;v�� ����=���fW��/Z��/�?*�3 d �� `pU6V�V'�F�E�/�����-�u���f��(��1 �$��M0t�E�A�w�{��Ρm����u�ڣ���w �5 ���bW6�J����'�Z�=;#�#⦅��?���3��N˿�m Q �8!�{6% hZ@X`r_+� F������-wo��w���_+w��3B�  @�  K ��S-ϔ��\}�羢_��86��*�M[�� ������  @'��.��-lj�I7@�ma QA@�{�wKDdx۝{����u�Gg@�! @�  K ��]��l,��F_	9}�n[�|����d�?�؏
�^ô��G&w� 0Pi.������,�6�-�E��7'Ϳ�-�m��X��Z����a�(��u�g ""���K���1�	  �^dW6�J+���'���"�����
��?(�/�u���nmRA ���)���y��I@�m�� ���{A�~�޾cx�=_�m�gm��p6��D �� d	 ��q�Bu}�p�03�r��C��L��K�Ms=�h�������'ЅA���?z ��tJ�{5%@�� ���t��)qC��0@ds�@nd�>kh��ܖ}��@ ��! @� ��j�0Z��^_�4�����+��˨�?l�?����T�����'�g�H �-n�^��h'
�^O ���a����M���mٹ��m�g���!�M � d	@v9�]���c������ѥ��G��D\7m�
 �����&��������'� ���h�lsj���0�� j1�wm +�z[]@���a�þt�Kw��6>*"��o�s��e����}���Q�   ���Ƙ]Z�\*̌�o��F�E��8E�{i�5�?n@�#�Q�K�9Em:� dI� �Q�����Z��6-��A�-�2�3���}���X��=b��ԁΣ YC ���
�N�8S�X+��4����¶���;N�t5�������Q�: �%��V�t#�\q��o�_��� ��w(,��H�S`x���ж=�5|�   ��-��������X�07��wE�������S���qV�w�����]�G ���n ���+��t�?����/�\�]Fm3��d����Y���ж=""Vn��K�h �: �%t �Ν�/"RY_)�͎���BȈ��)"n�������"�����K� @w�A���v�6�� �eAߟap�0�d��8�a!�{[4��h�G�����Qۛw޾ch�����-;=�n`���m7���	�c��;�}@]nhD����nF����|�~{m���r�=���Q����8E�n��l[ܯ�.��ǚ������_��@W �$��^7��&��t�U�^t�A�����Q� ��[��[𻗺"�;l�?h[��>΢~����.u�Q�6 3X �������j�n�>޿]-������������S�Q������lQ����u�6�1I"(   y�Ee��CA�� A@���ddޤ؏[��}E�O��b���XG�i�����5M�t�?�3 N ��a�A�Lnm��  ��N U���V
�����A@��碻��$�PG/2maO:0-�M�$C�V����q�Ź  �gd�d[Tv�v�o�@�E;��v ��C�,�  �0 n���$C�����ߤ+��(� �v��8a@���Q~�eT�' 0Y�/n0@�����uqC �zRA@�@ ���t|A�Aw=��_�_�6��  ���F��,�M��B?͂?�}ݖ��Qہ��t�$����#�a��&#�q�D����M����Mn�� ��E����G�A�������}&��>�>����@���t��NA������J�o���M  @g�	 LF�M.�F���[-�[�5�O�D�t��8���ۭ~�3�߭n �g��  f��QA@�6�  ��v����8�{�-�Q�jr����@��s�3�n u[TQg����@�����E}A�K�m?~�  ,�h����t�_�����E���Î=콋f��@O�r�4� �2�P �<G�����ݖ�mQ��]wۏ�5  D3):�
}���e� N ��*������>�ہ���$��mQ���4:��c�z_A�A�u~�  `&� ��n����n�+��L�%�3�S�G���n �A��Q�������s���=�~���nK����  �`�7��ȿz[W��o���=�����&���a�L��
�cP�}�u�ף�Z��mk�� �t�M.��I�6  _P��^7	��q
��vF��^����Z��tI�u�������8!��u¶�]�]����w  �L
Q� ӂ9(h�v����F]7}?��a�L����Z)\[�
p/��q����o'0��  ��*jMG����vD����5���Dl�s?����J*P�G�q����A�cz���A�M� `P���UDG�m�����®�m�s?00�c�k���4 ����H�����L���  �d���� ��I�q�|��L�_����?΁hit]7	��MC��}t�QǨ�'l[�� &j; �m&�q���u\��öŹh��K�+ ���B>h�v/M���  ���;���eP���N��h?�"�8�3��I*Po�iя���q�1h��}  `SX57 �/j���c��_+ B�G9ОvZ�M�����i�'   ��� ��v�yl���c�H	��h�+@w_��ۙ������>  ����8�v�4������kg !��H^�a��vT!��4�V�'�  ��i[��ByI��7-��or_�} �s ]���[)���3���  ��j �v�0��1����@�c�ӟ��#��>W����   �v
�V��V��㈺��� ��?Ё�H"�?�S��Z��; �t��>��}�l�s�� $�?ց��s���{+=��  dS�v��I��S�]4�� �$�@�U� �lj�(��}�� 2��; �Z�M2@Hj�  h_�#�i��S�E �[Z-��  @�:�j���(����@ok�g8��~�  �9I��<?У���?�  @$�B�b�#����~�� @�U�S�}�?ށ���   �>0��p#�  �IDAT��@~G  �{(�h��=���{ �dQ�                                                                                                                                                                                                                                                                                                                                                               @<�?�3=�    IEND�B`�
```

File: assets\css\style.css:
```
/**
 * Stylesheet Komponen Antarmuka - PetRescue.id
 * Mendefinisikan kelas komponen yang dapat digunakan ulang (tombol, kartu,
 * form input, badge status, dan grid responsif) di luar utility Tailwind CSS.
 */

/* --- Tombol (Button) --- */
.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0.625rem 1.25rem;
  font-weight: 600;
  border-radius: 14px;
  border: 2px solid transparent;
  transition: all 0.15s ease;
  text-align: center;
  cursor: pointer;
}
.btn:active {
  transform: scale(0.97);
}
.btn-p {
  background-color: #14B8A6;
  color: #FFFFFF;
  border-color: #14B8A6;
}
.btn-p:hover {
  background-color: #0D9488;
  border-color: #0D9488;
}
.btn-a {
  background-color: #F59E0B;
  color: #FFFFFF;
  border-color: #F59E0B;
}
.btn-a:hover {
  background-color: #D97706;
  border-color: #D97706;
}
.btn-o {
  color: #14B8A6;
  border-color: #14B8A6;
  background-color: transparent;
}
.btn-o:hover {
  background-color: #CCFBF1;
}
.btn-d {
  background-color: #DC2626;
  color: #FFFFFF;
  border-color: #DC2626;
}
.sm {
  padding: 0.25rem 0.75rem;
  font-size: 0.875rem;
}

/* --- Wadah Kartu & Kotak --- */
.card {
  background-color: #FFFFFF;
  border-radius: 14px;
  border: 1px solid #F1F5F9;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
  overflow: hidden;
  display: flex;
  flex-direction: column;
}
.box {
  background-color: #FFFFFF;
  border-radius: 14px;
  border: 1px solid #F1F5F9;
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);
  padding: 1.25rem;
}
.item {
  border: 1px solid #E2E8F0;
  border-radius: 14px;
  padding: 0.75rem;
  margin-bottom: 0.75rem;
  background-color: #FFFFFF;
}

/* --- Formulir (Input & Label) --- */
.inp {
  width: 100%;
  border: 1px solid #CBD5E1;
  border-radius: 14px;
  padding: 0.625rem 0.75rem;
  background-color: #FFFFFF;
}
.inp:focus {
  outline: none;
  box-shadow: 0 0 0 2px #14B8A6;
}
.lbl {
  display: block;
  font-size: 0.875rem;
  font-weight: 600;
  margin-top: 0.75rem;
  margin-bottom: 0.25rem;
}

/* --- Badge Status & Tipografi --- */
.bdg {
  font-size: 0.75rem;
  font-weight: 700;
  padding: 0.125rem 0.5rem;
  border-radius: 9999px;
  background-color: #CCFBF1;
  color: #0D9488;
  display: inline-block;
}
h2.t {
  font-size: 1.25rem;
  font-weight: 700;
  margin-top: 1.5rem;
  margin-bottom: 0.75rem;
}

/* --- Tata Letak Grid Responsif --- */
.gridc {
  display: grid;
  gap: 1.25rem;
}
@media (min-width: 640px) {
  .gridc {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
@media (min-width: 1024px) {
  .gridc {
    grid-template-columns: repeat(3, minmax(0, 1fr));
  }
}

.two {
  display: grid;
  gap: 1.25rem;
}
@media (min-width: 768px) {
  .two {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

```

