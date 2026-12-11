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
