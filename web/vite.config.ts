import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// The PHP API runs separately; in development Vite forwards /api to it.
const target = process.env.VITE_API_PROXY ?? 'http://localhost:8080';

export default defineConfig({
  plugins: [react()],
  server: { port: 5173, proxy: { '/api': { target, changeOrigin: true } } },
});
