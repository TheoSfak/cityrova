package gr.cityrova.app.links

import android.content.pm.ApplicationInfo
import android.os.CancellationSignal
import androidx.core.content.ContextCompat
import androidx.credentials.CredentialManager
import androidx.credentials.CredentialManagerCallback
import androidx.credentials.CustomCredential
import androidx.credentials.GetCredentialRequest
import androidx.credentials.GetCredentialResponse
import androidx.credentials.exceptions.GetCredentialCancellationException
import androidx.credentials.exceptions.GetCredentialException
import androidx.credentials.exceptions.NoCredentialException
import com.google.android.libraries.identity.googleid.GetSignInWithGoogleOption
import com.google.android.libraries.identity.googleid.GoogleIdTokenCredential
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
 *   config() → { debug, apiBase, linkHost, googleSignIn, push }: the API server and App Link host this build was made
 *   for, and whether it was built with a Google client id (gradle -PcityrovaGoogleClientId=…).
 *   googleSignIn() → { idToken }: Google's "Sign in with Google" sheet (Credential Manager); the web layer sends
 *   the id token to POST /auth/google. Rejects with code CANCELLED, UNAVAILABLE or FAILED.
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
            put("googleSignIn", context.getString(R.string.cityrova_google_client_id).isNotBlank())
            put("push", context.resources.getBoolean(R.bool.cityrova_push))
        })
    }

    @PluginMethod
    fun googleSignIn(call: PluginCall) {
        val clientId = context.getString(R.string.cityrova_google_client_id)
        val host = activity
        if (clientId.isBlank() || host == null) {
            call.reject("Google sign-in is not set up in this build", "UNAVAILABLE")
            return
        }
        val request = GetCredentialRequest.Builder()
            .addCredentialOption(GetSignInWithGoogleOption.Builder(clientId).build())
            .build()
        CredentialManager.create(host).getCredentialAsync(
            host, request, CancellationSignal(), ContextCompat.getMainExecutor(host),
            object : CredentialManagerCallback<GetCredentialResponse, GetCredentialException> {
                override fun onResult(result: GetCredentialResponse) {
                    val credential = result.credential
                    if (credential is CustomCredential && credential.type == GoogleIdTokenCredential.TYPE_GOOGLE_ID_TOKEN_CREDENTIAL) {
                        try {
                            val token = GoogleIdTokenCredential.createFrom(credential.data).idToken
                            call.resolve(JSObject().apply { put("idToken", token) })
                        } catch (e: Exception) {
                            call.reject("Google returned an unreadable credential", "FAILED")
                        }
                    } else {
                        call.reject("Google returned an unexpected credential", "FAILED")
                    }
                }

                override fun onError(e: GetCredentialException) {
                    when (e) {
                        is GetCredentialCancellationException -> call.reject("Cancelled", "CANCELLED")
                        is NoCredentialException -> call.reject(e.message ?: "No Google account", "UNAVAILABLE")
                        else -> call.reject(e.message ?: "Google sign-in failed", "FAILED")
                    }
                }
            },
        )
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
