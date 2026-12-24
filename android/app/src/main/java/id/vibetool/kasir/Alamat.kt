package id.vibetool.kasir

/** Alamat server yang diketik pengguna. */
object Alamat {
    private val lokal = Regex("""^(localhost|10\..*|127\..*|192\.168\..*|172\.(1[6-9]|2\d|3[01])\..*|[^.]+|.*\.local)$""")

    /** "kasir.toko.id" menjadi https, "192.168.1.10:8000" menjadi http. null bila tidak masuk akal. */
    fun rapikan(s: String): String? {
        val m = Regex("""^(?:(https?)://)?([A-Za-z0-9.-]+)(:\d{1,5})?(?:/.*)?$""").matchEntire(s.trim()) ?: return null
        val (skema, host, port) = m.destructured
        if (host.startsWith(".") || host.endsWith(".") || host.contains("..")) return null
        return (skema.ifEmpty { if (lokal.matches(host)) "http" else "https" }) + "://" + host.lowercase() + port
    }

    fun asal(url: String?): String? = url?.let { Regex("""^https?://[^/?#]+""").find(it)?.value?.lowercase() }
}
