import { useState } from 'react'
import { del, get, post, put } from '../lib/api'
import { applyMe, can, session, useSession } from '../lib/session'
import { local, num, rp, sumBy, tgl } from '../lib/util'
import { editBox, type Fld } from '../ui/crud'
import { Act, ask, confirmBox, F, Load, Modal, Money, Num, Sel, Tabs, Tag, Tbl, Text, toast, useLoad } from '../ui/kit'

const PTKP: [string, string][] = [['TK/0', 'TK/0: lajang'], ['TK/1', 'TK/1: lajang, 1 tanggungan'], ['TK/2', 'TK/2: lajang, 2 tanggungan'], ['TK/3', 'TK/3: lajang, 3 tanggungan'], ['K/0', 'K/0: menikah'], ['K/1', 'K/1: menikah, 1 tanggungan'], ['K/2', 'K/2: menikah, 2 tanggungan'], ['K/3', 'K/3: menikah, 3 tanggungan']]
const JKK: [string, string][] = [['1', 'Sangat rendah, 0,24% (toko)'], ['2', 'Rendah, 0,54% (resto, laundry)'], ['3', 'Sedang, 0,89%'], ['4', 'Tinggi, 1,27%'], ['5', 'Sangat tinggi, 1,74%']]
const BPJS: Record<string, string> = { kesehatan: 'BPJS Kesehatan', jht: 'JHT', jp: 'JP', jkk: 'JKK', jkm: 'JKM' }

