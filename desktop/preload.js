const { contextBridge, ipcRenderer } = require('electron')
contextBridge.exposeInMainWorld('KasirBridge', {
  platform: 'Windows', version: '1.1.0',
  list: () => ipcRenderer.invoke('daftar'),
  print: (a, b) => ipcRenderer.invoke('cetak', String(a), String(b)),
  printHtml: (a, h) => ipcRenderer.invoke('halaman', String(a), String(h)),
  io: (f, j) => ipcRenderer.invoke('io', String(f), String(j)),
  onData: f => { ipcRenderer.removeAllListeners('data'); ipcRenderer.on('data', (_, id, d) => f(id, d)) },
  server: () => ipcRenderer.invoke('ganti'),
})
