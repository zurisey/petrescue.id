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