export function Payroll() {
  const [t, st] = useState('slip')
  return <><Tabs value={t} onChange={st} items={[['slip', 'Slip gaji'], ['data', 'Pajak dan BPJS karyawan'], ['tarif', 'Tarif']]} />{t === 'slip' ? <Slips /> : t === 'data' ? <Profiles /> : <Rates />}</>
}
function Slips() {
  const [p, sp] = useState(local().date.slice(0, 7)), l = useLoad(() => post<any[]>('/payroll', { period: p }), [p]), biz = useSession().me!.business
  const edit = (x: any) => ask<void>(d => <Slip x={x} biz={biz.name} onClose={() => { d(null); l.reload() }} />)
  return <><div className="row wrap"><Text type="month" value={p} onChange={v => v && sp(v)} style={{ width: 170 }} aria-label="Bulan" /><span className="mut sm grow">{biz.settings.payroll_tax ? 'Dihitung dari absensi, tunjangan, komisi, iuran BPJS, dan PPh 21.' : 'Dihitung dari absensi, tunjangan, komisi, dan iuran BPJS. PPh 21 belum dinyalakan.'}</span></div>
    <Load q={l}><p>Total diterima karyawan <b>{rp(sumBy(l.data ?? [], x => x.total))}</b></p><Tbl name={`gaji ${p}`} rows={l.data ?? []} onRow={edit} cols={[{ h: 'Nama', v: x => <b>{x.name}</b>, x: x => x.name }, { h: 'Hari masuk', r: true, hide: true, v: x => x.detail.days }, { h: 'Pokok', r: true, hide: true, v: x => rp(x.detail.base), x: x => x.detail.base }, { h: 'Komisi', r: true, hide: true, v: x => rp(x.detail.commission), x: x => x.detail.commission }, { h: 'BPJS karyawan', r: true, hide: true, v: x => rp(x.detail.bpjs_pekerja ?? 0), x: x => x.detail.bpjs_pekerja ?? 0 }, { h: 'BPJS perusahaan', r: true, hide: true, v: x => rp(x.detail.bpjs_usaha ?? 0), x: x => x.detail.bpjs_usaha ?? 0 }, { h: 'PPh 21', r: true, hide: true, v: x => rp(x.detail.tax ?? 0), x: x => x.detail.tax ?? 0 }, { h: 'Diterima', r: true, v: x => <b>{rp(x.total)}</b>, x: x => x.total }, { h: '', v: x => <Tag k={x.status === 'dibayar' ? 'ok' : undefined}>{x.status === 'dibayar' ? `dibayar ${tgl(x.paid_on)}` : 'belum dibayar'}</Tag>, x: x => x.status }]} /></Load></>
}
const Li = ({ k, h, v, s }: { k: React.ReactNode; h?: React.ReactNode; v: number; s?: boolean }) => <div className="row sb"><span>{k} {h && <small className="mut">{h}</small>}</span>{s ? <b className="big">{rp(v)}</b> : <b>{v < 0 ? `-${rp(-v)}` : rp(v)}</b>}</div>
function Slip({ x: x0, biz, onClose }: { x: any; biz: string; onClose: () => void }) {
  const [x, sx] = useState(x0), [e, se] = useState({ bonus: x0.detail.bonus, deduction: x0.detail.deduction, note: x0.detail.note ?? '' }), d = x.detail, paid = x.status === 'dibayar', [m, sm] = useState('transfer')
  const dirty = e.bonus !== d.bonus || e.deduction !== d.deduction || e.note !== (d.note ?? ''), cut = (d.tax ?? 0) - (d.dtp ?? 0)
  const save = async () => { const r = await put(`/payroll/${x.id}`, e); sx({ ...x, ...r }) }
  const slip = [biz, `Slip gaji ${x.period}`, x.name, '', `Pokok ${rp(d.base)}`, `Tunjangan ${rp(d.allowance)}`, `Komisi ${rp(d.commission)}`, `Bonus ${rp(d.bonus)}`, ...(d.bpjs_pekerja ? [`Iuran BPJS ${rp(d.bpjs_pekerja)}`] : []), ...(cut ? [cut > 0 ? `PPh 21 ${rp(cut)}` : `Pengembalian PPh 21 ${rp(-cut)}`] : []), ...(d.dtp ? [`PPh 21 ditanggung pemerintah ${rp(d.dtp)}`] : []), `Potongan lain ${rp(d.deduction)}`, `Diterima ${rp(x.total)}`].join('\n')
  return <Modal title={`Gaji ${x.name} ${x.period}`} size={2} onClose={onClose} footer={<><button className="btn" onClick={() => { navigator.clipboard?.writeText(slip); toast('Slip disalin') }}>Salin slip</button>{!paid && (dirty ? <Act className="btn pri" onClick={save}>Simpan dan hitung ulang</Act> : <Act className="btn pri" onClick={async () => { await post(`/payroll/${x.id}/pay`, { method: m }); toast('Gaji dicatat sebagai dibayar'); onClose() }}>Tandai dibayar {rp(x.total)}</Act>)}</>}>
    <Li k="Pokok" v={d.base} h={d.pay_type === 'bulanan' ? '' : d.pay_type === 'harian' ? `${d.days} hari x ${rp(d.rate)}` : `${num(Math.round(d.minutes / 6) / 10)} jam x ${rp(d.rate)}`} /><Li k="Tunjangan" v={d.allowance} /><Li k="Komisi" v={d.commission} />{d.late_minutes > 0 && <p className="mut sm">Telat total {d.late_minutes} menit bulan ini.</p>}
    <div className="grid2"><F label="Bonus"><Money value={e.bonus} onChange={n => se({ ...e, bonus: n })} disabled={paid} /></F><F label="Potongan lain"><Money value={e.deduction} onChange={n => se({ ...e, deduction: n })} disabled={paid} /></F></div><F label="Catatan"><Text value={e.note} disabled={paid} onChange={v => se({ ...e, note: v })} /></F>
    {d.bpjs && Object.keys(d.bpjs).length > 0 && <table className="t"><thead><tr><th>Iuran</th><th className="r">Dipotong dari gaji</th><th className="r">Dibayar perusahaan</th></tr></thead><tbody>{Object.entries<any>(d.bpjs).map(([k, v]) => <tr key={k}><td>{BPJS[k]}</td><td className="r">{rp(v.pekerja)}</td><td className="r">{rp(v.usaha)}</td></tr>)}<tr><td><b>Jumlah</b></td><td className="r"><b>{rp(d.bpjs_pekerja)}</b></td><td className="r"><b>{rp(d.bpjs_usaha)}</b></td></tr></tbody></table>}
    {d.tax_note && <><Li k="PPh 21" h={d.tax_note} v={d.tax} /><p className="mut sm">Bruto pajak bulan ini {rp(d.tax_gross)}. Pajak dan iuran masuk ke utang di pembukuan sampai Anda setor.</p></>}
    {d.annual && <p className="mut sm">Hitungan setahun ({d.annual.months} bulan): bruto {rp(d.annual.gross)}, biaya jabatan {rp(d.annual.jabatan)}, neto {rp(d.annual.net)}, PTKP {rp(d.annual.ptkp)}, kena pajak {rp(d.annual.pkp)}, pajak setahun {rp(d.annual.tax)}, sudah dipotong {rp(d.annual.withheld)}.</p>}
    <Li k="Diterima" v={x.total} s />{dirty && <p className="warn sm">Angka di atas belum memakai perubahan Anda. Simpan dulu.</p>}
    {!paid && <F label="Dibayar dari" hint="Aplikasi hanya mencatat. Uangnya Anda kirim sendiri."><Sel value={m} onChange={sm} options={[['transfer', 'Rekening bank'], ['brankas', 'Kas besar / brankas'], ['pemilik', 'Uang pribadi pemilik']]} /></F>}</Modal>
}

