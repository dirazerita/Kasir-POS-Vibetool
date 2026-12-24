import { useLiveQuery } from 'dexie-react-hooks'
import { BarChart3, Bell, Boxes, CalendarClock, ChefHat, ClipboardList, CloudOff, FileClock, Fingerprint, Landmark, LayoutDashboard, Lock as LockI, Menu, MessagesSquare, Monitor, Moon, Package, Percent, RefreshCw, Settings2, ShoppingCart, Store, Sun, UserCog, Users, UtensilsCrossed, Wallet } from 'lucide-react'
import { Component, lazy, Suspense, useEffect, useState, type ReactNode } from 'react'
import { Link, Redirect, Route, Switch, useLocation } from 'wouter'
import { post, tokens } from './lib/api'
import { db } from './lib/db'
import { lang } from './i18n/jsx-runtime'
import { cart } from './lib/posstore'
import { can, enter, lock, signOut, useSession } from './lib/session'
import { startSync, syncNow } from './lib/sync'
import { cx } from './lib/util'
import { Lock, Welcome } from './pages/Auth'
import { History } from './pages/History'
import { Kds } from './pages/Kds'
import { Orders } from './pages/Orders'
import { Pos } from './pages/Pos'
import { ShiftPage } from './pages/Shift'
import { Tables } from './pages/Tables'
import { clearR } from './ui/crud'
import { Act, ask, Empty, F, Modal, Page, Sel, Text, toast, Toasts } from './ui/kit'

const pub = () => import('./pages/Public'), disp = () => import('./pages/Displays')
const Receipt = lazy(() => pub().then(m => ({ default: m.Receipt }))), TableMenu = lazy(() => pub().then(m => ({ default: m.TableMenu }))), Shop = lazy(() => pub().then(m => ({ default: m.Shop }))), Book = lazy(() => pub().then(m => ({ default: m.Book }))), StopPromo = lazy(() => pub().then(m => ({ default: m.StopPromo }))), Chats = lazy(() => import('./pages/Messages').then(m => ({ default: m.Chats })))
const CustomerDisplay = lazy(() => disp().then(m => ({ default: m.CustomerDisplay }))), QueueDisplay = lazy(() => disp().then(m => ({ default: m.QueueDisplay }))), Kiosk = lazy(() => disp().then(m => ({ default: m.Kiosk }))), Speaker = lazy(() => import('./pages/Devices').then(m => ({ default: m.Speaker }))), PriceCheck = lazy(() => disp().then(m => ({ default: m.PriceCheck })))
const Products = lazy(() => import('./pages/Products').then(m => ({ default: m.Products }))), StockPage = lazy(() => import('./pages/Stock').then(m => ({ default: m.StockPage }))), Customers = lazy(() => import('./pages/Customers').then(m => ({ default: m.Customers }))), Promos = lazy(() => import('./pages/Promos').then(m => ({ default: m.Promos }))), Bookings = lazy(() => import('./pages/Bookings').then(m => ({ default: m.Bookings })))
const StaffPage = lazy(() => import('./pages/Staff').then(m => ({ default: m.StaffPage }))), Clock2 = lazy(() => import('./pages/Staff').then(m => ({ default: m.ClockIn }))), Finance = lazy(() => import('./pages/Finance').then(m => ({ default: m.Finance }))), Dashboard = lazy(() => import('./pages/Reports').then(m => ({ default: m.Dashboard }))), Reports = lazy(() => import('./pages/Reports').then(m => ({ default: m.ReportsPage }))), AuditPage = lazy(() => import('./pages/Reports').then(m => ({ default: m.AuditPage }))), SettingsPage = lazy(() => import('./pages/Settings').then(m => ({ default: m.SettingsPage })))

