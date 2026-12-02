import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// https://vitejs.dev/config/
export default defineConfig(({ mode }) => ({
  plugins: [react()],
  build: {
    // Единый фронт: сборка колеса выкладывается прямо в корень бэкенда —
    // один сайт IIS/Apache (backend/public), без отдельного фронта и прокси.
    //   backend/public/index.html + assets/ -> колесо (SPA) на /
    //   backend/public/admin/               -> админка (не трогается, emptyOutDir:false)
    // Для режима мока (демо без PHP/БД) оставляем обычную папку frontend/dist.
    outDir: mode === 'mock' ? 'dist' : '../backend/public',
    emptyOutDir: mode === 'mock',
  },
  server: {
    port: 5173,
    proxy: {
      // Все /api запросы проксируются на PHP-бэкенд (php -S localhost:8080)
      '/api': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
    },
  },
}));
