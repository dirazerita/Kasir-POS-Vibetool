const net = require('node:net'), os = require('node:os')

/** Aliran TCP untuk timbangan jaringan, dan penghubung pesanan antarperangkat di jaringan toko. */
const BARIS = 4_000_000, SISA = 500
module.exports = function buat(kirim) {
  const conn = new Map()
  let n = 0, hub = null
  function open({ address }) {
    const m = /^tcp:([\w.-]+):(\d{1,5})$/.exec(address)
    if (!m) throw new Error('Alamat tidak dikenal.')
    return new Promise((ok, no) => {
      const s = net.connect({ host: m[1], port: Number(m[2]) }), id = String(++n)
      s.setNoDelay(true)
      s.setTimeout(5000, () => s.destroy(new Error('waktu habis')))
      s.once('connect', () => { s.setTimeout(0); conn.set(id, s); ok({ id }) })
      s.on('data', d => kirim(id, d.toString('base64')))
      s.on('error', () => no(new Error(`${m[1]} tidak menjawab. Periksa jaringan dan alamatnya.`)))
      s.on('close', () => { if (conn.delete(id)) kirim(id, null) })
    })
  }
  /** Tiap baris dari satu perangkat diteruskan ke semua yang lain. Isinya sudah disandikan; penghubung tidak bisa membacanya. */
  function serve({ port }) {
    if (hub) return { ips: ips() }
    const live = new Set(), log = []
    return new Promise((ok, no) => {
      const s = net.createServer(c => {
        if (live.size >= 40) return c.destroy()
        let buf = ''
        c.setNoDelay(true); c.setKeepAlive(true, 15000); c.setEncoding('latin1')
        for (const x of log) c.write(x, 'latin1')
        live.add(c)
        c.on('data', d => {
          buf += d
          for (let i; (i = buf.indexOf('\n')) >= 0; buf = buf.slice(i + 1)) {
            const l = buf.slice(0, i + 1)
            log.push(l); if (log.length > SISA) log.shift()
            for (const o of live) if (o !== c && o.writableLength < 8 * BARIS) o.write(l, 'latin1')
          }
          if (buf.length > BARIS) c.destroy()
        })
        c.on('error', () => {}); c.on('close', () => live.delete(c))
      })
      s.on('error', e => { hub = null; no(new Error(e.code === 'EADDRINUSE' ? `Pintu ${port} dipakai aplikasi lain.` : 'Penghubung tidak bisa dinyalakan.')) })
      s.listen(port, () => { hub = { s, live }; ok({ ips: ips(), port: s.address().port }) })
    })
  }
  const ips = () => Object.values(os.networkInterfaces()).flat().filter(x => x.family === 'IPv4' && !x.internal).map(x => x.address)
  const cmd = {
    open, serve,
    ports: () => ({ ports: [] }),
    write: ({ id, data }) => { const s = conn.get(id); if (!s) throw new Error('Sambungan sudah tertutup.'); s.write(Buffer.from(data, 'base64')); return {} },
    close: ({ id }) => { const s = conn.get(id); conn.delete(id); s?.destroy(); return {} },
    unserve: () => { hub?.live.forEach(c => c.destroy()); hub?.s.close(); hub = null; return {} },
  }
  return async (f, a) => { try { if (!Object.hasOwn(cmd, f)) throw new Error('Perintah tidak dikenal.'); return await cmd[f](a) } catch (e) { return { error: e.message } } }
}