class Guard extends Component<{ children: ReactNode; k?: string }, { e: Error | null }> {
  state = { e: null as Error | null }
  static getDerivedStateFromError(e: Error) { return { e } }
  componentDidUpdate(p: { k?: string }) { if (p.k !== this.props.k && this.state.e) this.setState({ e: null }) }
  render() { return this.state.e ? <div className="page"><Empty title="Halaman ini bermasalah"><span>{this.state.e.message}</span><button className="btn pri" onClick={() => location.reload()}>Muat ulang</button></Empty></div> : this.props.children }
}
const Wait = () => <Empty title="Memuat..." />
type Item = [string, string, any, string[], boolean?]
/** Alamat, nama, ikon, hak, hanya untuk perangkat kasir. */
const NAV: [string, Item[]][] = [
  ['Jualan', [['/', 'Kasir', ShoppingCart, ['kasir.jual', 'meja'], true], ['/meja', 'Meja', UtensilsCrossed, ['meja'], true], ['/pesanan', 'Pesanan', ClipboardList, ['kasir.jual', 'meja'], true], ['/dapur', 'Dapur', ChefHat, ['dapur', 'meja'], true], ['/janji', 'Reservasi', CalendarClock, ['meja', 'kasir.jual']], ['/riwayat', 'Riwayat', FileClock, ['kasir.jual'], true], ['/shift', 'Shift dan kas', Wallet, ['kasir.shift', 'kasir.kas'], true], ['/absen', 'Absen', Fingerprint, [], true]]],
  ['Barang', [['/produk', 'Produk', Package, ['produk.lihat']], ['/stok', 'Stok', Boxes, ['stok.lihat', 'stok.ubah', 'stok.beli']], ['/promo', 'Promo', Percent, ['promo.ubah']], ['/pelanggan', 'Pelanggan', Users, ['pelanggan.lihat']], ['/percakapan', 'Percakapan', MessagesSquare, ['pelanggan.lihat']]]],
  ['Usaha', [['/beranda', 'Ringkasan', LayoutDashboard, ['laporan']], ['/laporan', 'Laporan', BarChart3, ['laporan', 'keuangan']], ['/keuangan', 'Keuangan', Landmark, ['keuangan']], ['/karyawan', 'Karyawan', UserCog, ['karyawan.ubah', 'karyawan.gaji']], ['/aktivitas', 'Aktivitas', Bell, ['laporan']], ['/pengaturan', 'Pengaturan', Settings2, ['pengaturan', 'kasir.jual']]]],
]
const allowed = (p: string[]) => !p.length || can(...p)

