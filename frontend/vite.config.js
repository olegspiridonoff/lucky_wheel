import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// https://vitejs.dev/config/
export default defineConfig(({ mode }) => ({
  plugins: [react()],
  build: {
    // Привычная схема: КОРЕНЬ САЙТА = папка site/ (index.html, assets/, web.config).
    // Бэкенд (PHP) лежит внутри неё в подпапке server-php/.
    //   npm run build      -> site/index.html + site/assets/  (колесо, SPA)
    //   npm run mock:build -> frontend/dist/                  (демо без PHP/БД)
    // emptyOutDir=false: в site/ лежат admin/, server-php/, prizes/ — не удаляем их.
    outDir: mode === 'mock' ? 'dist' : '../site',
    emptyOutDir: false,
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
