const net = require('node:net'), fs = require('node:fs'), os = require('node:os'), path = require('node:path')
const { execFile } = require('node:child_process')

/** Printer jaringan (port 9100). */
function tcp(host, data, wait = 5000) {
  const [h, p] = host.split(':')
  return new Promise((ok, no) => {
    const s = net.connect({ host: h, port: Number(p) || 9100 })
    const fail = () => { s.destroy(); no(new Error(`Printer ${h} tidak menjawab. Periksa jaringan dan alamatnya.`)) }
    s.setTimeout(wait, fail)
    s.on('error', fail)
    s.on('connect', () => s.end(data, () => ok()))
  })
}
/** Printer yang terpasang di Windows (USB, Bluetooth, LAN dengan driver), dikirim mentah. Di Linux dan Mac memakai lp. */
function sistem(name, data, script) {
  const f = path.join(os.tmpdir(), `struk-${process.pid}-${Date.now()}.bin`)
  fs.writeFileSync(f, data)
  const [cmd, args] = process.platform === 'win32' ? ['powershell.exe', ['-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', script, '-Printer', name, '-Berkas', f]] : ['lp', ['-d', name, '-o', 'raw', f]]
  return new Promise((ok, no) => execFile(cmd, args, { windowsHide: true, timeout: 20000 }, e => { fs.rm(f, () => {}); e ? no(new Error(`Printer ${name} gagal mencetak.`)) : ok() }))
}
exports.kirim = (address, data, script) => {
  const i = address.indexOf(':'), k = address.slice(0, i), r = address.slice(i + 1)
  if (k === 'tcp') return tcp(r, data)
  if (k === 'win') return sistem(r, data, script)
  return Promise.reject(new Error('Alamat printer tidak dikenal.'))
}
