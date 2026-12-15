import SwiftUI
import Capacitor
import WebKit

public struct CapacitorView: UIViewControllerRepresentable {
    public func makeUIViewController(context: Context) -> CAPBridgeViewController {
        TufferoBridgeViewController()
    }

    public func updateUIViewController(_ vc: CAPBridgeViewController, context: Context) {}
}

/// D-224: mendaftarkan penanganan tautan e-wallet. Ditaruh di berkas ini supaya tidak perlu menambah berkas ke proyek Xcode.
class TufferoBridgeViewController: CAPBridgeViewController {
    override func capacitorDidLoad() {
        bridge?.registerPluginInstance(ExternalSchemePlugin())
    }
}

/// Tautan skema aplikasi (mis. gojek://, shopeeid://) dari dalam iframe Midtrans/DOKU. Capacitor hanya membuka skema asing
/// bila navigasinya di frame utama; di iframe WKWebView menolaknya diam-diam. http(s) dan skema internal tidak disentuh.
class ExternalSchemePlugin: CAPPlugin, CAPBridgedPlugin {
    let identifier = "ExternalSchemePlugin"
    let jsName = "TufferoExternalScheme"
    let pluginMethods: [CAPPluginMethod] = []

    private static let webSchemes: Set<String> = ["http", "https", "about", "data", "blob", "file", "capacitor"]

    override func shouldOverrideLoad(_ navigationAction: WKNavigationAction) -> NSNumber? {
        guard let url = navigationAction.request.url,
              let scheme = url.scheme?.lowercased(),
              !ExternalSchemePlugin.webSchemes.contains(scheme) else {
            return nil
        }

        DispatchQueue.main.async {
            UIApplication.shared.open(url, options: [:], completionHandler: nil)
        }

        return true
    }
}
