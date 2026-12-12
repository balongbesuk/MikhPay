package com.mikhpay.forwarder

/**
 * Pembaca nominal notifikasi pembayaran — SATU sumber kebenaran dipakai
 * listener (notifikasi nyata) dan tombol "Uji Pola" di Pengaturan Lanjutan,
 * supaya hasil uji selalu sama dengan perilaku nyata.
 *
 * Urutan: regex kustom pengguna → prefix Rp/IDR eksplisit → angka tanpa
 * prefix HANYA bila ada konteks "uang masuk" (masuk/terima/credit/received).
 * Tanpa konteks itu, nomor referensi/HP/OTP tidak dianggap nominal.
 * Filter arah dana (uang keluar) TIDAK di sini — listener menjalankannya
 * lebih dulu sebelum nominal dibaca.
 */
object AmountParser {

    /** Maks. panjang teks notifikasi yang diproses regex. */
    private const val MAX_TEXT_LENGTH = 1000

    /** Konteks "uang masuk" yang wajib ada sebelum angka tanpa Rp dibaca. */
    private val INCOMING_CONTEXT_KEYWORDS = listOf(
        "masuk",
        "terima",
        "credit",
        "received"
    )

    /**
     * Kata tepat sebelum angka polos yang menandainya BUKAN nominal
     * (nomor referensi/kode/OTP/tanggal/jam) — kandidat seperti itu dilewati.
     */
    private val PLAIN_NUMBER_BLOCKERS = listOf(
        "ref", "referensi", "kode", "otp", "pin", "id", "no.", "no:", "#",
        "tanggal", "tgl", "pukul", "jam", "berakhiran", "xxxx"
    )

    fun extract(title: String, body: String, customRegexStr: String): String? {
        val fullText = "$title $body".take(MAX_TEXT_LENGTH)

        // Regex 0: regex kustom pengguna bila diatur.
        if (customRegexStr.isNotEmpty()) {
            try {
                val customRegex = Regex(customRegexStr, RegexOption.IGNORE_CASE)
                val match = customRegex.find(fullText)
                if (match != null) {
                    val matchedVal = if (match.groupValues.size > 1) match.groupValues[1] else match.value
                    return matchedVal.replace(".", "").replace(",", "").trim()
                }
            } catch (_: Exception) {
                // Pola kustom rusak: lanjut ke pola bawaan, jangan gagal total.
            }
        }

        // Regex 1: prefix Rp/IDR eksplisit (Rp 10.045, Rp. 10.045, IDR 10,000).
        // Lookahead huruf menolak singkatan seperti "Rp5rb" agar tidak terbaca 5.
        val rpRegex = Regex(
            """(?:Rp\.?|IDR)\s*([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]{1,3}(?:,[0-9]{3})+|[0-9]+)(?![0-9A-Za-z])""",
            RegexOption.IGNORE_CASE
        )
        rpRegex.find(fullText)?.let {
            return it.groupValues[1].replace(".", "").replace(",", "").trim()
        }

        // Angka tanpa prefix hanya bila ada konteks "uang masuk".
        val lowerText = fullText.lowercase()
        if (!INCOMING_CONTEXT_KEYWORDS.any { lowerText.contains(it) }) {
            return null
        }

        // Regex 2a: angka berkelompok ribuan (10.045 / 10,045).
        val groupedRegex = Regex("""(?<![0-9.,:/-])([0-9]{1,3}(?:\.[0-9]{3})+|[0-9]{1,3}(?:,[0-9]{3})+)(?![0-9.,:/A-Za-z-])""")
        groupedRegex.find(fullText)?.let {
            return it.groupValues[1].replace(".", "").replace(",", "").trim()
        }

        // Regex 2b: angka polos 4–8 digit ("5000 masuk"). Kandidat yang
        // didahului penanda referensi/kode/OTP/tanggal/jam dilewati, dan
        // pemisah tanggal/jam (12/12, 18:48, 2026-12-13) tidak ikut terbaca
        // karena lookaround menolak angka yang menempel pada / : - . ,
        val plainRegex = Regex("""(?<![0-9.,:/-])([0-9]{4,8})(?![0-9.,:/A-Za-z-])""")
        for (candidate in plainRegex.findAll(fullText)) {
            // Jendela sempit: penanda hanya memblokir angka yang langsung
            // mengikutinya, bukan nominal sah sesudahnya dalam kalimat sama.
            val before = fullText.substring(maxOf(0, candidate.range.first - 14), candidate.range.first)
                .lowercase()
            // Penanda diperiksa per kata agar "id" tidak ikut menangkap kata
            // lain yang kebetulan mengandung huruf itu.
            val wordsBefore = before.split(Regex("[^a-z#]+")).filter { it.isNotEmpty() }
            if (wordsBefore.any { it in PLAIN_NUMBER_BLOCKERS } ||
                before.contains("no.") || before.contains("no:")
            ) continue
            return candidate.groupValues[1]
        }

        return null
    }
}
