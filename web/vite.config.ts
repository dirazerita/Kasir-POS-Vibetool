import { defineConfig, type Plugin } from 'vite'
import react from '@vitejs/plugin-react'
import { createHash } from 'node:crypto'
import { fileURLToPath } from 'node:url'
import { readFileSync, readdirSync } from 'node:fs'

/** Service worker berisi daftar semua berkas hasil build, supaya aplikasi terbuka tanpa internet. */
function offline(): Plugin {
  return {
    name: 'offline', apply: 'build', enforce: 'post',
    generateBundle(_, bundle) {
      const files = Object.keys(bundle).filter(f => !f.endsWith('.map') && f !== 'index.html').concat(readdirSync('public').filter(f => f !== 'sw-template.js'))
      const hash = createHash('sha1').update(files.join() + Object.values(bundle).map(b => ('code' in b ? b.code : String(b.source).length)).join('')).digest('hex').slice(0, 10)
      const src = readFileSync('sw-template.js', 'utf8').replace('__VERSION__', hash).replace('__FILES__', JSON.stringify(files.map(f => '/app/' + f)))
      this.emitFile({ type: 'asset', fileName: 'sw.js', source: src })
    },
  }
}

export default defineConfig({
  base: '/app/',
  plugins: [react({ jsxImportSource: '@bahasa' }), offline()],
  resolve: { alias: { '@bahasa': fileURLToPath(new URL('./src/i18n', import.meta.url)) } },
  build: { outDir: '../server/public/app', emptyOutDir: true, chunkSizeWarningLimit: 900 },
  server: { proxy: { '/api': 'http://127.0.0.1:8000', '/gambar': 'http://127.0.0.1:8000' } },
  test: { include: ['test/**/*.test.ts'], environment: 'node' },
} as never)
