import { useLiveQuery } from 'dexie-react-hooks'
import { LogOut } from 'lucide-react'
import { useState } from 'react'
import { call } from '../lib/api'
import { db } from '../lib/db'
import { enter, signOut, unlock, useSession } from '../lib/session'
import { cart } from '../lib/posstore'
import { startSync, syncNow } from '../lib/sync'
import { Act, F, fail, PinPad, Sel, Tabs, Text, toast } from '../ui/kit'

export function Welcome() {
  const [tab, setTab] = useState('masuk'), [f, set] = useState<any>({ type: 'toko' })
  const u = (k: string) => (v: string) => set((x: any) => ({ ...x, [k]: v }))
  const go = async (path: string, body: any) => { const r = await call('POST', path, body, 'none', 60000); await enter(r); cart.clearMemory(); if (r.device_token) startSync(); return r }
  const demo = async (type: string) => { const r = await go('/auth/demo', { type }); await syncNow(); const o = (await db.users.toArray()).find(x => x.id === r.user.id); if (o) await unlock(o, r.demo_pin); toast(`Usaha contoh siap. PIN semua orang: ${r.demo_pin}`) }
  return <div className="lockw"><div className="lockc" style={{ maxWidth: 420 }}>
    <div className="row"><img src="/app/ikon.svg" width={44} style={{ borderRadius: 12 }} alt="" /><div><h1>Kasir Vibetool</h1><p className="mut sm">Tetap berjualan walau internet mati</p></div></div>
    <div className="card col">
      <Tabs value={tab} onChange={setTab} items={[['masuk', 'Masuk'], ['kode', 'Perangkat kasir'], ['daftar', 'Daftar']]} />
      {tab === 'masuk' && <form className="col" onSubmit={e => { e.preventDefault(); go('/auth/login', { email: f.email, password: f.password }).catch(fail) }}>
        <F label="Email"><Text type="email" autoComplete="username" value={f.email} onChange={u('email')} required /></F><F label="Kata sandi"><Text type="password" autoComplete="current-password" value={f.password} onChange={u('password')} required /></F><button className="btn pri lg">Masuk</button></form>}
      {tab === 'kode' && <form className="col" onSubmit={e => { e.preventDefault(); go('/auth/activate', { code: f.code }).catch(fail) }}>
        <F label="Kode perangkat" hint="Dibuat pemilik di Pengaturan, Perangkat. Berlaku 1 jam."><Text value={f.code} onChange={v => u('code')(v.toUpperCase())} autoCapitalize="characters" required /></F><button className="btn pri lg">Jadikan kasir</button></form>}
      {tab === 'daftar' && <form className="col" onSubmit={e => { e.preventDefault(); go('/auth/register', f).catch(fail) }}>
        <F label="Nama usaha"><Text value={f.business} onChange={u('business')} required /></F>
        <F label="Jenis usaha"><Sel value={f.type} onChange={u('type')} options={[['toko', 'Toko, warung, minimarket'], ['resto', 'Resto, kafe, warung makan'], ['jasa', 'Jasa: laundry, barbershop, bengkel, servis']]} /></F>
        <F label="Nama Anda"><Text value={f.name} onChange={u('name')} required /></F><F label="Email"><Text type="email" value={f.email} onChange={u('email')} required /></F>
        <F label="Kata sandi" hint="Minimal 8 huruf"><Text type="password" autoComplete="new-password" value={f.password} onChange={u('password')} minLength={8} required /></F>
        <F label="PIN 6 angka" hint="Untuk membuka kasir dan memberi persetujuan. Hindari angka kembar atau berurutan."><Text inputMode="numeric" pattern="\d{6}" maxLength={6} value={f.pin} onChange={u('pin')} required /></F>
        <button className="btn pri lg">Buat usaha</button></form>}
    </div>
    <div className="col" style={{ gap: 8 }}><p className="c mut sm">Mau lihat dulu? Buka usaha contoh yang sudah berisi data.</p>
      <div className="grid3 k">{[['resto', 'Kafe'], ['toko', 'Toko'], ['jasa', 'Jasa']].map(([k, l]) => <Act key={k} className="btn acc" onClick={() => demo(k)}>{l}</Act>)}</div></div>
  </div></div>
}
export function Lock() {
  const s = useSession(), [who, setWho] = useState<any>(null), [busy, setBusy] = useState(false), [err, setErr] = useState(0)
  const users = useLiveQuery(async () => (await db.users.toArray()).filter(u => u.active && u.pin_check && (!u.outlet_ids?.length || u.outlet_ids.includes(s.me?.device?.outlet_id ?? ''))).sort((a, b) => a.name.localeCompare(b.name)), [])
  const o = s.me?.outlets.find(x => x.id === s.me?.device?.outlet_id)
  return <div className="lockw"><div className="lockc">
    <div className="c"><h1>{s.me?.business.name}</h1><p className="mut">{o?.name}, {s.me?.device?.name}</p></div>
    {!who ? <><p className="c b">Siapa yang bertugas?</p><div className="who">{users?.map(u => <button key={u.id} onClick={() => { setErr(0); setWho(u) }}><span className="av">{u.name[0].toUpperCase()}</span>{u.name}</button>)}</div>{!users?.length && <p className="c mut">Mengambil data dari server...</p>}</>
      : <><p className="c b">PIN {who.name}</p><PinPad busy={busy} error={err} onPin={async p => { setBusy(true); const ok = await unlock(who, p).catch(e => { fail(e); return false }); setBusy(false); if (!ok) setErr(e => e + 1) }} />{err > 0 && <p className="c bad" role="alert">PIN salah</p>}<button className="btn gh" onClick={() => setWho(null)}>Bukan {who.name}?</button></>}
    {s.revoked && <p className="c bad" role="alert">Perangkat ini sudah dicabut oleh pemilik.</p>}
    <Act className="btn gh sm" onClick={async () => { await signOut(); cart.clearMemory() }}><LogOut size={15} />Lepas perangkat ini</Act>
  </div></div>
}
