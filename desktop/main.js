const { app, BrowserWindow, dialog, ipcMain, Menu, screen, session, shell } = require('electron')
const fs = require('node:fs'), path = require('node:path')
const { rapikan } = require('./alamat'), { kirim } = require('./cetak')

const file = () => path.join(app.getPath('userData'), 'pengaturan.json')
const baca = () => { try { return JSON.parse(fs.readFileSync(file(), 'utf8')) } catch { return {} } }
const script = () => (app.isPackaged ? path.join(process.resourcesPath, 'cetak-mentah.ps1') : path.join(__dirname, 'cetak-mentah.ps1'))
let win, kedua, server = null

const asal = u => { try { return new URL(u).origin } catch { return null } }
/** Jembatan printer hanya melayani halaman utama dari server yang dipilih pengguna. */
const sah = e => e.senderFrame && e.senderFrame === e.sender.mainFrame && asal(e.senderFrame.url) === server
const jaga = w => {
  w.webContents.setWindowOpenHandler(({ url }) => {
    if (asal(url) === server) return { action: 'allow', overrideBrowserWindowOptions: { autoHideMenuBar: true, webPreferences: web(true) } }
    if (/^(https?|mailto|tel|whatsapp):/.test(url)) shell.openExternal(url)
    return { action: 'deny' }
  })
  w.webContents.on('will-navigate', (e, url) => { if (asal(url) !== server && !url.startsWith('file:')) { e.preventDefault(); if (/^https?:/.test(url)) shell.openExternal(url) } })
}
const web = bridge => ({ contextIsolation: true, sandbox: true, nodeIntegration: false, ...(bridge ? { preload: path.join(__dirname, 'preload.js') } : {}) })

function buka() {
  server = baca().server ?? null
  if (!server) return win.loadFile(path.join(__dirname, 'alamat.html'))
  win.loadURL(server + '/')
  kedua?.close(); kedua = null
  // Layar kedua menghadap pembeli.
  const lain = screen.getAllDisplays().find(d => d.id !== screen.getPrimaryDisplay().id)
  if (lain) { kedua = new BrowserWindow({ x: lain.bounds.x, y: lain.bounds.y, fullscreen: true, autoHideMenuBar: true, webPreferences: web(false) }); jaga(kedua); kedua.loadURL(server + '/layar'); kedua.on('closed', () => { kedua = null }) }
}
if (!app.requestSingleInstanceLock()) app.quit()
app.on('second-instance', () => { if (win) { if (win.isMinimized()) win.restore(); win.focus() } })
app.whenReady().then(() => {
  Menu.setApplicationMenu(Menu.buildFromTemplate([{ label: 'Kasir', submenu: [{ label: 'Muat ulang', accelerator: 'F5', click: () => win.reload() }, { label: 'Layar penuh', accelerator: 'F11', click: () => win.setFullScreen(!win.isFullScreen()) }, { label: 'Ganti alamat server', click: ganti }, { type: 'separator' }, { label: 'Keluar', role: 'quit' }] }, { label: 'Ubah', role: 'editMenu' }]))
  const boleh = (wc, p, o) => ['media', 'geolocation', 'fullscreen', 'clipboard-sanitized-write', 'serial', 'usb', 'hid'].includes(p) && asal(o) === server
  session.defaultSession.setPermissionRequestHandler((wc, p, cb, d) => cb(boleh(wc, p, d.requestingUrl)))
  session.defaultSession.setPermissionCheckHandler((wc, p, o) => boleh(wc, p, o))
  // Timbangan dan alat serial lain: halaman meminta, orang memilih pintunya dari daftar.
  session.defaultSession.setDevicePermissionHandler(d => ['serial', 'usb'].includes(d.deviceType) && asal(d.origin) === server)
  session.defaultSession.on('select-serial-port', (e, list, wc, cb) => {
    e.preventDefault()
    if (!list.length) { dialog.showMessageBox(win, { type: 'info', message: 'Tidak ada pintu serial yang terlihat.', detail: 'Colokkan kabel timbangan dan pasang drivernya, lalu coba lagi.' }); return cb('') }
    dialog.showMessageBox(win, { type: 'question', message: 'Pilih pintu serial', buttons: [...list.map(p => `${p.displayName || p.portName} (${p.portName})`), 'Batal'], cancelId: list.length }).then(r => cb(list[r.response]?.portId ?? ''))
  })
  win = new BrowserWindow({ width: 1280, height: 800, minWidth: 360, autoHideMenuBar: true, icon: path.join(__dirname, 'ikon.png'), backgroundColor: '#f4f2ea', webPreferences: web(true) })
  win.maximize(); jaga(win)
  win.webContents.on('did-fail-load', (e, code, desc, url, main) => { if (main && code !== -3) win.loadFile(path.join(__dirname, 'alamat.html'), { query: { gagal: desc, server: server ?? '' } }) })
  win.on('closed', () => app.quit())
  buka()
})
app.on('window-all-closed', () => app.quit())
function ganti() { win.loadFile(path.join(__dirname, 'alamat.html'), { query: { server: server ?? '' } }) }

ipcMain.handle('daftar', async e => (sah(e) ? JSON.stringify((await e.sender.getPrintersAsync()).map(p => ({ address: 'win:' + p.name, name: p.displayName || p.name, type: 'Printer Windows' }))) : '[]'))
ipcMain.handle('cetak', async (e, address, b64) => { if (!sah(e)) return 'Ditolak'; try { await kirim(address, Buffer.from(b64, 'base64'), script()); return 'ok' } catch (x) { return x.message } })
ipcMain.handle('halaman', async (e, address, html) => {
  if (!sah(e)) return 'Ditolak'
  const w = new BrowserWindow({ show: false, webPreferences: { ...web(false), javascript: false } })
  try {
    await w.loadURL('data:text/html;charset=utf-8,' + encodeURIComponent(html))
    const nama = address.startsWith('win:') ? address.slice(4) : ''
    return await new Promise(r => w.webContents.print({ silent: !!nama, ...(nama ? { deviceName: nama } : {}), printBackground: true, margins: { marginType: 'none' } }, (ok, why) => r(ok || /cancel/i.test(why) ? 'ok' : 'Gagal mencetak: ' + why)))
  } finally { w.destroy() }
})
const io = require('./io')((id, d) => { if (win && !win.isDestroyed()) win.webContents.send('data', id, d) })
ipcMain.handle('io', async (e, f, j) => JSON.stringify(sah(e) ? await io(f, JSON.parse(j)) : { error: 'Ditolak' }))
ipcMain.handle('ganti', e => { if (sah(e)) ganti() })
// Halaman alamat berjalan dari berkas lokal; alamat baru dikirim lewat judul halaman supaya tidak perlu jembatan lain.
app.on('web-contents-created', (_, wc) => wc.on('page-title-updated', (e, t) => {
  if (!wc.getURL().startsWith('file:') || !t.startsWith('server=')) return
  const s = rapikan(t.slice(7))
  if (s) { fs.writeFileSync(file(), JSON.stringify({ ...baca(), server: s })); buka() }
}))
