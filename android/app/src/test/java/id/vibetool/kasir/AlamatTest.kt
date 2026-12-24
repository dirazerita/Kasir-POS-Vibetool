package id.vibetool.kasir

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class AlamatTest {
    @Test
    fun rapikan() {
        assertEquals("https://kasir.toko.id", Alamat.rapikan(" kasir.toko.id/ "))
        assertEquals("http://192.168.1.10:8000", Alamat.rapikan("192.168.1.10:8000"))
        assertEquals("https://192.168.1.10", Alamat.rapikan("https://192.168.1.10/masuk"))
        assertEquals("http://kasir.local", Alamat.rapikan("Kasir.local"))
        assertNull(Alamat.rapikan("javascript:alert(1)"))
        assertNull(Alamat.rapikan("a b"))
        assertNull(Alamat.rapikan(""))
    }

    @Test
    fun asal() {
        assertEquals("https://kasir.toko.id", Alamat.asal("https://Kasir.toko.id/s/abc?x=1"))
        assertNull(Alamat.asal("file:///etc/hosts"))
    }
}
