package com.mikhpay.forwarder

import java.net.URI

/**
 * Kebijakan URL untuk webhook & pengiriman token GoBiz (K-03).
 *
 * Aturan: https SELALU boleh; http HANYA bila host adalah IP privat RFC1918
 * (10/8, 172.16/12, 192.168/16), 127.0.0.1/::1, atau localhost; http ke host
 * publik = DITOLAK (jangan kirim apa pun, catat FAILED, beri tahu pengguna).
 *
 * Sengaja TIDAK memakai networkSecurityConfig / usesCleartextTraffic=false:
 * config OS tidak bisa menyatakan rentang RFC1918, jadi pelarangan cleartext
 * global akan ikut mematikan pengecualian IP-privat yang sah (server lokal
 * http://192.168.x.x, sesuai README). Kebijakan ini ditegakkan di kode,
 * di satu helper bersama ini, di semua titik pengiriman.
 */
object UrlPolicy {

    enum class Verdict {
        /** https — selalu diizinkan. */
        HTTPS,
        /** http ke host privat/lokal — diizinkan dengan peringatan eksplisit di UI. */
        HTTP_PRIVATE,
        /** http ke host publik — ditolak, jangan kirim. */
        BLOCKED_PUBLIC_HTTP,
        /** Bukan URL http(s) yang valid (skema lain, tanpa host, kosong). */
        INVALID
    }

    fun classify(rawUrl: String): Verdict {
        val url = rawUrl.trim()
        if (url.isEmpty()) return Verdict.INVALID
        val uri = try {
            URI(url)
        } catch (_: Exception) {
            return Verdict.INVALID
        }
        val scheme = uri.scheme?.lowercase() ?: return Verdict.INVALID
        val host = uri.host ?: return Verdict.INVALID
        return when (scheme) {
            "https" -> Verdict.HTTPS
            "http" -> if (isPrivateHost(host)) Verdict.HTTP_PRIVATE else Verdict.BLOCKED_PUBLIC_HTTP
            else -> Verdict.INVALID
        }
    }

    /** true bila URL boleh dipakai untuk mengirim kredensial (https, atau http privat). */
    fun isAllowed(rawUrl: String): Boolean {
        val verdict = classify(rawUrl)
        return verdict == Verdict.HTTPS || verdict == Verdict.HTTP_PRIVATE
    }

    /** true bila URL memakai http tanpa enkripsi ke host privat (wajib tampilkan peringatan di UI). */
    fun isHttpPrivate(rawUrl: String): Boolean = classify(rawUrl) == Verdict.HTTP_PRIVATE

    /** RFC1918 (10/8, 172.16/12, 192.168/16), loopback, atau localhost. */
    fun isPrivateHost(host: String): Boolean {
        val h = host.trim().removePrefix("[").removeSuffix("]").lowercase()
        if (h == "localhost" || h == "127.0.0.1" || h == "::1") return true
        val parts = h.split(".")
        if (parts.size != 4) return false
        val octets = parts.map { it.toIntOrNull() ?: return false }
        if (octets.any { it < 0 || it > 255 }) return false
        val (a, b) = octets
        return when {
            a == 10 -> true
            a == 172 && b in 16..31 -> true
            a == 192 && b == 168 -> true
            else -> false
        }
    }
}