// ------------------------------------------------------------------ data karyawan
const PF: Fld[] = [
  { k: 'ptkp', l: 'Status PTKP', t: 'sel', req: true, o: PTKP, h: 'Keadaan pada 1 Januari' }, { k: 'worker', l: 'Jenis pegawai', t: 'sel', req: true, o: [['tetap', 'Tetap (dihitung ulang tiap Desember)'], ['tidak_tetap', 'Tidak tetap, dibayar bulanan']] },
  { k: 'nik_valid', l: 'NIK atau NPWP sudah valid', t: 'bool', h: 'Bila tidak, pajaknya ditambah 20%' }, { k: 'dtp', l: 'PPh 21 ditanggung pemerintah', t: 'bool', h: 'Hanya bila KLU usaha Anda tercantum di PMK 105/2025, misalnya resto dan kafe' },
  { k: 'bpjs_kes', l: 'Ikut BPJS Kesehatan', t: 'bool' }, { k: 'bpjs_tk', l: 'Ikut JKK, JKM, dan JHT', t: 'bool' }, { k: 'bpjs_jp', l: 'Ikut Jaminan Pensiun', t: 'bool' }, { k: 'extra_family', l: 'Anggota keluarga tambahan BPJS Kesehatan', t: 'int', show: v => v.bpjs_kes, h: '1% per orang, dipotong dari gaji' },
  { k: 'start_on', l: 'Mulai bekerja', t: 'date' }, { k: 'end_on', l: 'Terakhir bekerja', t: 'date', h: 'Pajak dihitung ulang di bulan ini' },
  { k: 'prev_net', l: 'Penghasilan neto dari pemberi kerja sebelumnya', t: 'money', show: v => !!v.start_on, h: 'Dari bukti potong tahun yang sama' }, { k: 'prev_tax', l: 'PPh 21 yang sudah dipotong di sana', t: 'money', show: v => !!v.start_on },
]
function Profiles() {
  const l = useLoad(async () => { const [u, p] = await Promise.all([get<any[]>('/r/users'), get<any[]>('/pay-profiles')]); return u.filter(x => x.active).map(x => ({ id: x.id, name: x.name, p: p.find(y => y.user_id === x.id) })) }, [])
  const open = (r: any) => editBox({ title: `Pajak dan BPJS ${r.name}`, f: PF, v: { ptkp: 'TK/0', worker: 'tetap', nik_valid: true, ...r.p, start_on: r.p?.start_on?.slice(0, 10), end_on: r.p?.end_on?.slice(0, 10) }, save: async v => { await put(`/pay-profiles/${r.id}`, v); l.reload() } })
  return <>{can('pengaturan') && <PaySettings />}<Load q={l}><Tbl rows={l.data ?? []} onRow={open} cols={[{ h: 'Nama', v: r => <b>{r.name}</b> }, { h: 'PTKP', v: r => r.p?.ptkp ?? <span className="mut">belum diisi, dihitung TK/0</span> }, { h: 'BPJS', v: r => [r.p?.bpjs_kes && 'Kesehatan', r.p?.bpjs_tk && 'Ketenagakerjaan', r.p?.bpjs_jp && 'Pensiun'].filter(Boolean).join(', ') || '-' }, { h: 'Pegawai', hide: true, v: r => (r.p?.worker === 'tidak_tetap' ? 'tidak tetap' : 'tetap') }]} /></Load></>
}
function PaySettings() {
  const b = useSession().me!.business.settings, [v, s] = useState<any>({ payroll_tax: b.payroll_tax, payroll_jkk_class: b.payroll_jkk_class, payroll_umk: b.payroll_umk })
  return <div className="card col"><div className="grid2"><F label="Hitung PPh 21"><Sel value={v.payroll_tax ? '1' : ''} onChange={x => s({ ...v, payroll_tax: !!x })} options={[['', 'Tidak'], ['1', 'Ya, potong otomatis']]} /></F><F label="Kelas risiko JKK" hint="Tertulis di dokumen kepesertaan BPJS Ketenagakerjaan usaha Anda"><Sel value={String(v.payroll_jkk_class)} onChange={x => s({ ...v, payroll_jkk_class: Number(x) })} options={JKK} /></F><F label="Upah minimum daerah" hint="Batas bawah iuran BPJS Kesehatan. Isi 0 untuk usaha mikro atau kecil."><Money value={v.payroll_umk} onChange={n => s({ ...v, payroll_umk: n })} /></F></div><p className="mut sm">Bila dinyalakan di tengah tahun, bulan sebelumnya dianggap belum dipotong dan kekurangannya ditagih di hitungan Desember. Periksa hasilnya dengan petugas pajak Anda sebelum menyetor.</p><div><Act className="btn pri" onClick={async () => { const me = await post('/settings', { settings: v }); applyMe({ ...me, device: session.get().me!.device }); toast('Tersimpan') }}>Simpan</Act></div></div>
}

