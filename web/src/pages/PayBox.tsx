import { useEffect, useRef, useState } from 'react'
import QRCode from 'qrcode'
import { call } from '../lib/api'
import { roundCash } from '../lib/cart'
import { deposits, finish, METHODS, ONLINE_METHODS, orderPayload, PLATFORM, type Draft } from '../lib/pos'
import { cart } from '../lib/posstore'
import { useSession } from '../lib/session'
import { runOnline } from '../lib/sync'
import type { Customer, Line, Order, Pay } from '../lib/types'
import { cx, num, parseNum, rp, uid } from '../lib/util'
import { approval } from '../ui/approve'
import { Act, F, Modal, Money, Sel, Text, toast } from '../ui/kit'
import { nextNo } from '../lib/pos'

const quick = (n: number) => [...new Set([n, ...[5000, 10000, 20000, 50000, 100000].map(k => Math.ceil(n / k) * k)])].filter(x => x >= n).sort((a, b) => a - b).slice(0, 5)

export function Qr({ v, size = 220 }: { v: string; size?: number }) { const [u, s] = useState(''); useEffect(() => { QRCode.toDataURL(v, { margin: 2, width: size * 2 }).then(s) }, [v]); return u ? <img src={u} width={size} height={size} alt="Kode QR" style={{ borderRadius: 12, margin: '0 auto', background: '#fff' }} /> : null }

