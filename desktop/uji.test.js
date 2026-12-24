const test = require('node:test'), assert = require('node:assert'), net = require('node:net')
const { rapikan } = require('./alamat'), { kirim } = require('./cetak')

test('alamat server', () => {
  assert.equal(rapikan(' kasir.toko.id/ '), 'https://kasir.toko.id')
  assert.equal(rapikan('192.168.1.10:8000'), 'http://192.168.1.10:8000')
  assert.equal(rapikan('https://192.168.1.10/x'), 'https://192.168.1.10')
  for (const x of ['', 'a b', 'javascript:alert(1)', 'file:///x', '..']) assert.equal(rapikan(x), null)
})
test('printer jaringan menerima data utuh', async () => {
  const got = new Promise(r => { const s = net.createServer(c => { const b = []; c.on('data', d => b.push(d)); c.on('end', () => { s.close(); r(Buffer.concat(b)) }) }); s.listen(0, '127.0.0.1', () => { s.port = s.address().port; kirim('tcp:127.0.0.1:' + s.port, Buffer.alloc(100000, 7)) }) })
  assert.equal((await got).length, 100000)
})
test('printer jaringan mati memberi pesan jelas', () => assert.rejects(kirim('tcp:127.0.0.1:1', Buffer.from('x')), /tidak menjawab/))
test('alamat asing ditolak', () => assert.rejects(kirim('file:/etc', Buffer.from('x')), /tidak dikenal/))
