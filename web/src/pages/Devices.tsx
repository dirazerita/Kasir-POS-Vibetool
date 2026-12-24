import { Radio, Scale } from 'lucide-react'
import { useEffect, useRef, useState } from 'react'
import { call } from '../lib/api'
import { hasIo, ioPorts } from '../lib/io'
import { isHub, setHub, useLan } from '../lib/lan'
import { bridge } from '../lib/printer'
import { saveScale, scaleCfg, type ScaleCfg } from '../lib/scale'
import { useSession } from '../lib/session'
import { jam, nowIso, num, rp } from '../lib/util'
import { Act, ask, Empty, F, Modal, Sel, Tag, Text, toast } from '../ui/kit'
import { ScaleLive } from '../ui/scale'
import { beep } from './Kds'
import { speak } from './PayBox'

export function ScaleSetup() {
  const [c, sc] = useState(scaleCfg()), [test, st] = useState(false), demo = useSession().me!.business.is_demo, serial = !!(navigator as any).serial
  const save = (x: ScaleCfg | null) => { saveScale(x); sc(x); st(false) }, base = { baud: 9600, bits: 8 as const, parity: 'none' as const, ask: '' as const }
  const viaSerial = async () => { const p = await (navigator as any).serial.requestPort(); save({ ...base, via: 'serial', address: JSON.stringify(p.getInfo()), name: 'Kabel serial' }) }
  const viaApp = async () => { const list = await ioPorts(), r = await ask<any>(d => <Pick list={list} done={d} />); if (r) save({ ...base, via: 'bridge', address: r.address, name: r.name }) }
  return <div className="card col"><h2><Scale size={18} /> Timbangan</h2><p className="mut sm">Barang yang dijual per timbang diisi beratnya langsung dari timbangan. Mendukung timbangan yang mengirim berat lewat kabel serial, Bluetooth, atau jaringan.</p>
    {!c ? <div className="row wrap">{hasIo() && <Act className="btn pri" onClick={viaApp}>{bridge()?.platform === 'Android' ? 'Bluetooth, USB, atau jaringan' : 'Timbangan jaringan'}</Act>}{serial && <Act className="btn" onClick={viaSerial}>Kabel serial atau USB</Act>}{demo && <button className="btn" onClick={() => save({ ...base, via: 'simulasi', address: '', name: 'Simulasi' })}>Simulasi</button>}{!hasIo() && !serial && <span className="mut sm">Buka lewat Chrome atau Edge di komputer, atau aplikasi Android dan Windows Kasir Vibetool.</span>}</div>
      : <><div className="row"><b className="grow">{c.name}</b><button className="btn sm" onClick={() => st(!test)}>{test ? 'Selesai mencoba' : 'Coba baca'}</button><button className="btn sm dng" onClick={() => save(null)}>Lepas</button></div>
        {c.via !== 'simulasi' && !c.address.startsWith('tcp:') && <div className="grid3"><F label="Kecepatan"><Sel value={c.baud} onChange={v => save({ ...c, baud: Number(v) })} options={['1200', '2400', '4800', '9600', '19200', '38400'].map(x => [x, x])} /></F><F label="Bentuk data"><Sel value={`${c.bits}${c.parity}`} onChange={v => save({ ...c, bits: Number(v[0]) as 7 | 8, parity: v.slice(1) as any })} options={[['8none', '8N1 (umum)'], ['7even', '7E1 (CAS, Mettler)'], ['7odd', '7O1']]} /></F><F label="Cara membaca"><Sel value={c.ask} onChange={v => save({ ...c, ask: v as any })} options={[['W', 'Diminta dengan W'], ['ENQ', 'Diminta dengan ENQ']]} empty="Timbangan mengirim terus" /></F></div>}
        {test && <ScaleLive tare={0} />}{test && c.via !== 'simulasi' && <p className="mut sm">Bila angkanya tidak muncul, cocokkan kecepatan dan bentuk data dengan buku petunjuk timbangan Anda.</p>}</>}</div>
}
function Pick({ list, done }: { list: any[]; done: (v: any) => void }) {
  const [ip, s] = useState('')
  return <Modal title="Pilih timbangan" onClose={() => done(null)}>{list.map(x => <button key={x.address} className="ln" onClick={() => done(x)}><b>{x.name}</b><span className="mut sm">{x.type}</span></button>)}{!list.length && bridge()?.platform === 'Android' && <Empty title="Belum ada alat yang terlihat"><span>Pasangkan timbangannya dulu di pengaturan Bluetooth perangkat.</span></Empty>}<div className="row" style={{ alignItems: 'end' }}><div className="grow"><F label="Alamat timbangan jaringan"><Text placeholder="192.168.1.60:23" value={ip} onChange={s} /></F></div><button className="btn" disabled={!/^[\w.-]+:\d+$/.test(ip)} onClick={() => done({ address: 'tcp:' + ip, name: `Timbangan ${ip}` })}>Pakai</button></div></Modal>
}
export function LanSetup() {
  const l = useLan(), hub = isHub(), n = Object.values(l.seen).filter(t => Date.now() - t < 3600e3).length, dev = useSession().me?.device
  if (!hasIo()) return <div className="card col"><h2><Radio size={18} /> Jaringan lokal</h2><p className="mut sm">Saat internet mati, pesanan bisa tetap sampai ke dapur dan kasir lain lewat Wi-Fi toko. Ini perlu aplikasi Android atau Windows Kasir Vibetool di tiap perangkat, karena browser tidak boleh menyambung ke perangkat lain secara langsung.</p></div>
  return <div className="card col"><h2><Radio size={18} /> Jaringan lokal</h2><p className="mut sm">Saat internet mati, pesanan tetap sampai ke dapur dan kasir lain lewat Wi-Fi toko. Pilih satu perangkat yang selalu menyala sebagai penghubung, misalnya komputer kasir. Perangkat lain di outlet yang sama ikut sendiri.</p>
    <p>{l.on === 'tersambung' ? <Tag k="ok">Tersambung</Tag> : l.on === 'mencari' ? <Tag k="warn">Mencari penghubung</Tag> : <Tag>Belum ada penghubung</Tag>} {l.addr && !hub && <span className="mut sm">{l.addr}</span>} {n > 0 && <span className="mut sm">{n} perangkat lain terlihat satu jam terakhir</span>}</p>
    <div>{hub ? <Act className="btn" onClick={async () => { await setHub(false); toast('Perangkat ini bukan penghubung lagi') }}>Berhenti menjadi penghubung</Act> : <Act className="btn pri" onClick={async () => { await setHub(true); toast(`${dev?.name} menjadi penghubung`) }}>Jadikan perangkat ini penghubung</Act>}</div>
    {hub && <p className="mut sm">Bila Windows bertanya soal firewall, izinkan untuk jaringan pribadi. Sebaiknya alamat perangkat ini dibuat tetap di pengaturan router.</p>}</div>
}

