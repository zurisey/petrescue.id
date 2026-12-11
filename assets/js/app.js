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
