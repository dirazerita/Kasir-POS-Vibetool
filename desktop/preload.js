const { contextBridge, ipcRenderer } = require('electron')
contextBridge.exposeInMainWorld('KasirBridge', {
  platform: 'Windows', version: '1.0.0',
  list: () => ipcRenderer.invoke('daftar'),
  print: (a, b) => ipcRenderer.invoke('cetak', String(a), String(b)),
  printHtml: (a, h) => ipcRenderer.invoke('halaman', String(a), String(h)),
  server: () => ipcRenderer.invoke('ganti'),
})
