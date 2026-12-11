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
