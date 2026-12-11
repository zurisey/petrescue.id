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
