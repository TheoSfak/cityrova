// NOT YET COMPILED: written on Windows without Xcode. Build and test on a Mac before release.

import Capacitor

/// The app's bridge: Capacitor's view controller plus CITYROVA's own native plugins
/// (the same two the Android MainActivity registers).
class CityrovaViewController: CAPBridgeViewController {
    override open func capacitorDidLoad() {
        bridge?.registerPluginInstance(WalkRecorderPlugin())
        bridge?.registerPluginInstance(LinksPlugin())
    }
}
