import react from '@vitejs/plugin-react'
import { defineConfig, type ProxyOptions } from 'vite'

// The app calls the API at /api, and Vite forwards it to the backend on this
// computer. So a phone on the same Wi-Fi only needs to reach Vite
// (`npm run dev:lan`): the backend stays on localhost and needs no CORS.
const api: Record<string, ProxyOptions> = {
  '/api': {
    target: 'http://localhost:8000',
    rewrite: (path) => path.replace(/^\/api/, ''),
  },
  // The account service (PHP), if it runs here too; otherwise the app shows
  // online saving as unavailable.
  '/account': {
    target: 'http://localhost:8080',
    rewrite: (path) => path.replace(/^\/account/, ''),
  },
}

// Vite answers only to the addresses it knows. The temporary Cloudflare tunnel
// (`phone-tunnel.ps1`) reaches it on a random *.trycloudflare.com address, so
// those are allowed too.
const allowedHosts = ['.trycloudflare.com']

// https://vite.dev/config/
export default defineConfig({
  plugins: [react()],
  server: { proxy: api, allowedHosts },
  preview: { proxy: api, allowedHosts },
})
