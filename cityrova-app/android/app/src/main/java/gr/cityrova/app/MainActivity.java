package gr.cityrova.app;

import android.os.Bundle;
import androidx.activity.EdgeToEdge;
import com.getcapacitor.BridgeActivity;
import gr.cityrova.app.links.LinksPlugin;
import gr.cityrova.app.walk.WalkRecorderPlugin;

public class MainActivity extends BridgeActivity {

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        registerPlugin(WalkRecorderPlugin.class);
        registerPlugin(LinksPlugin.class);
        super.onCreate(savedInstanceState);
        EdgeToEdge.enable(this);
    }
}
