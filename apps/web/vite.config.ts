import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// base relatif agar bisa di-deploy di GitHub Pages (subpath /<repo>/)
export default defineConfig({
  base: './',
  plugins: [react()],
  // Hanya dipakai `npm run dev:api`: meneruskan /api ke server PHP lokal.
  server: { proxy: { '/api': 'http://127.0.0.1:8000' } },
})
