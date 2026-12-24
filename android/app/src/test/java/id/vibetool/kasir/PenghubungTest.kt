package id.vibetool.kasir

import org.junit.Assert.assertEquals
import org.junit.Test
import java.net.Socket

class PenghubungTest {
    private fun baca(s: Socket, n: Int): String {
        s.soTimeout = 5000
        return String(ByteArray(n) { s.getInputStream().read().toByte() })
    }

    @Test
    fun meneruskanBarisUtuhDanMenyimpanYangTerakhir() {
        val h = Penghubung(0)
        val a = Socket("127.0.0.1", h.port)
        val b = Socket("127.0.0.1", h.port)
        Thread.sleep(200)
        a.getOutputStream().write("sa".toByteArray())
        a.getOutputStream().flush()
        Thread.sleep(50)
        a.getOutputStream().write("tu\ndua\n".toByteArray())
        assertEquals("satu\ndua\n", baca(b, 9))
        val c = Socket("127.0.0.1", h.port)
        assertEquals("satu\ndua\n", baca(c, 9))
        b.getOutputStream().write("balas\n".toByteArray())
        assertEquals("balas\n", baca(a, 6))
        h.tutup()
        assertEquals(-1, runCatching { b.getInputStream().read() }.getOrDefault(-1))
    }
}
