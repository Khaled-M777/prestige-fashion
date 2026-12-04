import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// في التطوير: كل /api بيتحول للباك إند على Docker (بورت 8080) فمفيش مشاكل CORS
export default defineConfig({
  plugins: [react()],
  server: { port: 5173, proxy: { '/api': { target: process.env.VITE_API_TARGET || 'http://localhost:8080', changeOrigin: true } } },
});
