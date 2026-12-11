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
