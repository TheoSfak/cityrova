package gr.cityrova.app.links

import android.content.pm.ApplicationInfo
import com.android.installreferrer.api.InstallReferrerClient
import com.android.installreferrer.api.InstallReferrerStateListener
import com.getcapacitor.JSObject
import com.getcapacitor.Plugin
import com.getcapacitor.PluginCall
import com.getcapacitor.PluginMethod
import com.getcapacitor.annotation.CapacitorPlugin
import gr.cityrova.app.R
import java.util.concurrent.atomic.AtomicBoolean

/**
 * Build settings and deferred deep linking for the web layer.
 *   config() → { debug, apiBase, linkHost }: the API server and App Link host this build was made for.
 *   installReferrer() → { referrer }: the Play Install Referrer string ("route:12" when the install came
 *   from a shared link's Play Store button), or null when Play has none (organic, sideloaded, no Play).
 * Debug builds also accept the referrer as an intent extra, to test the flow without the Play Store:
 *   adb shell am start -n gr.cityrova.app/.MainActivity --es crv_referrer "club:12"
 */
@CapacitorPlugin(name = "Links")
class LinksPlugin : Plugin() {

    private val debug: Boolean
        get() = (context.applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE) != 0

    @PluginMethod
    fun config(call: PluginCall) {
        call.resolve(JSObject().apply {
            put("debug", debug)
            put("apiBase", context.getString(R.string.cityrova_api_base))
            put("linkHost", context.getString(R.string.cityrova_link_host))
        })
    }

    @PluginMethod
    fun installReferrer(call: PluginCall) {
        if (debug) {
            activity?.intent?.getStringExtra("crv_referrer")?.let { fake ->
                call.resolve(JSObject().apply { put("referrer", fake) })
                return
            }
        }
        val done = AtomicBoolean(false)
        val finish = { referrer: String? ->
            if (done.compareAndSet(false, true)) {
                call.resolve(JSObject().apply { put("referrer", referrer ?: JSObject.NULL) })
            }
        }
        val client = try {
            InstallReferrerClient.newBuilder(context).build()
        } catch (e: Exception) {
            finish(null)
            return
        }
        try {
            client.startConnection(object : InstallReferrerStateListener {
                override fun onInstallReferrerSetupFinished(responseCode: Int) {
                    val referrer = if (responseCode == InstallReferrerClient.InstallReferrerResponse.OK) {
                        try { client.installReferrer.installReferrer } catch (e: Exception) { null }
                    } else null
                    try { client.endConnection() } catch (_: Exception) { }
                    finish(referrer)
                }

                override fun onInstallReferrerServiceDisconnected() {
                    finish(null)
                }
            })
        } catch (e: Exception) {
            finish(null)
        }
    }
}
