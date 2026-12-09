package gr.cityrova.app;

import android.os.Bundle;
import android.os.SystemClock;
import android.webkit.WebView;
import androidx.activity.EdgeToEdge;
import androidx.core.splashscreen.SplashScreen;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.WebViewListener;
import gr.cityrova.app.links.LinksPlugin;
import gr.cityrova.app.walk.WalkRecorderPlugin;

public class MainActivity extends BridgeActivity {

    /** The longest the launch screen waits for the page, so a slow WebView never holds the app back. */
    private static final long SPLASH_MAX_MS = 4000;

    /** How long the launch screen stays over the page once the page is ready (www's opening waits 0.3 s for it). */
    private static final long SPLASH_EXIT_DELAY_MS = 200;

    private volatile boolean pageVisible = false;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        // The launch screen stays until the page has drawn: its loading screen (www/index.html #boot) starts on the
        // same picture, so the hand-off does not show; without this, one blank frame of the WebView came between.
        // installSplashScreen goes before super.onCreate, the condition after it (it needs the AppCompat theme
        // BridgeActivity sets there).
        SplashScreen splash = SplashScreen.installSplashScreen(this);
        long shownAt = SystemClock.uptimeMillis();

        registerPlugin(WalkRecorderPlugin.class);
        registerPlugin(LinksPlugin.class);
        super.onCreate(savedInstanceState);
        EdgeToEdge.enable(this);
        splash.setKeepOnScreenCondition(() -> !pageVisible && SystemClock.uptimeMillis() - shownAt < SPLASH_MAX_MS);
        // No fade out: the page under it shows the same picture, and the system's fade let a frame or two of the
        // WebView's bare background through. A short wait covers the page's first paint on slow phones.
        splash.setOnExitAnimationListener((view) -> view.getView().postDelayed(view::remove, SPLASH_EXIT_DELAY_MS));

        bridge.addWebViewListener(new WebViewListener() {
            @Override
            public void onPageCommitVisible(WebView view, String url) {
                // The next frame shows the page: release the launch screen after it.
                view.postVisualStateCallback(0, new WebView.VisualStateCallback() {
                    @Override
                    public void onComplete(long requestId) {
                        pageVisible = true;
                    }
                });
            }
        });
    }
}