/** Pengeras suara: HP atau tablet mana pun menyebutkan pembayaran online yang sudah dipastikan penyedia. */
export function Speaker() {
  const s = useSession(), [on, so] = useState(false), [rows, sr] = useState<any[]>([]), [err, se] = useState(''), seen = useRef(new Set<string>()), after = useRef(nowIso())
  useEffect(() => {
    if (!on) return
    let dead = false, t: ReturnType<typeof setTimeout>
    const lock = (navigator as any).wakeLock?.request('screen').catch(() => null)
    const go = async () => {
      try {
        const r = await call('GET', `/payments/recent?after=${encodeURIComponent(new Date(Date.parse(after.current) - 60000).toISOString())}`, undefined, 'device')
        const neu = r.rows.filter((x: any) => !seen.current.has(x.id))
        for (const x of neu) { seen.current.add(x.id); if (x.paid_at > after.current) after.current = x.paid_at }
        // Yang sudah ada sebelum halaman ini dinyalakan tidak diucapkan lagi.
        const say = neu.filter((x: any) => x.paid_at >= started.current)
        if (say.length) { beep(1); for (const x of say) speak(`${x.demo ? 'Simulasi. ' : ''}Pembayaran ${num(x.amount).replace(/\./g, '')} rupiah diterima`); sr(o => [...say.reverse(), ...o].slice(0, 12)) }
        se('')
      } catch (e) { se(e instanceof Error ? e.message : String(e)) }
      if (!dead) t = setTimeout(go, 3000)
    }
    go()
    return () => { dead = true; clearTimeout(t); lock?.then((x: any) => x?.release()) }
  }, [on])
  const started = useRef(nowIso())
  return <div className="lockw"><div className="card c col" style={{ maxWidth: 520, width: '100%' }}><h1>{s.me?.business.name}</h1>
    {!on ? <><p>Perangkat ini akan menyebutkan setiap pembayaran online yang masuk ke outlet ini. Taruh di dekat kasir dan keraskan suaranya.</p><button className="btn pri lg" onClick={() => { started.current = after.current = nowIso(); so(true); speak('Pengeras suara menyala') }}>Nyalakan suara</button></>
      : <>{err ? <p className="bad">{err} Pembayaran yang masuk selama ini akan disebutkan begitu tersambung.</p> : <p><Tag k="ok">Menyala</Tag></p>}{rows[0] ? <p className="big" style={{ fontSize: 52 }}>{rp(rows[0].amount)}</p> : <p className="mut">Belum ada pembayaran sejak dinyalakan.</p>}{rows.map(x => <div key={x.id} className="row sb"><span>{jam(x.paid_at)} {x.demo && <Tag k="warn">simulasi</Tag>}</span><b>{rp(x.amount)}</b></div>)}</>}
    <p className="mut xs">Hanya QRIS otomatis, link bayar, dan mesin EDC yang tersambung. QRIS stiker dan transfer tidak memberi tahu aplikasi.</p></div></div>
}