// ------------------------------------------------------------------ tarif
const KIND: [string, string][] = [['ter', 'Tarif efektif PPh 21 per bulan'], ['ptkp', 'PTKP'], ['pasal17', 'Tarif setahun dan biaya jabatan'], ['dtp', 'PPh 21 ditanggung pemerintah'], ['bpjs_kes', 'BPJS Kesehatan'], ['jht', 'JHT'], ['jp', 'Jaminan Pensiun'], ['jkk', 'JKK'], ['jkm', 'JKM']]
const pc = (ppm: number) => num(ppm / 10000) + '%'
const steps = (r: [number | null, number][]) => r.map(([b, p]) => `${b === null ? 'lebih' : num(b)} ; ${num(p / 10000)}`).join('\n')
const angka = (s: string) => Number(s.trim().replace(/\./g, '').replace(',', '.'))
function unsteps(t: string): [number | null, number][] {
  return t.split('\n').filter(x => x.trim()).map((x, i, a) => { const [b, p] = x.split(';'); if (p === undefined || Number.isNaN(angka(p)) || (i < a.length - 1 && !(angka(b) > 0))) throw new Error(`Baris ${i + 1} tidak terbaca: ${x}`); return [i === a.length - 1 ? null : angka(b), Math.round(angka(p) * 10000)] })
}
function brief(k: string, d: any): string {
  if (k === 'ter') return `A ${d.A.length}, B ${d.B.length}, C ${d.C.length} lapis`
  if (k === 'ptkp') return `TK/0 ${rp(d['TK/0'][0])}, K/3 ${rp(d['K/3'][0])}`
  if (k === 'pasal17') return d.lapis.map((x: any) => pc(x[1])).join(', ')
  if (k === 'dtp') return `upah sampai ${rp(d.batas)}, berlaku sampai ${d.sampai}`
  if (k === 'jkk') return d.kelas.map(pc).join(', ')
  if (k === 'jkm') return pc(d.usaha)
  return `perusahaan ${pc(d.usaha)}, karyawan ${pc(d.pekerja)}${d.batas ? `, batas upah ${rp(d.batas)}` : ''}`
}
function Rates() {
  const l = useLoad(() => get<any[]>('/pay-rates'), []), now = local().date
  const open = (r?: any) => ask<void>(d => <RateBox r={r} all={l.data ?? []} onClose={ok => { d(null); if (ok) l.reload() }} />)
  const used = (r: any) => (l.data ?? []).find(x => x.kind === r.kind && x.effective_on <= now) === r
  return <><div className="row wrap"><span className="mut sm grow">Tarif dipilih menurut tanggal mulai berlakunya. Bila aturan berubah, tambahkan baris baru; slip lama tetap memakai tarif lama.</span><button className="btn pri" onClick={() => open()}>Tarif baru</button></div>
    <Load q={l}><Tbl rows={l.data ?? []} onRow={open} cols={[{ h: 'Jenis', v: r => <><b>{KIND.find(k => k[0] === r.kind)?.[1]}</b> {used(r) && <Tag k="ok">dipakai sekarang</Tag>}{r.own && <Tag k="info">Anda tambahkan</Tag>}</> }, { h: 'Mulai berlaku', v: r => tgl(r.effective_on) }, { h: 'Isi', hide: true, v: r => brief(r.kind, r.data) }, { h: 'Sumber', hide: true, v: r => <span className="sm" style={{ wordBreak: 'break-word' }}>{r.source}</span> }]} /></Load></>
}
function RateBox({ r, all, onClose }: { r?: any; all: any[]; onClose: (ok?: boolean) => void }) {
  const [k, sk] = useState(r?.kind ?? 'bpjs_kes'), base = (r ?? all.find(x => x.kind === k))?.data, ro = !!r && !r.own
  const [on, so] = useState(r?.effective_on ?? local().date), [src, ss] = useState(r?.source ?? ''), [d, sd] = useState<any>(() => shape(k, base))
  const [copy, sc] = useState(false), lock = ro && !copy, kind = (x: string) => { sk(x); sd(shape(x, all.find(y => y.kind === x)?.data)) }, set = (p: any) => sd({ ...d, ...p })
  const P = (key: string, l: string) => <F key={key} label={l}><Num scale={10000} suffix="%" value={d[key]} onChange={n => set({ [key]: n })} disabled={lock} /></F>
  const A = (key: string, l: string) => <F key={key} label={l} full hint="Tiap baris: batas atas ; persen. Baris terakhir untuk selebihnya."><textarea className="inp" rows={7} style={{ fontFamily: 'monospace' }} value={d[key]} disabled={lock} onChange={e => set({ [key]: e.target.value })} /></F>
  const save = async () => { await post('/pay-rates', { kind: k, effective_on: on, source: src, data: unshape(k, d) }); toast('Tarif disimpan'); onClose(true) }
  return <Modal title={KIND.find(x => x[0] === k)![1]} size={2} onClose={() => onClose()} footer={<>{r?.own && <Act className="btn dng" onClick={async () => { if (await confirmBox('Hapus tarif ini?', 'Slip yang belum dibayar akan memakai tarif sebelumnya.', 'Hapus', true)) { await del(`/pay-rates/${r.id}`); onClose(true) } }}>Hapus</Act>}<span className="grow" />{lock ? <button className="btn" onClick={() => { sc(true); so(local().date); ss('') }}>Salin menjadi tarif baru</button> : <Act className="btn pri" disabled={!src.trim() || !on} onClick={save}>Simpan</Act>}</>}>
    <div className="grid2">{!r && <F label="Jenis"><Sel value={k} onChange={kind} options={KIND} /></F>}<F label="Mulai berlaku"><Text type="date" value={on} onChange={so} disabled={lock} /></F><F label="Sumber" full hint="Nomor peraturan atau alamat resminya"><Text value={src} onChange={ss} disabled={lock} /></F>
      {k === 'ter' && ['A', 'B', 'C'].map(x => A(x, `Kategori ${x}`))}
      {k === 'ptkp' && PTKP.map(([x]) => <F key={x} label={`${x} (kategori ${d[x][1]})`}><Money value={d[x][0]} disabled={lock} onChange={n => set({ [x]: [n, d[x][1]] })} /></F>)}
      {k === 'pasal17' && <>{A('lapis', 'Lapis penghasilan kena pajak setahun')}{P('jabatan_ppm', 'Biaya jabatan')}<F label="Biaya jabatan paling banyak sebulan"><Money value={d.jabatan_bulan} disabled={lock} onChange={n => set({ jabatan_bulan: n })} /></F>{P('tanpa_nik_ppm', 'Tambahan tanpa NIK atau NPWP valid')}</>}
      {k === 'dtp' && <><F label="Upah tetap sebulan paling tinggi"><Money value={d.batas} disabled={lock} onChange={n => set({ batas: n })} /></F><F label="Sampai bulan"><Text type="month" value={d.sampai} disabled={lock} onChange={x => set({ sampai: x })} /></F></>}
      {['bpjs_kes', 'jht', 'jp', 'jkm'].includes(k) && P('usaha', 'Dibayar perusahaan')}{['bpjs_kes', 'jht', 'jp'].includes(k) && <>{P('pekerja', 'Dipotong dari gaji')}<F label="Batas atas upah" hint="0 berarti tidak dibatasi"><Money value={d.batas ?? 0} disabled={lock} onChange={n => set({ batas: n || null })} /></F></>}
      {k === 'jkk' && [0, 1, 2, 3, 4].map(i => P('k' + i, `Kelas ${i + 1}`))}</div></Modal>
}
function shape(k: string, d: any): any {
  if (!d) return {}
  return k === 'ter' ? { A: steps(d.A), B: steps(d.B), C: steps(d.C) } : k === 'pasal17' ? { ...d, lapis: steps(d.lapis) } : k === 'jkk' ? Object.fromEntries(d.kelas.map((v: number, i: number) => ['k' + i, v])) : { ...d }
}
function unshape(k: string, d: any): any {
  return k === 'ter' ? { A: unsteps(d.A), B: unsteps(d.B), C: unsteps(d.C) } : k === 'pasal17' ? { ...d, lapis: unsteps(d.lapis) } : k === 'jkk' ? { kelas: [0, 1, 2, 3, 4].map(i => d['k' + i]) } : d
}
