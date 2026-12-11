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
