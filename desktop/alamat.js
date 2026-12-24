/** Alamat server yang diketik pengguna: "kasir.toko.id" menjadi https, alamat jaringan lokal menjadi http. */
const lokal = /^(localhost|10\..*|127\..*|192\.168\..*|172\.(1[6-9]|2\d|3[01])\..*|[^.]+|.*\.local)$/i
exports.rapikan = s => {
  const m = /^(?:(https?):\/\/)?([a-z0-9.-]+)(:\d{1,5})?(?:\/.*)?$/i.exec(String(s ?? '').trim())
  if (!m || m[2].startsWith('.') || m[2].endsWith('.') || m[2].includes('..')) return null
  return `${m[1] ? m[1].toLowerCase() : lokal.test(m[2]) ? 'http' : 'https'}://${m[2].toLowerCase()}${m[3] ?? ''}`
}