/** Jendela pembayaran. $deposit = terima uang muka saja, pesanan tetap terbuka. */
export function PayBox({ d, customer, kitchen, onClose, onDone, exchange, deposit }: { d: Draft; customer?: Customer | null; kitchen: boolean; onClose: () => void; onDone: (o: Order, sent: Line[], change: number) => void; exchange?: { id: string; amount: number } | null; deposit?: (p: Pay) => Promise<void> }) {
  const s = useSession(), set = s.settings!, plain = d.total - d.rounding, dep = deposits(d)
  const [pays, setPays] = useState<Pay[]>(() => (exchange ? [{ id: uid(), method: 'tukar', amount: Math.min(exchange.amount, plain - dep), ref: exchange.id }] : []))
  const [m, setM] = useState(PLATFORM.includes(d.channel) ? 'kanal' : 'tunai'), [amt, setAmt] = useState<number | null>(null), [tender, setTender] = useState<number | null>(null), [ref, setRef] = useState(''), [cur, setCur] = useState(''), [fx, setFx] = useState(''), [due, setDue] = useState(d.due_date ?? '')
  const [intent, setIntent] = useState<any>(null), busy = useRef(false)
  const got = pays.reduce((a, p) => a + p.amount, 0)
  const hasCash = pays.some(p => p.method === 'tunai') || d.payments.some(p => p.method === 'tunai' && !p.reversed) || m === 'tunai'
  const step = d.cfg.round_to
  const round = !deposit && hasCash ? roundCash(plain, step, d.cfg.round_mode) : 0
  const total = plain + round, left = total - dep - got
  const amount = Math.min(amt ?? (deposit ? 0 : left), left)
  const rate = (set.currencies as any[])?.find(c => c.code === cur)?.rate ?? 0
  const given = cur ? Math.floor(parseNum(fx) * rate) : (tender ?? amount)
  const isCash = m === 'tunai', last = amount === left
  const methods = (deposit ? ['tunai', 'qris', 'transfer', 'kartu', 'ewallet', 'saldo'] : ['tunai', 'qris', 'qris_dinamis', 'edc', 'kartu', 'ewallet', 'transfer', 'link', 'tempo', 'saldo', 'kartu_hadiah', 'kanal'])
    .filter(x => (x === 'edc' ? set.edc_provider : x === 'qris_dinamis' || x === 'link' ? set.payment_provider : x === 'tempo' ? customer : x === 'saldo' ? (customer?.store_credit ?? 0) > 0 : x === 'kanal' ? PLATFORM.includes(d.channel) : true))
  const online = ONLINE_METHODS.includes(m), bill = m === 'qris_dinamis' || m === 'link' || m === 'edc'

  const complete = async (list: Pay[]) => {
    if (busy.current) return
    busy.current = true
    try {
      if (m === 'tempo' && due) d.due_date = due
      const rounding = list.some(p => p.method === 'tunai') || d.payments.some(p => p.method === 'tunai' && !p.reversed) ? round : 0
      const { order, sent } = await finish(d, list, { total: plain + rounding, rounding }, kitchen)
      onDone(order, sent, list.reduce((a, p) => a + (p.change ?? 0), 0))
    } finally { busy.current = false }
  }
  const add = async (x: Partial<Pay> = {}) => {
    if (amount <= 0 && !(total - dep - got === 0)) return
    if (isCash && given < amount) throw new Error('Uang yang diterima kurang.')
    if (m === 'kartu_hadiah' && !ref.trim()) throw new Error('Isi kode kartu hadiah.')
    if (m === 'tempo') {
      const a = await approval('pelanggan.piutang', 'piutang', d.id, String(amount), `Jual tempo ${rp(amount)} untuk ${customer?.name ?? 'pelanggan'}`)
      if (!a) return
      d.approvals = [...d.approvals.filter(x => x.action !== 'piutang'), ...a]
    }
    const p: Pay = { id: uid(), method: m, amount, ref: ref.trim() || null, ...(isCash ? { tendered: given, change: given - amount } : {}), ...(isCash && cur ? { currency: cur, fx_rate: rate, fx_amount_c: Math.round(parseNum(fx) * 100) } : {}), ...x }
    if (deposit) { await deposit(p); return }
    const list = amount > 0 ? [...pays, p] : pays
    if (last) return complete(list)
    setPays(list); setAmt(null); setTender(null); setRef(''); setIntent(null); setFx(''); setCur('')
  }
  const makeQr = async () => {
    if (!d.no) d.no = await nextNo()
    await runOnline('order.put', orderPayload(d), { order_id: d.id, label: `Simpan ${d.no}` })
    d._server = true; cart.set(d)
    const i = await call('POST', '/payments/intents', { order_id: d.id, amount, kind: m === 'link' || m === 'edc' ? m : 'qris' }, 'device')
    setIntent(i)
    if (i.qr_string && m !== 'edc') cart.show({ type: 'qr', qr: i.qr_string, amount })
  }
  const check = async (loud = true) => {
    const r = await call('GET', `/payments/intents/${intent.id}`, undefined, 'device')
    if (r.status === 'lunas') { if (r.sandbox && !s.me!.business.is_demo) { setIntent(r); if (loud) toast('Tes berhasil. Ini mode uji, jadi penjualan tidak diselesaikan.'); return } say(amount); await add({ intent_id: intent.id }); return }
    setIntent(r)
    if (loud) toast(r.status === 'menunggu' ? 'Belum masuk. Minta pelanggan menunggu sebentar.' : 'Kode ini sudah tidak berlaku. Buat kode baru.', r.status !== 'menunggu')
  }
  useEffect(() => { if (!intent || intent.status !== 'menunggu') return; const t = setInterval(() => check(false).catch(() => {}), 4000); return () => clearInterval(t) }, [intent?.id, intent?.status])
  useEffect(() => { if (m === 'qris' && set.static_qris) cart.show({ type: 'qr', qr: set.static_qris, amount }) }, [m, amount])
  useEffect(() => { setIntent(null); setAmt(null); setTender(null); setRef(''); setCur('') }, [m])
  if (!deposit && total - dep - got === 0 && !pays.length) return <Modal title="Bayar" onClose={onClose} footer={<Act className="btn pri lg w" onClick={() => complete([])}>Selesaikan</Act>}><p className="c big">{rp(total)}</p><p className="c mut">{dep ? 'Sudah lunas dari uang muka.' : 'Tidak ada yang perlu dibayar.'}</p></Modal>

  return <Modal title={deposit ? 'Terima uang muka' : 'Bayar'} onClose={onClose} size={2} footer={<Act className="btn pri lg w" disabled={amount <= 0 || (online && !s.online) || (bill && !!intent)} onClick={() => (bill ? makeQr() : add())}>
    {m === 'qris_dinamis' ? (intent ? 'Menunggu pembayaran' : `Buat QR ${rp(amount)}`) : m === 'link' ? (intent ? 'Menunggu pembayaran' : 'Buat link bayar') : m === 'edc' ? (intent ? 'Menunggu mesin EDC' : `Kirim ${rp(amount)} ke mesin EDC`) : deposit ? `Terima ${rp(amount)}` : last ? (isCash ? (given > amount ? `Selesai, kembali ${rp(given - amount)}` : 'Uang pas, selesai') : `Sudah diterima ${rp(amount)}`) : `Tambah ${METHODS[m]} ${rp(amount)}`}</Act>}>
    <div className="row sb top"><div><p className="mut sm">{deposit ? 'Sisa tagihan' : got || dep ? 'Sisa yang dibayar' : 'Total'}</p><p className="big">{rp(left)}</p>{round !== 0 && <p className="mut xs">Termasuk pembulatan tunai {num(round)}</p>}</div>
      {(dep > 0 || pays.length > 0) && <div className="sm r">{dep > 0 && <p>Uang muka {rp(dep)}</p>}{pays.map(p => <p key={p.id}>{METHODS[p.method]} {rp(p.amount)} {p.method !== 'tukar' && !p.intent_id && <button className="btn gh sm" onClick={() => setPays(pays.filter(x => x !== p))} aria-label="Hapus pembayaran">hapus</button>}</p>)}</div>}</div>
    <div className="row wrap" role="radiogroup" aria-label="Cara bayar">{methods.map(k => <button key={k} role="radio" aria-checked={m === k} className={cx('chip', m === k && 'on')} disabled={!s.online && ONLINE_METHODS.includes(k)} onClick={() => setM(k)}>{METHODS[k]}</button>)}</div>
    <F label={deposit ? 'Nilai uang muka' : 'Dibayar dengan cara ini'} hint={!deposit && 'Ubah angkanya untuk membagi pembayaran ke beberapa cara.'}><Money value={amount} onChange={setAmt} /></F>
    {isCash && <>
      {(set.currencies as any[])?.length > 0 && <Sel value={cur} onChange={v => { setCur(v); setTender(null) }} empty="Rupiah" options={(set.currencies as any[]).map(c => [c.code, `${c.code}, kurs ${num(c.rate)}`] as [string, string])} />}
      {cur ? <F label={`Diterima (${cur})`} hint={fx ? `Setara ${rp(given)}` : undefined}><Text inputMode="decimal" value={fx} onChange={setFx} /></F> : <><F label="Uang diterima"><Money value={tender ?? 0} placeholder={num(amount)} onChange={setTender} auto /></F><div className="row wrap">{quick(amount).map((q, i) => <button key={q} className={cx('chip', given === q && 'on')} onClick={() => setTender(q)}>{i === 0 ? 'Uang pas' : num(q)}</button>)}</div></>}
      {given > amount && <div className="card c"><p className="mut sm">Kembalian</p><p className="big">{rp(given - amount)}</p></div>}
    </>}
    {m === 'qris' && <div className="col c">{set.static_qris ? <Qr v={set.static_qris} /> : <p className="mut">Gambar QRIS toko belum diisi di Pengaturan, Pembayaran. Arahkan pelanggan ke QRIS cetak Anda.</p>}<p className="warn sm">QRIS statis tidak memberi tahu aplikasi. Lihat uang masuk di aplikasi bank Anda dulu, baru tekan sudah diterima.</p></div>}
    {bill && intent && <div className="col c">{intent.provider === 'demo' && <p className="tag warn" style={{ margin: '0 auto' }}>Demo, bukan pembayaran sungguhan</p>}{intent.qr_string && m !== 'edc' && <Qr v={intent.qr_string} />}{intent.url && <><Qr v={intent.url} /><a href={intent.url} target="_blank" rel="noreferrer">Buka link bayar</a></>}
      <p>{intent.status === 'lunas' ? 'Tes berhasil. Mode uji tidak menyelesaikan penjualan sungguhan.' : intent.status === 'menunggu' ? (m === 'edc' ? 'Minta pelanggan menempelkan atau memasukkan kartu di mesin. Untuk membatalkan, tekan batal di mesinnya.' : 'Menunggu pembayaran. Selesai sendiri begitu uangnya masuk.') : m === 'edc' ? 'Pembayaran di mesin gagal atau dibatalkan.' : 'Kode ini sudah tidak berlaku.'}</p><div className="row" style={{ justifyContent: 'center' }}><Act onClick={() => check()}>Cek status</Act>{intent.provider === 'demo' && <Act className="btn acc" onClick={async () => { await call('POST', `/payments/intents/${intent.id}/simulate`, {}, 'device'); await check() }}>Simulasikan dibayar</Act>}{intent.status !== 'menunggu' && <button className="btn" onClick={() => setIntent(null)}>Buat baru</button>}</div></div>}
    {m === 'kartu_hadiah' && <F label="Kode kartu hadiah"><div className="row"><Text value={ref} onChange={v => setRef(v.toUpperCase())} /><Act onClick={async () => { const r = await call('POST', '/check', { kind: 'kartu_hadiah', code: ref }, 'device'); toast(`Saldo ${rp(r.balance)}`); setAmt(Math.min(left, r.balance)) }}>Cek saldo</Act></div></F>}
    {m === 'saldo' && customer && <p className="mut">Saldo {customer.name}: {rp(customer.store_credit)}</p>}
    {m === 'tempo' && customer && <><p className="mut">Utang {customer.name} sekarang {rp(customer.debt)}, batas {rp(customer.credit_limit)}.{customer.debt + amount > customer.credit_limit && <b className="bad"> Transaksi ini melewati batas dan akan ditandai untuk pemilik.</b>}</p><F label="Jatuh tempo"><Text type="date" value={due} onChange={setDue} /></F></>}
    {['kartu', 'transfer', 'ewallet', 'qris', 'kanal'].includes(m) && <F label={m === 'kartu' ? 'Nomor persetujuan EDC (boleh kosong)' : m === 'kanal' ? 'Nomor pesanan aplikasi (boleh kosong)' : 'Nomor referensi (boleh kosong)'}><Text value={ref} onChange={setRef} /></F>}
    {m === 'transfer' && set.bank_info && <p className="card sm" style={{ whiteSpace: 'pre-wrap' }}>{set.bank_info}</p>}
  </Modal>
}
/** Ucapkan pembayaran masuk, pengganti kotak suara. */
export function say(n: number) {
  if (localStorage.getItem('suara') !== '0') speak(`Pembayaran ${num(n).replace(/\./g, '')} rupiah diterima`)
}
export function speak(t: string) {
  if (window.KasirBridge?.say) return window.KasirBridge.say(t)
  if (!('speechSynthesis' in window)) return
  const u = new SpeechSynthesisUtterance(t)
  u.lang = 'id-ID'; speechSynthesis.speak(u)
}