export function App() {
  const [path] = useLocation()
  return <><Guard k={path}><Suspense fallback={<Wait />}><Switch>
    <Route path="/s/:t">{p => <Receipt token={p.t} />}</Route><Route path="/m/:t">{p => <TableMenu token={p.t} />}</Route><Route path="/toko/:s">{p => <Shop slug={p.s} />}</Route><Route path="/berhenti/:t">{p => <StopPromo token={p.t} />}</Route><Route path="/pesan-janji/:s">{p => <Book slug={p.s} />}</Route>
    <Route><Inside /></Route>
  </Switch></Suspense></Guard><Toasts /></>
}
function Inside() {
  const s = useSession(), [path] = useLocation()
  useEffect(() => { if (s.ready && tokens.device) startSync() }, [s.ready])
  // Terkunci sendiri bila ditinggal, supaya orang lain tidak bertransaksi atas nama kasir ini.
  useEffect(() => {
    const min = s.settings?.auto_lock_min
    if (!s.staff || !min) return
    let last = Date.now()
    const t = () => { last = Date.now() }, i = setInterval(() => { if (Date.now() - last > min * 60000 && !['/dapur', '/antrean', '/layar', '/kios', '/cek-harga', '/suara'].includes(location.pathname)) lock() }, 10000)
    addEventListener('pointerdown', t); addEventListener('keydown', t)
    return () => { clearInterval(i); removeEventListener('pointerdown', t); removeEventListener('keydown', t) }
  }, [s.staff?.id, s.settings?.auto_lock_min])
  useEffect(() => { clearR() }, [s.staff?.id, s.me?.business.id])
  if (!s.ready) return <Wait />
  if (!s.me) return <Welcome />
  if (s.me.device) {
    const D = { '/layar': CustomerDisplay, '/antrean': QueueDisplay, '/kios': Kiosk, '/cek-harga': PriceCheck, '/suara': Speaker }[path]
    if (D) return <D />
    if (!s.staff || s.revoked) return <Lock />
  }
  return <Shell />
}
function useCounts() {
  return useLiveQuery(async () => ({ q: await db.queue.where('status').equals('antre').count(), bad: await db.queue.where('status').equals('ditolak').count(), open: await db.orders.where('status').equals('buka').filter(o => o.kind === 'jual' && ['online', 'kiosk'].includes(o.channel) && o.stage === 'baru').count(), sync: (await db.kv.get('sinkron_terakhir'))?.v as string | undefined }), [])
}
function Shell() {
  const s = useSession(), [path, go] = useLocation(), [open, setOpen] = useState(false), n = useCounts(), dev = !!s.me?.device
  const [neu, setNeu] = useState<ServiceWorker | null>(null), [dark, setDark] = useState(document.documentElement.dataset.theme === 'dark')
  useEffect(() => { const f = (e: any) => setNeu(e.detail); addEventListener('versi-baru', f); return () => removeEventListener('versi-baru', f) }, [])
  useEffect(() => { setOpen(false) }, [path])
  const resto = s.me?.business.type === 'resto', items = NAV.map(([g, l]) => [g, l.filter(i => allowed(i[3]) && (!i[4] || dev) && (resto || !['/meja', '/dapur'].includes(i[0])))] as [string, Item[]]).filter(x => x[1].length)
  const flat = items.flatMap(x => x[1]), cur = flat.find(i => i[0] === path || (i[0] !== '/' && path.startsWith(i[0])))
  const theme = () => { const d = !dark; setDark(d); localStorage.setItem('tema', d ? 'dark' : 'light'); if (d) document.documentElement.dataset.theme = 'dark'; else delete document.documentElement.dataset.theme }
  const first = flat[0]?.[0] ?? '/pengaturan'
  return <div className="shell">
    <aside className={cx('side', open && 'open')}><div className="logo"><img src="/app/ikon.svg" alt="" /><span className="el">{s.me?.business.name}</span></div>
      <nav aria-label="Menu utama">{items.map(([g, l]) => <div key={g}><h4>{g}</h4>{l.map(([to, name, I]) => <Link key={to} href={to} className={cx('nav', cur?.[0] === to && 'on')} aria-current={cur?.[0] === to ? 'page' : undefined}><I />{name}{to === '/pesanan' && !!n?.open && <span className="n tag warn">{n.open}</span>}{to === '/riwayat' && !!n?.bad && <span className="n tag bad">{n.bad}</span>}</Link>)}</div>)}</nav>
      <div className="row" style={{ padding: 10, borderTop: '1px solid var(--line)' }}><span className="grow el sm"><b>{s.staff?.name ?? s.me?.user?.name}</b><br /><span className="mut">{s.staff?.role ?? s.me?.user?.role}</span></span><button className="btn gh sm" style={{ padding: '0 6px' }} onClick={() => { localStorage.setItem('bahasa', lang() === 'en' ? 'id' : 'en'); location.reload() }} aria-label={lang() === 'en' ? 'Bahasa Indonesia' : 'English'}>{lang() === 'en' ? 'ID' : 'EN'}</button><button className="btn gh ic sm" onClick={theme} aria-label={dark ? 'Mode terang' : 'Mode gelap'}>{dark ? <Sun size={17} /> : <Moon size={17} />}</button>{dev ? <button className="btn gh ic sm" onClick={lock} aria-label="Kunci layar"><LockI size={17} /></button> : <Act className="btn gh sm" onClick={async () => { await signOut(); cart.clearMemory() }}>Keluar</Act>}</div></aside>
    {open && <div style={{ position: 'fixed', inset: 0, background: '#0006', zIndex: 39 }} onClick={() => setOpen(false)} />}
    <main className="main">
      <div className="topb mobi" style={{ display: undefined }}><button className="btn gh ic" onClick={() => setOpen(true)} aria-label="Buka menu"><Menu /></button><b className="grow el">{cur?.[1] ?? s.me?.business.name}</b>{dev && <button className="btn gh ic" onClick={lock} aria-label="Kunci layar"><LockI size={18} /></button>}</div>
      {neu && <div className="strip info">Versi baru siap dipakai.<button className="btn sm" onClick={() => { navigator.serviceWorker.addEventListener('controllerchange', () => location.reload()); neu.postMessage('aktifkan') }}>Muat ulang</button></div>}
      {s.me?.business.is_demo && path !== '/' && <div className="strip info">Usaha contoh. Pembayaran digital, pulsa, kurir, dan pesannya hanya simulasi. Datanya dihapus setelah beberapa hari.</div>}
      {dev && !s.online && <div className="strip warn"><CloudOff size={15} />Tanpa internet. Jualan tetap jalan{n?.q ? `, ${n.q} catatan menunggu dikirim` : ''}.<button className="btn sm" onClick={() => syncNow()}>Coba sambung</button></div>}
      {dev && s.online && !!n?.q && n.q > 5 && <div className="strip info"><RefreshCw size={14} />Mengirim {n.q} catatan...</div>}
      {dev && !!n?.bad && path !== '/riwayat' && <div className="strip bad">{n.bad} catatan ditolak server.<Link className="btn sm" href="/riwayat">Tinjau</Link></div>}
      <Guard k={path}><Suspense fallback={<Wait />}><div style={{ flex: 1, minHeight: 0, display: 'flex', flexDirection: 'column' }}>{path === '/' && dev && can('kasir.jual', 'meja') ? <Pos /> : <Switch>
        <Route path="/meja"><Need p={['meja']} dev={dev}><Tables /></Need></Route><Route path="/pesanan"><Need p={['kasir.jual', 'meja']} dev={dev}><Orders /></Need></Route><Route path="/dapur"><Need p={['dapur', 'meja']} dev={dev}><Kds /></Need></Route>
        <Route path="/riwayat"><Need p={['kasir.jual']} dev={dev}><History /></Need></Route><Route path="/shift"><Need p={['kasir.shift', 'kasir.kas']} dev={dev}><ShiftPage /></Need></Route><Route path="/absen"><Need p={[]} dev={dev}><Clock2 /></Need></Route>
        <Route path="/janji"><Need p={['meja', 'kasir.jual']}><Bookings /></Need></Route><Route path="/produk/*?"><Need p={['produk.lihat']}><Products /></Need></Route><Route path="/stok/*?"><Need p={['stok.lihat', 'stok.ubah', 'stok.beli']}><StockPage /></Need></Route>
        <Route path="/promo/*?"><Need p={['promo.ubah']}><Promos /></Need></Route><Route path="/pelanggan/*?"><Need p={['pelanggan.lihat']}><Customers /></Need></Route><Route path="/percakapan"><Need p={['pelanggan.lihat']}><Chats /></Need></Route><Route path="/beranda"><Need p={['laporan']}><Dashboard /></Need></Route>
        <Route path="/laporan/:nama?">{p => <Need p={['laporan', 'keuangan']}><Reports nama={p.nama} /></Need>}</Route><Route path="/keuangan/*?"><Need p={['keuangan']}><Finance /></Need></Route><Route path="/karyawan/*?"><Need p={['karyawan.ubah', 'karyawan.gaji']}><StaffPage /></Need></Route>
        <Route path="/aktivitas"><Need p={['laporan']}><AuditPage /></Need></Route><Route path="/pengaturan/*?"><SettingsPage /></Route>
        <Route>{path === '/' && !dev ? (can('pengaturan') ? <NoDevice go={go} /> : <Redirect to={first} />) : path === '/' ? <Redirect to={first} /> : <Page title="Tidak ditemukan"><Empty title="Halaman ini tidak ada"><Link className="btn" href={first}>Kembali</Link></Empty></Page>}</Route>
      </Switch>}</div></Suspense></Guard>
    </main>
  </div>
}
function Need({ p, dev = true, children }: { p: string[]; dev?: boolean; children: ReactNode }) {
  if (!dev) return <Page title="Khusus perangkat kasir"><Empty title="Perangkat ini belum menjadi kasir"><Link className="btn" href="/">Jadikan kasir</Link></Empty></Page>
  return allowed(p) ? <>{children}</> : <Page title="Tidak bisa dibuka"><Empty title="Anda tidak punya hak untuk halaman ini"><span>Minta pemilik mengubah peran Anda di Karyawan.</span></Empty></Page>
}
function NoDevice({ go }: { go: (p: string) => void }) {
  const s = useSession()
  return <Page title={`Selamat datang, ${s.me?.user?.name ?? ''}`}><div className="card col" style={{ maxWidth: 560 }}><Store size={30} color="var(--brand)" /><h2>Pakai perangkat ini untuk berjualan?</h2><p>Kasir berjalan di perangkat yang terdaftar supaya tetap bisa dipakai tanpa internet. Setelah terdaftar, orang yang bertugas masuk dengan PIN.</p><div className="row wrap"><button className="btn pri lg" onClick={() => registerThis()}><Monitor size={18} />Jadikan kasir</button><button className="btn lg" onClick={() => go('/produk')}>Isi produk dulu</button></div></div></Page>
}
export async function registerThis() {
  const s = (await import('./lib/session')).session.get()
  await ask<boolean>(done => { const st = { name: 'Kasir 1', outlet_id: s.me!.outlets[0]?.id }; return <RegBox st={st} outlets={s.me!.outlets} done={done} /> })
}
function RegBox({ st, outlets, done }: { st: any; outlets: any[]; done: (v: boolean | null) => void }) {
  const [v, set] = useState(st)
  return <Modal title="Jadikan kasir" onClose={() => done(null)} footer={<Act className="btn pri" onClick={async () => { await enter(await post('/devices', v)); cart.clearMemory(); startSync(); toast('Perangkat terdaftar. Masuk dengan PIN Anda.'); done(true) }}>Daftarkan</Act>}><F label="Nama perangkat"><Text value={v.name} onChange={x => set({ ...v, name: x })} autoFocus /></F><F label="Outlet"><Sel value={v.outlet_id} onChange={x => set({ ...v, outlet_id: x })} options={outlets} /></F></Modal>
}
