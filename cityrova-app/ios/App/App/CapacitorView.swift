import SwiftUI
import Capacitor

public struct CapacitorView: UIViewControllerRepresentable {
    public func makeUIViewController(context: Context) -> CAPBridgeViewController {
        CityrovaViewController() // registers CITYROVA's native plugins
    }

    public func updateUIViewController(_ vc: CAPBridgeViewController, context: Context) {}
}
