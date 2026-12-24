import { Download, Upload } from 'lucide-react'
import { useEffect, useState } from 'react'
import { call, downloadAuth, get, post } from '../lib/api'
import { db } from '../lib/db'
import { can, refreshMe, useSession } from '../lib/session'
import { syncNow } from '../lib/sync'
import { inputDT, nowIso, num, tgl, wkt } from '../lib/util'
import { clearR } from '../ui/crud'
import { Act, ask, confirmBox, F, fail, Modal, Text, toast } from '../ui/kit'

/** Unduh cadangan, dan bagi Pemilik: memulihkannya. */
export function Backup() {
  const s = useSession(), owner = s.me?.user?.role === 'Pemilik', [snaps, ss] = useState<any[]>([]), load = () => { if (owner) get('/restore/snapshots').then(ss, () => {}) }
  useEffect(load, [owner])
  const start = async (src: { file?: File; snapshot?: string }) => {
    try {
      if (await db.queue.count()) throw new Error('Perangkat ini masih punya catatan yang belum terkirim. Kirim dulu, lalu pulihkan.')
      const body = (more: any = {}) => { const b = new FormData(); if (src.file) b.append('file', src.file); else b.append('snapshot', src.snapshot!); for (const k in more) b.append(k, more[k]); return b }
      const c = await call('POST', '/restore/check', body(), 'user', 600000)
      const ok = await ask<boolean>(d => <Confirm c={c} name={s.me!.business.name} run={v => call('POST', '/restore', body(v), 'user', 1800000)} done={d} />)
      if (!ok) return
      clearR(); await refreshMe(); await syncNow(); load(); toast('Data sudah dipulihkan')
    } catch (e) { fail(e) }
  }
  return <div className="card col"><h2>Cadangan</h2><p className="mut sm">Seluruh data usaha dalam satu berkas: produk dan fotonya, penjualan, stok, pelanggan, karyawan, pembukuan, dan pengaturan. Kata sandi, PIN, dan kunci penyedia tidak ikut. Milik Anda, bisa diambil kapan saja.</p>
    <div className="row wrap"><Act className="btn pri" onClick={() => downloadAuth('/backup', `cadangan-${inputDT(nowIso()).slice(0, 10)}.json`)}><Download size={16} />Unduh cadangan</Act>{owner && <label className="btn"><Upload size={16} />Pulihkan dari berkas<input hidden type="file" accept=".json,application/json" onChange={e => { const f = e.target.files?.[0]; e.target.value = ''; if (f) start({ file: f }) }} /></label>}</div>
    {!!snaps.length && <div className="fld"><span>Keadaan sebelum pemulihan terakhir</span>{snaps.map(x => <div key={x.name} className="row"><span className="grow">{wkt(x.at)} <small className="mut">{num(Math.max(1, Math.round(x.size / 1024)))} KB</small></span><Act className="btn sm" onClick={() => start({ snapshot: x.name })}>Kembalikan</Act></div>)}<small className="mut">Disimpan otomatis di server setiap kali Anda memulihkan, lima yang terbaru.</small></div>}</div>
}
function Confirm({ c, name, run, done }: { c: any; name: string; run: (v: any) => Promise<any>; done: (v: boolean | null) => void }) {
  const [v, s] = useState({ name: '', password: '' })
  return <Modal title="Ganti semua data dengan isi cadangan?" size={2} onClose={() => done(null)} footer={<><button className="btn" onClick={() => done(null)}>Batal</button><Act className="btn dng" disabled={v.name.trim() !== name || !v.password} onClick={async () => { await run(v); done(true) }}>Ganti data dan pulihkan</Act></>}>
    <p>Cadangan <b>{c.name}</b>{c.made_at && <> dibuat {wkt(c.made_at)}</>}{c.last_sale && <>, penjualan terakhir {tgl(c.last_sale)}</>}.</p>
    <table className="t"><thead><tr><th>Data</th><th className="r">Sekarang</th><th className="r">Di cadangan</th></tr></thead><tbody>{c.rows.map((r: any) => <tr key={r.label}><td>{r.label}</td><td className="r">{num(r.now)}</td><td className="r">{num(r.file)}</td></tr>)}</tbody></table>
    <p className="warn">Semua yang dicatat sesudah cadangan ini dibuat akan hilang dari usaha ini. Keadaan sekarang disimpan dulu di server supaya bisa dikembalikan. Pastikan kasir lain sudah mengirim datanya dan sedang tidak berjualan.</p>
    {!c.same && <p className="warn">Berkas ini berasal dari usaha lain atau server lain. Isinya ditulis sebagai milik {name}; usaha asalnya tidak disentuh. Karyawan selain Anda perlu dibuatkan PIN dan kata sandi baru.</p>}
    <div className="grid2"><F label={`Ketik nama usaha: ${name}`}><Text value={v.name} onChange={x => s({ ...v, name: x })} autoComplete="off" /></F><F label="Kata sandi Anda"><Text type="password" value={v.password} onChange={x => s({ ...v, password: x })} autoComplete="current-password" /></F></div></Modal>
}

/** Cara menghitung harga modal barang keluar. */
export function CostMethod() {
  const b = useSession().me!.business.settings, now = b.cost_method === 'fifo' ? 'fifo' : 'rata', to = now === 'fifo' ? 'rata' : 'fifo', N: Record<string, string> = { rata: 'Rata-rata', fifo: 'FIFO (masuk pertama, keluar pertama)' }
  if (!can('produk.modal')) return null
  const go = async () => {
    if (!(await confirmBox(`Ganti ke ${N[to]}?`, 'Berlaku untuk barang yang keluar mulai sekarang. Laba dan HPP di laporan yang lalu tidak berubah, dan nilai stok saat ini tetap sama. Untuk pajak, cara penilaian harus dipakai taat asas, jadi ganti hanya di awal tahun buku dan dengan persetujuan yang berlaku.', 'Ganti'))) return
    await post('/cost-method', { method: to }); await refreshMe(); toast('Cara menghitung modal diganti')
  }
  return <div className="card col" style={{ maxWidth: 780 }}><h2>Cara menghitung modal (HPP)</h2><p>Sekarang: <b>{N[now]}</b>{b.cost_method_since && <span className="mut"> sejak {tgl(b.cost_method_since)}</span>}</p><p className="mut sm">Rata-rata meratakan harga beli lama dan baru. FIFO memakai harga beli paling lama lebih dulu.</p><div><Act className="btn" onClick={go}>Ganti ke {N[to]}</Act></div></div>
}
