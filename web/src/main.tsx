import '@fontsource-variable/plus-jakarta-sans'
import './ui/app.css'
import { createRoot } from 'react-dom/client'
import { App } from './App'
import { boot } from './lib/session'

const theme = localStorage.getItem('tema')
if (theme === 'dark') document.documentElement.dataset.theme = 'dark'
navigator.storage?.persist?.().catch(() => {})
boot().finally(() => createRoot(document.getElementById('root')!).render(<App />))
if ('serviceWorker' in navigator && import.meta.env.PROD) navigator.serviceWorker.register('/sw.js', { scope: '/' }).then(r => {
  const ready = (w: ServiceWorker | null) => w?.addEventListener('statechange', () => { if (w.state === 'installed' && navigator.serviceWorker.controller) dispatchEvent(new CustomEvent('versi-baru', { detail: w })) })
  if (r.waiting && navigator.serviceWorker.controller) setTimeout(() => dispatchEvent(new CustomEvent('versi-baru', { detail: r.waiting })), 500)
  r.addEventListener('updatefound', () => ready(r.installing))
  setInterval(() => r.update().catch(() => {}), 3600e3)
}).catch(console.warn)
