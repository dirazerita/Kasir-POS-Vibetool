package id.vibetool.kasir

import java.io.InputStream
import java.net.InetSocketAddress
import java.net.ServerSocket
import java.net.Socket
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.LinkedBlockingQueue
import kotlin.concurrent.thread

/**
 * Penghubung pesanan antarperangkat di jaringan toko. Tiap baris dari satu perangkat diteruskan ke semua yang lain,
 * dan yang terakhir disimpan untuk perangkat yang baru menyala. Isinya sudah disandikan, jadi penghubung tidak bisa membacanya.
 */
class Penghubung(port: Int) {
    private class Klien(val s: Socket) {
        val antre = LinkedBlockingQueue<ByteArray>(2000)
    }

    private val server = ServerSocket().apply { reuseAddress = true; bind(InetSocketAddress(port)) }
    private val klien = CopyOnWriteArrayList<Klien>()
    private val log = ArrayDeque<ByteArray>()
    val port get() = server.localPort

    init {
        thread(isDaemon = true, name = "penghubung") {
            while (!server.isClosed) {
                val s = runCatching { server.accept() }.getOrNull() ?: break
                if (klien.size >= 40) s.close() else terima(s)
            }
        }
    }

    private fun terima(s: Socket) {
        s.tcpNoDelay = true
        s.keepAlive = true
        val k = Klien(s)
        synchronized(log) {
            log.forEach { k.antre.offer(it) }
            klien.add(k)
        }
        thread(isDaemon = true) {
            runCatching { val o = s.getOutputStream(); while (true) { o.write(k.antre.take()); if (k.antre.isEmpty()) o.flush() } }
            lepas(k)
        }
        thread(isDaemon = true) {
            runCatching { baris(s.getInputStream()) { sebar(k, it) } }
            lepas(k)
        }
    }

    private fun sebar(dari: Klien, b: ByteArray) = synchronized(log) {
        log.addLast(b)
        if (log.size > 500) log.removeFirst()
        // Perangkat yang macet diputus supaya tidak menahan yang lain; ia menyambung lagi sendiri.
        klien.forEach { if (it !== dari && !it.antre.offer(b)) lepas(it) }
    }

    private fun lepas(k: Klien) {
        klien.remove(k)
        runCatching { k.s.close() }
        k.antre.clear()
        k.antre.offer(ByteArray(0))
    }

    fun tutup() {
        runCatching { server.close() }
        klien.forEach { lepas(it) }
    }

    companion object {
        private const val BATAS = 4_000_000

        /** Bagi aliran menjadi baris, termasuk tanda akhirnya. */
        fun baris(i: InputStream, ada: (ByteArray) -> Unit) {
            val buf = java.io.ByteArrayOutputStream()
            val b = ByteArray(16384)
            while (true) {
                val n = i.read(b)
                if (n < 0) return
                var from = 0
                for (x in 0 until n) if (b[x] == '\n'.code.toByte()) {
                    buf.write(b, from, x + 1 - from)
                    ada(buf.toByteArray())
                    buf.reset()
                    from = x + 1
                }
                buf.write(b, from, n - from)
                if (buf.size() > BATAS) return
            }
        }
    }
}
