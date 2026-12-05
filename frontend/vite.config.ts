import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

const laravelProxyTarget = process.env.EEV_LARAVEL_PROXY_URL ?? 'http://127.0.0.1:8001';

export default defineConfig({
  plugins: [react()],
  server: {
    proxy: {
      '/api': { target: laravelProxyTarget, changeOrigin: true },
      '/downloads': { target: laravelProxyTarget, changeOrigin: true },
      '/sanctum': { target: laravelProxyTarget, changeOrigin: true },
      '/login': { target: laravelProxyTarget, changeOrigin: true },
      '/logout': { target: laravelProxyTarget, changeOrigin: true },
      '/two-factor-challenge': { target: laravelProxyTarget, changeOrigin: true },
      '/forgot-password': {
        target: laravelProxyTarget, changeOrigin: true,
        bypass: (request) => request.method === 'POST' ? undefined : request.url,
      },
      '/reset-password': {
        target: laravelProxyTarget, changeOrigin: true,
        bypass: (request) => request.method === 'POST' ? undefined : request.url,
      },
    },
  },
});
