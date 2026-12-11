# Add project specific ProGuard rules here.
# By default, the noise in this file is disabled.

# H-06: di build release, buang panggilan Log debug/verbose agar isi
# notifikasi atau data lain tidak pernah tertulis ke logcat dari APK release.
# (ProGuard hanya aktif di build release — minifyEnabled true.)
-assumenosideeffects class android.util.Log {
    public static *** d(...);
    public static *** v(...);
}

# Keep OkHttp rules if needed
-keepattributes Signature, *Annotation*, InnerClasses
-dontwarn okhttp3.**
-dontwarn okio.**
-dontwarn javax.annotation.**
-dontwarn org.conscrypt.**
# Keep our listener classes
-keep class com.mikhpay.forwarder.MikhPayListenerService { *; }
