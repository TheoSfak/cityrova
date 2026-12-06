// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release
// (docs/IOS_RELEASE.md). Port of android/.../links/LinksPlugin.kt.

import Capacitor
import Foundation

/**
 * Build settings for the web layer, as on Android:
 *   config() → { debug, apiBase, linkHost }: the API server and Universal Link host this build was made
 *   for (Info.plist CityrovaApiBase / CityrovaLinkHost, from the CITYROVA_* build settings).
 *   installReferrer() → { referrer: null }: the App Store passes nothing like Play's Install Referrer,
 *   so on iOS a shared link opens its target only once the app is installed (Universal Links).
 */
@objc(LinksPlugin)
public class LinksPlugin: CAPPlugin, CAPBridgedPlugin {
    public let identifier = "LinksPlugin"
    public let jsName = "Links"
    public let pluginMethods: [CAPPluginMethod] = [
        CAPPluginMethod(name: "config", returnType: CAPPluginReturnPromise),
        CAPPluginMethod(name: "installReferrer", returnType: CAPPluginReturnPromise),
    ]

    @objc func config(_ call: CAPPluginCall) {
        #if DEBUG
        let debug = true
        #else
        let debug = false
        #endif
        call.resolve([
            "debug": debug,
            "apiBase": Bundle.main.object(forInfoDictionaryKey: "CityrovaApiBase") as? String ?? "",
            "linkHost": Bundle.main.object(forInfoDictionaryKey: "CityrovaLinkHost") as? String ?? "",
        ])
    }

    @objc func installReferrer(_ call: CAPPluginCall) {
        call.resolve(["referrer": NSNull()])
    }
}
