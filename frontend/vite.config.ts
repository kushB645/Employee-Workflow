import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
  plugins: [react()],
  server: {
    proxy: {
      '/api': { target: 'http://127.0.0.1:8000', changeOrigin: true },
      '/sanctum': { target: 'http://127.0.0.1:8000', changeOrigin: true },
      '/login': { target: 'http://127.0.0.1:8000', changeOrigin: true },
      '/logout': { target: 'http://127.0.0.1:8000', changeOrigin: true },
      '/two-factor-challenge': { target: 'http://127.0.0.1:8000', changeOrigin: true },
      '/forgot-password': {
        target: 'http://127.0.0.1:8000', changeOrigin: true,
        bypass: (request) => request.method === 'POST' ? undefined : request.url,
      },
      '/reset-password': {
        target: 'http://127.0.0.1:8000', changeOrigin: true,
        bypass: (request) => request.method === 'POST' ? undefined : request.url,
      },
    },
  },
});
