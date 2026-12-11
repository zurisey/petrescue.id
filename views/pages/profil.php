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
